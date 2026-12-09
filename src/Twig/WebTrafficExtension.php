<?php

/*
 * This file is part of the Enabel Monitoring package.
 * Copyright (c) Enabel <https://enabel.be/>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Enabel\Monitoring\Twig;

use Sentry\State\HubInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * enabel_web_traffic(): the script tag of Rustrak's Web Traffic plugin, built from the Sentry DSN.
 * Empty without a DSN or outside the configured Sentry environments. A nonce, for a nonce-based
 * Content Security Policy, is added as the tag's nonce attribute.
 */
final class WebTrafficExtension extends AbstractExtension
{
    /**
     * @param list<string> $environments the Sentry environments that load the script
     */
    public function __construct(
        private readonly HubInterface $hub,
        private readonly array $environments,
    ) {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('enabel_web_traffic', $this->scriptTag(...), ['is_safe' => ['html']])];
    }

    public function scriptTag(?string $nonce = null): string
    {
        $options = $this->hub->getClient()?->getOptions();
        $dsn = $options?->getDsn();
        if (null === $options || null === $dsn || !\in_array($options->getEnvironment(), $this->environments, true)) {
            return '';
        }

        $origin = $dsn->getScheme().'://'.$dsn->getHost();
        if (('http' === $dsn->getScheme() && 80 !== $dsn->getPort()) || ('https' === $dsn->getScheme() && 443 !== $dsn->getPort())) {
            $origin .= ':'.$dsn->getPort();
        }

        return \sprintf(
            '<script defer src="%s"%s data-project="%s" data-key="%s"></script>',
            htmlspecialchars($origin.$dsn->getPath().'/public/web-traffic/script.js', \ENT_QUOTES),
            null === $nonce || '' === $nonce ? '' : ' nonce="'.htmlspecialchars($nonce, \ENT_QUOTES).'"',
            htmlspecialchars($dsn->getProjectId(), \ENT_QUOTES),
            htmlspecialchars($dsn->getPublicKey(), \ENT_QUOTES),
        );
    }
}
