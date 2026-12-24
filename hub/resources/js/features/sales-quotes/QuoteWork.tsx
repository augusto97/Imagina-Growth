import { FileDown, FileText, LoaderCircle, Sparkles, Trash2 } from 'lucide-react';
import { type ReactNode, type RefObject, useEffect, useImperativeHandle, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenuItem, DropdownMenuSeparator } from '@/components/ui/dropdown-menu';
import { MoreMenu } from '@/components/ui/more-menu';
import { SheetBody, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatMoney } from '@/lib/format';
import { toast } from '@/stores/toast';
import { compareQuote, quotePdfUrl } from './api';
import { ChangeList, ConflictDialog } from './ConflictDialog';
import { emptyForm, filled, fromData, type LineProblem, toData, totalsOf } from './form';
import { DeleteDialog, TemplateDialog } from './QuoteActions';
import { QuoteEditor } from './QuoteEditor';
import { SaveLine } from './SaveLine';
import { SendStep } from './SendStep';
import { TemplateMenu } from './TemplateMenu';
import type { QuoteDetail, QuoteFor, QuoteStart, SendVia } from './types';
import { useProposal, type ProposalState } from './useProposal';
import { useQuoteDraft } from './useQuoteDraft';

/** Lo que la hoja necesita saber de lo que se está escribiendo para cerrarse sin perder nada. */
export interface WorkGuard {
    discard: () => void;
}

interface Props {
    /** Para quién es, en una nueva; en una que ya existe, null. */
    target: QuoteFor | null;
    start: QuoteStart | null;
    quote: QuoteDetail | null;
    memo: string;
    guard: RefObject<WorkGuard | null>;
    /** Cerrar ahora perdería algo. */
    onRisk: (risk: boolean) => void;
    onSent: (via: SendVia, quote: QuoteDetail) => void;
    /** Se copió su enlace: ya está mandada y la hoja sigue abierta. */
    onShared: (quote: QuoteDetail) => void;
    /** Se guardó una que el cliente ya tiene. `tell`: además se la va a mandar otra vez. */
    onSaved: (quote: QuoteDetail, tell: boolean) => void;
    onCancel: () => void;
    /** Empezar de nuevo sin lo que se recuperó. */
    onRestart: () => void;
    onLeft: (quote: QuoteDetail | null) => void;
    onClose: () => void;
}

const COLUMNS: Record<keyof LineProblem, string> = { name: 'name', quantity: 'quantity', price: 'price', discount: 'discount', tax_rate: 'tax' };

/**
 * La mesa donde se hace una cotización (0.92.0): escribir, revisar cómo la verá el cliente y mandarla, sin salir de la hoja. Un borrador se
 * guarda solo; una que el cliente ya tiene se guarda con su botón, después de ver qué va a cambiar para él.
 */
