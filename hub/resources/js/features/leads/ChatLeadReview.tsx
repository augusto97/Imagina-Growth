import { CircleCheck, MessageCircle, MessageSquareWarning, Phone, UserCheck } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Checkbox } from '@/components/ui/input';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatRelative } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useMarkRelationship } from '@/features/contacts/RelationshipMenu';
import { RelationshipNumbersDialog } from '@/features/contacts/RelationshipNumbersDialog';
import type { NonBusiness } from '@/features/contacts/relationship';
import { useLeadReview, useLeadReviewActions } from './api';
import { NotLeadMenu } from './NotLeadMenu';
import type { LeadReview } from './types';

/**
 * Lo que salió de los chats y conviene revisar (lote 0.4.2), arriba del tablero y de la lista: chats que parecen de un
 * cliente («Por confirmar», con «Crear leads de los chats» en «sugerírmelos») y leads de chats que podrían no serlo
 * (familia, amigos, equipo o proveedores). Sin nada que revisar no se pinta.
 */
export function ChatLeadReviewNotice() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const review = useLeadReview(workspace.id);
    const [open, setOpen] = useState(false);
    const suggested = review.data?.suggested.length ?? 0;
    const weak = review.data?.weak.length ?? 0;
    if (suggested + weak === 0) return null;
    return (
        <>
            <Callout
                tone={weak > 0 ? 'warning' : 'brand'}
                icon={weak > 0 ? MessageSquareWarning : MessageCircle}
                className="igr:mb-4"
                title={weak > 0 ? t('leads.review.weakTitle', { count: weak }) : t('leads.review.suggestedTitle', { count: suggested })}
                action={
                    <Button size="sm" variant="outline" onClick={() => setOpen(true)} aria-haspopup="dialog">
                        {t('leads.review.open')}
                    </Button>
                }
            >
                {weak > 0 && suggested > 0 ? t('leads.review.bothBody', { count: suggested }) : weak > 0 ? t('leads.review.weakBody') : t('leads.review.suggestedBody')}
            </Callout>
            {review.data ? <ChatLeadReviewSheet open={open} onOpenChange={setOpen} review={review.data} /> : null}
        </>
    );
}

function ChatLeadReviewSheet({ open, onOpenChange, review }: { open: boolean; onOpenChange: (open: boolean) => void; review: LeadReview }) {
    const { t } = useTranslation();
    const [numbers, setNumbers] = useState(false);
    const empty = review.suggested.length + review.weak.length === 0;
    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent side="right" className="igr:max-w-xl">
                <SheetHeader>
                    <SheetTitle>{t('leads.review.title')}</SheetTitle>
                    <SheetDescription>{t('leads.review.description')}</SheetDescription>
                </SheetHeader>
                <SheetBody className="igr:space-y-6">
                    {empty ? (
                        <Callout tone="success" icon={CircleCheck} title={t('leads.review.allDone')}>
                            {t('leads.review.allDoneBody')}
                        </Callout>
                    ) : null}
                    {review.suggested.length > 0 ? <SuggestedList items={review.suggested} /> : null}
                    {review.weak.length > 0 ? <WeakList items={review.weak} /> : null}
                </SheetBody>
                <SheetFooter className="igr:justify-between">
                    <Button variant="ghost" size="sm" onClick={() => setNumbers(true)}>
                        <Phone aria-hidden />
                        {t('contacts.relationship.bulk.openNumbers')}
                    </Button>
                    <Button variant="outline" size="sm" onClick={() => onOpenChange(false)}>
                        {t('common.close')}
                    </Button>
                </SheetFooter>
                {numbers ? <RelationshipNumbersDialog open onOpenChange={setNumbers} /> : null}
            </SheetContent>
        </Sheet>
    );
}

