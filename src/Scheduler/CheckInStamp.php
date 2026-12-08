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
 * Carries the check-in of a run from the received message to its outcome (internal). A run that failed
 * for good adds a closed one: the envelope kept by the failure transport must not close it again when
 * it is retried by hand, which is a new run.
 */
final class CheckInStamp implements StampInterface
{
    public function __construct(
        public readonly string $checkInId,
        public readonly float $startedAt,
        public readonly bool $closed = false,
    ) {
    }
}
