import SwagPaypalCheckout, { type SwagPaypalCheckoutOptions } from '../base/swag-paypal.checkout';
import { ElementHelper } from '../helper/element.helper';

export default class SwagPaypalCheckoutPaypal extends SwagPaypalCheckout<'paypal'> {
    declare el: PayPalCoreJS.HTMLPaypalButton | undefined;

    static options: SwagPaypalCheckoutOptions = {
        ...SwagPaypalCheckout.options,

        /**
         * Gives up early on a slow SDK, as the order can be placed without it, see {@link handleSdkBlocked}
         */
        sdkInitTimeout: 5_000,
    };

    protected get metadata(): { components: 'paypal-payments'[]; fundingSource: 'paypal'; product: 'spb' } {
        return {
            components: ['paypal-payments'],
            fundingSource: 'paypal',
            product: 'spb',
        };
    }

    protected async setup(): Promise<void> {
        const paymentSession = this.instance!.createPayPalOneTimePaymentSession({
            onApprove: this.onApprove.bind(this),
            onCancel: this.onCancel.bind(this),
            onError: this.onError.bind(this),
        });

        if (paymentSession.hasReturned?.() === true && paymentSession.resume) {
            await this.resumeAppSwitch({ paymentSession });

            return;
        }

        this.el!.type = 'pay';
        this.el!.addEventListener('click', () => void this.submissionFlow({ paymentSession }));
    }

    /**
     * PayPal does not need the SDK: an order submitted without a PayPal order id redirects the buyer to PayPal.
     */
    protected handleSdkBlocked(): boolean {
        ElementHelper.hide(this.el!);
        ElementHelper.enable(this.confirmOrderButton);

        return true;
    }

    protected async submit(data: { paymentSession: PayPalCoreJS.PaymentSession<'paypal'> }): Promise<void> {
        await this.tryStartWithAppSwitch(data);
    }
}
