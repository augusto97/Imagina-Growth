import { type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CopyButton } from '@/components/ui/copy-field';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Checkbox, Input, Textarea } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { useLostReasons } from '@/features/leads/close/api';
import { pickable } from '@/features/leads/close/lost';
import { RecordPaymentDialog } from '@/features/payments/RecordPaymentDialog';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatMoney } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type ChargedQuote, useChargeQuote, useCopyQuote, useDeleteQuote, useMoveQuote, usePayQuote } from './api';
import { addDays, dayName, today } from './dates';
import { fromData, MAX_TITLE, totalsOf, VALID_DAYS } from './form';
import { useSending } from './sending';
import type { QuoteDetail, SendVia } from './types';
import { WayPicker } from './WayPicker';

/*
 * Lo que se hace con una cotización después de mandarla (0.92.0): recordarla, cobrarla, anotar lo que pagaron o lo que dijeron por fuera de la
 * página, renovarla y retirarla. Cada una es un diálogo corto que dice qué va a pasar; las reglas las pone el hub.
 */

export type QuoteDialog = 'remind' | 'charge' | 'pay' | 'accept' | 'decline' | 'renew' | 'cancel' | 'template' | 'delete';


interface Props {
    quote: QuoteDetail;
    onClose: () => void;
}

/** El que esté abierto. `chat`: el que se está mirando, por si el cobro sale por ahí. */
export function QuoteDialogs({ open, chat, onDeleted, onPay, ...props }: Props & { open: QuoteDialog | null; chat?: string; onDeleted: () => void; onPay: () => void }) {
    if (open === 'remind') return <RemindDialog {...props} />;
    if (open === 'charge') return <ChargeQuoteDialog {...props} chat={chat} onPay={onPay} />;
    if (open === 'pay') return <PayQuoteDialog {...props} />;
    if (open === 'accept') return <AcceptDialog {...props} />;
    if (open === 'decline') return <DeclineDialog {...props} />;
    if (open === 'renew') return <RenewDialog {...props} />;
    if (open === 'cancel') return <CancelDialog {...props} />;
    if (open === 'template') return <TemplateDialog {...props} />;
    return open === 'delete' ? <DeleteDialog {...props} onDeleted={onDeleted} /> : null;
}

const Problem = ({ error }: { error: unknown }) => {
    const { t } = useTranslation();
    return error === null || error === undefined ? null : (
        <p role="alert" className="igr:text-support igr:text-destructive">
            {errorMessage(error, t)}
        </p>
    );
};

/** Mientras se guarda y mientras se cierra: otro toque no lo manda, no lo cobra ni lo anota dos veces. */
const busy = (m: { isPending: boolean; isSuccess: boolean }): boolean => m.isPending || m.isSuccess;

const useMoney = (quote: Pick<QuoteDetail, 'currency'>) => {
    const { workspace } = useWorkspace();
    return (value: string) => formatMoney(value, quote.currency, workspace.locale);
};

/** Recordársela: el mensaje ya está escrito y sale por donde se pueda hoy. */
export function RemindDialog({ quote, onClose }: Props) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const sending = useSending(workspace.id, quote, 'remind', (via: SendVia) => {
        toast.success(t(via === 'email' ? 'salesQuotes.remind.doneEmail' : 'salesQuotes.remind.done'));
        onClose();
    });
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('salesQuotes.remind.title')}</DialogTitle>
                    <DialogDescription>{t('salesQuotes.remind.help', { name: quote.name })}</DialogDescription>
                </DialogHeader>
                <WayPicker sending={sending} quote={quote} />
                <DialogFooter>
                    <Button type="button" variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    {quote.url !== null ? <CopyButton value={quote.url}>{t('salesQuotes.link.copy')}</CopyButton> : null}
                    {sending.way !== null ? (
                        <Button type="button" loading={sending.sending} disabled={sending.long} onClick={sending.go}>
                            {t('salesQuotes.remind.go')}
                        </Button>
                    ) : null}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** Cobrar el anticipo o lo que falta: un enlace para pagar, por el chat o para copiarlo. */
