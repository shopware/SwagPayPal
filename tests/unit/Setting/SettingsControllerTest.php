<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Setting;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Routing\RoutingException;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SystemConfig\Validation\SystemConfigValidator;
use Shopware\PayPalSDK\Struct\V1\MerchantIntegrations\Credentials;
use Swag\PayPal\RestApi\Exception\PayPalApiException;
use Swag\PayPal\Setting\Service\ApiCredentialService;
use Swag\PayPal\Setting\Service\MerchantIntegrationsService;
use Swag\PayPal\Setting\Service\SettingsSaverInterface;
use Swag\PayPal\Setting\SettingsController;
use Swag\PayPal\Setting\Struct\MerchantInformationStruct;
use Swag\PayPal\Setting\Struct\SettingsInformationStruct;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(SettingsController::class)]
class SettingsControllerTest extends TestCase
{
    public function testTestApiWithValidData(): void
    {
        $apiCredentialService = $this->createMock(ApiCredentialService::class);
        $apiCredentialService->expects($this->once())
            ->method('testApiCredentials')
            ->with('clientId', 'clientSecret', true, null)
            ->willReturn(true);

        $content = $this->createController($apiCredentialService)->testApiCredentials(new RequestDataBag([
            'clientId' => 'clientId',
            'clientSecret' => 'clientSecret',
            'sandboxActive' => true,
        ]))->getContent();
        static::assertNotFalse($content);

        static::assertSame(['valid' => true, 'errors' => []], \json_decode($content, true));
    }

    public function testTestApiWithInvalidData(): void
    {
        $apiCredentialService = static::createStub(ApiCredentialService::class);
        $apiCredentialService->method('testApiCredentials')
            ->willThrowException(new PayPalApiException('TEST', 'generalClientExceptionMessage', Response::HTTP_BAD_REQUEST));

        $content = $this->createController($apiCredentialService)->testApiCredentials(new RequestDataBag([
            'clientId' => 'invalidClientId',
            'clientSecret' => 'invalidClientSecret',
            'sandboxActive' => false,
        ]))->getContent();
        static::assertNotFalse($content);

        static::assertSame([
            'valid' => false,
            'errors' => [
                [
                    'status' => '400',
                    'code' => 'SWAG_PAYPAL__API_EXCEPTION',
                    'title' => 'Bad Request',
                    'detail' => 'The error "TEST" occurred with the following message: generalClientExceptionMessage',
                    'meta' => [
                        'parameters' => [
                            'name' => 'TEST',
                            'message' => 'generalClientExceptionMessage',
                            'issue' => null,
                        ],
                    ],
                ],
            ],
        ], \json_decode($content, true));
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('invalidTestApiCredentialsProvider')]
    public function testTestApiWithInvalidParameter(array $data, string $parameter): void
    {
        $apiCredentialService = $this->createMock(ApiCredentialService::class);
        $apiCredentialService->expects($this->never())->method('testApiCredentials');

        $controller = $this->createController($apiCredentialService);

        $this->expectExceptionObject(RoutingException::invalidRequestParameter($parameter));

        $controller->testApiCredentials(new RequestDataBag($data));
    }

    public static function invalidTestApiCredentialsProvider(): \Generator
    {
        yield 'missing client id' => [['clientSecret' => 'clientSecret'], 'clientId'];
        yield 'empty client id' => [['clientId' => '', 'clientSecret' => 'clientSecret'], 'clientId'];
        yield 'missing client secret' => [['clientId' => 'clientId'], 'clientSecret'];
        yield 'empty client secret' => [['clientId' => 'clientId', 'clientSecret' => ''], 'clientSecret'];
        yield 'merchant payer id not a string' => [['clientId' => 'clientId', 'clientSecret' => 'clientSecret', 'merchantPayerId' => ['payer']], 'merchantPayerId'];
    }

    public function testTestApiPassesMerchantPayerId(): void
    {
        $apiCredentialService = $this->createMock(ApiCredentialService::class);
        $apiCredentialService->expects($this->once())
            ->method('testApiCredentials')
            ->with('clientId', 'clientSecret', false, 'payerId')
            ->willReturn(true);

        $this->createController($apiCredentialService)->testApiCredentials(new RequestDataBag([
            'clientId' => 'clientId',
            'clientSecret' => 'clientSecret',
            'merchantPayerId' => 'payerId',
        ]));
    }

