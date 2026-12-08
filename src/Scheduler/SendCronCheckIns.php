<?php

/*
 * This file is part of the Enabel Monitoring package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Monitoring\Scheduler;

use Sentry\CheckInStatus;
use Sentry\State\HubInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Stamp\RedispatchStamp;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;

/**
 * Reports the runs of scheduled messages marked MonitoredCron as cron check-ins.
 *
 * The scheduler worker receives the message with a RedispatchStamp and only forwards it to its
 * transport (SendMessageMiddleware removes the stamp once sent): it is ignored there, so that the
 * worker that really handles the message sends the check-ins, once per run. A retry keeps the
 * CheckInStamp and so does not open a second check-in.
 */
final class SendCronCheckIns implements EventSubscriberInterface
{
    /**
     * @param list<string> $environments the Sentry environments that send check-ins
     */
    public function __construct(
        private readonly HubInterface $hub,
        private readonly MonitorConfigFactory $monitorConfigFactory,
        private readonly array $environments,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            WorkerMessageReceivedEvent::class => 'onReceived',
            WorkerMessageHandledEvent::class => 'onHandled',
            WorkerMessageFailedEvent::class => 'onFailed',
        ];
    }

    public function onReceived(WorkerMessageReceivedEvent $event): void
    {
        $envelope = $event->getEnvelope();
        $cron = $this->monitoredCron($envelope);
        $scheduled = $envelope->last(ScheduledStamp::class);
        if (null === $cron || null === $scheduled || null !== $envelope->last(CheckInStamp::class)) {
            return;
        }

        $id = $this->hub->captureCheckIn($cron->slug, CheckInStatus::inProgress(), null, $this->monitorConfigFactory->fromScheduledStamp($scheduled, $cron));
        if (null !== $id) {
            $event->addStamps(new CheckInStamp($id, microtime(true)));
        }
    }

    public function onHandled(WorkerMessageHandledEvent $event): void
    {
        $this->close($event->getEnvelope(), CheckInStatus::ok());
    }

    public function onFailed(WorkerMessageFailedEvent $event): void
    {
        if ($event->willRetry()) {
            return;
        }

        $this->close($event->getEnvelope(), CheckInStatus::error());
    }

    private function close(Envelope $envelope, CheckInStatus $status): void
    {
        $cron = $this->monitoredCron($envelope);
        $stamp = $envelope->last(CheckInStamp::class);
        if (null === $cron || null === $stamp) {
            return;
        }

        $this->hub->captureCheckIn($cron->slug, $status, microtime(true) - $stamp->startedAt, null, $stamp->checkInId);
    }

    private function monitoredCron(Envelope $envelope): ?MonitoredCron
    {
        $cron = $envelope->last(MonitoredCron::class);
        if (null === $cron || null !== $envelope->last(RedispatchStamp::class)) {
            return null;
        }

        $options = $this->hub->getClient()?->getOptions();
        if (null === $options || null === $options->getDsn() || !\in_array($options->getEnvironment(), $this->environments, true)) {
            return null;
        }

        return $cron;
    }
}
