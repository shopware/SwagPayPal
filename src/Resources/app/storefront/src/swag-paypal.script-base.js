import { loadScript } from '@paypal/paypal-js';
import { TestSessionHelper } from './helper/test-session.helper';

const Plugin = window.PluginBaseClass;

const availableAPMs = [
    'card',
    'bancontact',
    'blik',
    'eps',
    'giropay',
    'ideal',
    'mybank',
    'p24',
    'sepa',
    'sofort',
    'venmo',
];

/**
 * @deprecated tag:v11.0.0 - Will be removed and is replaced by `base/swag-paypal.base.ts`
 */
export default class SwagPayPalScriptBase extends Plugin {
    static options = {
        /**
         * This option holds the client id specified in the settings
         *
         * @type string
         */
        clientId: '',

        /**
         * This option holds the client token required for field rendering
         *
         * @type string
         */
        clientToken: '',

        /**
         * This option holds the merchant id specified in the settings
         *
         * @type string
         */
        merchantPayerId: '',

        /**
         * This option holds the partner attribution id
         *
         * @type string
         */
        partnerAttributionId: '',

        /**
         * This option holds the url to fetch the values that depend on the PayPal environment in a test session
         *
         * @type string|null
         */
        scriptConfigUrl: null,

        /**
         * This options specifies the currency of the PayPal button
         *
         * @type string
         */
        currency: 'EUR',

        /**
         * This options defines the payment intent
         *
         * @type string
         */
        intent: 'capture',

        /**
         * This option toggles the PayNow/Login text at PayPal
         *
         * @type boolean
         */
        commit: true,

        /**
         * This option specifies the language of the PayPal button
         *
         * @type string
         */
        languageIso: 'en_GB',

        /**
         * This option toggles if the pay later button should be shown
         *
         * @type boolean
         */
        showPayLater: true,

        /**
         * This option removes `paylater` from the script's `enable-funding`
         *
         * @type boolean
         */
        disablePayLater: false,

        /**
         * This option toggles if credit card and ELV should be shown
         *
         * @type boolean
         */
        useAlternativePaymentMethods: true,

        /**
         * This option specifies if selected APMs should be hidden
         *
         * @type string[]
         */
        disabledAlternativePaymentMethods: [],

        /**
         * User ID token for vaulting
         *
         * @type string|null
         */
        userIdToken: null,

        /**
         * This option will await the visibility of the element before continue loading the script.
         * Useful for listing pages to not load all express buttons at once.
         *
         * @type boolean
         */
        scriptAwaitVisibility: false,

        /**
         * This option toggles when the script should be loaded.
         * If false, the script will be loaded on 'load' instead of 'DOMContentLoaded' event.
         * See 'DOMContentLoaded' and 'load' event for more information.
         *
         * @type boolean
         */
        partOfDomContentLoading: true,
    };

    static scriptPromises = {};

    static paypal = {};

    _init() {
        this._bindBfcacheRestore();

        if (this.options.partOfDomContentLoading || document.readyState === 'complete') {
            super._init();
        } else {
            window.addEventListener('load', () => {
                super._init();
            });
        }
    }

    /**
     * PayPal widgets render into iframes that do not survive bfcache restores
     * (browser Back/Forward). Re-render when the page is restored from bfcache.
     *
     * @private
     */
    _bindBfcacheRestore() {
        if (this._bfcacheBound) {
            return;
        }

        this._bfcacheBound = true;
        this._onPageShow = (event) => {
            if (!event.persisted) {
                return;
            }

            this.onBfcacheRestore();
        };

        window.addEventListener('pageshow', this._onPageShow);
    }

    /**
     * Re-render PayPal UI after the page was restored from bfcache.
     * Override in subclasses that render into this.el.
     */
    onBfcacheRestore() {
        // no-op by default
    }

    destroy() {
        this._cancelPendingVisibility();

        if (this._onPageShow) {
            window.removeEventListener('pageshow', this._onPageShow);
            this._onPageShow = null;
            this._bfcacheBound = false;
        }

        super.destroy();
    }

