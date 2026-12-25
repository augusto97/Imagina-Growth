import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout, type CalloutTone } from '@/components/ui/callout';
import { CopyField } from '@/components/ui/copy-field';
import { InlineFold } from '@/components/ui/fold';
import { AllowVisits } from '@/features/sites/AllowVisits';
import { toast } from '@/stores/toast';
import { said, useWebAddresses } from './api';
import { GuideText } from './GuideText';
import type { WebCheck } from './types';

const TONES: Record<WebCheck['says']['tone'], CalloutTone> = { ok: 'success', wait: 'info', warning: 'warning', error: 'danger' };

/** Qué pasó al comprobar y qué hacer, con lo que se arregla ahí mismo: sumar la dirección a la que lleva, permitir nuestra IP o copiar lo que falta. */
export function CheckResult({ workspaceId, siteId, check, onFixed }: { workspaceId: string; siteId: string; check: WebCheck; onFixed: () => void }) {
    const { t } = useTranslation();
    const { add } = useWebAddresses(workspaceId, siteId);
    const { says } = check;
    const to = check.result === 'moved' && check.can_add === true ? (check.to ?? null) : null;
    const sum = (address: string) =>
        add.mutate(
            { address },
            {
                onSuccess: () => {
                    toast.success(t('anyWeb.addresses.added', { address }));
                    onFixed();
                },
                onError: (e) => toast.error(t('anyWeb.failed'), said(e, t('errors.generic'))),
            },
        );
    return (
        <Callout
            tone={TONES[says.tone]}
            title={says.title}
            action={
                to !== null ? (
                    <Button type="button" size="sm" variant="outline" loading={add.isPending} onClick={() => sum(to)}>
                        {t('anyWeb.install.addAddress', { address: to })}
                    </Button>
                ) : undefined
            }
        >
            {says.text !== null ? (
                <p>
                    <GuideText text={says.text} />
                </p>
            ) : null}
            {check.result === 'blocked' ? (
                <InlineFold label={t('allowVisits.title')} className="igr:mt-2">
                    <AllowVisits ip={check.ip ?? null} firewall={check.firewall ?? null} use="site" className="igr:mt-2.5 igr:pb-1" />
                </InlineFold>
            ) : says.copy.length > 0 ? (
                <div className="igr:mt-3 igr:space-y-3">
                    {says.copy.map((row) => (
                        <CopyField key={row.label} label={row.label} value={row.value} mono />
                    ))}
                </div>
            ) : null}
        </Callout>
    );
}
