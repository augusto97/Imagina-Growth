import { useQuery } from '@tanstack/react-query';
import { type ReactNode, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { ErrorState } from '@/components/ui/misc';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { ContactPicker } from '@/features/contacts/ContactPicker';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { useToasts } from '@/stores/toast';
import { quoteQuery, useQuoteStart } from './api';
import { CopyDialog } from './CopyDialog';
import { type QuoteTask, targetId, useQuoteSheet } from './open';
import { type QuoteDialog, QuoteDialogs } from './QuoteActions';
import { QuoteView } from './QuoteView';
import { QuoteWork, type WorkGuard } from './QuoteWork';
import { SendStep } from './SendStep';
import { StateText } from './StateText';
import type { QuoteDetail, QuoteFor, QuoteStart, SendVia } from './types';
import { isGone, keptDraft } from './useQuoteDraft';

/** Lo que se toca en la franja abre solo su diálogo, sin la hoja detrás. */
const DIALOGS: Partial<Record<QuoteTask, QuoteDialog>> = { recordar: 'remind', cobrar: 'charge', pago: 'pay', renovar: 'renew' };

/** La hoja de las cotizaciones (0.92.0): empezar una, seguir con un borrador, mirar una que ya se mandó y lo que se hace con ella. */
export function QuoteSheet({ id, target, picking = false, task }: { id: string | null; target: QuoteFor | null; picking?: boolean; task: QuoteTask | null }) {
    const { t } = useTranslation();
    const sheet = useQuoteSheet();
    const [risk, setRisk] = useState(false);
    const guard = useRef<WorkGuard | null>(null);
    const dialog = id !== null && task !== null ? (DIALOGS[task] ?? null) : null;

    /** Se cierra sin preguntar: lo que hubiera que guardar ya se guardó o la persona dijo que no. */
    const leave = () => {
        guard.current?.discard();
        sheet.close();
    };
    const say = (title: string, quote: QuoteDetail, description?: string) =>
        useToasts.getState().push({ title, description, tone: 'success', action: { label: t('quoteStrip.do.view'), onClick: () => sheet.open(quote.id) } });
    const sent = (via: SendVia, quote: QuoteDetail) => {
        leave();
        const name = quote.contact?.name;
        say(t(via === 'email' ? 'salesQuotes.send.doneEmail' : 'salesQuotes.send.done'), quote, name ? t('salesQuotes.send.doneHelp', { name }) : t('salesQuotes.send.doneHelpNoName'));
    };
    const left = (quote: QuoteDetail | null) => {
        if (quote !== null && !quote.is_template) say(t('salesQuotes.edit.left'), quote);
    };
    const common = { guard, onRisk: setRisk, onSent: sent, onClose: leave, onLeft: left };

    return (
        <>
            {dialog !== null && id !== null ? <TaskDialog key={`${id}-${dialog}`} id={id} open={dialog} onClose={sheet.close} onDone={sheet.close} /> : null}
            {picking ? <PersonDialog onPick={sheet.picked} onClose={sheet.close} /> : null}
            <Sheet open={(id !== null || target !== null) && dialog === null} onOpenChange={(open) => !open && (risk ? leave() : sheet.close())}>
                {/* Ancha para escribir; al leer una (`data-quote-read`) se angosta: el nombre y su valor quedan cerca. */}
                <SheetContent className="igr:max-w-5xl igr:transition-[max-width] igr:has-data-quote-read:max-w-2xl" dirty={risk}>
                    {id !== null ? <OpenQuote key={id} id={id} sending={task === 'enviar'} {...common} /> : target !== null ? <NewQuote key={targetId(target)} target={target} {...common} /> : null}
                </SheetContent>
            </Sheet>
        </>
    );
}

/** «¿Para quién?»: elegirla abre el editor; no hay nada más que confirmar. */
function PersonDialog({ onPick, onClose }: { onPick: (contact: string) => void; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('salesQuotes.who.title')}</DialogTitle>
                    <DialogDescription>{t('salesQuotes.who.help')}</DialogDescription>
                </DialogHeader>
                <Field label={t('salesQuotes.who.label')}>
                    {(field) => (
                        <ContactPicker
                            id={field.id}
                            value={null}
                            onChange={(person) => person !== null && onPick(person.id)}
                            canAdd={workspace.abilities.includes('editContacts') || workspace.abilities.includes('useLeads')}
                        />
                    )}
                </Field>
            </DialogContent>
        </Dialog>
    );
}

