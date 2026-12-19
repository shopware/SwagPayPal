// test orders came with `order.isTest`, the definition of the admin under test may have it or not
export function setOrderProperties(properties: Record<string, unknown>): void {
    Shopware.EntityDefinition.add('order', { entity: 'order', properties });
}
