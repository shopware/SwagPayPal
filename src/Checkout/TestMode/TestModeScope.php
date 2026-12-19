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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Carries whether the current PayPal work belongs to a test order or a test session, so that every PayPal call made
 * within uses the sandbox (see {@see \Swag\PayPal\Setting\Service\CredentialsUtil::isSandbox()}).
 *
 * Before an order exists, the test-mode state of the sales channel context decides. Once it exists, only the order
 * decides, never the session it is handled in. On core versions without test orders, nothing is a test and the
 * configured environment applies as before.
 *
 * Outside a scope, the configured environment applies, so cacheable output never depends on a test session.
 */
#[Package('checkout')]
class TestModeScope implements ResetInterface
{
    /**
     * The state core adds to the sales channel context of a test session and of a context assembled for a test order.
     * The value of `CheckoutTestMode::STATE`, which 6.7 minors before test orders do not have.
     */
    public const CONTEXT_STATE = 'test-mode';

    /**
     * `OrderEntity::isTest()`, which 6.7 minors before test orders do not have
     */
    private const ORDER_PROPERTY = 'isTest';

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
        // the property exists from the core version on that introduced test orders
        return $order->has(self::ORDER_PROPERTY) && $order->get(self::ORDER_PROPERTY) === true;
    }

    /**
     * Whether this core version has test orders
     */
    public function supportsTestOrders(): bool
    {
        return \property_exists(OrderEntity::class, self::ORDER_PROPERTY);
    }

    /**
     * Runs the callback for work before an order exists: a test session runs in the sandbox.
     * Within another scope, e.g. a route called for the page of an existing order, that scope keeps deciding.
     *
     * @template T
     *
     * @param \Closure(): T $callback
     *
     * @return T
     */
    public function runForContext(SalesChannelContext $context, \Closure $callback): mixed
    {
        if ($this->scopes !== []) {
            return $callback();
        }

        return $this->run($this->isTestContext($context), $callback);
    }

    /**
     * Runs the callback for storefront output before an order exists. The HTTP cache shares cacheable output between
     * all visitors, test session or not, so it always uses the configured environment.
     *
     * @template T
     *
     * @param \Closure(): T $callback
     *
     * @return T
     */
    public function runForPage(SalesChannelContext $context, ?Request $request, \Closure $callback): mixed
    {
        return $this->run(!$this->isCacheable($request) && $this->isTestContext($context), $callback);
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
     * Runs the callback for the page of an existing order, which follows the order like its payment, or for work before
     * an order exists, which follows a test session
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
     * Runs the callback for the order of a transaction. Without the order loaded, the environment stays as it is.
     *
     * @template T
     *
     * @param \Closure(): T $callback
     *
     * @return T
     */
    public function runForTransaction(OrderTransactionEntity $transaction, \Closure $callback): mixed
    {
        $order = $transaction->getOrder();

        return $order !== null ? $this->runForOrder($order, $callback) : $callback();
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
