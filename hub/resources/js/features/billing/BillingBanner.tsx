import { OctagonAlert, TriangleAlert } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link, useLocation } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate } from '@/lib/format';
import { bannerText, billingBanner } from './model';

/**
 * Aviso de gracia, suspensión o fin de prueba en todo el panel (M21). Lo ven todos los
 * roles, porque la suspensión frena los envíos de marketing que preparan; el enlace a
 * «Plan y facturación» solo aparece a quien puede resolverlo. En esa página no se repite.
 */
export function BillingBanner() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { pathname } = useLocation();
    const billing = workspace.billing;
    if (!billing || pathname.endsWith('/facturacion')) {
        return null;
    }
    const banner = billingBanner(billing.status, billing.grace_ends_at, billing.trial_ends_at);
    if (!banner) {
        return null;
    }
    const text = bannerText(banner.kind, billing.reason);
    const canResolve = workspace.abilities.includes('manageBilling');

    return (
        <Callout
            tone={banner.tone === 'critical' ? 'danger' : 'warning'}
            icon={banner.tone === 'critical' ? OctagonAlert : TriangleAlert}
            title={t(`${text}.title`)}
            className="igr:mb-4"
            action={
                canResolve ? (
                    <Button asChild size="sm" variant="outline">
                        <Link to={`/w/${workspace.id}/facturacion`}>{t('billing.banner.cta')}</Link>
                    </Button>
                ) : undefined
            }
        >
            {t(`${text}.body`, { date: formatDate(banner.until, workspace.locale, workspace.timezone) })}
        </Callout>
    );
}
