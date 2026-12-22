<?php

declare(strict_types=1);

namespace Flytachi\Winter\Redis\Tests\Unit;

use Flytachi\Winter\Redis\Config\RedisConfig;
use Flytachi\Winter\Redis\RedisPool;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;

/** An address nothing listens on: the pool is built before the first connect fails. */
class NowhereRedisConfig extends RedisConfig
{
    public function setUp(): void
    {
        $this->host    = '127.0.0.1';
        $this->port    = 1;
        $this->timeout = 0.2;
    }
}

/**
 * A logger that yields on every record, as a file logger does under Swoole's hooks: the
 * write goes to an AIO thread and the coroutine waits for it.
 */
final class YieldingLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $lines = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->lines[] = (string) $message;
        if (\Swoole\Coroutine::getCid() > 0) {
            \Swoole\Coroutine::sleep(0.005);
        }
    }
}

/**
 * The first commands of a worker arrive together. Each found no pool, and while it waited
 * on the config's log record the others found none either: every one built a pool of its
 * own, only the last stayed registered, and the rest lived on unreachable — each with its
 * housekeeping timer, which shutdown() could not clear, so a stopping worker hung until
 * Swoole killed it at max_wait_time ("worker exit timeout").
 *
 * Needs no Redis server: the race is over before the first connect.
 */
#[CoversClass(RedisPool::class)]
#[RequiresPhpExtension('swoole')]
final class ConcurrentFirstUseTest extends TestCase
{
    private YieldingLogger $log;

    protected function setUp(): void
    {
        RedisPool::reset();
        $this->log = new YieldingLogger();
        RedisPool::setLogger($this->log);
    }

    protected function tearDown(): void
    {
        RedisPool::reset();
        RedisPool::setLogger(new \Psr\Log\NullLogger());
    }

    /** @return list<string> */
    private function logged(string $prefix): array
    {
        return array_values(array_filter(
            $this->log->lines,
            static fn(string $line): bool => str_starts_with($line, $prefix),
        ));
    }

    public function test_concurrent_first_use_shares_one_pool_and_one_config(): void
    {
        \Swoole\Coroutine\run(function (): void {
            $done = new \Swoole\Coroutine\WaitGroup();
            for ($i = 0; $i < 10; $i++) {
                $done->add();
                \Swoole\Coroutine::create(static function () use ($done): void {
                    \Swoole\Coroutine::defer(static fn() => $done->done());
                    try {
                        RedisPool::store(NowhereRedisConfig::class);
                    } catch (\Throwable) {
                        // nothing listens there — the pool is what is under test
                    }
                });
            }
            $done->wait();
            RedisPool::shutdown();
            // A leaked timer would keep this run() from ever returning.
            \Swoole\Timer::clearAll();
        });

        self::assertCount(1, $this->logged('config registered:'), 'one config object');
        self::assertCount(1, $this->logged('pool created:'), 'one config, one pool');
    }
}
