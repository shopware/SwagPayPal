import { test as base } from '@shopware-ag/acceptance-test-suite';

const disconnectedMerchant = {
    merchantIntegrations: null,
    capabilities: {},
    sdkV6Eligible: null,
};

export type StubPayPalMerchantInformationTask = Task<[]>;

/**
 * The onboarding button is rendered only after merchant information has been stored.
 * A failed request leaves that store empty, so the button never mounts and its return URL cannot be read.
 * Answer the request the admin already sends, before opening the page, with a merchant that is not connected.
 */
export const StubPayPalMerchantInformation = base.extend<FixtureTypes>({
    StubPayPalMerchantInformation: async ({ AdminPage }, use) => {
        let installed = false;

        const task: StubPayPalMerchantInformationTask = () => {
            return async function StubPayPalMerchantInformation() {
                if (installed) {
                    return;
                }

                installed = true;
                await AdminPage.route('**/_action/paypal/merchant-information*', async (route) => {
                    await route.fulfill({
                        status: 200,
                        contentType: 'application/json',
                        body: JSON.stringify(disconnectedMerchant),
                    });
                });
            };
        };

        await use(task);
    },
});
