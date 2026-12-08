<?php

/*
 * This file is part of the Enabel Monitoring package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Monitoring\Tests;

use Enabel\Monitoring\Tests\App\InMemoryTransport;
use Enabel\Monitoring\Tests\App\TestKernel;
use PHPUnit\Framework\TestCase;
use Sentry\State\HubInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

final class TestKernelTest extends TestCase
{
    public function testSentryEventsAreCapturedInMemory(): void
    {
        $kernel = new TestKernel('test', ['enabel_monitoring' => ['logs_level' => 'error']]);
        $kernel->boot();

        $container = $kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);
        $hub = $container->get(HubInterface::class);
        self::assertInstanceOf(HubInterface::class, $hub);
        $hub->captureMessage('hello');

        $transport = $container->get(InMemoryTransport::class);
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        self::assertCount(1, $transport->events());
        self::assertSame('hello', $transport->events()[0]->getMessage());

        $kernel->shutdown();
    }
}
