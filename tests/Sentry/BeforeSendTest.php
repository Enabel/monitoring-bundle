<?php

/*
 * This file is part of the Enabel Monitoring package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Monitoring\Tests\Sentry;

use Enabel\Monitoring\Sentry\BeforeSend;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sentry\Event;
use Sentry\EventHint;
use Sentry\UserDataBag;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

final class BeforeSendTest extends TestCase
{
    /**
     * @return iterable<string, array{\Throwable}>
     */
    public static function clientErrors(): iterable
    {
        yield '404' => [new NotFoundHttpException()];
        yield '405' => [new MethodNotAllowedHttpException(['GET'])];
        yield '400' => [new BadRequestHttpException()];
        yield '403' => [new AccessDeniedHttpException()];
    }

    #[DataProvider('clientErrors')]
    public function testClientErrorsAreDropped(\Throwable $exception): void
    {
        self::assertNull((new BeforeSend())(Event::createEvent(), EventHint::fromArray(['exception' => $exception])));
    }

    /**
     * @return iterable<string, array{\Throwable}>
     */
    public static function serverErrors(): iterable
    {
        yield 'plain exception' => [new \RuntimeException()];
        yield '500' => [new HttpException(500)];
        yield '503' => [new ServiceUnavailableHttpException()];
    }

    #[DataProvider('serverErrors')]
    public function testServerErrorsAreKept(\Throwable $exception): void
    {
        $event = Event::createEvent();

        self::assertSame($event, (new BeforeSend())($event, EventHint::fromArray(['exception' => $exception])));
    }

    public function testClientIpIsRemovedEverywhereTheSdkPutsIt(): void
    {
        $event = Event::createTransaction();
        $event->setRequest(['url' => 'https://eagle.enabel.be/', 'env' => ['REMOTE_ADDR' => '203.0.113.7']]);
        $event->setContext('trace', ['trace_id' => 'abc', 'data' => ['net.peer.ip' => '203.0.113.7', 'http.request.method' => 'GET']]);

        $event = (new BeforeSend())($event);

        self::assertSame(['url' => 'https://eagle.enabel.be/'], $event?->getRequest());
        self::assertSame(['trace_id' => 'abc', 'data' => ['http.request.method' => 'GET']], $event->getContexts()['trace']);
    }

    public function testAppLogContextStaysOutOfIssues(): void
    {
        $event = Event::createEvent();
        $event->setExtra(['monolog.channel' => 'app', 'monolog.context' => ['recipient' => 'jane.doe@enabel.be']]);

        self::assertSame(['monolog.channel' => 'app'], (new BeforeSend())($event)?->getExtra());
    }

    public function testOtherChannelsKeepTheirContextOnTheIssue(): void
    {
        // Only the app channel goes to the Rustrak logs: elsewhere, the issue is the only copy.
        $extra = ['monolog.channel' => 'messenger', 'monolog.context' => ['class' => 'App\\Message\\EipExport', 'retryCount' => 3]];
        $event = Event::createEvent();
        $event->setExtra($extra);

        self::assertSame($extra, (new BeforeSend())($event)?->getExtra());
    }

    public function testUserIsKeptWithoutIpAddress(): void
    {
        $event = Event::createTransaction();
        $event->setUser(UserDataBag::createFromArray([
            'id' => 'jane.doe@enabel.be',
            'ip_address' => '203.0.113.7',
            'impersonator_username' => 'admin@enabel.be',
        ]));

        $user = (new BeforeSend())($event)?->getUser();

        self::assertSame('jane.doe@enabel.be', $user?->getId());
        self::assertNull($user->getIpAddress());
        self::assertSame(['impersonator_username' => 'admin@enabel.be'], $user->getMetadata());
    }
}
