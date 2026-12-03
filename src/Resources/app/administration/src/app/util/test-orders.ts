/**
 * Whether this Shopware version has test orders, which are paid with the sandbox account of their sales channel.
 * Versions before them have no `order.isTest`, and their settings behave as before.
 *
 * @private
 */
export function supportsTestOrders(): boolean {
    return Shopware.EntityDefinition.has('order')
        && Object.hasOwn(Shopware.EntityDefinition.get('order').properties, 'isTest');
}
