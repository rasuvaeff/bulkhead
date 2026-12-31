<?php

declare(strict_types=1);

namespace Rasuvaeff\Bulkhead\Redis;

use Predis\ClientInterface;
use Predis\Response\ErrorInterface;
use Predis\Response\ServerException;
use Rasuvaeff\Bulkhead\BulkheadMultiKeyScriptRunner;

/**
 * predis-backed {@see BulkheadMultiKeyScriptRunner}.
 *
 * Sends EVALSHA first so the (constant) script body is not re-transmitted and
 * re-hashed by Redis on every acquire/poll tick; falls back to EVAL once per
 * script cache miss (NOSCRIPT), which also loads the script into the cache.
 *
 * @api
 */
final readonly class PredisScriptRunner implements BulkheadMultiKeyScriptRunner
{
    public function __construct(
        private ClientInterface $client,
    ) {}

    #[\Override]
    public function run(string $script, string $key, array $args): int
    {
        return (int) $this->evaluate($script, [$key], $args);
    }

    #[\Override]
    public function runMany(string $script, array $keys, array $args): array
    {
        /** @var mixed $reply */
        $reply = $this->evaluate($script, $keys, $args);
        $counts = [];

        /** @var mixed $count */
        foreach (is_array($reply) ? $reply : [] as $count) {
            $counts[] = (int) $count;
        }

        return $counts;
    }

    /**
     * @param list<string>     $keys
     * @param list<int|string> $args
     */
    private function evaluate(string $script, array $keys, array $args): mixed
    {
        /** @var mixed $reply */
        $reply = $this->execute('EVALSHA', [sha1($script), count($keys), ...$keys, ...$args]);

        if ($reply instanceof ErrorInterface && $reply->getErrorType() === 'NOSCRIPT') {
            /** @var mixed $reply */
            $reply = $this->execute('EVAL', [$script, count($keys), ...$keys, ...$args]);
        }

        if ($reply instanceof ErrorInterface) {
            throw $reply instanceof ServerException ? $reply : new ServerException($reply->getMessage());
        }

        return $reply;
    }

    /**
     * A client with `exceptions => false` returns the error instead of throwing it.
     *
     * @param list<int|string> $arguments
     */
    private function execute(string $command, array $arguments): mixed
    {
        // createCommand/executeCommand are real ClientInterface methods; the
        // magic eval()/evalsha() @method annotations are not resolvable by
        // psalm across every supported predis release.
        try {
            return $this->client->executeCommand($this->client->createCommand($command, $arguments));
        } catch (ServerException $e) {
            return $e;
        }
    }
}
