import { mount, type VueWrapper } from '@vue/test-utils';
import type { ShowLogEntries } from 'SwagPayPal/constant/swag-paypal-diagnostics.constant';
import SwagPayPalSettingsDiagnostics from '.';

const showEntries = jest.fn();

async function createWrapper() {
    return mount(
        await Shopware.Component.build('swag-paypal-settings-diagnostics') as typeof SwagPayPalSettingsDiagnostics,
        {
            global: {
                stubs: {
                    'swag-paypal-settings-diagnostics-express-callback': {
                        inject: ['swagPayPalShowLogEntries'],
                        template: '<div class="express-callback" />',
                    },
                    'swag-paypal-settings-diagnostics-webhook': true,
                    'swag-paypal-settings-diagnostics-twig': true,
                    'swag-paypal-settings-diagnostics-log': {
                        methods: { showEntries },
                        template: '<div class="log" />',
                    },
                },
            },
        },
    );
}

describe('swag-paypal-settings-diagnostics', () => {
    beforeAll(() => {
        Shopware.Component.register('swag-paypal-settings-diagnostics', Promise.resolve(SwagPayPalSettingsDiagnostics));
    });

    it('should provide the cards a way to show entries in the log card', async () => {
        const wrapper = await createWrapper();
        const card = (wrapper.findComponent('.express-callback') as VueWrapper).vm as unknown as { swagPayPalShowLogEntries: ShowLogEntries };

        await card.swagPayPalShowLogEntries({ term: 'EXPRESS_CALLBACK', code: null, level: 400 });

        expect(showEntries).toHaveBeenCalledWith({ term: 'EXPRESS_CALLBACK', code: null, level: 400 });
    });
});
