/**
 * Shopware versions before test orders have no `order.isTest`.
 *
 * @private
 */
export function supportsTestOrders(): boolean {
    return Shopware.EntityDefinition.has('order')
        && Object.hasOwn(Shopware.EntityDefinition.get('order').properties, 'isTest');
}
