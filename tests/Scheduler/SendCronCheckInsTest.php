<?php

/*
 * This file is part of the Enabel Monitoring package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Monitoring\Tests\Scheduler;

use Enabel\Monitoring\Scheduler\CheckInStamp;
use Enabel\Monitoring\Scheduler\MonitoredCron;
use Enabel\Monitoring\Tests\Integration\KernelTestTrait;
use PHPUnit\Framework\TestCase;
use Sentry\CheckIn;
use Sentry\CheckInStatus;
use Sentry\EventType;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Stamp\RedispatchStamp;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;
use Symfony\Component\Scheduler\Trigger\SerializedTrigger;

final class SendCronCheckInsTest extends TestCase
{
    use KernelTestTrait;

    private const array PRODUCTION = ['parameters' => ['env(SENTRY_ENVIRONMENT)' => 'production']];

    public function testReceivedMessageOpensACheckInWithItsMonitorConfig(): void
    {
        $this->boot(['enabel_monitoring' => []] + self::PRODUCTION);

        $event = $this->receive($this->envelope());

        $checkIns = $this->checkIns();
        self::assertCount(1, $checkIns);
        self::assertSame('eip-export', $checkIns[0]->getMonitorSlug());
        self::assertSame((string) CheckInStatus::inProgress(), (string) $checkIns[0]->getStatus());
        self::assertSame('30 4 * * *', $checkIns[0]->getMonitorConfig()?->getSchedule()->getValue());
        self::assertSame('production', $checkIns[0]->getEnvironment());

        $stamp = $event->getEnvelope()->last(CheckInStamp::class);
        self::assertNotNull($stamp);
        self::assertSame($checkIns[0]->getId(), $stamp->checkInId);
    }

    public function testHandledMessageClosesTheCheckInWithOk(): void
    {
        $this->boot(self::PRODUCTION);
        $envelope = $this->receive($this->envelope())->getEnvelope();

        $this->dispatcher()->dispatch(new WorkerMessageHandledEvent($envelope, 'async'));

        $checkIns = $this->checkIns();
        self::assertCount(2, $checkIns);
        self::assertSame((string) CheckInStatus::ok(), (string) $checkIns[1]->getStatus());
        self::assertSame($checkIns[0]->getId(), $checkIns[1]->getId());
        self::assertNotNull($checkIns[1]->getDuration());
        self::assertNull($checkIns[1]->getMonitorConfig());
    }

    public function testFailureThatWillRetryLeavesTheCheckInOpen(): void
    {
        $this->boot(self::PRODUCTION);
        $envelope = $this->receive($this->envelope())->getEnvelope();

        $event = new WorkerMessageFailedEvent($envelope, 'async', new \RuntimeException('boom'));
        $event->setForRetry();
        $this->dispatcher()->dispatch($event);

        self::assertCount(1, $this->checkIns());
    }

    public function testFailureForGoodClosesTheCheckInWithError(): void
    {
        $this->boot(self::PRODUCTION);
        $envelope = $this->receive($this->envelope())->getEnvelope();

        $this->dispatcher()->dispatch(new WorkerMessageFailedEvent($envelope, 'async', new UnrecoverableMessageHandlingException('no retry')));

        $checkIns = $this->checkIns();
        self::assertCount(2, $checkIns);
        self::assertSame((string) CheckInStatus::error(), (string) $checkIns[1]->getStatus());
        self::assertSame($checkIns[0]->getId(), $checkIns[1]->getId());
    }

    public function testRetriedDeliveryDoesNotOpenASecondCheckIn(): void
    {
        $this->boot(self::PRODUCTION);
        $envelope = $this->receive($this->envelope())->getEnvelope();

        $this->receive($envelope);

        self::assertCount(1, $this->checkIns());
    }

    public function testSchedulerWorkerThatOnlyRedispatchesSendsNothing(): void
    {
        $this->boot(self::PRODUCTION);

        $event = $this->receive($this->envelope()->with(new RedispatchStamp()));
        self::assertNull($event->getEnvelope()->last(CheckInStamp::class));

        $this->dispatcher()->dispatch(new WorkerMessageHandledEvent($this->envelope()->with(new RedispatchStamp()), 'scheduler_default'));

        self::assertSame([], $this->checkIns());
    }

    public function testMessageWithoutMonitoredCronSendsNothing(): void
    {
        $this->boot(self::PRODUCTION);

        $this->receive(new Envelope(new \stdClass(), [$this->scheduledStamp()]));

        self::assertSame([], $this->checkIns());
    }

    public function testMessageNotComingFromTheSchedulerSendsNothing(): void
    {
        $this->boot(self::PRODUCTION);

        $this->receive(new Envelope(new \stdClass(), [new MonitoredCron('eip-export')]));

        self::assertSame([], $this->checkIns());
    }

    public function testEnvironmentOutsideTheListSendsNothing(): void
    {
        $this->boot(['parameters' => ['env(SENTRY_ENVIRONMENT)' => 'staging']]);

        $event = $this->receive($this->envelope());

        self::assertSame([], $this->checkIns());
        self::assertNull($event->getEnvelope()->last(CheckInStamp::class));
    }

    public function testConfiguredEnvironmentSendsCheckIns(): void
    {
        $this->boot(['parameters' => ['env(SENTRY_ENVIRONMENT)' => 'staging'], 'enabel_monitoring' => ['crons' => ['environments' => ['staging']]]]);

        $this->receive($this->envelope());

        self::assertCount(1, $this->checkIns());
    }

    public function testClientWithoutDsnSendsNothing(): void
    {
        $this->boot(['sentry' => ['dsn' => ''], 'parameters' => ['env(SENTRY_ENVIRONMENT)' => 'production']]);

        $event = $this->receive($this->envelope());
        $this->dispatcher()->dispatch(new WorkerMessageHandledEvent($event->getEnvelope(), 'async'));

        self::assertSame([], $this->checkIns());
        self::assertNull($event->getEnvelope()->last(CheckInStamp::class));
    }

    private function envelope(): Envelope
    {
        return new Envelope(new \stdClass(), [$this->scheduledStamp(), new MonitoredCron('eip-export')]);
    }

    private function scheduledStamp(): ScheduledStamp
    {
        return new ScheduledStamp(new MessageContext('default', 'id', new SerializedTrigger('30 4 * * *'), new \DateTimeImmutable(), null));
    }

    private function receive(Envelope $envelope): WorkerMessageReceivedEvent
    {
        $event = new WorkerMessageReceivedEvent($envelope, 'async');
        $this->dispatcher()->dispatch($event);

        return $event;
    }

    /**
     * @return list<CheckIn>
     */
    private function checkIns(): array
    {
        $checkIns = [];
        foreach ($this->transport()->eventsOfType(EventType::checkIn()) as $event) {
            $checkIn = $event->getCheckIn();
            self::assertNotNull($checkIn);
            $checkIns[] = $checkIn;
        }

        return $checkIns;
    }

    private function dispatcher(): EventDispatcherInterface
    {
        $dispatcher = $this->container()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        return $dispatcher;
    }
}
