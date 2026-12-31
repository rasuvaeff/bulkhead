<?php

declare(strict_types=1);

namespace Rasuvaeff\Bulkhead\Tests\Integration;

use Rasuvaeff\Bulkhead\ApcuBulkheadStore;
use Rasuvaeff\Duration\Duration;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Test]
#[Covers(ApcuBulkheadStore::class)]
final class ApcuBulkheadIntegrationTest
{
    private const string NAME = 'it';

    private ?ApcuBulkheadStore $store = null;

    #[BeforeTest]
    public function setUp(): void
    {
        if (!ApcuBulkheadStore::isAvailable()) {
            return;
        }

        apcu_clear_cache();
        $this->store = new ApcuBulkheadStore();
    }

    public function acquiresUpToMaxThenReturnsNull(): void
    {
        if ($this->store === null) {
            return;
        }

        $lease = Duration::seconds(30);

        $first = $this->store->tryAcquire(self::NAME, 2, $lease);
        $second = $this->store->tryAcquire(self::NAME, 2, $lease);
        $third = $this->store->tryAcquire(self::NAME, 2, $lease);

        Assert::true($first !== null);
        Assert::true($second !== null);
        Assert::null($third);
        Assert::same(strlen($first), 32);
        Assert::same($this->store->activeCount(self::NAME), 2);
    }

    public function activeCountsSnapshotsManyNamesPrunesExpiredAndZeroesMissing(): void
    {
        if ($this->store === null) {
            return;
        }

        Assert::true($this->store->tryAcquire('busy', 3, Duration::seconds(30)) !== null);
        Assert::true($this->store->tryAcquire('busy', 3, Duration::seconds(30)) !== null);
        Assert::true($this->store->tryAcquire('stale', 3, Duration::millis(100)) !== null);
        usleep(200_000);

        $names = array_map(static fn(int $i): string => 'proxy-' . $i, range(1, 120));
        $counts = $this->store->activeCounts(['busy', 'stale', 'missing', 'busy', ...$names]);

        Assert::same(array_slice($counts, 0, 3, preserve_keys: true), ['busy' => 2, 'stale' => 0, 'missing' => 0]);
        Assert::same(count($counts), 123);
        Assert::same(array_sum($counts), 2);
    }

    public function namesAreIsolated(): void
    {
        if ($this->store === null) {
            return;
        }

        $lease = Duration::seconds(30);

        Assert::true($this->store->tryAcquire('name-a', 1, $lease) !== null);
        Assert::true($this->store->tryAcquire('name-b', 1, $lease) !== null);
        Assert::same($this->store->activeCount('name-a'), 1);
        Assert::same($this->store->activeCount('name-b'), 1);
    }

    public function differentKeyPrefixesAreIsolated(): void
    {
        if ($this->store === null) {
            return;
        }

        $lease = Duration::seconds(30);
        $storeA = new ApcuBulkheadStore('a:');
        $storeB = new ApcuBulkheadStore('b:');

        Assert::true($storeA->tryAcquire(self::NAME, 1, $lease) !== null);
        Assert::true($storeB->tryAcquire(self::NAME, 1, $lease) !== null);
        Assert::same($storeA->activeCount(self::NAME), 1);
        Assert::same($storeB->activeCount(self::NAME), 1);
    }

    public function slotsAreStoredUnderPrefixThenName(): void
    {
        if ($this->store === null) {
            return;
        }

        $store = new ApcuBulkheadStore('px:');

        Assert::true($store->tryAcquire('slots', 2, Duration::seconds(30)) !== null);

        $stored = apcu_fetch('px:slots');
        Assert::true(is_array($stored));
        Assert::same(count($stored), 1);
        Assert::false(apcu_exists('slotspx:'));
    }

    public function aNameThatLooksLikeALockDoesNotBlockAnother(): void
    {
        if ($this->store === null) {
            return;
        }

        $store = new ApcuBulkheadStore('px:', lockMaxAttempts: 1, lockRetryMicros: 1);
        $token = $store->tryAcquire('lock:orders', 5, Duration::seconds(30));
        Assert::true($token !== null);
        $store->release('lock:orders', $token);

        Assert::true($store->tryAcquire('orders', 5, Duration::seconds(30)) !== null);
    }

    public function acquireReturnsNullWhenTheInternalLockIsHeld(): void
    {
        if ($this->store === null) {
            return;
        }

        $store = new ApcuBulkheadStore('px:', lockMaxAttempts: 3, lockRetryMicros: 50_000);
        apcu_add('px:lock#held', true, 60);

        $startedAt = hrtime(as_number: true);
        $token = $store->tryAcquire('held', 5, Duration::seconds(30));
        $elapsedMs = (hrtime(as_number: true) - $startedAt) / 1_000_000;

        Assert::null($token);
        Assert::true($elapsedMs >= 100.0);
        Assert::same($store->activeCount('held'), 0);
    }

