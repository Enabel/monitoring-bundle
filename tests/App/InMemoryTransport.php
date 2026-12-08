<?php

/*
 * This file is part of the Enabel Monitoring package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Monitoring\Tests\App;

use Sentry\Event;
use Sentry\EventType;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

/**
 * Keeps in memory what Sentry would send, so that tests can inspect it.
 * It records every event it is given, DSN or not: dropping events without a DSN is the job of the
 * SDK's HttpTransport, which this transport replaces in tests.
 */
final class InMemoryTransport implements TransportInterface
{
    /** @var list<Event> */
    private array $events = [];

    public function send(Event $event): Result
    {
        $this->events[] = $event;

        return new Result(ResultStatus::success(), $event);
    }

    public function close(?int $timeout = null): Result
    {
        return new Result(ResultStatus::success());
    }

    /**
     * @return list<Event>
     */
    public function events(): array
    {
        return $this->events;
    }

    /**
     * @return list<Event>
     */
    public function eventsOfType(EventType $type): array
    {
        return array_values(array_filter(
            $this->events,
            static fn (Event $event): bool => (string) $event->getType() === (string) $type,
        ));
    }

    public function reset(): void
    {
        $this->events = [];
    }
}