type Common = Pick<Parameters<typeof QuoteWork>[0], 'guard' | 'onRisk' | 'onSent' | 'onClose' | 'onLeft'>;

function Head({ title, children }: { title: ReactNode; children?: ReactNode }) {
    return (
        <SheetHeader>
            <SheetTitle>{title}</SheetTitle>
            <SheetDescription>{children}</SheetDescription>
        </SheetHeader>
    );
}

function Loading({ title, read = false }: { title: string; read?: boolean }) {
    const { t } = useTranslation();
    return (
        <>
            <Head title={title} />
            <SheetBody data-quote-read={read || undefined}>
                <div role="status" aria-label={t('common.loading')} className="igr:space-y-4">
                    <Skeleton className="igr:h-9 igr:w-full igr:max-w-lg" />
                    <Skeleton className="igr:h-14 igr:w-full" />
                    <Skeleton className="igr:h-40 igr:w-full" />
                </div>
            </SheetBody>
        </>
    );
}

function NewQuote({ target, ...common }: { target: QuoteFor } & Common) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const sheet = useQuoteSheet();
    const start = useQuoteStart(workspace.id, target);
    const memo = `cotizacion:nueva:${targetId(target)}`;
    // Volver a empezar monta el editor otra vez, en blanco.
    const [round, setRound] = useState(0);
    const [other, setOther] = useState(false);
    const [kept] = useState(() => keptDraft(memo) !== null);
    if (blockedByError(start)) {
        return (
            <>
                <Head title={t('salesQuotes.edit.new')} />
                <SheetBody>
                    <ErrorState error={start.error} onRetry={() => void start.refetch()} />
                </SheetBody>
            </>
        );
    }
    if (start.data === undefined) return <Loading title={t('salesQuotes.edit.new')} />;
    if (start.data.draft !== null && !other && !kept) return <HalfDone start={start.data} onOther={() => setOther(true)} />;
    return (
        <QuoteWork
            key={round}
            target={target}
            start={start.data}
            quote={null}
            memo={memo}
            {...common}
            onShared={(quote) => {
                common.guard.current?.discard();
                sheet.swap(quote.id);
            }}
            onSaved={() => undefined}
            onCancel={common.onClose}
            onRestart={() => setRound(round + 1)}
        />
    );
}

