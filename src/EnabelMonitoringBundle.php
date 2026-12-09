<?php

/*
 * This file is part of the Enabel Monitoring package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Monitoring;

use Enabel\Monitoring\Scheduler\SendCronCheckIns;
use Enabel\Monitoring\Sentry\BeforeSend;
use Enabel\Monitoring\Twig\WebTrafficExtension;
use Sentry\Monolog\ExceptionToSentryIssueHandler;
use Sentry\Monolog\LogToSentryIssueHandler;
use Sentry\SentryBundle\Monolog\LogsHandler;
use Symfony\Component\Config\Definition\Configuration;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Injects the Sentry and Monolog configuration of Enabel applications: errors, traces and logs go to
 * the tracker (no-op without SENTRY_DSN), with the request's personal data stripped. Prepended, so that the
 * application's own config/packages files win.
 */
final class EnabelMonitoringBundle extends AbstractBundle
{
    private const string ALIAS = 'enabel_monitoring';

    private const array MONOLOG_CONFIG = [
        'handlers' => [
            // Tracker logs, application channel only: "request" logs every 404.
            'sentry_logs' => [
                'type' => 'service',
                'id' => LogsHandler::class,
                'channels' => ['app'],
            ],
            // Tracker issues: anything logged as an error, on any channel.
            'sentry_exceptions' => [
                'type' => 'service',
                'id' => ExceptionToSentryIssueHandler::class,
            ],
            'sentry_messages' => [
                'type' => 'service',
                'id' => LogToSentryIssueHandler::class,
            ],
        ],
    ];

    /**
     * Sentry handler services an older setup may still declare under another name.
     */
    private const array SENTRY_HANDLER_SERVICES = [
        'Sentry\\Monolog\\Handler',
        ExceptionToSentryIssueHandler::class,
        LogToSentryIssueHandler::class,
        LogsHandler::class,
    ];

    /**
     * HttpKernel logs any 4xx as an error: keep the production logs for real errors (BeforeSend
     * drops 4xx from the tracker itself). A user opening something they may not see is expected.
     */
    private const array FRAMEWORK_PROD_CONFIG = [
        'exceptions' => [
            NotFoundHttpException::class => ['log_level' => 'info'],
            MethodNotAllowedHttpException::class => ['log_level' => 'info'],
            BadRequestHttpException::class => ['log_level' => 'warning'],
            AccessDeniedHttpException::class => ['log_level' => 'warning'],
        ],
    ];

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        // The Sentry recipe enables SentryBundle for prod only: without this check, dev would fail
        // with a missing HubInterface service, or silently send nothing without MonologBundle.
        if (!$builder->hasExtension('sentry') || !$builder->hasExtension('monolog')) {
            throw new \LogicException('EnabelMonitoringBundle needs SentryBundle and MonologBundle enabled for all environments: set them to [\'all\' => true] in config/bundles.php.');
        }
        $this->rejectLeftoverSentryHandlers($builder);

        // The bundle's own configuration, as loadExtension() will receive it later.
        /** @var array{logs_level: string, user_info: bool, http_headers: list<string>, crons: array{environments: list<string>}, web_traffic: array{environments: list<string>}} $config */
        $config = (new Processor())->processConfiguration(
            new Configuration($this, $builder, self::ALIAS),
            $builder->getExtensionConfig(self::ALIAS),
        );

        // An application that defines neither variable gets no EnvNotFoundException from its logger:
        // no DSN (nothing sent) and the kernel environment. Its .env or own parameter still wins.
        if (!$builder->hasParameter('env(SENTRY_DSN)')) {
            $builder->setParameter('env(SENTRY_DSN)', '');
        }
        if (!$builder->hasParameter('env(SENTRY_ENVIRONMENT)')) {
            $builder->setParameter('env(SENTRY_ENVIRONMENT)', $builder->getParameter('kernel.environment'));
        }

        $builder->prependExtensionConfig('sentry', $this->sentryConfig($config['user_info'], $config['http_headers']));
        $builder->prependExtensionConfig('monolog', self::MONOLOG_CONFIG);

