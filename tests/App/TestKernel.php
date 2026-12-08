<?php

/*
 * This file is part of the Enabel Monitoring package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Monitoring\Tests\App;

use Enabel\Monitoring\EnabelMonitoringBundle;
use Sentry\SentryBundle\SentryBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\MonologBundle\MonologBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel;

/**
 * Minimal application: boots the bundle with the given extension configuration
 * (['sentry' => [...], 'enabel_monitoring' => [...]]) and captures Sentry events in memory.
 */
final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array<string, array<string, mixed>> $config extension name => configuration, loaded after the defaults
     */
    public function __construct(string $environment = 'test', private readonly array $config = [])
    {
        parent::__construct($environment, true);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new MonologBundle();
        yield new SentryBundle();
        yield new EnabelMonitoringBundle();
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir().'/enabel_monitoring_tests/'.$this->getEnvironment().'/'.md5(serialize($this->config)).'/cache';
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir().'/enabel_monitoring_tests/'.$this->getEnvironment().'/'.md5(serialize($this->config)).'/log';
    }

    protected function configureContainer(ContainerBuilder $container, LoaderInterface $loader): void
    {
        $container->register(InMemoryTransport::class, InMemoryTransport::class)->setPublic(true);

        $container->loadFromExtension('framework', [
            'secret' => 'test',
            'test' => true,
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => true],
        ]);

        $config = $this->config;
        $sentry = $config['sentry'] ?? [];
        $options = $sentry['options'] ?? [];
        $sentry['options'] = (\is_array($options) ? $options : []) + ['transport' => InMemoryTransport::class];
        $config['sentry'] = $sentry + [
            'dsn' => 'http://public@localhost/1',
            // Keep PHPUnit's own handlers: the tests report through the hub explicitly.
            'register_error_listener' => false,
            'register_error_handler' => false,
        ];

        foreach ($config as $extension => $values) {
            $container->loadFromExtension($extension, $values);
        }
    }
}
