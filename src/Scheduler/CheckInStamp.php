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
 * Carries the open check-in of a run from the received message to its outcome (internal).
 */
final class CheckInStamp implements StampInterface
{
    public function __construct(
        public readonly string $checkInId,
        public readonly float $startedAt,
    ) {
    }
}
