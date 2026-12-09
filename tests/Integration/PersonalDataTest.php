<?php

/*
 * This file is part of the Enabel Monitoring package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Monitoring\Tests\Integration;

use Enabel\Monitoring\Tests\App\TestKernel;
use PHPUnit\Framework\TestCase;
use Sentry\Event;
use Sentry\EventType;
use Sentry\Serializer\PayloadSerializer;
use Symfony\Component\HttpFoundation\Request;

final class PersonalDataTest extends TestCase
{
    use KernelTestTrait;

    public function testRequestEventCarriesNoIpButItsLogContext(): void
    {
        $this->boot(['enabel_monitoring' => ['user_info' => true]]);
        self::assertNotNull($this->kernel);

        $response = $this->kernel->handle(Request::create('/log-error', server: ['REMOTE_ADDR' => TestKernel::clientIp()]));
        self::assertSame(200, $response->getStatusCode());

        $json = $this->issueJson();
        self::assertStringContainsString('log-error', $json, 'The event must come from the request.');
        self::assertStringNotContainsString(TestKernel::clientIp(), $json);
        self::assertStringContainsString(TestKernel::email(), $json, 'The log context helps debugging, on the app channel too.');
    }

    public function testMessengerChannelKeepsContext(): void
    {
        $this->boot(['monolog' => ['channels' => ['messenger']]]);

        $this->logger('messenger')->error('Something failed', ['exception' => new \RuntimeException('Something failed'), 'email' => TestKernel::email()]);

        self::assertStringContainsString(TestKernel::email(), $this->issueJson(), 'The log context helps debugging.');
    }

    public function testErrorWithoutExceptionKeepsItsContext(): void
    {
        $this->boot();

        $this->logger('app')->error('Notification not sent', ['recipient' => TestKernel::email()]);

        self::assertStringContainsString(TestKernel::email(), $this->issueJson(), 'The log context helps debugging.');
    }

    private function issueJson(): string
    {
        $events = $this->transport()->eventsOfType(EventType::event());
        self::assertCount(1, $events);

        return (new PayloadSerializer($this->options()))->serialize($events[0] ?? Event::createEvent());
    }
}
