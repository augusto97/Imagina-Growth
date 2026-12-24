import { Mail, MessageCircle } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import type { SiteDetail } from '@/api/types';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CopyField } from '@/components/ui/copy-field';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate } from '@/lib/format';
import { toast } from '@/stores/toast';
import { said, useInstallLink } from './api';
import { mailLink, whatsappLink } from './logic';
import type { WebLine } from './types';

/** El enlace con los pasos y el código para quien maneja la web (0.95.0): lo abre sin una cuenta, vence solo y se puede anular. */
export function ShareSteps({ site, web }: { site: SiteDetail; web: WebLine }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { create, revoke } = useInstallLink(workspace.id, site.id);
    const [asking, setAsking] = useState(false);
    const fail = (e: unknown) => toast.error(t('anyWeb.failed'), said(e, t('errors.generic')));
    const link = web.link;
    if (link === null) {
        return (
            <div className="igr:space-y-3">
                <p className="igr:text-support igr:text-muted-foreground">{t('anyWeb.share.body')}</p>
                <Button type="button" loading={create.isPending} onClick={() => create.mutate(undefined, { onError: fail })}>
                    {t('anyWeb.share.create')}
                </Button>
            </div>
        );
    }
    const text = t('anyWeb.share.message', { address: site.host });
    return (
        <div className="igr:space-y-3">
            <CopyField label={t('anyWeb.share.link')} value={link.url} hint={t('anyWeb.share.expires', { date: formatDate(link.expires_at, workspace.locale, workspace.timezone) })} />
            <div className="igr:flex igr:flex-wrap igr:gap-2">
                <Button asChild>
                    <a href={whatsappLink(text, link.url)} target="_blank" rel="noopener noreferrer">
                        <MessageCircle aria-hidden />
                        {t('anyWeb.share.whatsapp')}
                    </a>
                </Button>
                <Button asChild variant="outline">
                    <a href={mailLink(t('anyWeb.share.subject', { address: site.host }), text, link.url)}>
                        <Mail aria-hidden />
                        {t('anyWeb.share.mail')}
                    </a>
                </Button>
                <Button type="button" variant="ghost" onClick={() => setAsking(true)}>
                    {t('anyWeb.share.revoke')}
                </Button>
            </div>
            <ConfirmDialog
                open={asking}
                onOpenChange={setAsking}
                title={t('anyWeb.share.revokeTitle')}
                description={t('anyWeb.share.revokeBody')}
                confirmLabel={t('anyWeb.share.revoke')}
                tone="danger"
                loading={revoke.isPending}
                onConfirm={() =>
                    revoke.mutate(undefined, {
                        onSuccess: () => {
                            setAsking(false);
                            toast.success(t('anyWeb.share.revoked'));
                        },
                        onError: fail,
                    })
                }
            />
        </div>
    );
}