/** Ya había una a medias para esa persona: se sigue con ella o se empieza otra. */
function HalfDone({ start, onOther }: { start: QuoteStart; onOther: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const sheet = useQuoteSheet();
    const draft = start.draft;
    if (draft === null) return null;
    return (
        <>
            <Head title={start.person.name !== null ? t('salesQuotes.edit.for', { name: start.person.name }) : t('salesQuotes.edit.new')} />
            <SheetBody>
                <div className="igr:max-w-lg igr:rounded-2xl igr:border igr:p-5">
                    <h3 className="igr:text-heading igr:font-semibold">{t('salesQuotes.half.title')}</h3>
                    <p className="igr:mt-1 igr:text-support igr:text-muted-foreground">
                        {[draft.title, t('salesQuotes.half.lines', { count: draft.count ?? 0 }), formatMoney(draft.total, draft.currency, workspace.locale)].filter(Boolean).join(' · ')}
                    </p>
                    <p className="igr:text-support igr:text-muted-foreground">
                        <StateText quote={draft} />
                    </p>
                    <div className="igr:mt-4 igr:flex igr:flex-wrap igr:gap-2">
                        <Button type="button" autoFocus onClick={() => sheet.swap(draft.id)}>
                            {t('salesQuotes.half.go')}
                        </Button>
                        <Button type="button" variant="outline" onClick={onOther}>
                            {t('salesQuotes.half.other')}
                        </Button>
                    </div>
                </div>
            </SheetBody>
        </>
    );
}

function OpenQuote({ id, sending, ...common }: { id: string; sending: boolean } & Common) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const sheet = useQuoteSheet();
    const found = useQuery({ ...quoteQuery(workspace.id, id), refetchOnMount: 'always' });
    const [mode, setMode] = useState<'view' | 'edit' | 'send'>(sending ? 'send' : 'view');
    const [round, setRound] = useState(0);
    const [dialog, setDialog] = useState<QuoteDialog | 'copy' | null>(null);
    const quote = found.data;
    // Lo que se está escribiendo no cambia porque la cotización llegue otra vez del hub. Un borrador se abre con lo último: si otra persona lo
    // cambió desde la última vez que se vio aquí, no empieza en un conflicto.
    const [first, setFirst] = useState<QuoteDetail | null>(null);
    if (quote !== undefined && first === null && (quote.state !== 'draft' || !found.isFetching)) setFirst(quote);

    if (blockedByError(found)) {
        const gone = isGone(found.error);
        return (
            <>
                <Head title={t('salesQuotes.edit.one')} />
                <SheetBody>
                    {gone ? (
                        <div className="igr:space-y-3">
                            <p className="igr:text-support igr:text-muted-foreground">{t('salesQuotes.edit.gone')}</p>
                            <Button type="button" variant="outline" onClick={common.onClose}>
                                {t('common.close')}
                            </Button>
                        </div>
                    ) : (
                        <ErrorState error={found.error} onRetry={() => void found.refetch()} />
                    )}
                </SheetBody>
            </>
        );
    }
    if (quote === undefined || first === null) return <Loading title={t('salesQuotes.edit.one')} read={!sending} />;

    const swap = (next: QuoteDetail) => {
        common.guard.current?.discard();
        sheet.swap(next.id);
    };
    const back = () => {
        common.guard.current?.discard();
        setFirst(null);
        setMode('view');
    };
    const editing = first.state === 'draft' && quote.state === 'draft';
    if (editing || mode === 'edit') {
        return (
            <QuoteWork
                key={`${round}`}
                target={null}
                start={null}
                quote={first}
                memo={`cotizacion:${id}`}
                {...common}
                onShared={back}
                onSaved={(_, tell) => {
                    back();
                    if (tell) setMode('send');
                }}
                onCancel={back}
                onRestart={() => {
                    setFirst(quote);
                    setRound(round + 1);
                }}
            />
        );
    }
    const name = quote.contact?.name ?? null;
    if (mode === 'send' && quote.can.send) {
        return (
            <>
                <Head title={t('salesQuotes.send.title')}>{name !== null ? t('salesQuotes.send.help', { name }) : t('salesQuotes.send.helpNoName')}</Head>
                <SendStep quote={quote} onBack={() => setMode('view')} onSent={common.onSent} onShared={() => setMode('view')} />
            </>
        );
    }
    return (
        <>
            <Head title={[quote.name, name].filter(Boolean).join(' · ')}>{quote.number !== null && quote.title !== null ? t('salesQuotes.edit.number', { number: quote.number }) : t('salesQuotes.view.help')}</Head>
            <QuoteView
                quote={quote}
                onDialog={setDialog}
                onEdit={() => {
                    setFirst(quote);
                    setMode('edit');
                }}
                onSend={() => setMode('send')}
                onCopy={() => setDialog('copy')}
            />
            {dialog === 'copy' ? <CopyDialog quote={quote} onClose={() => setDialog(null)} onMade={swap} /> : <QuoteDialogs open={dialog} quote={quote} onClose={() => setDialog(null)} onPay={() => setDialog('pay')} onDeleted={common.onClose} />}
        </>
    );
}

/** Recordar, cobrar, anotar un pago o renovar desde la franja del chat o la lista, sin abrir la cotización. */
function TaskDialog({ id, open, onClose, onDone }: { id: string; open: QuoteDialog; onClose: () => void; onDone: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const found = useQuery(quoteQuery(workspace.id, id));
    const [now, setNow] = useState(open);
    // Se abrió con los datos de hace un momento: lo que se cobra y por dónde sale se pide otra vez.
    if (found.data !== undefined && !found.isPlaceholderData) {
        return <QuoteDialogs open={now} quote={found.data} chat={found.data.conversation_id ?? undefined} onClose={onClose} onPay={() => setNow('pay')} onDeleted={onDone} />;
    }
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{t('salesQuotes.edit.one')}</DialogTitle>
                    <DialogDescription>{blockedByError(found) ? null : t('common.loading')}</DialogDescription>
                </DialogHeader>
                {blockedByError(found) ? isGone(found.error) ? <p className="igr:text-support igr:text-muted-foreground">{t('salesQuotes.edit.gone')}</p> : <ErrorState error={found.error} onRetry={() => void found.refetch()} /> : <Skeleton className="igr:h-28 igr:w-full" />}
            </DialogContent>
        </Dialog>
    );
}

