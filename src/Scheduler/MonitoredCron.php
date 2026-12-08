<?php

/*
 * This file is part of the Enabel Monitoring package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Monitoring\Scheduler;

use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * Marks a scheduled message whose runs are reported to the tracker as cron check-ins (opt-in).
 *
 * AsCronTask takes stamp classes, not instances:
 *
 *     #[AsCronTask('30 4 * * *', stamps: [MonitoredCron::class => ['eip-export']])]
 *
 * or, with a margin and a maximum runtime (in minutes):
 *
 *     #[AsCronTask('30 4 * * *', stamps: [MonitoredCron::class => ['slug' => 'eip-export', 'checkinMargin' => 5, 'maxRuntime' => 30]])]
 *
 * RecurringMessage::cron(...)->withStamps(new MonitoredCron('eip-export')) works too.
 */
final class MonitoredCron implements StampInterface
{
    public function __construct(
        public readonly string $slug,
        public readonly ?int $checkinMargin = null,
        public readonly ?int $maxRuntime = null,
    ) {
    }
}
