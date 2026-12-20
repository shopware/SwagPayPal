import type * as PayPal from 'SwagPayPal/types';
import {
    SEVERITY_STATUSES,
    formatDiagnosticsDate,
    type DiagnosticsStatus,
    type ShowLogEntries,
} from 'SwagPayPal/constant/swag-paypal-diagnostics.constant';
import template from './swag-paypal-settings-diagnostics-express-callback.html.twig';

type ExpressCallbackResult = PayPal.Diagnostics<'express_callback_result'>;
type ExpressCallbackFinding = PayPal.Diagnostics<'express_callback_finding'>;

// the log search matches the code, and the callback codes share this prefix
const CALLBACK_LOG_TERM = 'EXPRESS_CALLBACK';

const STATUSES: Record<Exclude<ExpressCallbackResult['status'], 'active'>, DiagnosticsStatus> = {
    inactive: 'not-observed',
    local_environment: 'warning',
    disabled: 'info',
};

/**
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    inject: [
        'acl',
        'swagPayPalShowLogEntries',
    ],

    mixins: [
        Shopware.Mixin.getByName('swag-paypal-diagnostics-check'),
    ],

    data(): {
        checkName: 'expressCallback';
        isTestingReachability: boolean;
    } {
        return {
            checkName: 'expressCallback',
            isTestingReachability: false,
        };
    },

    computed: {
        result(): ExpressCallbackResult | null {
            return this.check?.status === 'done' ? this.check.result as ExpressCallbackResult : null;
        },

        status(): DiagnosticsStatus | null {
            if (!this.result || this.result.status === 'active') {
                return null;
            }

            return STATUSES[this.result.status];
        },

        lastCallbackDate(): string {
            return this.result?.lastCallback ? formatDiagnosticsDate(this.result.lastCallback.at) : '';
        },
    },

    methods: {
        onShowInLog() {
            return (this.swagPayPalShowLogEntries as ShowLogEntries)({ term: CALLBACK_LOG_TERM });
        },

        findingStatus(finding: ExpressCallbackFinding): DiagnosticsStatus {
            return SEVERITY_STATUSES[finding.severity];
        },
    },
});
