<?php

/*
 * This file is part of the Enabel Monitoring package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Monitoring\Tests\Scheduler;

use Enabel\Monitoring\Scheduler\MonitorConfigFactory;
use Enabel\Monitoring\Scheduler\MonitoredCron;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;
use Symfony\Component\Scheduler\Trigger\CronExpressionTrigger;
use Symfony\Component\Scheduler\Trigger\PeriodicalTrigger;
use Symfony\Component\Scheduler\Trigger\SerializedTrigger;
use Symfony\Component\Scheduler\Trigger\TriggerInterface;

final class MonitorConfigFactoryTest extends TestCase
{
    private string $timezone;

    protected function setUp(): void
    {
        $this->timezone = date_default_timezone_get();
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
    }

    public function testCronExpressionBecomesACrontabInTheTimezoneOfTheWorker(): void
    {
        date_default_timezone_set('Europe/Brussels');

        $config = (new MonitorConfigFactory())->fromScheduledStamp($this->stamp(new SerializedTrigger('30 4 * * *')), new MonitoredCron('eip-export', 5, 30));

        self::assertNotNull($config);
        self::assertSame('30 4 * * *', $config->getSchedule()->getValue());
        self::assertSame('crontab', $config->getSchedule()->getType());
        self::assertSame('Europe/Brussels', $config->getTimezone());
        self::assertSame(5, $config->getCheckinMargin());
        self::assertSame(30, $config->getMaxRuntime());
    }

    public function testCronExpressionTriggerBeforeItIsTransported(): void
    {
        $config = (new MonitorConfigFactory())->fromScheduledStamp($this->stamp(CronExpressionTrigger::fromSpec('0 2 * * 1')), new MonitoredCron('weekly'));

        self::assertSame('0 2 * * 1', $config?->getSchedule()->getValue());
    }

    public function testHashedExpressionIsResolvedToAFiveFieldCron(): void
    {
        $config = (new MonitorConfigFactory())->fromScheduledStamp($this->stamp(CronExpressionTrigger::fromSpec('#daily', 'eip-export')), new MonitoredCron('eip-export'));

        self::assertNotNull($config);
        self::assertMatchesRegularExpression('/^\d+ \d+ \* \* \*$/', (string) $config->getSchedule()->getValue());
    }

    public function testPeriodicTriggerHasNoMonitorConfig(): void
    {
        self::assertNull((new MonitorConfigFactory())->fromScheduledStamp($this->stamp(new SerializedTrigger('every 1 hour')), new MonitoredCron('hourly')));
        self::assertNull((new MonitorConfigFactory())->fromScheduledStamp($this->stamp(new PeriodicalTrigger(3600)), new MonitoredCron('hourly')));
    }

    public function testNamesAndStepsAreCronFields(): void
    {
        foreach (['0 4 * * MON-FRI', '*/15 * * JAN *', '0 0 1,15 * 1-5', '0 0 ? * mon', '0 0 L * *', '0 9 15W * *', '0 9 LW * *', '0 0 * * 5L', '0 9 * * 5#3', '0 9 * * MON#2'] as $expression) {
            $config = (new MonitorConfigFactory())->fromScheduledStamp($this->stamp(new SerializedTrigger($expression)), new MonitoredCron('x'));
            self::assertSame($expression, $config?->getSchedule()->getValue(), $expression);
        }
    }

    public function testFiveWordDescriptionsThatAreNotCronHaveNoMonitorConfig(): void
    {
        foreach (['every 1 hour 30 minutes', 'every 1 day 12 hours', 'my custom trigger runs often', '0 4 * * FOO', '0 4 * * MONDAY', '0 4 * * #', '@reboot', '@daily', '0 0 LL * *'] as $description) {
            self::assertNull((new MonitorConfigFactory())->fromScheduledStamp($this->stamp(new SerializedTrigger($description)), new MonitoredCron('x')), $description);
        }
    }

    public function testAliasesReachTheMonitorExpanded(): void
    {
        $config = (new MonitorConfigFactory())->fromScheduledStamp($this->stamp(CronExpressionTrigger::fromSpec('@daily')), new MonitoredCron('x'));

        self::assertSame('0 0 * * *', $config?->getSchedule()->getValue());
    }

    public function testJitterHasNoMonitorConfig(): void
    {
        self::assertNull((new MonitorConfigFactory())->fromScheduledStamp($this->stamp(new SerializedTrigger('30 4 * * * with 0-60 second jitter')), new MonitoredCron('nightly')));
    }

    private function stamp(TriggerInterface $trigger): ScheduledStamp
    {
        return new ScheduledStamp(new MessageContext('default', 'id', $trigger, new \DateTimeImmutable(), null));
    }
}