export function ChargeQuoteDialog({ quote, chat, onPay, onClose }: Props & { chat?: string; onPay: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const money = useMoney(quote);
    const charge = useChargeQuote(workspace.id, quote.id);
    const [made, setMade] = useState<ChargedQuote | null>(null);
    const due = quote.money;
    if (due === null) return null;
    const link = made?.link.url ?? due.link?.url ?? null;
    const amount = money(due.next);
    const send = () =>
        charge.mutate(
            { send: true, ...(chat !== undefined ? { chat } : {}) },
            {
                onSuccess: (r) => {
                    // El enlace quedó, pero no salió: se dice por qué y se copia.
                    if (r.message !== undefined) return setMade(r);
                    toast.success(t('salesQuotes.charge.sent', { amount }));
                    onClose();
                },
            },
        );
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t(due.kind === 'deposit' ? 'salesQuotes.charge.deposit' : 'salesQuotes.charge.title')}</DialogTitle>
                    <DialogDescription>{t(due.kind === 'deposit' ? 'salesQuotes.charge.depositHelp' : Number(due.paid) > 0 ? 'salesQuotes.charge.leftHelp' : 'salesQuotes.charge.allHelp', { total: money(quote.total), paid: money(due.paid) })}</DialogDescription>
                </DialogHeader>
                <p className="igr:text-figure igr:font-semibold igr:tabular-nums">{amount}</p>
                {due.blocked !== null ? (
                    <Callout tone="warning" title={t(`salesQuotes.charge.blocked.${due.blocked}`)}>
                        <p>{t(`salesQuotes.charge.blockedHelp.${due.blocked}`, { currency: quote.currency })}</p>
                        {due.blocked === 'no_account' ? (
                            <Button size="sm" variant="outline" className="igr:mt-2" asChild>
                                <Link to={`/w/${workspace.id}/conexiones?tarjeta=payments`}>{t('salesQuotes.charge.connect')}</Link>
                            </Button>
                        ) : null}
                    </Callout>
                ) : made?.message !== undefined ? (
                    <Callout tone="warning">{made.message}</Callout>
                ) : (
                    <p className="igr:text-support igr:text-muted-foreground">{t(quote.state === 'accepted' ? 'salesQuotes.charge.how' : 'salesQuotes.charge.accepts')}</p>
                )}
                <Problem error={charge.error} />
                <DialogFooter>
                    {quote.can.pay ? (
                        <Button type="button" variant="ghost" className="igr:mr-auto" onClick={onPay}>
                            {t('salesQuotes.charge.byHand')}
                        </Button>
                    ) : null}
                    {due.blocked !== null ? null : link !== null ? (
                        <CopyButton value={link}>{t('salesQuotes.charge.copy')}</CopyButton>
                    ) : (
                        <Button type="button" variant="outline" loading={charge.isPending && charge.variables?.send === false} onClick={() => charge.mutate({ send: false }, { onSuccess: setMade })}>
                            {t('salesQuotes.charge.make')}
                        </Button>
                    )}
                    {due.blocked === null && made?.message === undefined ? (
                        <Button type="button" loading={busy(charge) && charge.variables?.send === true} onClick={send}>
                            {t('salesQuotes.charge.go')}
                        </Button>
                    ) : null}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** Lo que pagó en efectivo, por transferencia o con datáfono. En una que todavía espera, pagar también es aceptarla. */
export function PayQuoteDialog({ quote, onClose }: Props) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const money = useMoney(quote);
    const pay = usePayQuote(workspace.id, quote.id);
    const due = quote.money;
    if (due === null) return null;
    return (
        <RecordPaymentDialog
            open
            title={t('salesQuotes.pay.title')}
            help={t(Number(due.paid) > 0 ? 'salesQuotes.pay.helpPaid' : 'salesQuotes.pay.help', { total: money(quote.total), paid: money(due.paid), left: money(due.left) })}
            currency={quote.currency}
            initial={String(Number(due.next) > 0 ? Number(due.next) : Number(due.left))}
            loading={busy(pay)}
            problem={pay.isError ? errorMessage(pay.error, t) : null}
            onChange={() => pay.reset()}
            notice={quote.state === 'accepted' ? undefined : <Callout tone="info">{t('salesQuotes.pay.accepts')}</Callout>}
            onSubmit={(payment) =>
                pay.mutate(payment, {
                    onSuccess: (r) => {
                        toast.success(t('salesQuotes.pay.done', { amount: money(payment.amount) }), Number(r.quote.money?.left ?? 0) > 0 ? t('salesQuotes.pay.left', { amount: money(r.quote.money?.left ?? '0') }) : t('salesQuotes.pay.settled'));
                        onClose();
                    },
                })
            }
            onClose={onClose}
        />
    );
}

