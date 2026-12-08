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
    /**
     * Only a 5-field cron expression can be described to the tracker: "every 1 hour", jitter or
     * periodic triggers give null, and the monitor must then exist in the tracker already.
     * The trigger carries no timezone: the one of the worker is used.
     */
    public function fromScheduledStamp(ScheduledStamp $stamp, MonitoredCron $cron): ?MonitorConfig
    {
        $expression = trim((string) $stamp->messageContext->trigger);

        if (1 !== preg_match('~^(?:[\w*,/?-]+\s+){4}[\w*,/?-]+$~', $expression)) {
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
