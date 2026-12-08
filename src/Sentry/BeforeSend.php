<?php

/*
 * This file is part of the Enabel Monitoring package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Monitoring\Sentry;

use Sentry\Event;
use Sentry\EventHint;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Sentry before_send and before_send_transaction.
 *
 * - 4xx HTTP exceptions are expected outcomes anyone can trigger (scanners, refused access, invalid
 *   input): they would bury the real errors. Filtered on the status code, not a list of classes.
 * - user_info gives the signed-in user and the impersonator, and the client IP in three places
 *   (user, request env, root span data): the IP is dropped from all of them.
 * - ExceptionToSentryIssueHandler attaches the whole log context to the issue. On the app channel,
 *   it may hold e-mail addresses and goes to the Rustrak logs (kept for a shorter time): dropped from
 *   the issue. Other channels (messenger, request) only carry technical context, kept on the issue.
 */
final class BeforeSend
{
    public function __invoke(Event $event, ?EventHint $hint = null): ?Event
    {
        $exception = $hint?->exception;
        if ($exception instanceof HttpExceptionInterface && $exception->getStatusCode() < 500) {
            return null;
        }

        $event->getUser()?->setIpAddress(null);

        $request = $event->getRequest();
        if (isset($request['env'])) {
            unset($request['env']);
            $event->setRequest($request);
        }

        $trace = $event->getContexts()['trace'] ?? null;
        if (\is_array($trace) && isset($trace['data']) && \is_array($trace['data']) && \array_key_exists('net.peer.ip', $trace['data'])) {
            unset($trace['data']['net.peer.ip']);
            $event->setContext('trace', $trace);
        }

        $extra = $event->getExtra();
        if ('app' === ($extra['monolog.channel'] ?? null) && \array_key_exists('monolog.context', $extra)) {
            unset($extra['monolog.context']);
            $event->setExtra($extra);
        }

        return $event;
    }
}
