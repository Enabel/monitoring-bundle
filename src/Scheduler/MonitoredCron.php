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
 * or, with a margin and a maximum runtime (in minutes), by constructor argument name:
 *
 *     #[AsCronTask('30 4 * * *', stamps: [MonitoredCron::class => ['slug' => 'eip-export', 'checkinMargin' => 5, 'maxRuntime' => 30]])]
 *
 * In a schedule provider, the message goes in an Envelope, wrapped in a RedispatchMessage when it
 * is sent to a transport (RecurringMessage has no withStamps()):
 *
 *     RecurringMessage::cron('30 4 * * *', new Envelope($message, [new MonitoredCron('eip-export')]))
 *     RecurringMessage::cron('30 4 * * *', new RedispatchMessage(new Envelope($message, [new MonitoredCron('eip-export')]), 'async'))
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
