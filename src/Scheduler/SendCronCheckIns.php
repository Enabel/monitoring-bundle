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
use Symfony\Component\Messenger\Stamp\TrustStamp;
use Symfony\Component\Messenger\Transport\Sender\SendersLocatorInterface;
use Symfony\Component\Messenger\Transport\Sync\SyncTransport;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;

/**
 * Reports the runs of scheduled messages marked MonitoredCron as cron check-ins.
 *
 * The scheduler worker receives the message with a RedispatchStamp, and SendMessageMiddleware then
 * forwards it to its senders. It only forwards it when it has senders: that is asked of the senders
 * locator, as the middleware does. Then the worker that consumes the transport sends the check-ins,
 * once per run. Without senders (no route, or the sync transport) the scheduler worker handles the
 * message itself, RedispatchStamp or not, and sends them. A retry keeps the CheckInStamp and so
 * does not open a second check-in.
 *
 * Monitoring never breaks a worker: whatever the SDK throws is swallowed.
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
        private readonly ?SendersLocatorInterface $sendersLocator = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // After the listener of messenger:failed:retry --redispatch, which sets shouldHandle(false): that run is the
            // one of the redispatched message, in another worker.
            WorkerMessageReceivedEvent::class => ['onReceived', -10],
            WorkerMessageHandledEvent::class => 'onHandled',
            WorkerMessageFailedEvent::class => 'onFailed',
        ];
    }

    public function onReceived(WorkerMessageReceivedEvent $event): void
    {
        try {
            $envelope = $event->getEnvelope();
            $cron = $this->monitoredCron($envelope);
            $scheduled = $envelope->last(ScheduledStamp::class);
            if (null === $cron || null === $scheduled || !$event->shouldHandle() || $this->isOpen($envelope) || $this->isOnlyForwarded($envelope)) {
                return;
            }

            $id = $this->hub->captureCheckIn($cron->slug, CheckInStatus::inProgress(), null, $this->monitorConfigFactory->fromScheduledStamp($scheduled, $cron));
            if (null !== $id) {
                $event->addStamps(new CheckInStamp($id, microtime(true)));
            }
        } catch (\Throwable) {
            // Never an exception from monitoring.
        }
    }

    public function onHandled(WorkerMessageHandledEvent $event): void
    {
        $this->close($event, CheckInStatus::ok());
    }

    public function onFailed(WorkerMessageFailedEvent $event): void
    {
        if ($event->willRetry()) {
            return;
        }

        $this->close($event, CheckInStatus::error());
    }

    private function close(WorkerMessageHandledEvent|WorkerMessageFailedEvent $event, CheckInStatus $status): void
    {
        try {
            $envelope = $event->getEnvelope();
            $cron = $this->monitoredCron($envelope);
            $stamp = $envelope->last(CheckInStamp::class);
            if (null === $cron || null === $stamp || $stamp->closed) {
                return;
            }

            $this->hub->captureCheckIn($cron->slug, $status, microtime(true) - $stamp->startedAt, null, $stamp->checkInId);
            $event->addStamps(new CheckInStamp($stamp->checkInId, $stamp->startedAt, true));
        } catch (\Throwable) {
            // Never an exception from monitoring.
        }
    }

    /**
     * A retry of the same run keeps its open check-in; a closed one (run failed for good, then retried
     * by hand from the failure transport) starts a new run.
     */
    private function isOpen(Envelope $envelope): bool
    {
        $stamp = $envelope->last(CheckInStamp::class);

        return null !== $stamp && !$stamp->closed;
    }

    /**
     * True when the scheduler worker only passes the message on to a transport (as
     * SendMessageMiddleware does with a trusted RedispatchStamp and senders): another worker runs it.
     */
    private function isOnlyForwarded(Envelope $envelope): bool
    {
        if (null === $envelope->last(RedispatchStamp::class) || true !== $envelope->last(TrustStamp::class)?->isTrusted()) {
            return false;
        }

        if (null === $this->sendersLocator) {
            return true;
        }

        $senders = $this->sendersLocator->getSenders($envelope);
        $forwarded = false;
        foreach ($senders as $sender) {
            // The sync transport runs the handler on the spot, in this worker.
            $forwarded = $forwarded || !$sender instanceof SyncTransport;
        }

        return $forwarded;
    }

    private function monitoredCron(Envelope $envelope): ?MonitoredCron
    {
        $cron = $envelope->last(MonitoredCron::class);
        if (null === $cron) {
            return null;
        }

        $options = $this->hub->getClient()?->getOptions();
        if (null === $options || null === $options->getDsn() || !\in_array($options->getEnvironment(), $this->environments, true)) {
            return null;
        }

        return $cron;
    }
}
