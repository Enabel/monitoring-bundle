<?php

/*
 * This file is part of the Enabel Monitoring package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use Enabel\Monitoring\Messenger\FlushSentryLogsAfterMessage;
use Enabel\Monitoring\Scheduler\MonitorConfigFactory;
use Enabel\Monitoring\Scheduler\SendCronCheckIns;
use Enabel\Monitoring\Sentry\BeforeSend;
use Enabel\Monitoring\Twig\WebTrafficExtension;
use Monolog\Level;
use Monolog\Processor\PsrLogMessageProcessor;
use Sentry\Monolog\ExceptionToSentryIssueHandler;
use Sentry\Monolog\LogToSentryIssueHandler;
use Sentry\SentryBundle\Monolog\LogsHandler;
use Sentry\State\HubInterface;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;
use Twig\Extension\AbstractExtension;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    // before_send and before_send_transaction of the Sentry client.
    $services->set(BeforeSend::class);

    // Tracker logs (handler "sentry_logs", app channel only). $level is set from enabel_monitoring.logs_level.
    $services->set(LogsHandler::class);

    // Tracker issues, for anything logged as an error on any channel: with an exception...
    $services->set(ExceptionToSentryIssueHandler::class)
        ->args([
            '$hub' => service(HubInterface::class),
            '$level' => Level::Error,
        ]);

    // ...and without one. No log context on the issue: on the app channel it goes to the logs.
    $services->set(LogToSentryIssueHandler::class)
        ->args([
            '$hub' => service(HubInterface::class),
            '$level' => Level::Error,
            '$fillExtraContext' => false,
        ]);

    // A "service" handler gets no PsrLogMessageProcessor from MonologBundle: without it, a failed
    // message or command would reach the tracker as "... handling message {class} ...".
    // The exception handler keeps the used fields: it reads the exception from the context once the
    // processor has run, and would send nothing for "Import failed: {exception}". The SDK leaves the
    // exception out of the context it attaches, and BeforeSend drops that context on the app channel.
    $services->set('enabel_monitoring.psr_log_message_processor.exceptions', PsrLogMessageProcessor::class)
        ->args(['$removeUsedContextFields' => false])
        ->tag('monolog.processor', ['handler' => 'sentry_exceptions']);
    $services->set('enabel_monitoring.psr_log_message_processor.messages', PsrLogMessageProcessor::class)
        ->args(['$removeUsedContextFields' => true])
        ->tag('monolog.processor', ['handler' => 'sentry_messages']);

    // symfony/messenger is only suggested.
    if (class_exists(WorkerMessageHandledEvent::class)) {
        // A worker runs for an hour: the SDK flushes the logs only at kernel.terminate or when a command ends.
        $services->set(FlushSentryLogsAfterMessage::class)
            ->tag('kernel.event_subscriber');
    }

    // symfony/scheduler is only suggested, and needs symfony/messenger.
    if (class_exists(ScheduledStamp::class) && class_exists(WorkerMessageHandledEvent::class)) {
        $services->set(MonitorConfigFactory::class);

        // $environments is set from enabel_monitoring.crons.environments.
        $services->set(SendCronCheckIns::class)
            ->args([
                '$hub' => service(HubInterface::class),
                '$monitorConfigFactory' => service(MonitorConfigFactory::class),
                '$sendersLocator' => service('messenger.senders_locator')->nullOnInvalid(),
            ])
            ->tag('kernel.event_subscriber');
    }

    // twig/twig is only suggested. $environments is set from enabel_monitoring.web_traffic.environments.
    if (class_exists(AbstractExtension::class)) {
        $services->set(WebTrafficExtension::class)
            ->args(['$hub' => service(HubInterface::class)])
            ->tag('twig.extension');
    }
};
