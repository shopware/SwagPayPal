import { expect } from '@shopware-ag/acceptance-test-suite';

export async function isPayPalPaymentActive(client: FixtureTypes['AdminApiContext']): Promise<boolean> {
    const response = await client.post('search/payment-method', {
        data: {
            limit: 5,
            filter: [
                {
                    type: 'contains',
                    field: 'handlerIdentifier',
                    value: 'PayPalPaymentHandler',
                },
            ],
        },
    });
    expect(response.ok(), 'Should read the PayPal payment method').toBeTruthy();

    const json = await response.json() as { data: { active?: boolean }[] };

    return json.data.some(method => method.active === true);
}
