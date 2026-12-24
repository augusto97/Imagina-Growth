import { ExternalLink } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { CopyButton } from '@/components/ui/copy-field';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate } from '@/lib/format';
import { type GmailConfirm, type Mailbox, useMailboxConfirmed } from './api';

/**
 * «Gmail pide confirmar» (0.96.0, docs/diseno/correo-que-entra.md §2): Gmail manda la confirmación a la dirección nueva, que nadie más puede
 * abrir. Con el botón se abre la página de Google; el código es para quien prefiera pegarlo. Si la pidió una cuenta que no es la del negocio,
 * lo dice antes: confirmarla metería sus correos aquí.
 */
export function GmailConfirmBox({ box, confirm }: { box: Pick<Mailbox, 'id' | 'public_address'>; confirm: GmailConfirm }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const done = useMailboxConfirmed(workspace.id);
    const how = confirm.url !== null ? 'body' : 'bodyCode';
    return (
        <Callout tone={confirm.other ? 'warning' : 'brand'} title={t('emailIn.gmail.title')}>
            <p className="igr:break-words">
                {confirm.other ? t('emailIn.gmail.other', { from: confirm.from, email: box.public_address }) : t(`emailIn.gmail.${how}${confirm.from === null ? 'Unknown' : ''}`, { from: confirm.from })}
            </p>
            <div className="igr:mt-2.5 igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                {confirm.url !== null ? (
                    <Button asChild size="sm" variant={confirm.other ? 'outline' : 'default'}>
                        <a href={confirm.url} target="_blank" rel="noopener noreferrer">
                            <ExternalLink aria-hidden />
                            {t('emailIn.gmail.open')}
                        </a>
                    </Button>
                ) : null}
                <Button type="button" size="sm" variant="ghost" loading={done.isPending} onClick={() => done.mutate(box.id)}>
                    {t('emailIn.gmail.done')}
                </Button>
            </div>
            {confirm.code !== null ? (
                <p className="igr:mt-2.5 igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
                    {t(confirm.url !== null ? 'emailIn.gmail.code' : 'emailIn.gmail.codeOnly')}
                    <span className="igr:inline-flex igr:items-center igr:gap-1">
                        <code className="igr:rounded igr:bg-card igr:px-1.5 igr:py-0.5 igr:font-mono igr:font-semibold igr:tracking-wider igr:text-foreground">{confirm.code}</code>
                        <CopyButton value={confirm.code} variant="ghost" className="igr:size-8" />
                    </span>
                </p>
            ) : null}
            <p className="igr:mt-1.5 igr:text-caption">{t('emailIn.gmail.until', { date: formatDate(confirm.expires_at, workspace.locale) })}</p>
        </Callout>
    );
}
