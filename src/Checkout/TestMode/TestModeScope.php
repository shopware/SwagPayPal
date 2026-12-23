<?php declare(strict_types=1);
/*
 * (c) shopware AG <info@shopware.com>
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Swag\PayPal\Checkout\TestMode;

use Shopware\Core\Checkout\Order\Aggregate\OrderTransaction\OrderTransactionEntity;
use Shopware\Core\Checkout\Order\OrderEntity;
use Shopware\Core\Framework\Log\Package;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SalesChannel\SalesChannelContext;
use Swag\PayPal\SwagPayPal;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Makes the PayPal calls of a test order or a test session use the sandbox.
 */
#[Package('checkout')]
class TestModeScope implements ResetInterface
{
    /**
     * `CheckoutTestMode::STATE`, which 6.7 minors before test orders do not have
     */
    public const CONTEXT_STATE = 'test-mode';

    /**
     * `OrderEntity::$isTest`, which 6.7 minors before test orders do not have
     */
    private const IS_TEST_PROPERTY = 'isTest';

    /**
     * Routes that enable the HTTP cache only after their page was loaded, e.g. by an app script
     */
    private const LATE_CACHEABLE_ROUTES = ['frontend.script_endpoint'];

    /**
     * @var list<bool>
     */
    private array $scopes = [];

    public function isTestContext(SalesChannelContext $context): bool
    {
        return $context->hasState(self::CONTEXT_STATE);
    }

    public static function isTestOrder(OrderEntity $order): bool
    {
        return $order->has(self::IS_TEST_PROPERTY) && $order->get(self::IS_TEST_PROPERTY) === true;
    }

    /**
     * Whether a transaction was paid as a test order. Older plugin versions charged test orders live and recorded that.
     */
    public static function isTestPayment(OrderTransactionEntity $transaction): bool
    {
        $order = $transaction->getOrder();

        return $order !== null
            && self::isTestOrder($order)
            && $transaction->getCustomFieldsValue(SwagPayPal::ORDER_TRANSACTION_CUSTOM_FIELDS_PAYPAL_IS_SANDBOX) !== false;
    }

    /**
     * Whether this core version has test orders
     */
    public function supportsTestOrders(): bool
    {
        return \property_exists(OrderEntity::class, self::IS_TEST_PROPERTY);
    }

    /**
     * Runs the callback for work before an order exists: a test session uses the sandbox, an outer scope still decides.
     *
     * @template T
     *
     * @param \Closure(): T $callback
     *
     * @return T
     */
    public function runForContext(SalesChannelContext $context, \Closure $callback): mixed
    {
        if ($this->isDecided()) {
            return $callback();
        }

        return $this->run($this->isTestContext($context), $callback);
    }

    /**
     * Runs the callback for a page: cacheable output is shared by all visitors, so nothing is decided for it and the
     * configured environment applies.
     *
     * @template T
     *
     * @param \Closure(): T $callback
     *
     * @return T
     */
    public function runForPage(SalesChannelContext $context, ?Request $request, \Closure $callback): mixed
    {
        return $this->isCacheable($request) ? $callback() : $this->run($this->isTestContext($context), $callback);
    }

    /**
     * Runs the callback for work on an existing order: a test order runs in the sandbox.
     *
     * @template T
     *
     * @param \Closure(): T $callback
     *
     * @return T
     */
    public function runForOrder(OrderEntity $order, \Closure $callback): mixed
    {
        return $this->run(self::isTestOrder($order), $callback);
    }

    /**
     * Runs the callback for an existing order, whatever the session, else for work before an order exists.
     *
     * @template T
     *
     * @param \Closure(): T $callback
     *
     * @return T
     */
    public function runForOrderOrContext(?OrderEntity $order, SalesChannelContext $context, \Closure $callback): mixed
    {
        return $order !== null ? $this->runForOrder($order, $callback) : $this->runForContext($context, $callback);
    }

    /**
     * Runs the callback for the payment of a transaction. Without the order loaded, the environment stays as it is.
     *
     * @template T
     *
     * @param \Closure(): T $callback
     *
     * @return T
     */
    public function runForTransaction(OrderTransactionEntity $transaction, \Closure $callback): mixed
    {
        return $transaction->getOrder() !== null ? $this->run(self::isTestPayment($transaction), $callback) : $callback();
    }

    /**
     * @template T
     *
     * @param \Closure(): T $callback
     *
     * @return T
     */
    public function run(bool $testMode, \Closure $callback): mixed
    {
        $this->scopes[] = $testMode;

        try {
            return $callback();
        } finally {
            \array_pop($this->scopes);
        }
    }

    /**
     * Whether the code runs for a test order or in a test session. The innermost scope decides.
     */
    public function isActive(): bool
    {
        $last = \array_key_last($this->scopes);

        return $last !== null && $this->scopes[$last];
    }

    /**
     * Whether an order, a page or a session already decided if this is a test. `isActive()` is also false before that.
     */
    public function isDecided(): bool
    {
        return $this->scopes !== [];
    }

    public function reset(): void
    {
        $this->scopes = [];
    }

    /**
     * The way core reads the attribute: settings or an attribute object enable the HTTP cache, other values as booleans
     */
    private function isCacheable(?Request $request): bool
    {
        if (\in_array($request?->attributes->get('_route'), self::LATE_CACHEABLE_ROUTES, true)) {
            return true;
        }

        $httpCache = $request?->attributes->get(PlatformRequest::ATTRIBUTE_HTTP_CACHE);

        if (\is_array($httpCache) || \is_object($httpCache)) {
            return true;
        }

        return \filter_var($httpCache, \FILTER_VALIDATE_BOOLEAN);
    }
}
