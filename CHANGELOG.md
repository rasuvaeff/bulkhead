# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 1.5.1 — 2026-12-31

- **Fixed:** the limit is enforced with a Predis client that has `exceptions => false`. The client returns errors, and `PredisScriptRunner` took a returned error for a granted slot (#68).
- **Fixed:** `PhpRedisScriptRunner` clears the last error of the client before its script. An old error of the application on the same client made the call throw and kept its slot, or lost the result of the callback (#68).
- **Fixed:** `ApcuBulkheadStore`: a bulkhead named `lock:X` no longer blocks the bulkhead `X` for ever. The key of the internal lock changed, so during a rollout the old and the new code on one host do not see each other's lock for a moment (#68).
- Documentation: when slots are lost with the store, and that APCu entries of one-off names stay.

## 1.5.0 — 2026-12-27

- **Changed:** `rasuvaeff/context` ^0.5 or ^1.0. Versions before 0.5 are no longer
  allowed; with them Composer keeps the previous release of this package.

## 1.4.3 — 2026-11-27

- Docs: the agent skill shows the `name` pattern with the `\z` anchor the code uses.

## 1.4.2 — 2026-11-22

- **Changed:** PHP 8.6 is supported: the `php` constraint is widened to
  `8.3 - 8.6` (#57). CI runs PHP 8.6 as a regular matrix entry; the
  backward-compatibility job runs on PHP 8.5.

## 1.4.1 — 2026-11-21

- Allow `rasuvaeff/context` ^0.4 and ^0.5.
- Mutation testing now runs with `--with-uncovered`, so code that tests execute but do not name in `#[Covers]` counts toward the MSI instead of being invisible. Added integration tests for `ApcuBulkheadStore` (key layout, internal lock held) and `PhpRedisScriptRunner` (script error reporting); `PublicVisibility` and parameter-default signature mutants, which no test can reach under pcov, are excluded in `infection.json5`. No `src` changes.

## 1.4.0 — 2026-10-15

- Add `ContextAwareBulkhead` and `SharedBulkhead::withContext(Context)`: the same slots, with the wait capped by a `rasuvaeff/context` budget (#48). When the budget ends first the wait ends with `ContextExpiredException`/`ContextCancelledException` — not `BulkheadFullException`, and `onRejected` is not called: the caller's exhausted budget is not an overload signal. A terminated context takes no slot. `rasuvaeff/context` ^0.3 becomes a runtime dependency.
- CI: experimental PHP 8.6 job (RC, tests only, not required).

## 1.3.0 — 2026-10-10

- Add `KeyedBulkhead`: the same wait, lease and observer semantics as `SharedBulkhead`, with the name and limit passed per call (`call(name, max, cb)`, `acquire()`, `tryAcquire()`, `availableSlots()`) — for one limit per proxy, tenant or browser context without dropping to the raw `BulkheadStore` and a hand-written `try`/`finally` (#43).
- Add `Slot`, a held slot as a value with an idempotent `release()`, returned by the new `SharedBulkhead::acquire()`/`tryAcquire()` and their `KeyedBulkhead` twins: take a slot in one place, release it where the work ends (#43). `acquire()` waits up to `maxWait` and throws `BulkheadFullException`; `tryAcquire()` never waits and returns `null`. A throwing `onAccepted` releases the slot before rethrowing, as in `call()`.
- `BulkheadFullException` now carries `waited` (time spent waiting) and `lease`, and `retryAfter(): ?Duration` returns the lease as an upper bound on when a slot frees — a `Retry-After` ceiling (#44). Both are new optional constructor parameters; an exception built by hand still works and reports `null`.
- `Sleeper\FakeSleeper` accepts an optional `onSleep` closure called after each recorded sleep, so a test can advance a fake clock without its own sleeper (#45, additive part).
- CI: tolerate roave's all-`SKIPPED` BC report, split the mutation path filter, verify the tagged commit before publishing a release.

## 1.2.0 — 2026-09-16

- Add `BatchBulkheadStore::activeCounts(list $names): array` — an active-load snapshot for many bulkheads at once, for least-loaded selection among hundreds of candidates without one store round trip per name (#38). All three bundled stores implement it: read-only for slots, `0` for names without active slots, duplicate names collapsed, first-seen order. `RedisBulkheadStore` does it in one Lua round trip that prunes expired leases and counts every key at the same server `TIME` (mutually consistent counts; any Redis error propagates, no partial result); APCu and in-memory read per name. Redis Cluster needs a hash tag in `keyPrefix` (`{bulkhead}:`) or the multi-key call fails with `CROSSSLOT`.
- Add `BulkheadMultiKeyScriptRunner::runMany(script, keys, args): list<int>`, implemented by `PredisScriptRunner` and `PhpRedisScriptRunner`. `RedisBulkheadStore` uses it for `activeCounts()` and degrades to one `activeCount()` call per name with a custom single-key `BulkheadScriptRunner`. Existing interfaces are unchanged.
- Switch the test suite's hand-rolled doubles (anonymous `BulkheadStore` scripted/throwing/poll-budget fakes and the predis `ClientInterface` fake) to `rasuvaeff/understudy` via the `rasuvaeff/understudy-testo` adapter: `scriptedStore(n)` is a `->returns(null × n, 'token')` chain (last link repeats), the poll-budget fake is `->returns(...)->then()->throws()`, an always-full store is a loose double with no stubs, and verification/reset run automatically after each test. Dev-only; no runtime changes.

## 1.1.3 — 2026-08-21

- Fix a slot leak: the `onAccepted` observer callback ran after acquire but outside the `try/finally` that guarantees `release()`, so a throwing observer (unreachable metrics backend, a `TypeError` in the closure) left the slot occupied — until lease expiry on Redis/APCu, and **permanently** with `InMemoryBulkheadStore` (which ignores the lease). The callback now runs inside the `try`.
- Document the release-path failure semantics: a `release()` exception masks the callback's exception (reachable via `getPrevious()`, which PHP chains automatically) and loses a successful result — a store exception from `call()` means "outcome unknown", never "did not happen". Pinned by tests.
- Docs: fix the name-pattern anchor shown in README.md/README.ru.md/llms.txt to the `\z` the code actually uses (`$` matches before a trailing newline); document that `keyPrefix` is trusted configuration (not validated, unlike `name`) and the token trust model (CSPRNG tokens protect against accidents, not adversaries — the trust boundary is Redis access itself).

## 1.1.2 — 2026-08-21

- Document that the store is a hard dependency: if Redis/APCu is unreachable, `call()` fails closed (throws) rather than admitting the call unboundedly. Callers who only caught `BulkheadFullException` could be surprised by an uncaught `Predis\Connection\ConnectionException` (or equivalent) on a store outage.
- Raise `rasuvaeff/property-testing-testo` to `^0.6`.

## 1.1.1 — 2026-07-25

- Reject trailing newlines in bulkhead-name validation: anchor
  `SharedBulkhead::NAME_PATTERN` with `\z` instead of `$` (PCRE `$` matches
  before a trailing `\n`, which let `"<name>\n"` pass and become the
  Redis/APCu key).

## 1.1.0 — 2026-07-25

- Ship an AI agent skill (`resources/skills/rasuvaeff-bulkhead/SKILL.md` +
  `extra.skills` in composer.json): projects using the `llm/skills` Composer
  plugin get the skill synced into `.agents/skills/` automatically on install.
- Bump `rasuvaeff/property-testing` dev dependency to `^2.6`.
- Property-generator methods in tests are now `public static` (private ones are
  removed by rector's `RemoveUnusedPrivateMethodRector` — they are only called
  via reflection).

## 1.0.1 — 2026-07-03

- `PredisScriptRunner` issues EVALSHA/EVAL through the typed
  `createCommand()`/`executeCommand()` API instead of magic `__call` — the
  `@method` annotations for `eval`/`evalsha` are not resolvable by psalm across
  every supported predis release (broke the prefer-lowest CI job).

## 1.0.0 — 2026-07-03

- Initial release: `SharedBulkhead` cross-process concurrency limiter with
  `RedisBulkheadStore` (multi-host, sorted set + Lua, EVALSHA-first script
  runners for predis and `ext-redis`), `ApcuBulkheadStore` (single-host,
  APCu spinlock) and `InMemoryBulkheadStore` (tests/CLI).
- Optional `pollJitter` desynchronizes waiters polling for a freed slot.
- `onAccepted`/`onRejected` callbacks receive the bulkhead name and the time
  waited for a slot.
- All Redis clients are optional dependencies (`suggest`): install
  `predis/predis` or `ext-redis` only if you use `RedisBulkheadStore`.
