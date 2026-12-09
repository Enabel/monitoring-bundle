<?php

/*
 * This file is part of the Enabel Monitoring package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Monitoring\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Twig\Environment;

final class WebTrafficTest extends TestCase
{
    use KernelTestTrait;

    public function testLayoutRendersTheScriptTagUnescapedInTheListedEnvironment(): void
    {
        self::assertSame(
            '<head><script defer src="http://localhost/public/web-traffic/script.js" data-project="1" data-key="public"></script></head>',
            $this->render(['twig' => [], 'sentry' => ['options' => ['environment' => 'production']]]),
        );
    }

    public function testLayoutPassesANonceByName(): void
    {
        self::assertSame(
            '<head><script defer src="http://localhost/public/web-traffic/script.js" nonce="n0nce" data-project="1" data-key="public"></script></head>',
            $this->render(['twig' => [], 'sentry' => ['options' => ['environment' => 'production']]], "<head>{{ enabel_web_traffic(nonce: 'n0nce') }}</head>"),
        );
    }

    public function testLayoutRendersNothingInAnotherEnvironment(): void
    {
        self::assertSame('<head></head>', $this->render(['twig' => [], 'sentry' => ['options' => ['environment' => 'test']]]));
    }

    /**
     * @param array<string, array<string, mixed>> $config
     */
    private function render(array $config, string $template = '<head>{{ enabel_web_traffic() }}</head>'): string
    {
        $twig = $this->boot($config)->get('twig');
        self::assertInstanceOf(Environment::class, $twig);

        return $twig->createTemplate($template)->render();
    }
}
