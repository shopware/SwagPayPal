import type { LogEntriesFilter, ShowLogEntries } from 'SwagPayPal/constant/swag-paypal-diagnostics.constant';
import template from './swag-paypal-settings-diagnostics.html.twig';

export default Shopware.Component.wrapComponentConfig({
    template,

    provide() {
        return {
            swagPayPalShowLogEntries: (filter: LogEntriesFilter) => (this.$refs.log as { showEntries: ShowLogEntries } | undefined)
                ?.showEntries(filter),
        };
    },
});
