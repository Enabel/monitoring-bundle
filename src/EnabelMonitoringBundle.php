<?php

/*
 * This file is part of the Enabel Monitoring package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Monitoring;

use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

final class EnabelMonitoringBundle extends AbstractBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->enumNode('logs_level')
                    ->info('Minimum Monolog level of the logs sent to the tracker.')
                    ->values(['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'])
                    ->defaultValue('warning')
                ->end()
                ->booleanNode('user_info')
                    ->info('Attach the authenticated user (without IP address) to events.')
                    ->defaultFalse()
                ->end()
                ->arrayNode('http_headers')
                    ->info('Request headers kept on events (allow list).')
                    ->scalarPrototype()->end()
                    ->defaultValue(['user-agent', 'accept-language', 'content-type'])
                ->end()
            ->end()
        ;
    }
}
