<?php

/*
 * This file is part of the Enabel Monitoring package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Monitoring\Tests\Integration;

use Enabel\Monitoring\Tests\App\InMemoryTransport;
use Enabel\Monitoring\Tests\App\TestKernel;
use Monolog\Logger;
use Sentry\Options;
use Sentry\State\HubInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Boots a TestKernel per test and reads its services through the test container.
 */
trait KernelTestTrait
{
    private ?TestKernel $kernel = null;

    protected function tearDown(): void
    {
        $this->kernel?->shutdown();
        $this->kernel = null;
    }

    /**
     * @param array<string, array<string, mixed>> $config
     */
    private function boot(array $config = [], string $environment = 'test'): ContainerInterface
    {
        $this->kernel?->shutdown();
        $this->kernel = new TestKernel($environment, $config);
        $this->kernel->boot();

        return $this->container();
    }

    private function container(): ContainerInterface
    {
        self::assertNotNull($this->kernel);
        $container = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);

        return $container;
    }

    private function options(): Options
    {
        $hub = $this->container()->get(HubInterface::class);
        self::assertInstanceOf(HubInterface::class, $hub);
        $options = $hub->getClient()?->getOptions();
        self::assertNotNull($options);

        return $options;
    }

    private function transport(): InMemoryTransport
    {
        $transport = $this->container()->get(InMemoryTransport::class);
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }

    private function logger(string $channel = 'app'): Logger
    {
        $logger = $this->container()->get('app' === $channel ? 'monolog.logger' : 'monolog.logger.'.$channel);
        self::assertInstanceOf(Logger::class, $logger);

        return $logger;
    }
}
