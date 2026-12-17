import { mount } from '@vue/test-utils';
import SwagPayPalSettingsWebhook from '.';

Shopware.Component.register('swag-paypal-settings-webhook', Promise.resolve(SwagPayPalSettingsWebhook));

const APP_URL_SOURCES = [
    { source: 'administration', host: 'shop.example' },
    { source: 'app_url', host: 'app.example' },
];

async function createWrapper(status: () => Promise<unknown> = () => Promise.resolve({ result: null })) {
    return mount(
        await Shopware.Component.build('swag-paypal-settings-webhook') as typeof SwagPayPalSettingsWebhook,
        {
            global: {
                mocks: { $tc: (key: string) => key },
                provide: {
                    acl: { can: () => true },
                    SwagPayPalWebhookService: {
                        status: jest.fn(status),
                        register: jest.fn(() => Promise.resolve()),
                    },
                    SwagPayPalSettingsService: {},
                    settingsStoreSavingSettings: Shopware.Vue.ref('none'),
                },
                stubs: {
                    'swag-paypal-setting': {
                        name: 'swag-paypal-setting',
                        props: ['path'],
                        template: '<div class="swag-paypal-setting"></div>',
                    },
                    'sw-label': await wrapTestComponent('sw-label', { sync: true }),
                    'sw-color-badge': await wrapTestComponent('sw-color-badge', { sync: true }),
                },
            },
        },
    );
}

