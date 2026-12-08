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
 *
 * Like the SDK's HttpTransport, it skips every event when the client has no DSN.
 */
final class InMemoryTransport implements TransportInterface
{
    /** @var list<Event> */
    private array $events = [];

    public function __construct(private readonly ?string $dsn = null)
    {
    }

    public function send(Event $event): Result
    {
        if (null === $this->dsn || '' === $this->dsn) {
            return new Result(ResultStatus::skipped(), $event);
        }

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
