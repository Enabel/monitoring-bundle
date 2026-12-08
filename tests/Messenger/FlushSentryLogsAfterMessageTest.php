<?php

/*
 * This file is part of the Enabel Monitoring package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Monitoring\Tests\Messenger;

use Enabel\Monitoring\Tests\Integration\KernelTestTrait;
use PHPUnit\Framework\TestCase;
use Sentry\EventType;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;

final class FlushSentryLogsAfterMessageTest extends TestCase
{
    use KernelTestTrait;

    public function testLogsAreSentWhenAMessageIsHandled(): void
    {
        $this->boot();
        $this->logger()->warning('Export finished with warnings');
        self::assertSame([], $this->transport()->eventsOfType(EventType::logs()), 'Logs wait for a flush.');

        $this->dispatcher()->dispatch(new WorkerMessageHandledEvent(new Envelope(new \stdClass()), 'async'));

        self::assertCount(1, $this->transport()->eventsOfType(EventType::logs()));
    }

    public function testLogsAreSentWhenAMessageFails(): void
    {
        $this->boot();
        $this->logger()->warning('Import went wrong');

        $this->dispatcher()->dispatch(new WorkerMessageFailedEvent(new Envelope(new \stdClass()), 'async', new \RuntimeException('boom')));

        self::assertCount(1, $this->transport()->eventsOfType(EventType::logs()));
    }

    private function dispatcher(): EventDispatcherInterface
    {
        $dispatcher = $this->container()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        return $dispatcher;
    }
}
