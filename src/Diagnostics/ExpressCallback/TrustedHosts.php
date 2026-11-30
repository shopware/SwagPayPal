<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Diagnostics\ExpressCallback;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\ContainsFilter;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\System\SalesChannel\Aggregate\SalesChannelDomain\SalesChannelDomainCollection;

/**
 * Anyone can make the shop record a Store API URL with any host, so only the origins of the APP_URL and the domains get requests.
 *
 * @internal
 */
#[Package('checkout')]
class TrustedHosts
{
    /**
     * @param EntityRepository<SalesChannelDomainCollection> $salesChannelDomainRepository
     */
    public function __construct(
        private readonly EntityRepository $salesChannelDomainRepository,
        private readonly string $appUrl,
    ) {
    }

    /**
     * The port is left out when it's HTTPS's default, so a plain HTTP URL on a trusted host stands out.
     */
    public static function hostOf(string $url): ?string
    {
        $origin = self::parse($url);
        if ($origin === null) {
            return null;
        }

        return $origin['port'] === 443 ? $origin['host'] : $origin['host'] . ($origin['port'] === null ? '' : ':' . $origin['port']);
    }

    public function contains(string $url, Context $context): bool
    {
        $origin = self::parse($url);
        if ($origin === null) {
            return false;
        }

        if ($origin === self::parse($this->appUrl)) {
            return true;
        }

        $domains = $this->salesChannelDomainRepository->search(
            (new Criteria())->addFilter(new ContainsFilter('url', $origin['host'])),
            $context,
        )->getEntities();

        foreach ($domains as $domain) {
            if ($origin === self::parse($domain->getUrl())) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{scheme: string, host: string, port: int|null}|null
     */
    private static function parse(string $url): ?array
    {
        $parts = \parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            return null;
        }

        $scheme = \strtolower($parts['scheme']);

        return [
            'scheme' => $scheme,
            'host' => \strtolower($parts['host']),
            'port' => $parts['port'] ?? match ($scheme) {
                'https' => 443,
                'http' => 80,
                default => null,
            },
        ];
    }
}
