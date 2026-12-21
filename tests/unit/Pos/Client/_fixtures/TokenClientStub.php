<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Pos\Client\_fixtures;

use GuzzleHttp\ClientInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Pos\Client\TokenClient;

/**
 * @internal
 */
#[Package('checkout')]
class TokenClientStub extends TokenClient
{
    public function __construct(ClientInterface $client)
    {
        $this->client = $client;
        $this->logger = new NullLogger();
    }
}
