import { test as base, expect } from '@shopware-ag/acceptance-test-suite';
import { readPayPalSetting } from '@services/PayPalSystemConfig';

const WEBHOOK_TOKEN_KEY = 'SwagPayPal.settings.webhookExecuteToken';

export type ReplacedWebhookToken = {
    value: string
    restore: () => Promise<void>
};

export type ReplaceWebhookTokenTask = () => () => Promise<ReplacedWebhookToken>;

async function writeWebhookToken(AdminApiContext: FixtureTypes['AdminApiContext'], token: unknown): Promise<void> {
    // the PayPal save route ignores the token
    const response = await AdminApiContext.post('./_action/system-config', {
        data: {
            [WEBHOOK_TOKEN_KEY]: token,
        },
    });

    expect(response.ok(), 'Should write the webhook token').toBeTruthy();
}

export const ReplaceWebhookToken = base.extend<FixtureTypes>({
    ReplaceWebhookToken: async ({ AdminApiContext, IdProvider }, use) => {
        const task: ReplaceWebhookTokenTask = () => {
            return async function ReplaceWebhookToken() {
                const previous = await readPayPalSetting(AdminApiContext, WEBHOOK_TOKEN_KEY);
                const value = IdProvider.getIdPair().uuid;

                await writeWebhookToken(AdminApiContext, value);

                return {
                    value,
                    restore: async () => {
                        await writeWebhookToken(AdminApiContext, previous ?? null);
                    },
                };
            };
        };

        await use(task);
    },
});
