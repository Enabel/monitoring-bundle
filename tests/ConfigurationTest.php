<?php

/*
 * This file is part of the Enabel Monitoring package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Monitoring\Tests;

use Enabel\Monitoring\EnabelMonitoringBundle;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Loader\DefinitionFileLoader;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\FileLocator;

final class ConfigurationTest extends TestCase
{
    public function testDefaults(): void
    {
        self::assertSame([
            'logs_level' => 'warning',
            'user_info' => false,
            'http_headers' => ['user-agent', 'accept-language', 'content-type'],
            'crons' => ['environments' => ['production']],
            'web_traffic' => ['environments' => ['production']],
        ], $this->process([]));
    }

    public function testOverrides(): void
    {
        self::assertSame([
            'logs_level' => 'info',
            'user_info' => true,
            'http_headers' => ['user-agent'],
            'crons' => ['environments' => ['production', 'staging']],
            'web_traffic' => ['environments' => ['staging']],
        ], $this->process(['logs_level' => 'info', 'user_info' => true, 'http_headers' => ['user-agent'], 'crons' => ['environments' => ['production', 'staging']], 'web_traffic' => ['environments' => ['staging']]]));
    }

    public function testUnknownLevelIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['logs_level' => 'loud']);
    }

    public function testHttpHeadersOfALaterFileReplaceTheEarlierOnes(): void
    {
        // An allow list must never grow silently, e.g. when config/packages/prod/ adds a file.
        self::assertSame(['accept-language'], $this->process(
            ['http_headers' => ['user-agent', 'content-type']],
            ['http_headers' => ['accept-language']],
        )['http_headers']);
    }

    public function testCronEnvironmentsOfALaterFileReplaceTheEarlierOnes(): void
    {
        self::assertSame(['crons' => ['environments' => ['staging']]], array_intersect_key($this->process(
            ['crons' => ['environments' => ['production']]],
            ['crons' => ['environments' => ['staging']]],
        ), ['crons' => true]));
    }

    public function testWebTrafficEnvironmentsOfALaterFileReplaceTheEarlierOnes(): void
    {
        // An empty list in a later file turns the script off everywhere.
        self::assertSame(['web_traffic' => ['environments' => []]], array_intersect_key($this->process(
            ['web_traffic' => ['environments' => ['production']]],
            ['web_traffic' => ['environments' => []]],
        ), ['web_traffic' => true]));
    }

    /**
     * @param array<string, mixed> ...$configs one per config file
     *
     * @return array<mixed>
     */
    private function process(array ...$configs): array
    {
        $bundle = new EnabelMonitoringBundle();
        $treeBuilder = new TreeBuilder('enabel_monitoring');
        $bundle->configure(new DefinitionConfigurator($treeBuilder, new DefinitionFileLoader($treeBuilder, new FileLocator()), __DIR__, __FILE__));

        return (new Processor())->process($treeBuilder->buildTree(), $configs);
    }
}
