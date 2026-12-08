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
use Enabel\Monitoring\Scheduler\MonitorConfigFactory;
use Enabel\Monitoring\Scheduler\MonitoredCron;
use Enabel\Monitoring\Scheduler\SendCronCheckIns;
use Enabel\Monitoring\Tests\App\InMemoryTransport;
use Enabel\Monitoring\Tests\App\RoutedMessage;
use Enabel\Monitoring\Tests\Integration\KernelTestTrait;
use PHPUnit\Framework\TestCase;
use Sentry\CheckIn;
use Sentry\CheckInStatus;
use Sentry\ClientBuilder;
use Sentry\EventType;
use Sentry\MonitorConfig;
use Sentry\State\Hub;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Stamp\RedispatchStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Messenger\Stamp\TrustStamp;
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

    public function testManualRetryFromTheFailureTransportIsANewRun(): void
    {
        $this->boot(self::PRODUCTION);
        $first = $this->receive($this->envelope())->getEnvelope();
        $failed = new WorkerMessageFailedEvent($first, 'async', new UnrecoverableMessageHandlingException('no retry'));
        $this->dispatcher()->dispatch($failed);

        // What the failure transport keeps, and messenger:failed:retry delivers (SentToFailureTransportStamp).
        $stored = $failed->getEnvelope()->with(new SentToFailureTransportStamp('async'));
        $second = $this->receive($stored);
        $this->dispatcher()->dispatch(new WorkerMessageHandledEvent($second->getEnvelope(), 'failed'));

        $checkIns = $this->checkIns();
        self::assertCount(4, $checkIns);
        self::assertSame(['in_progress', 'error', 'in_progress', 'ok'], array_map(static fn (CheckIn $c): string => (string) $c->getStatus(), $checkIns));
        self::assertSame($checkIns[0]->getId(), $checkIns[1]->getId());
        self::assertNotSame($checkIns[0]->getId(), $checkIns[2]->getId());
        self::assertSame($checkIns[2]->getId(), $checkIns[3]->getId());
    }

    public function testRedispatchedRetryIsANewRunInTheWorkerThatHandlesIt(): void
    {
        $this->boot(self::PRODUCTION);
        $first = $this->receive($this->envelope())->getEnvelope();
        $failed = new WorkerMessageFailedEvent($first, 'async', new UnrecoverableMessageHandlingException('no retry'));
        $this->dispatcher()->dispatch($failed);

        // messenger:failed:retry --redispatch: the failure worker does not handle the message (it sends it again,
        // without SentToFailureTransportStamp), and another worker receives it.
        $dispatcher = $this->dispatcher();
        $skip = static fn (WorkerMessageReceivedEvent $e) => $e->shouldHandle(false);
        $dispatcher->addListener(WorkerMessageReceivedEvent::class, $skip);
        $this->receive($failed->getEnvelope()->with(new SentToFailureTransportStamp('async')));
        self::assertCount(2, $this->checkIns(), 'The failure worker opens nothing.');
        $dispatcher->removeListener(WorkerMessageReceivedEvent::class, $skip);

        $again = $this->receive($failed->getEnvelope());
        $this->dispatcher()->dispatch(new WorkerMessageHandledEvent($again->getEnvelope(), 'async'));

        self::assertCount(4, $this->checkIns());
    }

    public function testSchedulerWorkerThatOnlyForwardsToATransportSendsNothing(): void
    {
        $this->bootWithRouting(['async']);

        $event = $this->receive($this->redispatched(new RoutedMessage()));
        self::assertNull($event->getEnvelope()->last(CheckInStamp::class));

        $this->dispatcher()->dispatch(new WorkerMessageHandledEvent($this->envelope(), 'scheduler_default'));

        self::assertSame([], $this->checkIns());
    }

    public function testTransportNamesOfARedispatchMessageCountAsAForward(): void
    {
        $this->bootWithRouting([]);

        $this->receive($this->redispatched(new \stdClass(), new TransportNamesStamp(['async'])));

        self::assertSame([], $this->checkIns());
    }

    public function testSchedulerWorkerThatHandlesAnUnroutedMessageSendsTheCheckIns(): void
    {
        // use_messenger_routing: the stamp stays on a message with no sender, which runs in this worker.
        $this->bootWithRouting(['async']);

        $event = $this->receive($this->redispatched(new \stdClass()));
        $this->dispatcher()->dispatch(new WorkerMessageHandledEvent($event->getEnvelope(), 'scheduler_default'));

        $checkIns = $this->checkIns();
        self::assertCount(2, $checkIns);
        self::assertSame((string) CheckInStatus::inProgress(), (string) $checkIns[0]->getStatus());
        self::assertSame((string) CheckInStatus::ok(), (string) $checkIns[1]->getStatus());
        self::assertSame($checkIns[0]->getId(), $checkIns[1]->getId());
    }

    public function testFailureOfAnUnroutedMessageClosesTheCheckInWithError(): void
    {
        $this->bootWithRouting(['async']);
        $event = $this->receive($this->redispatched(new \stdClass()));

        $this->dispatcher()->dispatch(new WorkerMessageFailedEvent($event->getEnvelope(), 'scheduler_default', new UnrecoverableMessageHandlingException('no retry')));

        self::assertCount(2, $this->checkIns());
    }

    public function testSyncTransportRunsInTheSchedulerWorkerThatSendsTheCheckIns(): void
    {
        $this->bootWithRouting(['async'], 'sync://');

        $this->receive($this->redispatched(new RoutedMessage()));

        self::assertCount(1, $this->checkIns());
    }

    public function testExceptionOfTheSdkNeverReachesTheWorker(): void
    {
        $client = ClientBuilder::create([
            'dsn' => 'http://public@localhost/1',
            'environment' => 'production',
            'default_integrations' => false,
        ])->setTransport(new InMemoryTransport())->getClient();
        // A hub whose check-in path fails, as a scope processor or a callback of the SDK could.
        $hub = new class($client) extends Hub {
            public function captureCheckIn(string $slug, CheckInStatus $status, $duration = null, ?MonitorConfig $monitorConfig = null, ?string $checkInId = null): ?string
            {
                throw new \RuntimeException('SDK failed');
            }
        };
        $listener = new SendCronCheckIns($hub, new MonitorConfigFactory(), ['production']);

        $received = new WorkerMessageReceivedEvent($this->envelope(), 'async');
        $listener->onReceived($received);
        $envelope = $this->envelope()->with(new CheckInStamp('id', microtime(true)));
        $listener->onHandled(new WorkerMessageHandledEvent($envelope, 'async'));
        $listener->onFailed(new WorkerMessageFailedEvent($envelope, 'async', new \RuntimeException('boom')));

        self::assertNull($received->getEnvelope()->last(CheckInStamp::class));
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

    /**
     * @param list<string> $routed transports the RoutedMessage class is sent to
     */
    private function bootWithRouting(array $routed, string $routedTransport = 'in-memory://'): void
    {
        $this->boot([
            'messenger' => [
                'transports' => ['async' => 'in-memory://', 'direct' => $routedTransport],
                'routing' => [RoutedMessage::class => 'sync://' === $routedTransport ? 'direct' : ($routed[0] ?? 'async')],
            ],
            'scheduler' => ['use_messenger_routing' => true],
        ] + self::PRODUCTION);
    }

    /**
     * What the scheduler worker receives with use_messenger_routing.
     */
    private function redispatched(object $message, StampInterface ...$stamps): Envelope
    {
        return new Envelope($message, [$this->scheduledStamp(), TrustStamp::trusted(), new RedispatchStamp(), new MonitoredCron('eip-export'), ...$stamps]);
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
