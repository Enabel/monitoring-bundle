<?php

/*
 * This file is part of the Enabel Monitoring package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Monitoring\Tests\App;

use Enabel\Monitoring\Scheduler\MonitoredCron;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

/**
 * A scheduled task as an application declares it, marked with the stamp.
 */
#[AsCronTask('30 4 * * *', stamps: [MonitoredCron::class => ['some-slug']])]
#[AsCronTask('0 2 * * 1', method: 'weekly', stamps: [MonitoredCron::class => ['slug' => 'weekly-slug', 'checkinMargin' => 5, 'maxRuntime' => 30]])]
final class ScheduledTask
{
    public function __invoke(): void
    {
    }

    public function weekly(): void
    {
    }
}
