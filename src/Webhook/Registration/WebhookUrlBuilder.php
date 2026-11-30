<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Webhook\Registration;

use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Swag\PayPal\Setting\Settings;
use Swag\PayPal\Webhook\Exception\WebhookAppUrlMissingException;
use Swag\PayPal\Webhook\WebhookService;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouterInterface;

/**
 * @internal
 */
#[Package('checkout')]
class WebhookUrlBuilder
{
    public function __construct(
        private readonly RouterInterface $router,
        private readonly RequestStack $requestStack,
        private readonly SystemConfigService $systemConfigService,
        private readonly string $appUrl,
    ) {
    }

    /**
     * @throws WebhookAppUrlMissingException
     */
    public function build(string $token, ?string $salesChannelId): string
    {
        return $this->buildFor($token, $this->getSource($salesChannelId))
            ?? throw new WebhookAppUrlMissingException();
    }

    public function getSource(?string $salesChannelId): WebhookUrlSource
    {
        return WebhookUrlSource::tryFrom($this->systemConfigService->getString(Settings::WEBHOOK_URL_SOURCE, $salesChannelId))
            ?? WebhookUrlSource::Administration;
    }

    /**
     * The sources with their own URL, the Administration's first.
     *
     * @return list<array{source: value-of<WebhookUrlSource>, host: string}>
     */
    public function getSources(): array
    {
        $sources = [];
        $urls = [];
        foreach (WebhookUrlSource::cases() as $source) {
            $url = $this->buildFor('token', $source);
            $host = $url === null ? null : \parse_url($url, \PHP_URL_HOST);
            if (!\is_string($host) || \in_array($url, $urls, true)) {
                continue;
            }

            $urls[] = $url;
            $port = \parse_url($url, \PHP_URL_PORT);
            $sources[] = ['source' => $source->value, 'host' => $port === null ? $host : $host . ':' . $port];
        }

        return $sources;
    }

    /**
     * The token authorizes webhooks, so it must not reach the browser.
     */
    public static function maskToken(string $url): string
    {
        return \preg_replace('/([?&]' . \preg_quote(WebhookService::PAYPAL_WEBHOOK_TOKEN_NAME, '/') . '=)[^&#]*/', '$1<token>', $url) ?? $url;
    }

    /**
     * HTTPS with the HTTPS port, not the port of the HTTP request or the APP_URL.
     * Restores the router context, so later URLs of the request don't change.
     */
    private function buildFor(string $token, WebhookUrlSource $source): ?string
    {
        if ($source === WebhookUrlSource::Administration && $this->requestStack->getMainRequest() !== null) {
            return $this->buildWithRouterContext($token);
        }

        // The Administration without a request falls back to the APP_URL
        $uri = \trim($this->appUrl);
        if ($uri === '' || !\is_string(\parse_url($uri, \PHP_URL_HOST))) {
            return $source === WebhookUrlSource::Administration ? $this->buildWithRouterContext($token) : null;
        }

        $original = $this->router->getContext();
        $context = RequestContext::fromUri($uri);
        $context->setScheme('https');
        $this->router->setContext($context);

        try {
            return $this->generate($token);
        } finally {
            $this->router->setContext($original);
        }
    }

    private function buildWithRouterContext(string $token): string
    {
        $context = $this->router->getContext();
        $scheme = $context->getScheme();
        $context->setScheme('https');

        try {
            return $this->generate($token);
        } finally {
            $context->setScheme($scheme);
        }
    }

    private function generate(string $token): string
    {
        return $this->router->generate(
            'api.action.paypal.webhook.execute',
            [WebhookService::PAYPAL_WEBHOOK_TOKEN_NAME => $token],
            UrlGeneratorInterface::ABSOLUTE_URL,
        );
    }
}
