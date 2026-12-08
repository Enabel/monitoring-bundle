<?php

/*
 * This file is part of the Enabel Monitoring package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Monitoring\Tests\Integration;

use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;
use Sentry\SentryBundle\Monolog\LogsHandler;

final class MonologConfigurationTest extends TestCase
{
    use KernelTestTrait;

    public function testAppChannelSendsLogsFromConfiguredLevel(): void
    {
        $this->boot();
        $handler = $this->logsHandler('app');
        self::assertNotNull($handler, 'The app channel must send its logs to the tracker.');
        self::assertTrue($handler->isHandling($this->record(Level::Warning)));
        self::assertFalse($handler->isHandling($this->record(Level::Info)), 'Info logs may carry personal data.');

        $this->boot(['enabel_monitoring' => ['logs_level' => 'info']]);
        $handler = $this->logsHandler('app');
        self::assertNotNull($handler);
        self::assertTrue($handler->isHandling($this->record(Level::Info)));
        self::assertFalse($handler->isHandling($this->record(Level::Debug)));
    }

    public function testRequestChannelHasNoLogsHandler(): void
    {
        $this->boot();

        self::assertNull($this->logsHandler('request'), 'The request channel logs every 404.');
    }

    public function testIssueHandlersCarryPsrProcessor(): void
    {
        $this->boot();

        $this->logger()->error('Handling message {class} failed', ['class' => 'App\Message\Import']);
        $this->logger()->error('Handling message {class} failed', ['class' => 'App\Message\Export', 'exception' => new \RuntimeException('boom')]);

        $events = $this->transport()->events();
        self::assertCount(2, $events);
        self::assertSame('Handling message App\Message\Import failed', $events[0]->getMessage());
        self::assertSame('Handling message App\Message\Export failed', $events[1]->getExtra()['monolog.message'] ?? null);
    }

    private function logsHandler(string $channel): ?LogsHandler
    {
        foreach ($this->logger($channel)->getHandlers() as $handler) {
            if ($handler instanceof LogsHandler) {
                return $handler;
            }
        }

        return null;
    }

    private function record(Level $level): LogRecord
    {
        return new LogRecord(new \DateTimeImmutable(), 'app', $level, 'm');
    }
}
