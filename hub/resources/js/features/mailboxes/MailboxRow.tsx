import { Copy, FlaskConical, ListChecks, SquarePen, Trash2 } from 'lucide-react';
import { lazy, Suspense, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StatusDot } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { copyText } from '@/components/ui/copy-field';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { MoreMenu } from '@/components/ui/more-menu';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatRelative } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type Mailbox, useRemoveMailbox } from './api';
import { GmailConfirmBox } from './GmailConfirmBox';
import type { WizardStep } from './MailboxWizard';
import { type MailboxState, mailboxState } from './model';

const MailboxDialog = lazy(() => import('./MailboxDialog'));

const DOTS: Record<MailboxState, 'success' | 'warning' | 'muted'> = { on: 'success', stopped: 'warning', confirm: 'warning', waiting: 'muted' };
const LABELS: Record<MailboxState, string> = { on: 'receiving', stopped: 'stopped', confirm: 'confirm', waiting: 'waiting' };

/** Una dirección que recibe (0.96.0): cómo va, qué le falta y lo que se puede hacer con ella. Quien no administra la ve sin botones. */
export function MailboxRow({ box, autoAssign, canManage, onContinue }: { box: Mailbox; autoAssign: boolean; canManage: boolean; onContinue: (step: WizardStep) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const remove = useRemoveMailbox(workspace.id);
    const [open, setOpen] = useState<'edit' | 'remove' | null>(null);
    const state = mailboxState(box);
    const copy = () => void copyText(box.address).then((ok) => ok && toast.success(t('emailIn.row.copied')));
    return (
        <li className="igr:space-y-2.5 igr:py-4 igr:first:pt-3 igr:last:pb-0">
            <div className="igr:flex igr:items-start igr:gap-2">
                <div className="igr:min-w-0 igr:flex-1">
                    <h4 className="igr:text-body igr:font-semibold igr:break-words">{box.name}</h4>
                    <p className="igr:text-support igr:break-all igr:text-muted-foreground">{box.public_address}</p>
                    <p className="igr:text-support igr:break-words igr:text-muted-foreground">{box.to !== null ? t('emailIn.row.to', { name: box.to.name }) : t('emailIn.row.toRules')}</p>
                </div>
                {canManage ? (
                    <MoreMenu label={t('emailIn.row.more', { name: box.name })} size="sm">
                        <DropdownMenuItem onSelect={() => setOpen('edit')}>
                            <SquarePen aria-hidden />
                            {t('emailIn.row.edit')}
                        </DropdownMenuItem>
                        <DropdownMenuItem onSelect={() => onContinue('forward')}>
                            <ListChecks aria-hidden />
                            {t('emailIn.row.steps')}
                        </DropdownMenuItem>
                        <DropdownMenuItem onSelect={() => onContinue('test')}>
                            <FlaskConical aria-hidden />
                            {t('emailIn.row.test')}
                        </DropdownMenuItem>
                        <DropdownMenuItem onSelect={copy}>
                            <Copy aria-hidden />
                            {t('emailIn.row.copy')}
                        </DropdownMenuItem>
                        <DropdownMenuItem onSelect={() => setOpen('remove')}>
                            <Trash2 aria-hidden />
                            {t('emailIn.row.remove')}
                        </DropdownMenuItem>
                    </MoreMenu>
                ) : null}
            </div>
            <div className="igr:text-support">
                <p className="igr:flex igr:items-center igr:gap-2 igr:font-medium">
                    <StatusDot tone={DOTS[state]} />
                    {t(`emailIn.row.${LABELS[state]}`)}
                </p>
                {box.problem ? null : <HowItGoes box={box} />}
            </div>
            {box.problem ? (
                <Callout
                    tone="warning"
                    action={
                        canManage ? (
                            <Button type="button" size="sm" onClick={() => onContinue('test')}>
                                {t('emailIn.row.tryNow')}
                            </Button>
                        ) : undefined
                    }
                >
                    <p className="igr:text-foreground">{box.problem.message}</p>
                </Callout>
            ) : null}
            {box.confirmation ? <GmailConfirmBox box={box} confirm={box.confirmation} /> : null}
            {state === 'waiting' && canManage ? (
                <Button type="button" size="sm" onClick={() => onContinue('forward')}>
                    {t('emailIn.row.continue')}
                </Button>
            ) : null}
            {open === 'edit' ? (
                <Suspense fallback={null}>
                    <MailboxDialog box={box} autoAssign={autoAssign} onClose={() => setOpen(null)} />
                </Suspense>
            ) : null}
            <ConfirmDialog
                open={open === 'remove'}
                onOpenChange={(next) => (next ? undefined : setOpen(null))}
                title={t('emailIn.remove.title', { name: box.name })}
                description={t('emailIn.remove.body')}
                confirmLabel={t('emailIn.remove.confirm')}
                tone="danger"
                loading={remove.isPending}
                onConfirm={() =>
                    remove.mutate(box, {
                        onSuccess: () => {
                            setOpen(null);
                            toast.success(t('emailIn.remove.done', { email: box.public_address }));
                        },
                        onError: (e) => toast.error(t('emailIn.remove.failed'), isApiError(e) ? e.message : undefined),
                    })
                }
            >
                <p className="igr:text-support igr:text-muted-foreground">{t('emailIn.remove.after')}</p>
            </ConfirmDialog>
        </li>
    );
}

/** «El último llegó hace 2 horas. Esta semana llegaron 12 correos; 9 fueron un chat.» */
function HowItGoes({ box }: { box: Mailbox }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (box.last_received_at === null) return <p className="igr:text-muted-foreground">{t('emailIn.row.none')}</p>;
    const { received, chats } = box.week;
    return (
        <p className="igr:text-muted-foreground">
            {t('emailIn.row.last', { when: formatRelative(box.last_received_at, workspace.locale) })}{' '}
            {received === 0 ? t('emailIn.row.week', { count: 0 }) : `${t('emailIn.row.week', { count: received })}; ${t('emailIn.row.chats', { count: chats })}`}
        </p>
    );
}
