import type * as PayPal from 'SwagPayPal/types';
import {
    SEVERITY_STATUSES,
    type DiagnosticsStatus,
} from 'SwagPayPal/constant/swag-paypal-diagnostics.constant';
import template from './swag-paypal-settings-diagnostics-twig.html.twig';
import './swag-paypal-settings-diagnostics-twig.scss';

type TwigResult = PayPal.Diagnostics<'twig_result'>;
type TemplateOverride = PayPal.Diagnostics<'twig_template_override'>;

const AREAS: (keyof TwigResult)[] = ['storefront', 'documents'];

/**
 * @private
 */
export default Shopware.Component.wrapComponentConfig({
    template,

    mixins: [
        Shopware.Mixin.getByName('swag-paypal-diagnostics-check'),
    ],

    data(): { checkName: 'twig' } {
        return {
            checkName: 'twig',
        };
    },

    computed: {
        areas() {
            if (this.check?.status !== 'done') {
                return [];
            }

            const result = this.check.result as TwigResult;

            return AREAS.map((name) => ({
                name,
                applicable: result[name].applicable,
                overrides: result[name].overrides.map((override) => ({
                    ...override,
                    paypalBlocks: this.paypalBlocks(override),
                })),
            }));
        },
    },

    methods: {
        overrideStatus(override: TemplateOverride): DiagnosticsStatus {
            return SEVERITY_STATUSES[override.severity];
        },

        location(override: TemplateOverride): string {
            // Templates stored in the database, like the ones of apps, have no file
            const path = override.file ?? override.templatePath;

            // The analysis reports 0 or -1 when a finding has no line
            return override.line > 0 ? `${path}:${override.line}` : path;
        },

        paypalBlocks(override: TemplateOverride): string[] {
            const blocks = new Set(override.affected.map(({ block }) => block));
            if (override.block) {
                blocks.delete(override.block);
            }

            return [...blocks];
        },

        featureLabels(override: TemplateOverride): string {
            const features = new Set(override.affected.map(({ feature }) => feature));

            return [...features].map((feature) => {
                const snippet = `swag-paypal-settings.diagnostics.twig.features.${feature}`;

                return this.$te(snippet) ? this.$t(snippet) : feature;
            }).join(', ');
        },
    },
});
