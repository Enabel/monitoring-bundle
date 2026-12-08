<?php

/*
 * This file is part of the Enabel Monitoring package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Monitoring\Tests\Scheduler;

use Enabel\Monitoring\Scheduler\MonitoredCron;
use Enabel\Monitoring\Tests\App\ScheduledTask;
use Enabel\Monitoring\Tests\Integration\KernelTestTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Generator\MessageGeneratorInterface;
use Symfony\Component\Scheduler\Messenger\SchedulerTransport;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;

/**
 * The ways an application marks a scheduled message reach the worker as a stamp.
 */
final class MonitoredCronMarkingTest extends TestCase
{
    use KernelTestTrait;

    public function testAsCronTaskAttributeCompilesAndCarriesTheStamp(): void
    {
        $container = $this->boot(['messenger' => [], 'scheduler' => []]);
        $schedule = $container->get('scheduler.provider.default');
        self::assertInstanceOf(Schedule::class, $schedule);

        $stamps = [];
        foreach ($schedule->getRecurringMessages() as $recurring) {
            foreach ($recurring->getMessages(new MessageContext('default', $recurring->getId(), $recurring->getTrigger(), new \DateTimeImmutable())) as $message) {
                self::assertInstanceOf(Envelope::class, $message);
                $cron = $message->last(MonitoredCron::class);
                self::assertInstanceOf(MonitoredCron::class, $cron);
                $stamps[$cron->slug] = $cron;
            }
        }

        self::assertSame(['some-slug', 'weekly-slug'], array_keys($stamps));
        self::assertNull($stamps['some-slug']->checkinMargin);
        self::assertSame(5, $stamps['weekly-slug']->checkinMargin);
        self::assertSame(30, $stamps['weekly-slug']->maxRuntime);
        self::assertTrue(class_exists(ScheduledTask::class));
    }

    public function testEnvelopeAndRedispatchMessageInAScheduleProviderCarryTheStamp(): void
    {
        $message = new \stdClass();
        $plain = RecurringMessage::cron('30 4 * * *', new Envelope($message, [new MonitoredCron('plain')]));
        $routed = RecurringMessage::cron('30 4 * * *', new RedispatchMessage(new Envelope($message, [new MonitoredCron('routed')]), 'async'));

        $envelopes = [];
        foreach ($this->transport([$plain, $routed])->get() as $envelope) {
            $envelopes[] = $envelope;
        }

        self::assertCount(2, $envelopes);
        self::assertSame('plain', $envelopes[0]->last(MonitoredCron::class)?->slug);
        self::assertSame('routed', $envelopes[1]->last(MonitoredCron::class)?->slug);
        self::assertSame(['async'], $envelopes[1]->last(TransportNamesStamp::class)?->getTransportNames());
    }

    /**
     * @param list<RecurringMessage> $recurring
     */
    private function transport(array $recurring): SchedulerTransport
    {
        $generator = new class($recurring) implements MessageGeneratorInterface {
            /** @param list<RecurringMessage> $recurring */
            public function __construct(private readonly array $recurring)
            {
            }

            public function getMessages(): \Generator
            {
                foreach ($this->recurring as $recurring) {
                    $context = new MessageContext('default', $recurring->getId(), $recurring->getTrigger(), new \DateTimeImmutable());
                    foreach ($recurring->getMessages($context) as $message) {
                        yield $context => $message;
                    }
                }
            }
        };

        return new SchedulerTransport($generator, true);
    }
}
