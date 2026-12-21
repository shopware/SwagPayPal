<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Test\Unit\AgenticCommerce\Validation\Constraint;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Shopware\Core\Framework\Log\Package;
use Swag\PayPal\AgenticCommerce\Validation\Constraint\PayPalExternalId;
use Swag\PayPal\AgenticCommerce\Validation\Constraint\PayPalExternalIdValidator;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

/**
 * @internal
 *
 * @extends ConstraintValidatorTestCase<PayPalExternalIdValidator>
 */
#[Package('checkout')]
#[CoversClass(PayPalExternalIdValidator::class)]
class PayPalExternalIdValidatorTest extends ConstraintValidatorTestCase
{
    public function testUnexpectedConstraintType(): void
    {
        $this->expectException(UnexpectedTypeException::class);

        $this->validator->validate(['PayPal:id'], new NotBlank());
    }

    #[DataProvider('providerValidValues')]
    public function testNoViolationForNonArraysAndListsWithAPayPalEntry(mixed $value): void
    {
        $this->validator->validate($value, new PayPalExternalId());

        $this->assertNoViolation();
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function providerValidValues(): iterable
    {
        yield 'non array' => ['PayPal:id'];
        yield 'null' => [null];
        yield 'paypal entry' => [['PayPal:merchant']];
        yield 'paypal entry among others' => [['Other:1', 'PayPal:merchant']];
        yield 'paypal entry after non string' => [[1, null, 'PayPal:merchant']];
    }

    #[DataProvider('providerInvalidValues')]
    public function testViolationWhenNoEntryStartsWithThePayPalPrefix(mixed $value): void
    {
        $constraint = new PayPalExternalId();

        $this->validator->validate($value, $constraint);

        $this->buildViolation($constraint->message)
            ->setCode(PayPalExternalId::NO_VALID_EXTERNAL_ID)
            ->assertRaised();
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function providerInvalidValues(): iterable
    {
        yield 'empty array' => [[]];
        yield 'other prefix' => [['Other:merchant']];
        yield 'prefix not at start' => [['x PayPal:merchant']];
        yield 'case differs' => [['paypal:merchant']];
        yield 'missing colon' => [['PayPal']];
        yield 'non string entry' => [[123]];
    }

    protected function createValidator(): PayPalExternalIdValidator
    {
        return new PayPalExternalIdValidator();
    }
}
