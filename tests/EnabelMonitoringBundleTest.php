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
use Enabel\Monitoring\Sentry\BeforeSend;
use Enabel\Monitoring\Tests\App\TestKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class EnabelMonitoringBundleTest extends TestCase
{
    public function testBundleRootIsThePackageRoot(): void
    {
        self::assertSame(\dirname(__DIR__), (new EnabelMonitoringBundle())->getPath());
    }

    public function testBeforeSendIsRegisteredAsAService(): void
    {
        $kernel = new TestKernel();
        $kernel->boot();

        $container = $kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);
        self::assertInstanceOf(BeforeSend::class, $container->get(BeforeSend::class));

        $kernel->shutdown();
    }
}