    public function releaseLeavesTheSlotWhenTheInternalLockIsHeld(): void
    {
        if ($this->store === null) {
            return;
        }

        $store = new ApcuBulkheadStore('px:', lockMaxAttempts: 2, lockRetryMicros: 1);
        $token = $store->tryAcquire('held', 5, Duration::seconds(30));
        Assert::true($token !== null);

        apcu_add('px:lock#held', true, 60);
        $store->release('held', $token);
        apcu_delete('px:lock#held');

        Assert::same($store->activeCount('held'), 1);
    }

    public function releaseFreesASlot(): void
    {
        if ($this->store === null) {
            return;
        }

        $lease = Duration::seconds(30);
        $token = $this->store->tryAcquire(self::NAME, 1, $lease);
        Assert::true($token !== null);
        Assert::null($this->store->tryAcquire(self::NAME, 1, $lease));

        $this->store->release(self::NAME, $token);

        Assert::same($this->store->activeCount(self::NAME), 0);
        Assert::true($this->store->tryAcquire(self::NAME, 1, $lease) !== null);
    }

    public function expiredLeaseIsReclaimed(): void
    {
        if ($this->store === null) {
            return;
        }

        $shortLease = Duration::millis(100);
        Assert::true($this->store->tryAcquire(self::NAME, 1, $shortLease) !== null);
        Assert::null($this->store->tryAcquire(self::NAME, 1, $shortLease));

        usleep(200_000);

        Assert::same($this->store->activeCount(self::NAME), 0);
        Assert::true($this->store->tryAcquire(self::NAME, 1, $shortLease) !== null);
    }

    /**
     * Forks real processes that all race for the same slots, instead of asserting on a
     * single sequential process. The internal acquire lock ({@see ApcuBulkheadStore})
     * is a spinlock over `apcu_add`; a single-process test cannot tell a correct
     * compare-and-set from one whose success/failure branches are swapped, because
     * `apcu_add`'s side effect (the lock key gets set) happens either way.
     *
     * Two things are required to make this reliable rather than flaky:
     * - A rendezvous barrier (`apcu_inc`/poll) so all workers hit `tryAcquire()` at
     *   the same instant. `pcntl_fork()` itself staggers children by however long
     *   each fork + loop iteration takes; without a barrier that stagger can exceed
     *   the critical section's duration and the race window is simply missed.
     * - Measuring **peak** concurrency, not total acquisitions. A worker that
     *   legitimately released its slot lets a later one reuse it; counting
     *   acquisitions over the whole run reads that correct behavior as a violation
     *   as soon as the pack cycles through the lock faster than the hold time —
     *   which is exactly what a CPU-saturated runner (`infection --threads=max`)
     *   produces. The shared `apcu_inc` counter is incremented after acquire and
     *   decremented **before** release, so its interval is contained in the hold
     *   interval and the recorded peak can only ever undercount true concurrency:
     *   no correct run can fail. A broken `lock()` still admits several workers at
     *   once for the whole 200ms hold, so the peak exceeds $max regardless of timing.
     *
     * The lease is far longer than the hold for the same reason: a lease that could
     * expire mid-hold on a saturated runner would let the store legitimately reclaim
     * a live worker's slot and hand it to another, which is a genuine over-admission
     * of the test's own making.
     */
    public function neverExceedsMaxConcurrentUnderRealForkContention(): void
    {
        if ($this->store === null || !extension_loaded('pcntl')) {
            return;
        }

        $max = 3;
        $workers = 60;
        $resultFile = tempnam(sys_get_temp_dir(), 'bulkhead-fork-stress-');
        Assert::true($resultFile !== false);

        apcu_store('test-barrier:ready', 0);
        apcu_store('test-barrier:go', 0);
        apcu_store('test-barrier:concurrent', 0);

        $pids = [];
        for ($i = 0; $i < $workers; ++$i) {
            $pid = pcntl_fork();
            Assert::true($pid !== -1);

            if ($pid === 0) {
                $store = new ApcuBulkheadStore();
                apcu_inc('test-barrier:ready');
                while (apcu_fetch('test-barrier:go') !== 1) {
                    usleep(200);
                }

                $token = $store->tryAcquire('stress', $max, Duration::seconds(60));
                if ($token !== null) {
                    $concurrent = (int) apcu_inc('test-barrier:concurrent');
                    file_put_contents($resultFile, $concurrent . "\n", \FILE_APPEND | \LOCK_EX);
                    usleep(200_000);
                    apcu_dec('test-barrier:concurrent');
                    $store->release('stress', $token);
                }

                exit(0);
            }

            $pids[] = $pid;
        }

        while (apcu_fetch('test-barrier:ready') < $workers) {
            usleep(200);
        }
        apcu_store('test-barrier:go', 1);

        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }

        $recorded = array_filter(
            explode("\n", (string) file_get_contents($resultFile)),
            static fn(string $line): bool => $line !== '',
        );
        unlink($resultFile);

        $peak = $recorded === [] ? 0 : max(array_map(intval(...), $recorded));

        Assert::true($peak >= 1);
        Assert::true($peak <= $max);
    }
}