    public function testGetApiCredentials(): void
    {
        $credentials = new Credentials();
        $credentials->setClientId('client-id');
        $credentials->setClientSecret('client-secret');
        $credentials->setPayerId('payer-id');

        $apiCredentialService = $this->createMock(ApiCredentialService::class);
        $apiCredentialService->expects($this->once())
            ->method('getApiCredentials')
            ->with('auth-code', 'shared-id', 'nonce', true)
            ->willReturn($credentials);

        $response = $this->createController($apiCredentialService)->getApiCredentials(new RequestDataBag([
            'authCode' => 'auth-code',
            'sharedId' => 'shared-id',
            'nonce' => 'nonce',
            'sandboxActive' => true,
        ]));

        static::assertSame([
            'client_id' => 'client-id',
            'client_secret' => 'client-secret',
            'payer_id' => 'payer-id',
        ], $this->decode($response->getContent()));
    }

    #[DataProvider('merchantInformationProvider')]
    public function testGetMerchantInformation(Request $request, ?string $expectedSalesChannelId): void
    {
        $context = Context::createDefaultContext();
        $information = new MerchantInformationStruct();
        $information->setMerchantIntegrations(null);
        $information->setCapabilities(['payment-method-id' => 'active']);

        $merchantIntegrationsService = $this->createMock(MerchantIntegrationsService::class);
        $merchantIntegrationsService->expects($this->once())
            ->method('getMerchantInformation')
            ->with($context, $expectedSalesChannelId)
            ->willReturn($information);

        $response = (new SettingsController(
            static::createStub(ApiCredentialService::class),
            $merchantIntegrationsService,
            static::createStub(SystemConfigValidator::class),
            static::createStub(SettingsSaverInterface::class),
        ))->getMerchantInformation($request, $context);

        $content = $this->decode($response->getContent());
        static::assertSame(['payment-method-id' => 'active'], $content['capabilities']);
    }

    public static function merchantInformationProvider(): \Generator
    {
        yield 'with sales channel' => [new Request(['salesChannelId' => 'abc123']), 'abc123'];
        yield 'without sales channel' => [new Request(), null];
        yield 'empty sales channel' => [new Request(['salesChannelId' => '']), null];
    }

    public function testSaveSettingsValidatesOnceAndSavesEverySalesChannelSeparately(): void
    {
        $context = Context::createDefaultContext();
        $global = new SettingsInformationStruct();
        $global->setSandboxCredentialsChanged(true);
        $salesChannel = new SettingsInformationStruct();
        $salesChannel->setLiveCredentialsValid(true);

        $payload = [
            'null' => ['SwagPayPal.settings.clientId' => 'global'],
            'sales-channel-id' => ['SwagPayPal.settings.clientId' => 'channel'],
        ];

        $validator = $this->createMock(SystemConfigValidator::class);
        $validator->expects($this->once())->method('validate')->with($payload, $context);

        $saver = $this->createMock(SettingsSaverInterface::class);
        $saver->expects($this->exactly(2))
            ->method('save')
            ->willReturnCallback(static fn (array $settings, ?string $salesChannelId) => match ($salesChannelId) {
                null => $global,
                'sales-channel-id' => $salesChannel,
                default => throw new \LogicException('Unexpected sales channel'),
            });

        $response = (new SettingsController(
            static::createStub(ApiCredentialService::class),
            static::createStub(MerchantIntegrationsService::class),
            $validator,
            $saver,
        ))->saveSettings(new RequestDataBag($payload), $context);

        $content = $this->decode($response->getContent());
        static::assertSame(['null', 'sales-channel-id'], \array_keys($content));
        static::assertTrue($content['null']['sandboxCredentialsChanged']);
        static::assertTrue($content['sales-channel-id']['liveCredentialsValid']);
        static::assertFalse($content['sales-channel-id']['sandboxCredentialsChanged']);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string|false $content): array
    {
        static::assertIsString($content);
        $decoded = \json_decode($content, true);
        static::assertIsArray($decoded);

        return $decoded;
    }

    private function createController(ApiCredentialService $apiCredentialService): SettingsController
    {
        return new SettingsController(
            $apiCredentialService,
            static::createStub(MerchantIntegrationsService::class),
            static::createStub(SystemConfigValidator::class),
            static::createStub(SettingsSaverInterface::class),
        );
    }
}
