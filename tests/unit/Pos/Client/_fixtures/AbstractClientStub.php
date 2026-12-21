<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Pos\Client\_fixtures;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Pos\Api\Exception\PosException;
use Swag\PayPal\Pos\Client\AbstractClient;

/**
 * @internal
 */
#[Package('checkout')]
class AbstractClientStub extends AbstractClient
{
    public function __construct(ClientInterface $client, LoggerInterface $logger)
    {
        parent::__construct($client, $logger);
    }

    /**
     * @return array<mixed>|null
     */
    public function send(string $method): ?array
    {
        return match ($method) {
            'post' => $this->post('/uri', []),
            'get' => $this->get('/uri'),
            'put' => $this->put('/uri', []),
            'delete' => $this->delete('/uri'),
            default => throw new \InvalidArgumentException($method),
        };
    }

    protected function handleError(RequestException $requestException, array $error): PosException
    {
        return new PosException('handled', (string) $error['message'], (int) $requestException->getCode());
    }
}
