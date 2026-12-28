import { mount } from '@vue/test-utils';
import SwagPayPalOnboardingButton from '.';

Shopware.Component.register('swag-paypal-onboarding-button', Promise.resolve(SwagPayPalOnboardingButton));

async function loadScript(script: Element) {
    window.PAYPAL = {
        apps: {
            // @ts-expect-error - not fully implemented on purpose
            Signup: {
                setup: jest.fn(),
                render: jest.fn(),
            },
        },
    };

    script.dispatchEvent(new Event('load'));

    await flushPromises();
}

async function createWrapper(query: Record<string, string> = {}) {
    return mount(
        await Shopware.Component.build('swag-paypal-onboarding-button') as typeof SwagPayPalOnboardingButton,
        {
            global: {
                mocks: {
                    $t: (key: string) => key,
                    $route: {
                        path: '/sw/path',
                        query,
                    },
                },
                provide: {
                    SwagPayPalSettingsService: {
                        getApiCredentials: jest.fn(),
                    },
                },
                stubs: {
                    'sw-loader': true,
                },
            },
        },
    );
}

describe('swag-paypal-onboarding-button', () => {
    it('should be a Vue.js component', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.vm).toBeTruthy();
    });

    it('should initialize component', async () => {
        global.activeAclRoles = ['swag_paypal.editor'];
        const wrapper = await createWrapper();

        const script = document.head.querySelector('#paypal-js');
        expect(script).toBeTruthy();
        await loadScript(script!);

        expect(typeof window.PAYPAL!.apps.Signup.render).toBe('function');
        expect(window.PAYPAL!.apps.Signup.setup).not.toHaveBeenCalled();

        const renderSpy = jest.spyOn(wrapper.vm, 'renderPayPalButton');

        wrapper.vm.loadPayPalScript();

        expect(renderSpy).not.toHaveBeenCalled();
        expect(window.PAYPAL!.apps.Signup.setup).toHaveBeenCalled();
    });

    it('should set config', async () => {
        const wrapper = await createWrapper();
        const store = Shopware.Store.get('swagPayPalSettings');

        store.setConfig(null, {});
        wrapper.setProps({ mode: 'live' });
        await wrapper.vm.$nextTick();

        expect(wrapper.vm.suffix).toBe('');
        wrapper.vm.setConfig('client-id', 'client-secret', 'payer-id');

        expect(store.allConfigs).toStrictEqual({
            null: {
                'SwagPayPal.settings.clientId': 'client-id',
                'SwagPayPal.settings.clientSecret': 'client-secret',
                'SwagPayPal.settings.merchantPayerId': 'payer-id',
                'SwagPayPal.settings.sandbox': false,
            },
        });

        store.setConfig(null, {});
        wrapper.setProps({ mode: 'sandbox' });
        await wrapper.vm.$nextTick();

        expect(wrapper.vm.suffix).toBe('Sandbox');
        wrapper.vm.setConfig('client-id', 'client-secret', 'payer-id');

        expect(store.allConfigs).toStrictEqual({
            null: {
                'SwagPayPal.settings.clientIdSandbox': 'client-id',
                'SwagPayPal.settings.clientSecretSandbox': 'client-secret',
                'SwagPayPal.settings.merchantPayerIdSandbox': 'payer-id',
                'SwagPayPal.settings.sandbox': true,
            },
        });
    });

    it('should keep the environment if told so', async () => {
        const wrapper = await createWrapper();
        const store = Shopware.Store.get('swagPayPalSettings');

        store.setConfig(null, { 'SwagPayPal.settings.sandbox': false });
        await wrapper.setProps({ mode: 'sandbox', keepEnvironment: true });

        wrapper.vm.setConfig('client-id', 'client-secret', 'payer-id');

        expect(store.allConfigs).toStrictEqual({
            null: {
                'SwagPayPal.settings.clientIdSandbox': 'client-id',
                'SwagPayPal.settings.clientSecretSandbox': 'client-secret',
                'SwagPayPal.settings.merchantPayerIdSandbox': 'payer-id',
                'SwagPayPal.settings.sandbox': false,
            },
        });
    });

    it('should change nothing if the credentials could not be fetched', async () => {
        const wrapper = await createWrapper();
        const store = Shopware.Store.get('swagPayPalSettings');
        const getApiCredentials = jest.spyOn(wrapper.vm.SwagPayPalSettingsService, 'getApiCredentials')
            .mockRejectedValue(new Error('some error'));

        store.setConfig(null, {});
        await wrapper.setData({ isLoading: false });

        await wrapper.vm.fetchCredentials('auth-code', 'shared-id');

        expect(getApiCredentials).toHaveBeenCalledTimes(1);
        expect(store.allConfigs).toStrictEqual({ null: {} });
        expect(wrapper.emitted('onboarded')).toBeUndefined();
    });

    it('should have right onboarding url', async () => {
        const wrapper = await createWrapper();

        const sharedParams = [
            ['channelId', 'partner'],
            ['product', 'ppcp'],
            ['secondaryProducts', 'advanced_vaulting,PAYMENT_METHODS'],
            ['capabilities', 'APPLE_PAY,GOOGLE_PAY,PAY_UPON_INVOICE,PAYPAL_WALLET_VAULTING_ADVANCED'],
            ['integrationType', 'FO'],
            ['features', 'PAYMENT,REFUND,READ_SELLER_DISPUTE,UPDATE_SELLER_DISPUTE,ADVANCED_TRANSACTIONS_SEARCH,ACCESS_MERCHANT_INFORMATION,TRACKING_SHIPMENT_READWRITE,VAULT,BILLING_AGREEMENT'],
            ['displayMode', 'minibrowser'],
            ['partnerLogoUrl', 'https://assets.shopware.com/media/logos/shopware_logo_blue.svg'],
        ];

        wrapper.vm.live.sellerNonce = 'live-nonce';
        wrapper.vm.sandbox.sellerNonce = 'sandbox-nonce';

        wrapper.setProps({ mode: 'live' });
        await wrapper.vm.$nextTick();

        const liveUrl = new URL(wrapper.vm.onboardingUrl);
        expect(liveUrl.origin).toBe('https://www.paypal.com');
        expect(liveUrl.pathname).toBe('/bizsignup/partner/entry');
        expect(Array.from(liveUrl.searchParams)).toStrictEqual([
            ...sharedParams,
            ['partnerId', 'DYKPBPEAW5JNA'],
            ['partnerClientId', 'AR1aQ13lHxH1c6b3CDd8wSY6SWad2Lt5fv5WkNIZg-qChBoGNfHr2kT180otUmvE_xXtwkgahXUBBurW'],
            ['sellerNonce', 'live-nonce'],
            ['returnToPartnerUrl', 'http://localhost/#/sw/path'],
        ]);

        wrapper.setProps({ mode: 'sandbox' });
        await wrapper.vm.$nextTick();

        const sandboxUrl = new URL(wrapper.vm.onboardingUrl);
        expect(sandboxUrl.origin).toBe('https://www.sandbox.paypal.com');
        expect(sandboxUrl.pathname).toBe('/bizsignup/partner/entry');
        expect(Array.from(sandboxUrl.searchParams)).toStrictEqual([
            ...sharedParams,
            ['partnerId', '45KXQA7PULGAG'],
            ['partnerClientId', 'AQ9g8qMYHpE8s028VCq_GO3Roy9pjeqGDjKTkR_sxzX0FtncBb3QUWbFtoQMtdpe2lG9NpnDT419dK8s'],
            ['sellerNonce', 'sandbox-nonce'],
            ['returnToPartnerUrl', 'http://localhost/#/sw/path'],
        ]);
    });

    it.each(['live', 'sandbox'])('should not take the merchant id from the %s onboarding return url', async (mode) => {
        global.activeAclRoles = ['swag_paypal.editor'];
        const store = Shopware.Store.get('swagPayPalSettings');
        store.setConfig(null, {});

        const wrapper = await createWrapper({
            ppOnboarding: mode,
            merchantIdInPayPal: 'foreign-merchant-id',
        });
        await flushPromises();

        expect(store.allConfigs).toStrictEqual({ null: {} });
        expect(wrapper.emitted('onboarded')).toBeUndefined();
    });

    it('should be able to change type after creation', async () => {
        const wrapper = await createWrapper();

        expect(wrapper.vm.suffix).toBe('');

        wrapper.vm.type = 'sandbox';

        expect(wrapper.vm.suffix).toBe('Sandbox');

        wrapper.vm.type = 'live';

        expect(wrapper.vm.suffix).toBe('');

        wrapper.setProps({ mode: 'sandbox' });
        await wrapper.vm.$nextTick();

        expect(wrapper.vm.suffix).toBe('Sandbox');
    });
});
