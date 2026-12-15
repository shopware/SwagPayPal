import type { Response } from '@playwright/test';
import { test as base } from '@shopware-ag/acceptance-test-suite';

export type SubmitPayPalSettingsTask = () => () => Promise<Response>;

export const SubmitPayPalSettings = base.extend<FixtureTypes>({
    SubmitPayPalSettings: async ({ AdminPayPalSettings }, use) => {
        const task: SubmitPayPalSettingsTask = () => {
            return async function SubmitPayPalSettings() {
                const saveResponse = AdminPayPalSettings.page.waitForResponse((response) => {
                    return response.url().includes('_action/paypal/save-settings') && response.request().method() === 'POST';
                });

                await AdminPayPalSettings.saveButton.click();

                return await saveResponse;
            };
        };

        await use(task);
    },
});
