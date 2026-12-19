<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Setting;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\Framework\Validation\DataBag\RequestDataBag;
use Shopware\Core\System\SystemConfig\Validation\SystemConfigValidator;
use Swag\PayPal\RestApi\Exception\PayPalApiException;
use Swag\PayPal\Setting\Service\ApiCredentialService;
use Swag\PayPal\Setting\Service\MerchantIntegrationsService;
use Swag\PayPal\Setting\Service\SettingsSaverInterface;
use Swag\PayPal\Setting\SettingsController;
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
