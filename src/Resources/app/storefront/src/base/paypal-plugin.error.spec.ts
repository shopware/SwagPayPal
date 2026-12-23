import { describe, expect, it } from '@jest/globals';
import PayPalPluginError from './paypal-plugin.error';

describe('PayPalPluginError.api', () => {
    it('takes the last error code of a JSON body and puts the body into the message', async () => {
        const body = JSON.stringify({ errors: [{ code: 'SWAG_PAYPAL__FIRST' }, { code: 42 }, { code: 'SWAG_PAYPAL__LAST' }, {}] });

        const error = await PayPalPluginError.api('create-order', new Response(body, { status: 400 }));

        expect(error).toBeInstanceOf(PayPalPluginError);
        expect(error.code).toBe('SWAG_PAYPAL__LAST');
        expect(error.message).toBe(`SWAG_PAYPAL__LAST occurred: API call "create-order" failed (400): ${body}`);
    });

    it('puts a body that is not JSON into the message', async () => {
        const error = await PayPalPluginError.api('client-token', new Response('<html>Bad Gateway</html>', { status: 502 }));

        expect(error).toBeInstanceOf(PayPalPluginError);
        expect(error.code).toBe(PayPalPluginError.CODE_GENERIC);
        expect(error.message).toBe('SWAG_PAYPAL__GENERIC_ERROR occurred: API call "client-token" failed (502): <html>Bad Gateway</html>');
    });
});
