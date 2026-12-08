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
use Psr\Log\LoggerInterface;
use Sentry\SentryBundle\SentryBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\MonologBundle\MonologBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Messenger\MessengerBundle;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\Scheduler\SchedulerBundle;

/**
 * Minimal application: boots the bundle with the given extension configuration
 * (['sentry' => [...], 'enabel_monitoring' => [...]]) and captures Sentry events in memory.
 *
 * The "prod" environment runs without debug, like a real production container. Its cache is not
 * checked for freshness then, so it is rebuilt for every kernel.
 */
final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * Personal data the tests look for in the captured events, never written as a literal: the
     * stack frames of an event carry the source lines around them.
     */
    public static function email(): string
    {
        return implode('@', ['jane.doe', 'example.org']);
    }

    public static function clientIp(): string
    {
        return implode('.', [203, 0, 113, 7]);
    }

    /**
     * @param array<string, array<string, mixed>> $config  extension name => configuration, loaded after the defaults;
     *                                                     the "parameters" key sets container parameters
     * @param list<class-string>                  $without bundles left out, as an application that enables them in some environments only
     */
    public function __construct(string $environment = 'test', private readonly array $config = [], private readonly array $without = [])
    {
        parent::__construct($environment, 'prod' !== $environment);

        if (!$this->debug) {
            (new Filesystem())->remove($this->getCacheDir());
        }
    }

    /**
     * GET /log-error: logs an error with an exception and an e-mail address on the app channel.
     */
    public function logError(LoggerInterface $logger): Response
    {
        $logger->error('Something failed', ['exception' => new \RuntimeException('Something failed'), 'email' => self::email()]);

        return new Response('logged');
    }

    public function registerBundles(): iterable
    {
        $bundles = [new FrameworkBundle(), new MonologBundle(), new SentryBundle(), new EnabelMonitoringBundle()];

        // Only the tests that configure them boot with Messenger and the Scheduler.
        if (isset($this->config['messenger'])) {
            $bundles[] = new MessengerBundle();
        }
        if (isset($this->config['scheduler'])) {
            $bundles[] = new SchedulerBundle();
        }
        if (isset($this->config['twig'])) {
            $bundles[] = new TwigBundle();
        }

        foreach ($bundles as $bundle) {
            if (!\in_array($bundle::class, $this->without, true)) {
                // The bundles of Messenger and the Scheduler 8.2 are of the DI kernel (RequiredBundle), not BundleInterface.
                yield $bundle; // @phpstan-ignore generator.valueType
            }
        }
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir().'/enabel_monitoring_tests/'.$this->getEnvironment().'/'.md5(serialize([$this->config, $this->without])).'/cache';
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir().'/enabel_monitoring_tests/'.$this->getEnvironment().'/'.md5(serialize([$this->config, $this->without])).'/log';
    }

    protected function configureContainer(ContainerBuilder $container, LoaderInterface $loader): void
    {
        $container->loadFromExtension('framework', [
            'secret' => 'test',
            'test' => true,
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => true],
        ]);

        $config = $this->config;
        if (!\in_array(SentryBundle::class, $this->without, true)) {
            $sentry = $config['sentry'] ?? [];
            $options = $sentry['options'] ?? [];
            $sentry['options'] = (\is_array($options) ? $options : []) + ['transport' => InMemoryTransport::class];
            $config['sentry'] = $sentry + ['dsn' => 'http://public@localhost/1'];
        }

        $container->register(InMemoryTransport::class, InMemoryTransport::class)->setPublic(true);

        // As in an application's .env, where an empty value disables tracing.
        $container->setParameter('env(SENTRY_TRACES_SAMPLE_RATE)', '');

        if (isset($config['scheduler'])) {
            $container->register(ScheduledTask::class, ScheduledTask::class)->setAutoconfigured(true);
        }

        foreach ($config['parameters'] ?? [] as $name => $value) {
            if (!\is_string($value)) {
                throw new \InvalidArgumentException(\sprintf('Parameter "%s" must be a string.', $name));
            }
            $container->setParameter($name, $value);
        }
        unset($config['parameters']);

        foreach ($config as $extension => $values) {
            $container->loadFromExtension($extension, $values);
        }
    }

    private function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('log_error', '/log-error')->controller([$this, 'logError']);
    }
}
