import type { Page, Locator, FixtureTypes } from '@shopware-ag/acceptance-test-suite';
import { AdminPageObjects } from '@shopware-ag/acceptance-test-suite';

export class OrderDetail extends AdminPageObjects.OrderDetail {
    public readonly payPalTab: Locator;
    public readonly payPalRefundButton: Locator;
    public readonly payPalRefundConfirmButton: Locator;
    public readonly payPalRefundSuccess: Locator;
    public readonly detailsTab: Locator;
    public readonly payPalCarrierDescription: Locator;
    public readonly payPalCarrierBlock: Locator;
    public readonly payPalCarrierInput: Locator;
    public readonly payPalCarrierLink: Locator;
    public readonly customerEmail: Locator;

    constructor(page: Page, instanceMeta: FixtureTypes['InstanceMeta']) {
        super(page, instanceMeta);

        this.payPalTab = page.getByRole('tab', { name: 'PayPal', exact: true });
        this.detailsTab = page.getByRole('tab', { name: 'Details' });
        this.payPalCarrierDescription = page.locator('.swag-paypal-order-carrier__description');
        this.payPalCarrierBlock = page.locator('.swag-paypal-order-carrier');
        this.payPalCarrierInput = this.payPalCarrierBlock.getByLabel(/Default shipping carrier|Standardversanddienstleister/i);
        this.payPalCarrierLink = this.payPalCarrierDescription.getByRole('link', { name: /click here|klicke hier/i });
        this.customerEmail = page.locator('.sw-order-detail-details__email');
        this.payPalRefundButton = page.getByRole('button', { name: 'Create a new refund' });
        this.payPalRefundConfirmButton = page.getByRole('dialog', { name: 'New refund' }).getByRole('button', { name: 'Execute' });
        this.payPalRefundSuccess = page.getByText('Your refund was successful.');
    }
}
