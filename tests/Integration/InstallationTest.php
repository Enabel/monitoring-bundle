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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sentry\SentryBundle\SentryBundle;
use Symfony\Bundle\MonologBundle\MonologBundle;

final class InstallationTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string}>
     */
    public static function requiredBundles(): iterable
    {
        yield 'SentryBundle' => [SentryBundle::class];
        yield 'MonologBundle' => [MonologBundle::class];
    }

    /**
     * @param class-string $bundle
     */
    #[DataProvider('requiredBundles')]
    public function testBundleNotEnabledInTheEnvironmentIsReported(string $bundle): void
    {
        $kernel = new TestKernel('test', [], [$bundle]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('EnabelMonitoringBundle needs SentryBundle and MonologBundle enabled for all environments: set them to [\'all\' => true] in config/bundles.php.');

        try {
            $kernel->boot();
        } finally {
            $kernel->shutdown();
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function leftoverSentryHandlers(): iterable
    {
        yield 'type sentry' => [['type' => 'sentry', 'level' => 'error', 'hub_id' => 'Sentry\\State\\HubInterface']];
        yield 'service' => [['type' => 'service', 'id' => 'Sentry\\Monolog\\Handler']];
        yield 'service with a leading backslash' => [['type' => 'service', 'id' => '\\Sentry\\Monolog\\Handler']];
        yield 'exception handler of an older setup' => [['type' => 'service', 'id' => 'Sentry\\Monolog\\ExceptionToSentryIssueHandler']];
        yield 'message handler of an older setup' => [['type' => 'service', 'id' => 'Sentry\\Monolog\\LogToSentryIssueHandler']];
        yield 'logs handler of an older setup' => [['type' => 'service', 'id' => 'Sentry\\SentryBundle\\Monolog\\LogsHandler']];
    }

    /**
     * @param array<string, mixed> $handler
     */
    #[DataProvider('leftoverSentryHandlers')]
    public function testLeftoverSentryHandlerIsReported(array $handler): void
    {
        $kernel = new TestKernel('test', ['monolog' => ['handlers' => ['glitchtip' => $handler]]]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The Monolog handler "glitchtip" sends to Sentry next to the handlers of EnabelMonitoringBundle (sentry_logs, sentry_exceptions, sentry_messages): remove it from the Monolog configuration, or every error or log is reported twice.');

        try {
            $kernel->boot();
        } finally {
            $kernel->shutdown();
        }
    }

    public function testOtherHandlersAreAccepted(): void
    {
        $kernel = new TestKernel('test', ['monolog' => ['handlers' => [
            'main' => ['type' => 'stream', 'path' => 'php://stderr', 'level' => 'debug'],
            'nothing' => ['type' => 'null'],
        ]]]);
        $kernel->boot();
        $kernel->shutdown();

        $this->addToAssertionCount(1);
    }
}
