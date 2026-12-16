<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\AgenticCommerce\Security;

use Psr\Clock\ClockInterface;
use Shopware\Core\Framework\JWT\JWTException;
use Shopware\Core\Framework\JWT\Struct\JWKCollection;
use Shopware\Core\Framework\JWT\Struct\JWKStruct;
use Shopware\Core\Framework\Log\Package;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @internal
 *
 * @phpstan-import-type JSONWebKey from JWKStruct
 */
#[Package('checkout')]
final class PayPalJwksProvider extends AbstractPayPalJwksProvider
{
    private const CACHE_KEY = 'swag_paypal.agentic_commerce.jwks';
    private const CACHE_TTL = 3600;
    private const MIN_REFRESH_INTERVAL = 300;
    private const JWKS_URL = 'https://www.paypal.ai/.well-known/jwks.json';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CacheInterface $cache,
        private readonly ClockInterface $clock,
    ) {
    }

    public function getJwks(bool $refresh = false): JWKCollection
    {
        $metadata = [];
        $jwks = $this->cache->get(self::CACHE_KEY, $this->loadJwks(...), null, $metadata);

        if ($refresh && $jwks instanceof JWKCollection && $this->isRefreshAllowed($metadata ?? [])) {
            $jwks = $this->cache->get(self::CACHE_KEY, function (ItemInterface $item) use ($jwks): JWKCollection {
                try {
                    return $this->loadJwks($item);
                } catch (JWTException) {
                    // storing the last known key set again restarts the refresh interval, so a failing endpoint is not requested on every refresh
                    return $jwks;
                }
            }, \INF);
        }

        if (!$jwks instanceof JWKCollection) {
            throw JWTException::invalidJwk('PayPal JWKS cache entry is invalid');
        }

        return $jwks;
    }

    private function loadJwks(ItemInterface $item): JWKCollection
    {
        $expiresAt = $this->clock->now()->add(new \DateInterval(\sprintf('PT%dS', self::CACHE_TTL)));
        $item->expiresAt($expiresAt);

        $jwks = $this->fetchJwks();

        try {
            $decoded = \json_decode($jwks, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw JWTException::invalidJwk('PayPal JWKS response is invalid JSON', $e);
        }

        if (!\is_array($decoded) || !isset($decoded['keys']) || !\is_array($decoded['keys'])) {
            throw JWTException::invalidJwk('PayPal JWKS response does not contain keys');
        }

        /** @var array{keys: array<int, JSONWebKey>} $decoded */
        return JWKCollection::fromArray($decoded);
    }

    /**
     * @param array<mixed> $metadata
     */
    private function isRefreshAllowed(array $metadata): bool
    {
        $expiry = $metadata[ItemInterface::METADATA_EXPIRY] ?? null;

        if (!\is_int($expiry) && !\is_float($expiry)) {
            return false;
        }

        $fetchedAt = $expiry - self::CACHE_TTL;
        $now = (float) $this->clock->now()->format('U.u');

        return $now - $fetchedAt >= self::MIN_REFRESH_INTERVAL;
    }

    private function fetchJwks(): string
    {
        try {
            $response = $this->httpClient->request('GET', self::JWKS_URL, [
                'headers' => [
                    'Accept' => 'application/json',
                ],
            ]);

            if ($response->getStatusCode() !== Response::HTTP_OK) {
                throw JWTException::invalidJwk(\sprintf('Could not fetch PayPal JWKS. Status code: %d', $response->getStatusCode()));
            }

            return $response->getContent();
        } catch (ExceptionInterface $e) {
            throw JWTException::invalidJwk('Could not fetch PayPal JWKS', $e instanceof \Exception ? $e : null);
        }
    }
}