        if ('prod' === $builder->getParameter('kernel.environment')) {
            $builder->prependExtensionConfig('framework', self::FRAMEWORK_PROD_CONFIG);
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->import('../config/services.php');

        $builder->getDefinition(LogsHandler::class)->setArgument('$level', $config['logs_level']);

        if ($builder->hasDefinition(SendCronCheckIns::class)) {
            /** @var array{environments: list<string>} $crons */
            $crons = $config['crons'];
            $builder->getDefinition(SendCronCheckIns::class)->setArgument('$environments', $crons['environments']);
        }

        if ($builder->hasDefinition(WebTrafficExtension::class)) {
            /** @var array{environments: list<string>} $webTraffic */
            $webTraffic = $config['web_traffic'];
            $builder->getDefinition(WebTrafficExtension::class)->setArgument('$environments', $webTraffic['environments']);
        }
    }

    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->enumNode('logs_level')
                    ->info('Minimum Monolog level of the logs sent to the tracker.')
                    ->values(['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'])
                    ->defaultValue('warning')
                ->end()
                ->booleanNode('user_info')
                    ->info('Attach the authenticated user (without IP address) to events.')
                    ->defaultFalse()
                ->end()
                ->arrayNode('http_headers')
                    ->info('Request headers kept on events (allow list).')
                    // An allow list never grows silently: a later config file replaces it.
                    ->performNoDeepMerging()
                    ->scalarPrototype()->end()
                    ->defaultValue(['user-agent', 'accept-language', 'content-type'])
                ->end()
                ->arrayNode('crons')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('environments')
                            ->info('Sentry environments that send the check-ins of scheduled messages marked MonitoredCron.')
                            // Like http_headers, a later config file replaces the list.
                            ->performNoDeepMerging()
                            ->scalarPrototype()->end()
                            ->defaultValue(['production'])
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('web_traffic')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('environments')
                            ->info('Sentry environments where enabel_web_traffic() renders the Web Traffic script tag.')
                            ->performNoDeepMerging()
                            ->scalarPrototype()->end()
                            ->defaultValue(['production'])
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;
    }

    /**
     * A Sentry handler left from an older setup (GlitchTip) would report every error a second time.
     * The application's config blocks are read raw: prepend runs before they are merged, and a
     * when@<env> block is among them only in its environment.
     */
    private function rejectLeftoverSentryHandlers(ContainerBuilder $builder): void
    {
        foreach ($builder->getExtensionConfig('monolog') as $config) {
            if (!\is_array($config) || !\is_array($config['handlers'] ?? null)) {
                continue;
            }

            foreach ($config['handlers'] as $name => $handler) {
                if (!\is_array($handler) || \array_key_exists($name, self::MONOLOG_CONFIG['handlers'])) {
                    continue;
                }

                $type = $handler['type'] ?? null;
                $id = $handler['id'] ?? null;
                if ('sentry' === $type || ('service' === $type && \is_string($id) && \in_array(ltrim($id, '\\'), self::SENTRY_HANDLER_SERVICES, true))) {
                    throw new \LogicException(\sprintf('The Monolog handler "%s" sends to Sentry next to the handlers of EnabelMonitoringBundle (sentry_logs, sentry_exceptions, sentry_messages): remove it from the Monolog configuration, or every error or log is reported twice.', $name));
                }
            }
        }
    }

    /**
     * Errors reach the tracker through Monolog (handlers "sentry_*"), so that a caught exception
     * logged as an error opens an issue too. The SDK's own listeners would report every uncaught
     * exception a second time, as HttpKernel already logs it as critical, and the worker logs a
     * message that failed for good.
     *
     * @param list<string> $httpHeaders
     *
     * @return array<string, mixed>
     */
    private function sentryConfig(bool $userInfo, array $httpHeaders): array
    {
        return [
            'dsn' => '%env(SENTRY_DSN)%',
            'register_error_listener' => false,
            'register_error_handler' => false,
            'messenger' => ['enabled' => false],
            'options' => [
                'environment' => '%env(SENTRY_ENVIRONMENT)%',
                'release' => '%env(default::SENTRY_RELEASE)%',
                'traces_sample_rate' => '%env(sentry_sample_rate:SENTRY_TRACES_SAMPLE_RATE)%',
                'enable_logs' => true,
                'before_send' => BeforeSend::class,
                'before_send_transaction' => BeforeSend::class,
                // Forms and searches carry personal data; the Upsun router adds the visitor's IP,
                // country and network to the headers. Keep only what helps debugging.
                'data_collection' => [
                    // The IP address that comes with the user is removed by BeforeSend.
                    'user_info' => $userInfo,
                    'cookies' => ['mode' => 'off'],
                    'http_headers' => ['mode' => 'allowList', 'terms' => $httpHeaders],
                    'http_bodies' => [],
                    'url_query_params' => ['mode' => 'off'],
                    'stack_frame_variables' => false,
                ],
            ],
        ];
    }
}