export function QuoteWork({ target, start, quote: opened, memo, guard, onRisk, onSent, onShared, onSaved, onCancel, onRestart, onLeft, onClose }: Props) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const explicit = opened !== null && opened.sent_at !== null;
    const template = opened?.is_template === true;
    const currency = opened?.currency ?? start?.currency ?? workspace.currency;
    const [initial] = useState(() => (opened !== null ? fromData(opened.input, opened.lines) : emptyForm(start?.defaults)));
    const draft = useQuoteDraft({ ws: workspace.id, target, quote: opened, initial, explicit, memo, onLeft });
    const proposal = useProposal(workspace.id, draft.restored ? null : target, currency, draft);
    const totals = useMemo(() => totalsOf(draft.form, currency), [draft.form, currency]);
    const [step, setStep] = useState<'write' | 'send'>('write');
    const [point, setPoint] = useState<{ key: string; col: string } | null>(null);
    const [empty, setEmpty] = useState(false);
    const [busy, setBusy] = useState(false);
    const [changes, setChanges] = useState<string[] | null>(null);
    const [dialog, setDialog] = useState<'template' | 'delete' | null>(null);
    const [recovered, setRecovered] = useState(draft.restored);
    const body = useRef<HTMLDivElement>(null);
    const money = (value: string) => formatMoney(value, currency, workspace.locale);

    useImperativeHandle(guard, () => ({ discard: draft.discard }), [draft.discard]);
    useEffect(() => {
        onRisk(draft.atRisk);
        return () => onRisk(false);
    }, [draft.atRisk, onRisk]);

    const name = opened?.contact?.name ?? start?.person.name ?? null;
    const { quote, form, wrong } = draft;
    if (step === 'send' && quote !== null) {
        return (
            <>
                <SheetHeader>
                    <SheetTitle>{t('salesQuotes.send.title')}</SheetTitle>
                    <SheetDescription>{name !== null ? t('salesQuotes.send.help', { name }) : t('salesQuotes.send.helpNoName')}</SheetDescription>
                </SheetHeader>
                <SendStep quote={quote} onBack={() => setStep('write')} onSent={onSent} onShared={onShared} />
            </>
        );
    }

    /** Señala lo primero que falta y le da el foco. `true` si se puede seguir. */
    const complete = (): boolean => {
        const lines = filled(form);
        setEmpty(lines.length === 0);
        const first = lines.find((l) => wrong.lines[l.key] !== undefined || (l.price === '' && !template));
        if (lines.length === 0 || first !== undefined) {
            const at = first ?? form.lines[0];
            const field = Object.keys(wrong.lines[first?.key ?? ''] ?? {})[0] as keyof LineProblem | undefined;
            if (at !== undefined) setPoint({ key: at.key, col: lines.length === 0 ? 'name' : COLUMNS[field ?? 'price'] });
            return false;
        }
        if (wrong.count === 0) return true;
        // El anticipo o los impuestos: su parte se abre y el campo recibe el foco.
        requestAnimationFrame(() => {
            const field = body.current?.querySelector<HTMLElement>('[aria-invalid="true"]');
            field?.closest('details')?.setAttribute('open', '');
            field?.focus();
        });
        return false;
    };

    const busily = async (work: () => Promise<void>) => {
        setBusy(true);
        try {
            await work();
        } finally {
            setBusy(false);
        }
    };
    const review = () =>
        void busily(async () => {
            if (!complete() || (await draft.save()) === null) return;
            setPoint(null);
            setStep('send');
        });
    const done = () =>
        void busily(async () => {
            if (!complete() || (await draft.save()) === null) return;
            draft.discard();
            onClose();
        });
    /** Una que ya se mandó: primero se ve qué cambia para el cliente. */
    const keep = () =>
        void busily(async () => {
            if (!complete() || opened === null) return;
            let list: string[];
            try {
                list = await compareQuote(workspace.id, opened.id, toData(form));
            } catch (error) {
                // Lo mismo que diría al guardar, en su campo.
                if (isApiError(error) && error.status >= 400 && error.status < 500) await draft.save();
                else toast.error(errorMessage(error, t));
                return;
            }
            if (list.length > 0) return setChanges(list);
            await store(false);
        });
    const store = async (tell: boolean) => {
        const saved = await draft.save();
        setChanges(null);
        if (saved === null) return;
        draft.discard();
        onSaved(saved, tell);
    };

    const title = template ? t('salesQuotes.edit.template') : opened !== null && opened.number !== null ? [t('salesQuotes.edit.number', { number: opened.number }), name].filter(Boolean).join(' · ') : name !== null ? t('salesQuotes.edit.for', { name }) : t('salesQuotes.edit.new');
    return (
        <>
            <SheetHeader>
                <SheetTitle>{title}</SheetTitle>
                <SheetDescription>
                    <SaveLine state={draft.state} dirty={draft.dirty} explicit={explicit} touched={draft.touched} />
                </SheetDescription>
            </SheetHeader>
            <SheetBody ref={body}>
                <QuoteEditor
                    draft={draft}
                    totals={totals}
                    currency={currency}
                    sent={explicit}
                    template={template}
                    point={point}
                    tools={template ? null : <TemplateMenu draft={draft} currency={currency} known={start?.templates} />}
                    notices={
                        <>
                            {recovered ? (
                                <Callout
                                    tone="info"
                                    title={t('salesQuotes.edit.restored')}
                                    onDismiss={() => setRecovered(false)}
                                    action={
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            onClick={() => {
                                                draft.discard();
                                                onRestart();
                                            }}
                                        >
                                            {t(opened === null ? 'salesQuotes.edit.startOver' : 'salesQuotes.edit.backToSaved')}
                                        </Button>
                                    }
                                />
                            ) : null}
                            <ProposalNote state={proposal.state} missing={totals.missing} onTake={proposal.take} onDismiss={proposal.dismiss} />
                            {empty && filled(form).length === 0 ? <Callout tone="warning">{t('salesQuotes.edit.empty')}</Callout> : null}
                        </>
                    }
                />
            </SheetBody>
            <SheetFooter className="igr:items-center igr:max-sm:px-4">
                <div className="igr:mr-auto igr:min-w-0">
                    <p className="igr:text-caption igr:text-muted-foreground">{totals.missing > 0 ? t('salesQuotes.edit.missing', { count: totals.missing }) : t('salesQuotes.totals.total')}</p>
                    <p className="igr:text-section igr:font-semibold igr:tabular-nums">{money(totals.total)}</p>
                </div>
                {explicit ? (
                    <>
                        <Button type="button" variant="ghost" onClick={onCancel}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="button" loading={busy} disabled={!draft.dirty} onClick={keep}>
                            {t('salesQuotes.edit.save')}
                        </Button>
                    </>
                ) : (
                    <>
                        {quote !== null ? (
                            <DraftMenu
                                quote={quote}
                                clean={!draft.dirty}
                                template={template}
                                onTemplate={() => void busily(async () => ((await draft.save()) !== null ? setDialog('template') : undefined))}
                                onDelete={() => setDialog('delete')}
                            />
                        ) : null}
                        <Button type="button" loading={busy} onClick={template ? done : review}>
                            {t(template ? 'salesQuotes.edit.done' : 'salesQuotes.edit.review')}
                        </Button>
                    </>
                )}
            </SheetFooter>
            <ConflictDialog
                conflict={draft.conflict}
                onMine={() => draft.resolve('mine')}
                onTheirs={() => {
                    const back = draft.resolve('theirs');
                    if (back !== undefined) toast.undo(t('salesQuotes.conflict.taken'), t('common.undo'), back);
                }}
            />
            {changes !== null ? (
                <Dialog open onOpenChange={(open) => !open && setChanges(null)}>
                    <DialogContent className="igr:max-w-md">
                        <DialogHeader>
                            <DialogTitle>{t('salesQuotes.changes.title')}</DialogTitle>
                            <DialogDescription>{t('salesQuotes.changes.help')}</DialogDescription>
                        </DialogHeader>
                        <ChangeList changes={changes} />
                        <DialogFooter>
                            <Button type="button" variant="ghost" className="igr:mr-auto" onClick={() => setChanges(null)}>
                                {t('salesQuotes.changes.back')}
                            </Button>
                            <Button type="button" variant="outline" disabled={busy} onClick={() => void busily(() => store(false))}>
                                {t('salesQuotes.changes.save')}
                            </Button>
                            <Button type="button" loading={busy} onClick={() => void busily(() => store(true))}>
                                {t('salesQuotes.changes.tell')}
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>
            ) : null}
            {dialog === 'template' && quote !== null ? <TemplateDialog quote={quote} onClose={() => setDialog(null)} /> : null}
            {dialog === 'delete' && quote !== null ? (
                <DeleteDialog
                    quote={quote}
                    onClose={() => setDialog(null)}
                    onDeleted={() => {
                        draft.discard();
                        onClose();
                    }}
                />
            ) : null}
        </>
    );
}

