<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Integration\Diagnostics\ExpressCallback\Recording;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Adapter\Storage\AbstractKeyValueStorage;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Test\TestCaseBase\DatabaseTransactionBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelEntity;
use Shopware\Core\Test\TestDefaults;
use Swag\PayPal\Diagnostics\ExpressCallback\Recording\ExpressCallbackStorage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @internal
 */
#[Package('checkout')]
class ExpressCallbackRecordingSubscriberKernelTest extends TestCase
{
    use DatabaseTransactionBehaviour;
    use KernelTestBehaviour;

    // The storage keeps what it loaded beyond the rolled back transactions, so a test can see recordings of another one
    #[Before]
    #[After]
    public function resetKeyValueStorage(): void
    {
        $storage = static::getContainer()->get(AbstractKeyValueStorage::class);
        if ($storage instanceof ResetInterface) {
            $storage->reset();
        }
    }

    public function testRecordsTheCallbackOfAValidPayload(): void
    {
        $storage = static::getContainer()->get(ExpressCallbackStorage::class);
        $before = $storage->getLastCallback(TestDefaults::SALES_CHANNEL);

        $this->postCallback([
            'id' => 'paypal-order-id',
            'shipping_address' => ['country_code' => 'DE'],
            'purchase_units' => [['reference_id' => 'default']],
        ]);

        $after = $storage->getLastCallback(TestDefaults::SALES_CHANNEL);
        static::assertNotNull($after);
        static::assertNotEquals($before?->at, $after->at);
    }

    public function testDoesNotRecordTheCallbackOfAnInvalidPayload(): void
    {
        $storage = static::getContainer()->get(ExpressCallbackStorage::class);
        $before = $storage->getLastCallback(TestDefaults::SALES_CHANNEL);

        $this->postCallback(['id' => 'paypal-order-id']);

        static::assertEquals($before, $storage->getLastCallback(TestDefaults::SALES_CHANNEL));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function postCallback(array $payload): void
    {
        $salesChannel = static::getContainer()->get('sales_channel.repository')->search(
            new Criteria([TestDefaults::SALES_CHANNEL]),
            Context::createDefaultContext(),
        )->getEntities()->first();
        static::assertInstanceOf(SalesChannelEntity::class, $salesChannel);

        $browser = KernelLifecycleManager::createBrowser($this->getKernel());
        $browser->request(
            Request::METHOD_POST,
            '/store-api/paypal/express/shipping-callback/' . TestDefaults::SALES_CHANNEL . '/' . Uuid::randomHex(),
            server: ['HTTP_' . \strtoupper(\str_replace('-', '_', PlatformRequest::HEADER_ACCESS_KEY)) => $salesChannel->getAccessKey(), 'CONTENT_TYPE' => 'application/json'],
            content: \json_encode($payload, \JSON_THROW_ON_ERROR),
        );
    }
}
