<?php

declare(strict_types=1);

namespace StarDust\Tests\Smoke\Daemon;

use Psr\Log\NullLogger;
use StarDust\Config\Config;
use StarDust\Daemon\PidFileGuard;
use StarDust\Daemon\ShutdownSignal;
use StarDust\Exception\WatcherSingletonViolationException;
use StarDust\StarDust;
use StarDust\Tests\Smoke\Phase5TestCase;

/**
 * `StarDust::runDaemon()` (ADR 0061) starts one persistent daemon by
 * name with the same guard and loop as `bin/stardust`, and returns once
 * its shutdown signal is requested.
 */
final class RunDaemonTest extends Phase5TestCase
{
    private string $runDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->runDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'stardust-run-' . bin2hex(random_bytes(4));
        mkdir($this->runDir, 0777, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->runDir) && is_dir($this->runDir)) {
            foreach (glob($this->runDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->runDir);
        }

        parent::tearDown();
    }

    public function testAnUnknownNameIsRejectedBeforeAnythingRuns(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown daemon "tick"');

        $this->engine()->runDaemon('tick', $this->stopAfter(0));
    }

    public function testTheWatcherHoldsItsPidFileWhileItRunsAndReleasesItAfter(): void
    {
        $heldDuringRun = null;
        $signal = $this->stopAfter(1, function () use (&$heldDuringRun): void {
            $heldDuringRun ??= PidFileGuard::tryAcquire($this->runDir, 'watcher') === null;
        });

        $this->engine()->runDaemon('watcher', $signal);

        self::assertTrue($heldDuringRun, 'The pid file should be locked while the Watcher runs.');
        $after = PidFileGuard::tryAcquire($this->runDir, 'watcher');
        self::assertNotNull($after, 'The pid file should be free once the Watcher returns.');
        $after->release();
    }

    public function testASecondWatcherIsRefusedWithoutTicking(): void
    {
        $first = PidFileGuard::acquire($this->runDir, 'watcher');
        $signal = $this->stopAfter(1);

        try {
            $this->engine()->runDaemon('watcher', $signal);
            self::fail('Expected WatcherSingletonViolationException.');
        } catch (WatcherSingletonViolationException) {
            self::assertSame(0, $signal->checks, 'A refused Watcher must not reach its loop.');
        } finally {
            $first->release();
        }
    }

    public function testTheReconcilerDrainsTheSyncQueueAndReturnsOnShutdown(): void
    {
        $modelId = $this->createModel(1, 'run_daemon_model');
        $this->createField($modelId, 'string', false, 'note');
        $entryId = $this->seedEntry(1, $modelId, ['note' => 'hello']);
        $this->enqueueSyncRow($entryId);
        self::assertGreaterThan(0, $this->queuedSyncRows());

        $this->engine()->runDaemon('reconciler', $this->stopAfter(1));

        self::assertSame(0, $this->queuedSyncRows());
    }

    public function testTheLiberatorAndTheChroniclerReturnOnShutdown(): void
    {
        foreach (['liberator', 'chronicler'] as $daemon) {
            $signal = $this->stopAfter(1);

            $this->engine()->runDaemon($daemon, $signal);

            self::assertSame(2, $signal->checks, "{$daemon} should tick once and then see the shutdown.");
        }
    }

    public function testTheDaemonListNamesTheFourPersistentDaemons(): void
    {
        self::assertSame(['watcher', 'reconciler', 'liberator', 'chronicler'], StarDust::DAEMONS);
    }

    private function queuedSyncRows(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM stardust_sync_queue')->fetchColumn();
    }

    private function engine(): StarDust
    {
        return new StarDust(new Config(
            pdo: $this->pdo,
            logger: new NullLogger(),
            artifactDir: $this->runDir,
            pidFileDir: $this->runDir,
            reconcilerCapacityWaitMillis: 1,
        ));
    }

    /**
     * A signal that stays clear for its first `$clearChecks` checks and
     * is requested after that. `$onCheck` runs on every check.
     */
    private function stopAfter(int $clearChecks, ?\Closure $onCheck = null): ShutdownSignal
    {
        return new class($clearChecks, $onCheck) implements ShutdownSignal {
            public int $checks = 0;

            public function __construct(private readonly int $clearChecks, private readonly ?\Closure $onCheck)
            {
            }

            public function isRequested(): bool
            {
                $this->checks++;
                if ($this->onCheck !== null) {
                    ($this->onCheck)();
                }

                return $this->checks > $this->clearChecks;
            }
        };
    }
}