    get scriptOptionsHash() {
        let hash = 0;
        for (const char of JSON.stringify(this.getScriptOptions())) {
            hash = (hash << 5) - hash + char.charCodeAt(0);
            hash |= 0; // Constrain to 32bit integer
        }

        return String(hash);
    }

    async createScript(callback) {
        if (!await this._applyScriptConfig()) {
            return;
        }

        SwagPayPalScriptBase.scriptPromises[this.scriptOptionsHash] ??= this._loadScript();

        const wrapper = async () => {
            callback(await SwagPayPalScriptBase.scriptPromises[this.scriptOptionsHash]);
        };

        if (this.options.scriptAwaitVisibility) {
            await this._awaitVisibility(wrapper);
        } else {
            await wrapper();
        }
    }

    /**
     * Drop a pending visibility observer so a later createScript() does not
     * render a second button into the same element. A queued callback from the
     * old observer is ignored via the generation counter.
     *
     * @private
     */
    _cancelPendingVisibility() {
        this._visibilityObserver?.disconnect();
        this._visibilityObserver = null;
        this._visibilityGeneration = (this._visibilityGeneration ?? 0) + 1;
    }

    async _awaitVisibility(callback) {
        this._cancelPendingVisibility();
        const generation = this._visibilityGeneration;

        const observer = new IntersectionObserver(([entry]) => {
            if (!entry.isIntersecting || generation !== this._visibilityGeneration) {
                return;
            }

            observer.disconnect();
            if (this._visibilityObserver === observer) {
                this._visibilityObserver = null;
            }

            callback();
        }, {
            rootMargin: '200px', // Load the buttons before they become visible
        });

        this._visibilityObserver = observer;
        observer.observe(this.el);
    }

    /**
     * Applies the values of a test session, as cacheable pages carry those of the configured environment.
     * Resolves to false if PayPal is not available in the test session.
     *
     * @private
     */
    async _applyScriptConfig() {
        const config = await TestSessionHelper.loadScriptConfig(this.options.scriptConfigUrl);
        if (config === null) {
            return true;
        }

        if (!config.available) {
            return false;
        }

        this.options.clientId = config.clientId;
        this.options.merchantPayerId = config.merchantPayerId;
        this.options.partnerAttributionId = config.partnerAttributionId;

        return true;
    }

    async _loadScript() {
        SwagPayPalScriptBase.paypal[this.scriptOptionsHash] = await loadScript(this.getScriptOptions());

        // overwriting an existing `window.paypal` object would remove previously rendered elements
        // therefore we remove it so other scripts can load it on their own
        delete window.paypal;

        return SwagPayPalScriptBase.paypal[this.scriptOptionsHash];
    }

    /**
     * The options the PayPal script will be loaded with.
     * Make sure to not create a flaky order of options, as this will
     * mess up the `scriptOptionsHash` and therefore affects script caching.
     */
    getScriptOptions() {
        const config = {
            components: 'buttons,messages,card-fields,funding-eligibility,applepay,googlepay',
            'client-id': this.options.clientId,
            commit: !!this.options.commit,
            locale: this.options.languageIso,
            currency: this.options.currency,
            intent: this.options.intent,
            'enable-funding': 'paylater,venmo',
        };

        if (this.options.disablePayLater) {
            config['enable-funding'] = 'venmo';
        }

        if (this.options.useAlternativePaymentMethods === false) {
            config['disable-funding'] = availableAPMs.join(',');
        } else if (this.options.disabledAlternativePaymentMethods.length > 0) {
            config['disable-funding'] = this.options.disabledAlternativePaymentMethods.join(',');
        }

        if (this.options.merchantPayerId) {
            config['merchant-id'] = this.options.merchantPayerId;
        }

        if (this.options.userIdToken) {
            config['data-user-id-token'] = this.options.userIdToken;
        }

        if (this.options.partnerAttributionId) {
            config['data-partner-attribution-id'] = this.options.partnerAttributionId;
        }

        return config;
    }
}
