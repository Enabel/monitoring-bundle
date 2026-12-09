<?php

/*
 * This file is part of the Enabel Monitoring package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Monitoring\Tests\Twig;

use Enabel\Monitoring\Twig\WebTrafficExtension;
use PHPUnit\Framework\TestCase;
use Sentry\ClientBuilder;
use Sentry\State\Hub;

final class WebTrafficExtensionTest extends TestCase
{
    public function testRendersTheTagFromTheDsn(): void
    {
        self::assertSame(
            '<script defer src="https://monitor.enabel.be/public/web-traffic/script.js" data-project="2" data-key="abc123"></script>',
            $this->extension('https://abc123@monitor.enabel.be/2', 'production')->scriptTag(),
        );
    }

    public function testKeepsAPathPrefixAndANonDefaultPort(): void
    {
        self::assertSame(
            '<script defer src="http://localhost:8000/sub/public/web-traffic/script.js" data-project="7" data-key="k"></script>',
            $this->extension('http://k@localhost:8000/sub/7', 'production')->scriptTag(),
        );
    }

    public function testAddsTheNonceOfANonceBasedCsp(): void
    {
        self::assertSame(
            '<script defer src="https://monitor.enabel.be/public/web-traffic/script.js" nonce="a&quot;b" data-project="2" data-key="abc123"></script>',
            $this->extension('https://abc123@monitor.enabel.be/2', 'production')->scriptTag('a"b'),
        );
    }

    public function testRendersNothingOutsideTheListedEnvironments(): void
    {
        self::assertSame('', $this->extension('https://abc123@monitor.enabel.be/2', 'preview')->scriptTag());
    }

    public function testRendersNothingWithoutDsn(): void
    {
        self::assertSame('', $this->extension(null, 'production')->scriptTag());
    }

    public function testRendersNothingWithoutClient(): void
    {
        self::assertSame('', (new WebTrafficExtension(new Hub(), ['production']))->scriptTag());
    }

    public function testIsAFunctionThatOutputsSafeHtml(): void
    {
        $functions = $this->extension(null, 'production')->getFunctions();

        self::assertCount(1, $functions);
        self::assertSame('enabel_web_traffic', $functions[0]->getName());
        self::assertSame(['html'], $functions[0]->getSafe(new \Twig\Node\Nodes()));
    }

    private function extension(?string $dsn, string $environment): WebTrafficExtension
    {
        $client = ClientBuilder::create(['dsn' => $dsn, 'environment' => $environment, 'default_integrations' => false])->getClient();

        return new WebTrafficExtension(new Hub($client), ['production']);
    }
}
