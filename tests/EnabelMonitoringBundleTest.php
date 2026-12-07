<?php

/*
 * This file is part of the Enabel Monitoring package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Monitoring\Tests;

use Enabel\Monitoring\EnabelMonitoringBundle;
use PHPUnit\Framework\TestCase;

final class EnabelMonitoringBundleTest extends TestCase
{
    public function testBundleRootIsThePackageRoot(): void
    {
        self::assertSame(\dirname(__DIR__), (new EnabelMonitoringBundle())->getPath());
    }
}