/** La persona dijo que sí por el chat, por teléfono o en el negocio: queda aceptada a nombre de quien la anota. */
function AcceptDialog({ quote, onClose }: Props) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const money = useMoney(quote);
    const move = useMoveQuote(workspace.id, quote.id);
    const optional = quote.input.lines.filter((l) => l.optional);
    const [chosen, setChosen] = useState(() => new Set(optional.filter((l) => l.chosen).map((l) => l.id)));
    const form = fromData({ ...quote.input, lines: quote.input.lines.map((l) => ({ ...l, chosen: l.optional && chosen.has(l.id) })) });
    const totals = totalsOf(form, quote.currency);
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('salesQuotes.accept.title')}</DialogTitle>
                    <DialogDescription>{t('salesQuotes.accept.help')}</DialogDescription>
                </DialogHeader>
                {optional.length > 0 ? (
                    <fieldset className="igr:space-y-2">
                        <legend className="igr:mb-1 igr:text-support igr:font-medium">{t('salesQuotes.accept.optional')}</legend>
                        {optional.map((l) => (
                            <label key={l.id} className="igr:flex igr:cursor-pointer igr:items-start igr:gap-2.5 igr:text-support igr:pointer-coarse:min-h-10 igr:pointer-coarse:py-2">
                                <Checkbox
                                    className="igr:mt-0.5"
                                    checked={chosen.has(l.id)}
                                    onChange={(e) => {
                                        const next = new Set(chosen);
                                        if (e.target.checked) next.add(l.id);
                                        else next.delete(l.id);
                                        setChosen(next);
                                    }}
                                />
                                <span className="igr:min-w-0 igr:flex-1">{l.name}</span>
                                <span className="igr:shrink-0 igr:text-muted-foreground igr:tabular-nums">{money(totals.lines[quote.input.lines.indexOf(l)]?.net ?? '0')}</span>
                            </label>
                        ))}
                    </fieldset>
                ) : null}
                <p className="igr:flex igr:items-baseline igr:justify-between igr:gap-4 igr:font-semibold">
                    {t('salesQuotes.totals.total')}
                    <span className="igr:tabular-nums">{money(totals.total)}</span>
                </p>
                <Problem error={move.error} />
                <DialogFooter>
                    <Button type="button" variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button
                        type="button"
                        loading={busy(move)}
                        onClick={() =>
                            move.mutate(
                                { act: 'accept', ...(optional.length > 0 ? { chosen: [...chosen].filter((id): id is string => id !== null) } : {}) },
                                {
                                    onSuccess: () => {
                                        toast.success(t('salesQuotes.accept.done'));
                                        onClose();
                                    },
                                },
                            )
                        }
                    >
                        {t('salesQuotes.accept.go')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** Dijo que no: el motivo queda para saber por qué se pierden. */
function DeclineDialog({ quote, onClose }: Props) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const move = useMoveQuote(workspace.id, quote.id);
    // La lista del embudo (0.92.0): por qué se pierde una venta se dice igual en el lead, en la cotización y en los informes.
    const list = useLostReasons(workspace.id);
    const reasons = pickable(list.data);
    const [reason, setReason] = useState<string | null>(null);
    const [note, setNote] = useState('');
    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        move.mutate(
            { act: 'decline', reason, note: note.trim() || null },
            {
                onSuccess: () => {
                    toast.success(t('salesQuotes.decline.done'));
                    onClose();
                },
            },
        );
    };
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('salesQuotes.decline.title')}</DialogTitle>
                    <DialogDescription>{t('salesQuotes.decline.help')}</DialogDescription>
                </DialogHeader>
                <form className="igr:space-y-4" onSubmit={submit}>
                    {list.isPending ? <Skeleton className="igr:h-16" /> : null}
                    {reasons.length > 0 ? (
                        <div className="igr:space-y-1.5">
                            <p className="igr:text-support igr:font-medium">{t('salesQuotes.decline.reason')}</p>
                            <ChipGroup label={t('salesQuotes.decline.reason')}>
                                {reasons.map((r) => (
                                    <Chip key={r.key} pressed={r.key === reason} onClick={() => setReason(r.key === reason ? null : r.key)}>
                                        {r.label}
                                    </Chip>
                                ))}
                            </ChipGroup>
                        </div>
                    ) : null}
                    <Field label={t('salesQuotes.decline.note')} optional>
                        {(field) => <Textarea {...field} rows={2} maxLength={500} value={note} onChange={(e) => setNote(e.target.value)} />}
                    </Field>
                    <Problem error={move.error} />
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={busy(move)}>
                            {t('salesQuotes.decline.go')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Otra fecha con los mismos precios: el enlace que ya tiene vuelve a servir. */
function RenewDialog({ quote, onClose }: Props) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const move = useMoveQuote(workspace.id, quote.id);
    const now = today(workspace.timezone);
    const [until, setUntil] = useState(() => addDays(now, VALID_DAYS));
    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        move.mutate(
            { act: 'renew', until },
            {
                onSuccess: () => {
                    toast.success(t('salesQuotes.renew.done', { day: dayName(until, workspace.locale) }));
                    onClose();
                },
            },
        );
    };
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('salesQuotes.renew.title')}</DialogTitle>
                    <DialogDescription>{t('salesQuotes.renew.help')}</DialogDescription>
                </DialogHeader>
                <form className="igr:space-y-4" onSubmit={submit}>
                    <Field label={t('salesQuotes.terms.valid')} error={isApiError(move.error) ? (move.error.fieldErrors.until ?? undefined) : undefined}>
                        {(field) => <Input {...field} type="date" required min={now} max={addDays(now, 365)} value={until} onChange={(e) => setUntil(e.target.value)} />}
                    </Field>
                    <Problem error={isApiError(move.error) && move.error.fieldErrors.until !== undefined ? null : move.error} />
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={busy(move)}>
                            {t('salesQuotes.renew.go')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function CancelDialog({ quote, onClose }: Props) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const move = useMoveQuote(workspace.id, quote.id);
    return (
        <ConfirmDialog
            open
            onOpenChange={(o) => !o && onClose()}
            tone="danger"
            title={t('salesQuotes.cancel.title', { name: quote.name })}
            description={t('salesQuotes.cancel.help')}
            confirmLabel={t('salesQuotes.cancel.go')}
            loading={busy(move)}
            onConfirm={() =>
                move.mutate(
                    { act: 'cancel' },
                    {
                        onSuccess: () => {
                            toast.success(t('salesQuotes.cancel.done'));
                            onClose();
                        },
                    },
                )
            }
        >
            <Problem error={move.error} />
        </ConfirmDialog>
    );
}

