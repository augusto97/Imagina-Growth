import { Check, Link2, Mail, Minus } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CopyButton } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { ContactPicker, type ContactHit } from '@/features/contacts/ContactPicker';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDate } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { decisionText } from './rules';
import { useAccessLinks, useServicesFor } from './rulesApi';
import type { ActiveAccessLink } from './types';

/**
 * «Probar con una persona» (0.79.0, docs/diseno/acciones-chat-citas-pago.md §3.2): qué le ofrecería la agenda a alguien y por
 * qué, y su enlace personal para que agende sin escribir sus datos.
 */
export function ServiceTryOut({ onClose }: { onClose: () => void }) {
    const { t } = useTranslation();
    const [contact, setContact] = useState<ContactHit | null>(null);
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:top-[5dvh] igr:max-h-[90dvh] igr:max-w-lg igr:overflow-y-auto">
                <DialogHeader>
                    <DialogTitle>{t('agenda.rules.try.title')}</DialogTitle>
                    <DialogDescription>{t('agenda.rules.try.description')}</DialogDescription>
                </DialogHeader>
                <div>
                    <Label htmlFor="try-contact">{t('agenda.rules.try.person')}</Label>
                    <ContactPicker id="try-contact" value={contact} onChange={setContact} canAdd={false} />
                </div>
                {contact !== null ? <Result key={contact.id} contact={contact} /> : null}
            </DialogContent>
        </Dialog>
    );
}

function Result({ contact }: { contact: ContactHit }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useServicesFor(workspace.id, contact.id);
    if (blockedByError(query)) return <ErrorState error={query.error} onRetry={() => void query.refetch()} />;
    if (query.isPending) return <Skeleton className="igr:h-28 igr:rounded-lg" />;
    return (
        <>
            {query.data.data.length === 0 ? (
                <p className="igr:text-support igr:text-muted-foreground">{t('agenda.rules.try.empty')}</p>
            ) : (
                <ul className="igr:divide-y igr:rounded-lg igr:border">
                    {query.data.data.map((row) => {
                        const Icon = row.decision.allowed ? Check : Minus;
                        return (
                            <li key={row.service.id} className="igr:flex igr:items-start igr:gap-2.5 igr:px-3 igr:py-2.5">
                                <Icon className={cn('igr:mt-0.5 igr:size-4 igr:shrink-0', row.decision.allowed ? 'igr:text-success-icon' : 'igr:text-muted-foreground')} aria-hidden />
                                <div className="igr:min-w-0">
                                    <p className="igr:text-body igr:font-medium">{row.service.name}</p>
                                    <p className="igr:text-support igr:text-muted-foreground">{decisionText(row, workspace, t)}</p>
                                </div>
                            </li>
                        );
                    })}
                </ul>
            )}
            <PersonalLink contact={contact} active={query.data.links} />
        </>
    );
}

/** Su enlace personal: se crea, se copia o se le manda a su correo, y se anula. La dirección solo se ve al crearlo. */
function PersonalLink({ contact, active }: { contact: ContactHit; active: ActiveAccessLink[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { create, revoke } = useAccessLinks(workspace.id, contact.id);
    const [ending, setEnding] = useState<ActiveAccessLink | null>(null);
    const made = create.data ?? null;
    const failed = (e: unknown) => toast.error(errorMessage(e, t));
    const run = (via: 'email' | null) =>
        create.mutate(via, {
            onSuccess: (link) => (link.sent_via === 'email' ? toast.success(t('agenda.rules.link.sent')) : undefined),
            onError: failed,
        });
    const date = (iso: string) => formatDate(iso, workspace.locale, workspace.timezone);
    return (
        <section className="igr:space-y-3 igr:border-t igr:pt-4">
            <div>
                <h3 className="igr:text-support igr:font-semibold">{t('agenda.rules.link.title')}</h3>
                <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t('agenda.rules.link.help')}</p>
            </div>
            {made !== null && made.sent_via === null ? (
                <div className="igr:space-y-1.5">
                    {create.variables === 'email' ? <Callout tone="warning">{t('agenda.rules.link.notSent')}</Callout> : null}
                    <div className="igr:flex igr:items-center igr:gap-2">
                        <Input readOnly value={made.url} aria-label={t('agenda.rules.link.title')} className="igr:min-w-0 igr:flex-1 igr:font-mono igr:text-caption" onFocus={(e) => e.target.select()} />
                        <CopyButton value={made.url} label={t('agenda.rules.link.copy')} />
                    </div>
                    <p className="igr:text-caption igr:text-muted-foreground">{t('agenda.rules.link.once', { date: date(made.expires_at) })}</p>
                </div>
            ) : null}
            <div className="igr:flex igr:flex-wrap igr:gap-2">
                <Button size="sm" variant="outline" loading={create.isPending && create.variables === null} disabled={create.isPending} onClick={() => run(null)}>
                    <Link2 />
                    {t('agenda.rules.link.create')}
                </Button>
                {contact.email ? (
                    <Button size="sm" variant="outline" loading={create.isPending && create.variables === 'email'} disabled={create.isPending} onClick={() => run('email')}>
                        <Mail />
                        {t('agenda.rules.link.email')}
                    </Button>
                ) : null}
            </div>
            {active.length > 0 ? (
                <ul className="igr:space-y-1.5" aria-label={t('agenda.rules.link.active')}>
                    {active.map((l) => (
                        <li key={l.id} className="igr:flex igr:items-center igr:justify-between igr:gap-3 igr:text-support">
                            <span className="igr:min-w-0 igr:text-muted-foreground">
                                {t('agenda.rules.link.until', { date: date(l.expires_at) })}
                                {' · '}
                                {l.last_used_at === null ? t('agenda.rules.link.unused') : t('agenda.rules.link.used', { date: date(l.last_used_at) })}
                            </span>
                            <Button size="sm" variant="ghost" onClick={() => setEnding(l)}>
                                {t('agenda.rules.link.revoke')}
                            </Button>
                        </li>
                    ))}
                </ul>
            ) : null}
            <ConfirmDialog
                open={ending !== null}
                onOpenChange={(o) => !o && setEnding(null)}
                tone="danger"
                title={t('agenda.rules.link.revokeTitle')}
                description={t('agenda.rules.link.revokeHelp', { name: contact.name })}
                confirmLabel={t('agenda.rules.link.revokeAction')}
                loading={revoke.isPending}
                onConfirm={() =>
                    ending &&
                    revoke.mutate(ending.id, {
                        onSuccess: () => {
                            toast.success(t('agenda.rules.link.revoked'));
                            if (made?.id === ending.id) create.reset();
                        },
                        onError: failed,
                        onSettled: () => setEnding(null),
                    })
                }
            />
        </section>
    );
}
