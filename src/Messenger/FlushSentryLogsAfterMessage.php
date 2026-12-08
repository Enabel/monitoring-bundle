<?php

/*
 * This file is part of the Enabel Monitoring package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Monitoring\Messenger;

use Sentry\Logs\Logs;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;

/**
 * Sends the Rustrak logs of each message (imports, exports, scheduled tasks...) once it is
 * handled. The SDK flushes them only at kernel.terminate and when a console command ends: a worker
 * runs for an hour. A flush threshold would do it too, but would also block web requests on Rustrak.
 */
final class FlushSentryLogsAfterMessage implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            WorkerMessageHandledEvent::class => 'flush',
            WorkerMessageFailedEvent::class => 'flush',
        ];
    }

    public function flush(): void
    {
        Logs::getInstance()->flush();
    }
}