/** «Por confirmar»: cada chat con lo último que escribió la persona, «Es lead» y «No es lead». */
function SuggestedList({ items }: { items: LeadReview['suggested'] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useLeadReviewActions(workspace.id);
    const [busy, setBusy] = useState<string | null>(null);
    const fail = (e: unknown) => toast.error(errorMessage(e, t));
    const settle = () => setBusy(null);
    const dismiss = (id: string, relationship: NonBusiness) => {
        setBusy(id);
        actions.dismiss.mutate(
            { relationship, conversation_ids: [id] },
            { onSuccess: () => toast.success(t(`contacts.relationship.saved.${relationship}`)), onError: fail, onSettled: settle },
        );
    };

    return (
        <section className="igr:space-y-2" aria-labelledby="review-suggested">
            <div>
                <h3 id="review-suggested" className="igr:text-support igr:font-semibold">
                    {t('leads.review.suggestedSection', { count: items.length })}
                </h3>
                <p className="igr:text-caption igr:text-muted-foreground">{t('leads.review.suggestedHelp')}</p>
            </div>
            <ul className="igr:divide-y igr:rounded-xl igr:border">
                {items.map((item) => (
                    <li key={item.conversation_id} className="igr:space-y-2 igr:p-3">
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                            <Link to={`/w/${workspace.id}/bandeja/${item.conversation_id}`} className="igr:min-w-0 igr:flex-1 igr:truncate igr:text-support igr:font-medium igr:hover:underline">
                                {item.contact?.name ?? t('leads.noName')}
                            </Link>
                            {item.channel ? <Badge variant="secondary">{t(`leads.origins.${item.channel}`, { defaultValue: item.channel })}</Badge> : null}
                            {item.suggested_at ? <span className="igr:text-caption igr:text-muted-foreground">{formatRelative(item.suggested_at, workspace.locale)}</span> : null}
                        </div>
                        {item.preview ? <p className="igr:line-clamp-2 igr:text-support igr:text-muted-foreground">«{item.preview}»</p> : null}
                        <div className="igr:flex igr:flex-wrap igr:gap-2">
                            <Button
                                size="sm"
                                loading={busy === item.conversation_id && actions.confirm.isPending}
                                disabled={busy !== null}
                                onClick={() => {
                                    setBusy(item.conversation_id);
                                    actions.confirm.mutate(item.conversation_id, { onSuccess: () => toast.success(t('leads.review.confirmed')), onError: fail, onSettled: settle });
                                }}
                            >
                                <CircleCheck aria-hidden />
                                {t('leads.review.isLead')}
                            </Button>
                            <NotLeadMenu align="start" disabled={busy !== null} loading={busy === item.conversation_id && actions.dismiss.isPending} onPick={(r) => dismiss(item.conversation_id, r)} />
                        </div>
                    </li>
                ))}
            </ul>
        </section>
    );
}

/** Leads de chats que podrían no serlo, con sus motivos; se eligen varios y se sacan del embudo de una vez. */
function WeakList({ items }: { items: LeadReview['weak'] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useLeadReviewActions(workspace.id);
    const { mark, pending: marking } = useMarkRelationship();
    const [chosen, setChosen] = useState<Set<string>>(new Set());
    const every = items.length > 0 && items.every((i) => chosen.has(i.lead_id));
    const some = !every && items.some((i) => chosen.has(i.lead_id));
    const toggle = (id: string) =>
        setChosen((prev) => {
            const next = new Set(prev);
            if (next.has(id)) next.delete(id);
            else next.add(id);
            return next;
        });
    const dismiss = (ids: string[], relationship: NonBusiness) =>
        actions.dismiss.mutate(
            { relationship, lead_ids: ids },
            {
                onSuccess: (r) => {
                    toast.success(t('leads.review.dismissed', { count: r.dismissed_leads }));
                    setChosen(new Set());
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );

    return (
        <section className="igr:space-y-2" aria-labelledby="review-weak">
            <div>
                <h3 id="review-weak" className="igr:text-support igr:font-semibold">
                    {t('leads.review.weakSection', { count: items.length })}
                </h3>
                <p className="igr:text-caption igr:text-muted-foreground">{t('leads.review.weakHelp')}</p>
            </div>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:rounded-lg igr:bg-muted/50 igr:px-3 igr:py-2">
                <label className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                    <Checkbox checked={every} indeterminate={some} onChange={() => setChosen(every ? new Set() : new Set(items.map((i) => i.lead_id)))} aria-label={t('leads.review.selectAll')} />
                    {chosen.size > 0 ? t('leads.review.selected', { count: chosen.size }) : t('leads.review.selectAll')}
                </label>
                <span className="igr:ml-auto">
                    <NotLeadMenu
                        label={t('leads.review.bulkNotLead')}
                        disabled={chosen.size === 0}
                        loading={actions.dismiss.isPending}
                        onPick={(r) => dismiss([...chosen], r)}
                    />
                </span>
            </div>
            <ul className="igr:divide-y igr:rounded-xl igr:border">
                {items.map((item) => (
                    <li key={item.lead_id} className="igr:flex igr:gap-3 igr:p-3">
                        <Checkbox
                            className="igr:mt-0.5"
                            checked={chosen.has(item.lead_id)}
                            onChange={() => toggle(item.lead_id)}
                            aria-label={t('leads.review.selectRow', { name: item.contact?.name ?? t('leads.noName') })}
                        />
                        <div className="igr:min-w-0 igr:flex-1 igr:space-y-1.5">
                            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                                <Link to={`/w/${workspace.id}/leads?lead=${item.lead_id}`} className="igr:min-w-0 igr:truncate igr:text-support igr:font-medium igr:hover:underline">
                                    {item.contact?.name ?? t('leads.noName')}
                                </Link>
                                <Badge variant="secondary">{t(`leads.origins.${item.origin}`, { defaultValue: item.origin })}</Badge>
                            </div>
                            <ul className="igr:space-y-0.5 igr:text-caption igr:text-muted-foreground">
                                {item.reasons.map((reason) => (
                                    <li key={reason}>· {t(`leads.review.reasons.${reason}`)}</li>
                                ))}
                            </ul>
                            <div className="igr:flex igr:flex-wrap igr:gap-2 igr:pt-0.5">
                                {item.contact ? (
                                    <Button size="sm" variant="ghost" disabled={marking} onClick={() => item.contact && mark(item.contact.id, 'customer')}>
                                        <UserCheck aria-hidden />
                                        {t('leads.review.yesLead')}
                                    </Button>
                                ) : null}
                                <NotLeadMenu align="start" variant="ghost" disabled={actions.dismiss.isPending} onPick={(r) => dismiss([item.lead_id], r)} />
                            </div>
                        </div>
                    </li>
                ))}
            </ul>
        </section>
    );
}
