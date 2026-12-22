<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\Webhook\Validation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\Test\Integration\Webhook\_fixtures\WebhookSignatureFixture;
use Swag\PayPal\Webhook\Validation\WebhookSignatureException;
use Swag\PayPal\Webhook\Validation\WebhookSignatureValidator;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[Package('checkout')]
#[CoversClass(WebhookSignatureValidator::class)]
class WebhookSignatureValidatorTest extends TestCase
{
    private const WEBHOOK_ID = '1JE4291016473214C';
    private const BODY = '{"id":"WH-2WR32451HC0233532-67976317FL4543714","event_type":"PAYMENT.CAPTURE.COMPLETED"}';

    private WebhookSignatureValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new WebhookSignatureValidator(
            WebhookSignatureFixture::createCertificateRetriever(),
            WebhookSignatureFixture::createClock(),
        );
    }

    public function testValidSignature(): void
    {
        $this->expectNotToPerformAssertions();

        $this->validator->validate($this->createRequest(), [self::WEBHOOK_ID]);
    }

    public function testValidSignatureForAnyOfTheWebhookIds(): void
    {
        $this->expectNotToPerformAssertions();

        $this->validator->validate($this->createRequest(), ['otherWebhookId', self::WEBHOOK_ID]);
    }

    public function testValidSignatureWithoutAlgorithmHeader(): void
    {
        $this->expectNotToPerformAssertions();

        $request = $this->createRequest();
        $request->headers->remove(WebhookSignatureValidator::HEADER_AUTH_ALGO);

        $this->validator->validate($request, [self::WEBHOOK_ID]);
    }

    public function testRejectsWithoutWebhookId(): void
    {
        $this->expectExceptionObject(WebhookSignatureException::webhookIdNotRegistered());

        $this->validator->validate($this->createRequest(), []);
    }

    public function testRejectsSignatureOfOtherWebhook(): void
    {
        $this->expectExceptionObject(WebhookSignatureException::signatureMismatch());

        $this->validator->validate($this->createRequest(), ['otherWebhookId']);
    }

    public function testRejectsModifiedBody(): void
    {
        $request = new Request([], [], [], [], [], [], \str_replace('COMPLETED', 'REFUNDED', self::BODY));
        $request->headers->add(WebhookSignatureFixture::createHeaders(self::BODY, self::WEBHOOK_ID));

        $this->expectExceptionObject(WebhookSignatureException::signatureMismatch());

        $this->validator->validate($request, [self::WEBHOOK_ID]);
    }

    public function testRejectsModifiedTransmissionId(): void
    {
        $request = $this->createRequest();
        $request->headers->set(WebhookSignatureValidator::HEADER_TRANSMISSION_ID, 'other-transmission-id');

        $this->expectExceptionObject(WebhookSignatureException::signatureMismatch());

        $this->validator->validate($request, [self::WEBHOOK_ID]);
    }

    public function testRejectsModifiedTransmissionTime(): void
    {
        $request = $this->createRequest();
        $request->headers->set(WebhookSignatureValidator::HEADER_TRANSMISSION_TIME, WebhookSignatureFixture::getTransmissionTime(-10));

        $this->expectExceptionObject(WebhookSignatureException::signatureMismatch());

        $this->validator->validate($request, [self::WEBHOOK_ID]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function requiredHeaderProvider(): iterable
    {
        yield 'transmission id' => [WebhookSignatureValidator::HEADER_TRANSMISSION_ID];
        yield 'transmission time' => [WebhookSignatureValidator::HEADER_TRANSMISSION_TIME];
        yield 'transmission signature' => [WebhookSignatureValidator::HEADER_TRANSMISSION_SIG];
        yield 'certificate url' => [WebhookSignatureValidator::HEADER_CERT_URL];
    }

    #[DataProvider('requiredHeaderProvider')]
    public function testRejectsMissingHeader(string $header): void
    {
        $request = $this->createRequest();
        $request->headers->remove($header);

        $this->expectExceptionObject(WebhookSignatureException::missingHeader($header));

        $this->validator->validate($request, [self::WEBHOOK_ID]);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function invalidHeaderProvider(): iterable
    {
        yield 'sha1 algorithm' => [WebhookSignatureValidator::HEADER_AUTH_ALGO, 'SHA1withRSA', 'Unsupported algorithm "SHA1withRSA"'];
        yield 'unknown algorithm' => [WebhookSignatureValidator::HEADER_AUTH_ALGO, 'HS256', 'Unsupported algorithm "HS256"'];
        yield 'signature not in base64' => [WebhookSignatureValidator::HEADER_TRANSMISSION_SIG, 'not base64!', 'Not encoded in Base64'];
        yield 'transmission time not a date' => [WebhookSignatureValidator::HEADER_TRANSMISSION_TIME, 'yesterday-ish', 'Not a valid date'];
    }

    #[DataProvider('invalidHeaderProvider')]
    public function testRejectsInvalidHeader(string $header, string $value, string $reason): void
    {
        $request = $this->createRequest();
        $request->headers->set($header, $value);

        $this->expectExceptionObject(WebhookSignatureException::invalidHeader($header, $reason));

        $this->validator->validate($request, [self::WEBHOOK_ID]);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function driftedClockProvider(): iterable
    {
        yield 'delivery too old' => [WebhookSignatureValidator::MAX_TRANSMISSION_TIME_DRIFT + 1];
        yield 'delivery too far in the future' => [-WebhookSignatureValidator::MAX_TRANSMISSION_TIME_DRIFT - 1];
    }

    #[DataProvider('driftedClockProvider')]
    public function testRejectsTransmissionTimeOutsideDrift(int $offset): void
    {
        // correctly signed, so it is only rejected because of its transmission time
        $validator = new WebhookSignatureValidator(
            WebhookSignatureFixture::createCertificateRetriever(),
            WebhookSignatureFixture::createClock($offset),
        );

        $this->expectExceptionObject(WebhookSignatureException::invalidHeader(
            WebhookSignatureValidator::HEADER_TRANSMISSION_TIME,
            \sprintf('Deviates more than %d seconds from the current time', WebhookSignatureValidator::MAX_TRANSMISSION_TIME_DRIFT),
        ));

        $validator->validate($this->createRequest(), [self::WEBHOOK_ID]);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function clockWithinDriftProvider(): iterable
    {
        yield 'delivery at the maximum age' => [WebhookSignatureValidator::MAX_TRANSMISSION_TIME_DRIFT];
        yield 'retry of a failed delivery after 3 days' => [3 * 24 * 60 * 60];
        yield 'delivery at the maximum time in the future' => [-WebhookSignatureValidator::MAX_TRANSMISSION_TIME_DRIFT];
    }

    #[DataProvider('clockWithinDriftProvider')]
    public function testAcceptsTransmissionTimeWithinDrift(int $offset): void
    {
        $validator = new WebhookSignatureValidator(
            WebhookSignatureFixture::createCertificateRetriever(),
            WebhookSignatureFixture::createClock($offset),
        );

        $this->expectNotToPerformAssertions();

        $validator->validate($this->createRequest(), [self::WEBHOOK_ID]);
    }

    public function testRejectsCertificateOfOtherHost(): void
    {
        $request = $this->createRequest();
        $request->headers->set(WebhookSignatureValidator::HEADER_CERT_URL, 'https://attacker.example/cert.pem');

        $this->expectExceptionObject(WebhookSignatureException::invalidCertificateUrl('https://attacker.example/cert.pem'));

        $this->validator->validate($request, [self::WEBHOOK_ID]);
    }

    private function createRequest(): Request
    {
        $request = new Request([], [], [], [], [], [], self::BODY);
        $request->headers->add(WebhookSignatureFixture::createHeaders(self::BODY, self::WEBHOOK_ID));

        return $request;
    }
}