function DraftMenu({ quote, clean, template, onTemplate, onDelete }: { quote: QuoteDetail; clean: boolean; template: boolean; onTemplate: () => void; onDelete: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <MoreMenu label={t('salesQuotes.do.more')}>
            {template ? null : (
                <DropdownMenuItem onSelect={onTemplate}>
                    <FileText aria-hidden />
                    {t('salesQuotes.do.template')}
                </DropdownMenuItem>
            )}
            {template || !clean ? null : (
                <DropdownMenuItem asChild>
                    <a href={quotePdfUrl(workspace.id, quote.id)} target="_blank" rel="noreferrer">
                        <FileDown aria-hidden />
                        {t('salesQuotes.do.pdf')}
                    </a>
                </DropdownMenuItem>
            )}
            {quote.can.delete ? (
                <>
                    {template ? null : <DropdownMenuSeparator />}
                    <DropdownMenuItem onSelect={onDelete}>
                        <Trash2 aria-hidden />
                        {t(template ? 'salesQuotes.do.deleteTemplate' : 'salesQuotes.do.delete')}
                    </DropdownMenuItem>
                </>
            ) : null}
        </MoreMenu>
    );
}

/** De dónde salieron los renglones que ya están, o que hay unos por agregar. */
function ProposalNote({ state, missing, onTake, onDismiss }: { state: ProposalState; missing: number; onTake: () => void; onDismiss: () => void }): ReactNode {
    const { t } = useTranslation();
    if (state.kind === 'none') return null;
    if (state.kind === 'reading') {
        return (
            <p role="status" className="igr:flex igr:items-center igr:gap-2 igr:text-support igr:text-muted-foreground">
                <LoaderCircle className="igr:size-3.5 igr:animate-spin igr:motion-reduce:animate-none" aria-hidden />
                {t('salesQuotes.proposal.reading')}
            </p>
        );
    }
    if (state.kind === 'offered') {
        return (
            <Callout
                tone="brand"
                icon={Sparkles}
                title={t(`salesQuotes.proposal.offered.${state.from}`, { count: state.count })}
                onDismiss={onDismiss}
                action={
                    <Button type="button" size="sm" variant="outline" onClick={onTake}>
                        {t('salesQuotes.proposal.take')}
                    </Button>
                }
            />
        );
    }
    return (
        <Callout tone="brand" icon={Sparkles} title={t(`salesQuotes.proposal.added.${state.from}`, { count: state.count })} onDismiss={onDismiss}>
            {missing > 0 ? t('salesQuotes.proposal.missing', { count: missing }) : t(state.priced ? 'salesQuotes.proposal.check' : 'salesQuotes.proposal.review')}
        </Callout>
    );
}
