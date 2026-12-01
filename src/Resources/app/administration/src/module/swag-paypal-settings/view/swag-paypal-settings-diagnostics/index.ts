import template from './swag-paypal-settings-diagnostics.html.twig';

// the search matches the code, the callback codes share the prefix
const CALLBACK_LOG_SEARCH = 'EXPRESS_CALLBACK';

export default Shopware.Component.wrapComponentConfig({
    template,

    methods: {
        onShowInLog() {
            return (this.$refs.log as { showEntries: (searchTerm: string) => Promise<void> } | undefined)
                ?.showEntries(CALLBACK_LOG_SEARCH);
        },
    },
});