/** Guardarla para volver a usarla: los mismos renglones, precios y condiciones, sin la persona. */
export function TemplateDialog({ quote, onClose }: Props) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const copy = useCopyQuote(workspace.id);
    const [title, setTitle] = useState(quote.title ?? '');
    const [empty, setEmpty] = useState(false);
    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        // El formulario de atrás (la hoja) no es de este diálogo.
        e.stopPropagation();
        setEmpty(title.trim() === '');
        if (title.trim() === '') return;
        copy.mutate(
            { from: quote.id, template: true, title: title.trim() },
            {
                onSuccess: () => {
                    toast.success(t('salesQuotes.template.saved'), t('salesQuotes.template.savedHelp'));
                    onClose();
                },
            },
        );
    };
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('salesQuotes.template.save')}</DialogTitle>
                    <DialogDescription>{t('salesQuotes.template.saveHelp')}</DialogDescription>
                </DialogHeader>
                <form className="igr:space-y-4" onSubmit={submit}>
                    <Field label={t('salesQuotes.template.name')} error={empty ? t('salesQuotes.template.nameNeeded') : isApiError(copy.error) ? copy.error.fieldErrors.title : undefined}>
                        {(field) => (
                            <Input
                                {...field}
                                autoFocus
                                maxLength={MAX_TITLE}
                                value={title}
                                placeholder={t('salesQuotes.terms.titlePlaceholder')}
                                onChange={(e) => {
                                    setTitle(e.target.value);
                                    setEmpty(false);
                                }}
                            />
                        )}
                    </Field>
                    <Problem error={isApiError(copy.error) && copy.error.fieldErrors.title !== undefined ? null : copy.error} />
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={busy(copy)}>
                            {t('salesQuotes.template.go')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

export function DeleteDialog({ quote, onClose, onDeleted }: { quote: Pick<QuoteDetail, 'id' | 'name' | 'is_template'>; onClose: () => void; onDeleted: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const remove = useDeleteQuote(workspace.id);
    return (
        <ConfirmDialog
            open
            onOpenChange={(o) => !o && onClose()}
            tone="danger"
            title={t(quote.is_template ? 'salesQuotes.delete.template' : 'salesQuotes.delete.title', { name: quote.name })}
            description={t(quote.is_template ? 'salesQuotes.delete.templateHelp' : 'salesQuotes.delete.help')}
            confirmLabel={t('salesQuotes.delete.go')}
            loading={busy(remove)}
            onConfirm={() =>
                remove.mutate(quote.id, {
                    onSuccess: () => {
                        toast.success(t('salesQuotes.delete.done'));
                        onDeleted();
                    },
                })
            }
        >
            <Problem error={remove.error} />
        </ConfirmDialog>
    );
}
