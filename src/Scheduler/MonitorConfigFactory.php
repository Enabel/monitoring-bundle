<?php

/*
 * This file is part of the Enabel Monitoring package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Monitoring\Scheduler;

use Sentry\MonitorConfig;
use Sentry\MonitorSchedule;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;

/**
 * Builds the monitor the tracker creates on the first check-in, from the trigger of the schedule.
 */
final class MonitorConfigFactory
{
    private const string NAME = 'JAN|FEB|MAR|APR|MAY|JUN|JUL|AUG|SEP|OCT|NOV|DEC|SUN|MON|TUE|WED|THU|FRI|SAT';
    private const string VALUE = '(?:\d+|'.self::NAME.')';
    // "L", "LW", "15W", "5L" and "5#3" are the extended syntax of the cron library of the Scheduler.
    private const string ITEM = '(?:\*|LW|L|'.self::VALUE.'(?:-'.self::VALUE.')?|'.self::VALUE.'[LW]|'.self::VALUE.'#\d+)(?:\/\d+)?';
    private const string FIELD = '(?:\?|'.self::ITEM.'(?:,'.self::ITEM.')*)';
    private const string CRON = '~^'.self::FIELD.'(?:\s+'.self::FIELD.'){4}$~i';

    /**
     * Only a 5-field cron expression can be described to the tracker: "every 1 hour", jitter or
     * periodic triggers give null, and the monitor must then exist in the tracker already.
     * The trigger carries no timezone: the one of the worker is used.
     */
    public function fromScheduledStamp(ScheduledStamp $stamp, MonitoredCron $cron): ?MonitorConfig
    {
        $expression = trim((string) $stamp->messageContext->trigger);

        // Digits, "*", ",", "-", "/", L, W, # and month or weekday names, "?" alone: "every 1 hour 30 minutes" has five words too.
        // An alias like @daily reaches us expanded: CronExpression::getExpression() returns "0 0 * * *".
        if (1 !== preg_match(self::CRON, $expression)) {
            return null;
        }

        return new MonitorConfig(
            MonitorSchedule::crontab(implode(' ', preg_split('/\s+/', $expression) ?: [])),
            $cron->checkinMargin,
            $cron->maxRuntime,
            date_default_timezone_get(),
        );
    }
}
