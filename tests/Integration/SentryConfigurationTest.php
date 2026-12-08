<?php

/*
 * This file is part of the Enabel Monitoring package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Monitoring\Tests\Integration;

use Enabel\Monitoring\Sentry\BeforeSend;
use PHPUnit\Framework\TestCase;
use Sentry\DataCollection\KeyValueCollectionBehavior;
use Sentry\SentryBundle\EventListener\ErrorListener as SentryErrorListener;
use Sentry\SentryBundle\EventListener\MessengerListener;
use Symfony\Component\HttpKernel\EventListener\ErrorListener;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class SentryConfigurationTest extends TestCase
{
    use KernelTestTrait {
        tearDown as private shutdownKernel;
    }

    protected function tearDown(): void
    {
        unset($_SERVER['SENTRY_TRACES_SAMPLE_RATE']);
        $this->shutdownKernel();
    }

    public function testClientOptions(): void
    {
        $_SERVER['SENTRY_TRACES_SAMPLE_RATE'] = '0.25';
        $this->boot();
        $options = $this->options();

        self::assertTrue($options->getEnableLogs());
        self::assertSame(0.25, $options->getTracesSampleRate());
        self::assertSame('test', $options->getEnvironment());
        self::assertInstanceOf(BeforeSend::class, $options->getBeforeSendCallback());
        self::assertInstanceOf(BeforeSend::class, $options->getBeforeSendTransactionCallback());

        $collection = $options->getDataCollection();
        self::assertNotNull($collection, 'data_collection must be configured (legacy mode sends full URLs).');
        self::assertFalse($collection->shouldCollectUserInfo());
        self::assertSame(KeyValueCollectionBehavior::MODE_OFF, $collection->getCookies()->getMode());
        $requestHeaders = $collection->getHttpHeaders()['request'];
        self::assertSame(KeyValueCollectionBehavior::MODE_ALLOW_LIST, $requestHeaders->getMode());
        self::assertSame(['user-agent', 'accept-language', 'content-type'], $requestHeaders->getTerms());
        self::assertSame([], $collection->getHttpBodies());
        self::assertSame(KeyValueCollectionBehavior::MODE_OFF, $collection->getUrlQueryParams()->getMode());
        self::assertSame(KeyValueCollectionBehavior::MODE_OFF, $collection->getStackFrameVariables()->getMode());
    }

    public function testUserInfoAndHeadersOverride(): void
    {
        $this->boot(['enabel_monitoring' => ['user_info' => true, 'http_headers' => ['user-agent']]]);
        $collection = $this->options()->getDataCollection();
        self::assertNotNull($collection);

        self::assertTrue($collection->shouldCollectUserInfo());
        self::assertSame(['user-agent'], $collection->getHttpHeaders()['request']->getTerms());
    }

    public function testSdkListenersAreOff(): void
    {
        $container = $this->boot();

        self::assertFalse($container->has(SentryErrorListener::class), 'Errors reach the tracker through Monolog only.');
        self::assertFalse($container->has(MessengerListener::class), 'The worker logs a failed message itself.');
    }

    public function testAnErrorLoggedOnceIsOneEvent(): void
    {
        $this->boot();

        $this->logger()->error('Something failed', ['exception' => new \RuntimeException('Something failed')]);

        self::assertCount(1, $this->transport()->events());
    }

    public function testEmptyDsnLeavesTheClientWithoutDsn(): void
    {
        $this->boot(['sentry' => ['dsn' => '']]);

        $this->logger()->error('Something failed', ['exception' => new \RuntimeException('Something failed')]);
        $this->logger()->error('Something else failed');

        // A client without DSN: the SDK's HttpTransport drops every event (replaced here by the
        // in-memory transport, which records them anyway).
        self::assertNull($this->options()->getDsn());
        self::assertNull($this->options()->getTracesSampleRate());
    }

    public function testUndefinedEnvVarsFallBackToDefaults(): void
    {
        // The DSN of the bundle's own block, with neither SENTRY_DSN nor SENTRY_ENVIRONMENT defined.
        $this->boot(['sentry' => ['dsn' => '%env(SENTRY_DSN)%']]);

        $this->logger()->error('Something failed', ['exception' => new \RuntimeException('Something failed')]);

        self::assertNull($this->options()->getDsn());
        self::assertSame('test', $this->options()->getEnvironment(), 'The kernel environment.');
    }

    public function testApplicationEnvVarDefaultsWin(): void
    {
        $this->boot(['parameters' => ['env(SENTRY_ENVIRONMENT)' => 'staging']]);

        self::assertSame('staging', $this->options()->getEnvironment());
    }

    public function testApplicationOverrideWins(): void
    {
        $this->boot(['sentry' => ['options' => ['traces_sample_rate' => 0.5]]]);

        self::assertSame(0.5, $this->options()->getTracesSampleRate());
    }

    public function testFourXxLogLevelsInProdOnly(): void
    {
        $expected = [
            NotFoundHttpException::class => 'info',
            MethodNotAllowedHttpException::class => 'info',
            BadRequestHttpException::class => 'warning',
            AccessDeniedHttpException::class => 'warning',
        ];

        $this->boot([], 'prod');
        self::assertSame($expected, array_map(
            static fn (array $mapping): mixed => $mapping['log_level'],
            $this->exceptionsMapping(),
        ));

        $this->boot();
        self::assertSame([], $this->exceptionsMapping());
    }

    /**
     * @return array<class-string, array{log_level: string|null, status_code: int|null, log_channel: string|null}>
     */
    private function exceptionsMapping(): array
    {
        $listener = $this->container()->get('exception_listener');
        self::assertInstanceOf(ErrorListener::class, $listener);

        /** @var array<class-string, array{log_level: string|null, status_code: int|null, log_channel: string|null}> */
        return (new \ReflectionProperty(ErrorListener::class, 'exceptionsMapping'))->getValue($listener);
    }
}