describe('swag-paypal-settings-webhook', () => {
    it('should be a Vue.js component', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.vm).toBeTruthy();
    });

    it('should fetch status on creation', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.vm.SwagPayPalWebhookService.status).toHaveBeenCalled();
    });

    it('should pick correct status variant', async () => {
        const wrapper = await createWrapper();

        wrapper.vm.allWebhookStatus.null = 'valid';
        expect(wrapper.vm.webhookStatusVariant).toBe('success');

        wrapper.vm.allWebhookStatus.null = 'missing';
        expect(wrapper.vm.webhookStatusVariant).toBe('danger');

        wrapper.vm.allWebhookStatus.null = 'invalid';
        expect(wrapper.vm.webhookStatusVariant).toBe('warning');

        wrapper.vm.allWebhookStatus.null = '';
        expect(wrapper.vm.webhookStatusVariant).toBe('neutral');

        wrapper.vm.allWebhookStatus.null = undefined;
        expect(wrapper.vm.webhookStatusVariant).toBe('neutral');
    });

    it('should allow refresh', async () => {
        const wrapper = await createWrapper();

        wrapper.vm.allWebhookStatus.null = 'valid';
        expect(wrapper.vm.allowRefresh).toBe(false);

        wrapper.vm.allWebhookStatus.null = 'missing';
        expect(wrapper.vm.allowRefresh).toBe(true);

        wrapper.vm.allWebhookStatus.null = 'invalid';
        expect(wrapper.vm.allowRefresh).toBe(true);

        wrapper.vm.allWebhookStatus.null = '';
        expect(wrapper.vm.allowRefresh).toBe(false);

        wrapper.vm.allWebhookStatus.null = undefined;
        expect(wrapper.vm.allowRefresh).toBe(false);
    });

    it('should have correct status label', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        wrapper.vm.allWebhookStatus.null = 'valid';
        expect(wrapper.vm.webhookStatusLabel).toBe('swag-paypal-settings.webhook.status.valid');

        wrapper.vm.allWebhookStatus.null = 'missing';
        expect(wrapper.vm.webhookStatusLabel).toBe('swag-paypal-settings.webhook.status.missing');

        wrapper.vm.allWebhookStatus.null = 'invalid';
        expect(wrapper.vm.webhookStatusLabel).toBe('swag-paypal-settings.webhook.status.invalid');

        wrapper.vm.allWebhookStatus.null = '';
        expect(wrapper.vm.webhookStatusLabel).toBe('swag-paypal-settings.webhook.status.unknown');

        wrapper.vm.allWebhookStatus.null = undefined;
        expect(wrapper.vm.webhookStatusLabel).toBe('swag-paypal-settings.webhook.status.unknown');
    });

    it('should show loading while fetching and unknown when the status could not be fetched', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        expect(wrapper.vm.webhookStatusLabel).toBe('swag-paypal-settings.webhook.status.unknown');

        wrapper.vm.SwagPayPalWebhookService.status = jest.fn(() => new Promise(() => {}));
        wrapper.vm.fetchWebhookStatus(null);

        expect(wrapper.vm.status).toBe('fetching');
        expect(wrapper.vm.webhookStatusLabel).toBe('swag-paypal-settings.webhook.status.loading');

        wrapper.vm.status = 'none';
        wrapper.vm.createNotificationError = jest.fn();
        wrapper.vm.SwagPayPalWebhookService.status = jest.fn(() => Promise.reject({ response: {} }));
        wrapper.vm.fetchWebhookStatus(null);

        expect(wrapper.vm.webhookStatusLabel).toBe('swag-paypal-settings.webhook.status.loading');

        await flushPromises();

        expect(wrapper.vm.createNotificationError).toHaveBeenCalledTimes(1);
        expect(wrapper.vm.webhookStatusLabel).toBe('swag-paypal-settings.webhook.status.unknown');
    });

    it('should reset the loading state when fetching fails and remember the failure', async () => {
        const wrapper = await createWrapper();
        await flushPromises();

        wrapper.vm.createNotificationError = jest.fn();
        const status = jest.fn(() => Promise.reject({ response: {} }));
        wrapper.vm.SwagPayPalWebhookService.status = status;

        wrapper.vm.fetchWebhookStatus(null);
        await flushPromises();

        expect(wrapper.vm.status).toBe('none');

        wrapper.vm.fetchWebhookStatus(null);
        await flushPromises();

        expect(status).toHaveBeenCalledTimes(1);

        // @ts-expect-error - property does exist, it got injected
        wrapper.vm.settingsStoreSavingSettings = 'success';
        await flushPromises();

        expect(status).toHaveBeenCalledTimes(2);
    });

    it('should fetch webhook status', async () => {
        const wrapper = await createWrapper();

        const spyStatus = jest.spyOn(wrapper.vm.SwagPayPalWebhookService, 'status');

        wrapper.vm.fetchWebhookStatus(null);

        expect(wrapper.vm.status).toBe('fetching');
        expect(spyStatus).toHaveBeenCalled();

        await wrapper.vm.$nextTick();

        expect(wrapper.vm.status).toBe('none');
    });

    it('should refresh webhook', async () => {
        const wrapper = await createWrapper();

        const spyStatus = jest.spyOn(wrapper.vm.SwagPayPalWebhookService, 'status');
        const spyRegister = jest.spyOn(wrapper.vm.SwagPayPalWebhookService, 'register');

        wrapper.vm.onRefreshWebhook();

        expect(wrapper.vm.status).toBe('refreshing');
        expect(spyRegister).toHaveBeenCalled();

        await flushPromises();

        expect(wrapper.vm.status).toBe('none');

        await wrapper.vm.$nextTick();

        expect(spyStatus).toHaveBeenCalled();
    });

    describe('with the APP_URL as a source', () => {
        const SELECT = '.swag-paypal-settings-webhook__url-source';

        const createWrapperWithAppUrl = (urlSources: unknown[] = APP_URL_SOURCES) => {
            return createWrapper(() => Promise.resolve({ result: 'invalid', urlSources }));
        };

        it('should offer both sources with their hosts as the setting', async () => {
            const wrapper = await createWrapperWithAppUrl();
            await flushPromises();

            const setting = wrapper.findComponent<VueComponent>(SELECT);

            expect(setting.exists()).toBe(true);
            expect(setting.props().path).toBe('SwagPayPal.settings.webhookUrlSource');
            expect(setting.vm.$attrs.options).toBe(wrapper.vm.urlSourceOptions);
            expect(setting.vm.$attrs.label).toBe('swag-paypal-settings.webhook.labelUrlSource');
            expect(wrapper.vm.urlSourceOptions).toEqual([
                { value: 'administration', label: 'swag-paypal-settings.webhook.urlSource.administration' },
                { value: 'app_url', label: 'swag-paypal-settings.webhook.urlSource.app_url' },
            ]);
        });

        it('should keep the select without an APP_URL and disable the app_url option', async () => {
            const wrapper = await createWrapperWithAppUrl([APP_URL_SOURCES[0]]);
            await flushPromises();

            expect(wrapper.find(SELECT).exists()).toBe(true);
            expect(wrapper.vm.urlSourceOptions).toEqual([
                { value: 'administration', label: 'swag-paypal-settings.webhook.urlSource.administration' },
                { value: 'app_url', label: 'swag-paypal-settings.webhook.urlSource.app_url_missing', disabled: true },
            ]);
        });

        it('should not disable the app_url option when the APP_URL is available', async () => {
            const wrapper = await createWrapperWithAppUrl();
            await flushPromises();

            expect(wrapper.vm.urlSourceOptions.some(({ disabled }) => disabled)).toBe(false);
        });

        it('should hide the select without sources in the status', async () => {
            const wrapper = await createWrapper(() => Promise.resolve({ result: 'invalid' }));
            await flushPromises();

            expect(wrapper.find(SELECT).exists()).toBe(false);
        });

        it('should offer the setting of all Sales Channels while a Sales Channel is selected', async () => {
            Shopware.Store.get('swagPayPalSettings').salesChannel = 'sales-channel-id';

            const wrapper = await createWrapperWithAppUrl();
            await flushPromises();

            expect(wrapper.vm.SwagPayPalWebhookService.status).toHaveBeenCalledTimes(1);
            expect(wrapper.vm.SwagPayPalWebhookService.status).toHaveBeenCalledWith('sales-channel-id');

            const setting = wrapper.findComponent<VueComponent>(SELECT);
            expect(setting.exists()).toBe(true);
            expect(setting.vm.$attrs).toHaveProperty('global');
        });

        it('should refresh without a source', async () => {
            const wrapper = await createWrapperWithAppUrl();
            await flushPromises();

            await wrapper.vm.onRefreshWebhook();

            expect(wrapper.vm.SwagPayPalWebhookService.register).toHaveBeenCalledWith(null);
        });

        describe('when app_url is configured without an APP_URL', () => {
            it('should keep app_url visible and selected', async () => {
                Shopware.Store.get('swagPayPalSettings').setConfig(null, { 'SwagPayPal.settings.webhookUrlSource': 'app_url' });

                const wrapper = await createWrapperWithAppUrl([APP_URL_SOURCES[0]]);
                await flushPromises();

                expect(wrapper.find(SELECT).exists()).toBe(true);
                expect(wrapper.vm.urlSourceOptions.at(-1)).toMatchObject({ value: 'app_url', disabled: true });
            });

            it('should keep the select after switching to the Administration URL', async () => {
                const store = Shopware.Store.get('swagPayPalSettings');
                store.setConfig(null, { 'SwagPayPal.settings.webhookUrlSource': 'app_url' });

                const wrapper = await createWrapperWithAppUrl([APP_URL_SOURCES[0]]);
                await flushPromises();

                store.set('SwagPayPal.settings.webhookUrlSource', 'administration');
                await flushPromises();

                expect(wrapper.find(SELECT).exists()).toBe(true);

                // @ts-expect-error - property does exist, it got injected
                wrapper.vm.settingsStoreSavingSettings = 'success';
                await flushPromises();

                expect(wrapper.find(SELECT).exists()).toBe(true);
            });
        });
    });

    it('should refresh webhook with error', async () => {
        const wrapper = await createWrapper();

        wrapper.vm.createNotificationError = jest.fn();

        wrapper.vm.SwagPayPalWebhookService.register = jest.fn(() => Promise.reject({ response: {} }));

        wrapper.vm.onRefreshWebhook();

        await wrapper.vm.$nextTick();

        expect(wrapper.vm.status).toBe('refreshing');
        expect(wrapper.vm.createNotificationError).toHaveBeenCalled();
    });

    it('should fetch webhook status on save', async () => {
        const wrapper = await createWrapper();

        const spyFetch = jest.spyOn(wrapper.vm, 'fetchWebhookStatus');

        // @ts-expect-error - property does exist, it got injected
        wrapper.vm.settingsStoreSavingSettings = 'success';

        await wrapper.vm.$nextTick();

        expect(spyFetch).toHaveBeenCalled();
    });

    it('should forget the status of every Sales Channel on save', async () => {
        const wrapper = await createWrapper(() => Promise.resolve({ result: 'valid' }));
        await flushPromises();
        wrapper.vm.allWebhookStatus['sales-channel-id'] = 'valid';
        wrapper.vm.failedSalesChannels['failed-sales-channel-id'] = true;

        // @ts-expect-error - property does exist, it got injected
        wrapper.vm.settingsStoreSavingSettings = 'success';
        await flushPromises();

        expect(wrapper.vm.allWebhookStatus).toEqual({ null: 'valid' });
        expect(wrapper.vm.failedSalesChannels).toEqual({});
    });

    it('should forget the status of every Sales Channel on refresh', async () => {
        const wrapper = await createWrapper(() => Promise.resolve({ result: 'valid' }));
        await flushPromises();
        wrapper.vm.allWebhookStatus['sales-channel-id'] = 'invalid';
        wrapper.vm.failedSalesChannels['failed-sales-channel-id'] = true;

        await wrapper.vm.onRefreshWebhook();
        await flushPromises();

        expect(wrapper.vm.allWebhookStatus).toEqual({ null: 'valid' });
        expect(wrapper.vm.failedSalesChannels).toEqual({});
    });
});
