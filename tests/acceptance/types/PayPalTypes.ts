export type PayPalExpressButton = 'paypal' | 'paylater';

export type MerchantSnapshot = {
    live: string | null
    sandbox: string | null
    channel: string | null
};
