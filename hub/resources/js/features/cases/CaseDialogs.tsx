import { ListChecks, Sparkles } from 'lucide-react';
import { type ReactNode, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { InlineFold } from '@/components/ui/fold';
import { Input, Select, Textarea } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate, formatMoney } from '@/lib/format';
import { toast } from '@/stores/toast';
import { useCaseAnswer, useCaseNew } from './api';
import { AttachButton, PickedList, usePickedFiles } from './CaseFiles';
import { businessDay, caseDraft, clearCaseDraft, draftFiles, extendDates, keepCaseDraft, reaches, stepsLeft, tomorrow, toCustomer } from './cases';
import { RouteNote, useCaseAction, WhileWriting } from './CaseWrite';
import { CASE_KINDS, type CaseAbout, type CaseDetail, type CaseKind } from './types';
import { useCaseClock } from './words';

/*
 * Lo que se hace con un caso en una ventana (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.4): resolverlo, darle más tiempo, dejarlo esperando a otra
 * empresa, volver a abrirlo, anularlo y corregir sus datos. Cada una dice qué le llega al cliente antes de hacerlo.
 */

export type CaseDialog = 'resolve' | 'extend' | 'wait' | 'reopen' | 'cancel' | 'edit';

interface DialogProps {
    c: CaseDetail;
    onOpenChange: (open: boolean) => void;
}

/** Solo existe mientras está abierta: cada vez empieza con lo que el caso tiene en ese momento. */
export function CaseDialogs({ c, open, onOpenChange }: DialogProps & { open: CaseDialog | null }) {
    const Box = open !== null ? BOXES[open] : null;
    // Mientras se va, sigue siendo la que era.
    const [last, setLast] = useState<CaseDialog>('resolve');
    if (open !== null && open !== last) setLast(open);
    return (
        <Dialog open={open !== null} onOpenChange={onOpenChange}>
            <DialogContent className={last === 'resolve' || last === 'edit' ? 'igr:max-w-xl' : 'igr:max-w-md'} dirty={last === 'resolve' ? false : undefined}>
                {Box !== null ? <Box c={c} onOpenChange={onOpenChange} /> : null}
            </DialogContent>
        </Dialog>
    );
}

/** El pie: «Cancelar» y la acción. Si alguien cambió el caso mientras tanto, se dice arriba y el botón sigue ahí. */
function Foot({ action, label, disabled = false, tone = 'default', onClose, onRun, children }: { action: ReturnType<typeof useCaseAction>; label: string; disabled?: boolean; tone?: 'default' | 'destructive'; onClose: () => void; onRun: () => void; children?: ReactNode }) {
    const { t } = useTranslation();
    return (
        <DialogFooter>
            {children}
            <Button type="button" variant="ghost" onClick={onClose}>
                {t('common.cancel')}
            </Button>
            <Button type="button" variant={tone} loading={action.busy} disabled={disabled} onClick={onRun}>
                {label}
            </Button>
        </DialogFooter>
    );
}

function Problem({ children }: { children: string | undefined }) {
    return children !== undefined ? <Callout tone="danger">{children}</Callout> : null;
}

/** «Avisarle ahora», diciendo por dónde le llega. Si no hay cómo, no hay nada que elegir: se dice qué falta. */
function TellNow({ c, tell, onChange }: { c: CaseDetail; tell: boolean; onChange: (tell: boolean) => void }) {
    const { t } = useTranslation();
    if (!reaches(c.route)) return <RouteNote c={c} />;
    return (
        <div className="igr:space-y-1">
            <Switch checked={tell} onCheckedChange={onChange} label={t('cases.tellNow', { who: toCustomer(c, t) })} />
            {tell ? <RouteNote c={c} className="igr:pl-14" /> : <p className="igr:pl-14 igr:text-caption igr:text-muted-foreground">{t('cases.tellLater')}</p>}
        </div>
    );
}

/** La política del negocio a la vista, para que todos respondan lo mismo. */
export function CasePolicy({ c }: { c: Pick<CaseDetail, 'policy' | 'kind'> }) {
    const { t } = useTranslation();
    if (c.policy === null || c.kind === 'request' || c.kind === 'suggestion') return null;
    return (
        <InlineFold label={t('cases.policy.title')} className="igr:font-medium">
            <p className="igr:mt-1 igr:font-normal igr:break-words igr:whitespace-pre-line igr:text-muted-foreground">{c.policy}</p>
        </InlineFold>
    );
}

/* --- Resolver --- */

function ResolveBox({ c, onOpenChange }: DialogProps) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const action = useCaseAction(c);
    const [version] = useState(c.version);
    const [text, setText] = useState(() => caseDraft(c.id, 'resolve'));
    const [tell, setTell] = useState(true);
    // Con algo a medias no se pregunta sola: se pide con su botón. Si la pidió la persona y no hubo, se dice.
    const [asked, setAsked] = useState(text === '');
    const [wanted, setWanted] = useState(false);
    const proposal = useCaseAnswer(workspace.id, c.id, version, asked);
    /** Lo que puso la app sin que nadie lo tocara: no es un borrador de la persona. */
    const [put, setPut] = useState<string | null>(null);
    const [seen, setSeen] = useState<unknown>(undefined);
    const picked = usePickedFiles(c.limits, draftFiles(c.id, 'resolve'));
    const done = useRef(false);
    const files = picked.files;
    const offer = proposal.data?.text ?? '';
    const starter = proposal.data?.starter ?? '';
    if (proposal.data !== undefined && seen !== proposal.data) {
        setSeen(proposal.data);
        if (text.trim() === '') {
            const first = offer !== '' ? offer : starter;
            setText(first);
            setPut(first);
        }
    }
    useEffect(() => {
        if (!done.current) keepCaseDraft(c.id, 'resolve', text === put ? '' : text, files);
    }, [c.id, text, put, files]);

    // Con lo que trae escrito («Revisamos lo que nos contaste.») todavía no se ha respondido nada.
    const empty = text.trim() === '' || text.trim() === starter.trim();
    const mine = offer !== '' && text === offer;
    const usesOther = offer !== '' && !mine && seen !== undefined;
    const use = () => {
        const before = text;
        setText(offer);
        setPut(offer);
        if (before.trim() !== '' && before !== starter) toast.undo(t('cases.resolve.replaced'), t('common.undo'), () => setText(before));
    };
    const pending = c.checklist.filter((s) => s.done_at === null);
    const lands = reaches(c.route);
    const send = () =>
        action.run({ do: 'resolve', answer: text.trim(), files, tell: tell && lands }, () => {
            done.current = true;
            clearCaseDraft(c.id, 'resolve');
            toast.success(t('cases.resolve.done', { number: c.number }), lands && tell ? t('cases.resolve.doneTold', { who: toCustomer(c, t) }) : undefined);
            onOpenChange(false);
        });
    return (
        <>
            <DialogHeader>
                <DialogTitle>{t('cases.resolve.title', { number: c.number })}</DialogTitle>
                <DialogDescription>{t('cases.resolve.help')}</DialogDescription>
            </DialogHeader>
            <div className="igr:space-y-4">
                <WhileWriting c={c} news={action.news} stopped={action.stopped} />
                {pending.length > 0 ? (
                    <Callout tone="warning" icon={ListChecks} title={t('cases.resolve.steps', { count: stepsLeft(c.checklist) })}>
                        {pending.map((s) => s.label).join(' · ')}
                    </Callout>
                ) : null}
                <Field label={t('cases.resolve.answer')} hint={proposal.isFetching || mine ? undefined : t(empty && text !== '' ? 'cases.resolve.unfinished' : 'cases.resolve.hint')}>
                    {(field) => (
                        <Textarea
                            {...field}
                            rows={7}
                            maxLength={10_000}
                            value={text}
                            placeholder={proposal.isFetching ? t('cases.resolve.writing') : t('cases.resolve.placeholder')}
                            className="igr:max-h-[45vh] igr:min-h-36 igr:[field-sizing:content]"
                            onChange={(e) => setText(e.target.value)}
                            {...picked.drop}
                        />
                    )}
                </Field>
                <div className="igr:-mt-1.5 igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1">
                    <AttachButton picked={picked} disabled={picked.full} className="igr:-ml-2.5">
                        {t('cases.files.attach')}
                    </AttachButton>
                    {proposal.isFetching ? (
                        <p role="status" className="igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:text-ai">
                            <Sparkles className="igr:size-3.5 igr:animate-pulse" aria-hidden />
                            {t('cases.resolve.writing')}
                        </p>
                    ) : mine ? (
                        <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:text-ai">
                            <Sparkles className="igr:size-3.5" aria-hidden />
                            {t('cases.resolve.proposed')}
                        </p>
                    ) : usesOther || !asked ? (
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            className="igr:text-ai igr:hover:text-ai"
                            onClick={() => {
                                if (asked) return use();
                                setAsked(true);
                                setWanted(true);
                            }}
                        >
                            <Sparkles aria-hidden />
                            {t(asked ? 'cases.resolve.use' : 'cases.resolve.ask')}
                        </Button>
                    ) : wanted ? (
                        <p role="status" className="igr:text-caption igr:text-muted-foreground">
                            {t('cases.resolve.none')}
                        </p>
                    ) : null}
                </div>
                <PickedList picked={picked} />
                <CasePolicy c={c} />
                <TellNow c={c} tell={tell} onChange={setTell} />
                <Problem>{action.problem}</Problem>
            </div>
            <Foot action={action} label={t(action.stopped ? 'cases.resolve.anyway' : 'cases.resolve.confirm')} disabled={empty || picked.busy} onClose={() => onOpenChange(false)} onRun={send} />
        </>
    );
}

/* --- Más tiempo --- */

function ExtendBox({ c, onOpenChange }: DialogProps) {
    const { t } = useTranslation();
    const clock = useCaseClock();
    const action = useCaseAction(c);
    const [dates] = useState(() => extendDates(c.due_on, businessDay(clock)));
    const [until, setUntil] = useState(dates.value);
    const [reason, setReason] = useState('');
    const good = until >= dates.min && until <= dates.max;
    return (
        <>
            <DialogHeader>
                <DialogTitle>{t('cases.extend.title')}</DialogTitle>
                <DialogDescription>{t('cases.extend.help')}</DialogDescription>
            </DialogHeader>
            <div className="igr:space-y-4">
                <WhileWriting c={c} news={action.news} stopped={action.stopped} />
                <Field label={t('cases.extend.until')} error={until !== '' && !good ? t('cases.extend.range') : undefined}>
                    {(field) => <Input {...field} type="date" min={dates.min} max={dates.max} value={until} onChange={(e) => setUntil(e.target.value)} />}
                </Field>
                <Field label={t('cases.extend.reason')} hint={t('cases.extend.reasonHint')}>
                    {(field) => <Textarea {...field} rows={3} maxLength={2000} value={reason} placeholder={t('cases.extend.placeholder')} onChange={(e) => setReason(e.target.value)} />}
                </Field>
                <RouteNote c={c} />
                <Problem>{action.problem}</Problem>
            </div>
            <Foot
                action={action}
                label={t(reaches(c.route) ? 'cases.extend.confirm' : 'cases.extend.confirmQuiet')}
                disabled={!good || reason.trim() === ''}
                onClose={() => onOpenChange(false)}
                onRun={() =>
                    action.run({ do: 'extend', until, reason: reason.trim() }, () => {
                        toast.success(t('cases.extend.done'));
                        onOpenChange(false);
                    })
                }
            />
        </>
    );
}

/* --- Esperar a otra empresa --- */

function WaitBox({ c, onOpenChange }: DialogProps) {
    const { t } = useTranslation();
    const clock = useCaseClock();
    const action = useCaseAction(c);
    const [min] = useState(() => tomorrow(businessDay(clock)));
    const [day, setDay] = useState(c.check_on !== null && c.check_on >= min ? c.check_on : '');
    return (
        <>
            <DialogHeader>
                <DialogTitle>{t('cases.wait.title')}</DialogTitle>
                <DialogDescription>{t('cases.wait.help')}</DialogDescription>
            </DialogHeader>
            <div className="igr:space-y-4">
                <WhileWriting c={c} news={action.news} stopped={action.stopped} />
                <Field label={t('cases.wait.day')} optional hint={t('cases.wait.dayHint')} error={day !== '' && day < min ? t('cases.wait.past') : undefined}>
                    {(field) => <Input {...field} type="date" min={min} value={day} onChange={(e) => setDay(e.target.value)} />}
                </Field>
                <Problem>{action.problem}</Problem>
            </div>
            <Foot
                action={action}
                label={t('cases.wait.confirm')}
                disabled={day !== '' && day < min}
                onClose={() => onOpenChange(false)}
                onRun={() => action.run({ do: 'wait', on: 'other', check_on: day === '' ? null : day }, () => onOpenChange(false))}
            />
        </>
    );
}

/* --- Volver a abrirlo --- */

function ReopenBox({ c, onOpenChange }: DialogProps) {
    const { t } = useTranslation();
    const action = useCaseAction(c);
    const [text, setText] = useState('');
    const [tell, setTell] = useState(true);
    return (
        <>
            <DialogHeader>
                <DialogTitle>{t('cases.reopen.title', { number: c.number })}</DialogTitle>
                <DialogDescription>{t('cases.reopen.help', { count: c.days })}</DialogDescription>
            </DialogHeader>
            <div className="igr:space-y-4">
                <WhileWriting c={c} news={action.news} stopped={action.stopped} />
                <Field label={t('cases.reopen.why')} optional hint={t('cases.reopen.whyHint')}>
                    {(field) => <Textarea {...field} rows={3} maxLength={2000} value={text} placeholder={t('cases.reopen.placeholder')} onChange={(e) => setText(e.target.value)} />}
                </Field>
                <TellNow c={c} tell={tell} onChange={setTell} />
                <Problem>{action.problem}</Problem>
            </div>
            <Foot
                action={action}
                label={t('cases.reopen.confirm')}
                onClose={() => onOpenChange(false)}
                onRun={() =>
                    action.run({ do: 'reopen', body: text.trim(), tell: tell && reaches(c.route) }, () => {
                        toast.success(t('cases.reopen.done', { number: c.number }));
                        onOpenChange(false);
                    })
                }
            />
        </>
    );
}

/* --- Anularlo --- */

function CancelBox({ c, onOpenChange }: DialogProps) {
    const { t } = useTranslation();
    const action = useCaseAction(c);
    const [reason, setReason] = useState('');
    // A quien se le contó que se abrió, se le cuenta que se anuló.
    const [tell, setTell] = useState(() => c.history.some((e) => e.sent !== null && !['page', 'failed'].includes(e.sent.state)));
    return (
        <>
            <DialogHeader>
                <DialogTitle>{t('cases.cancel.title', { number: c.number })}</DialogTitle>
                <DialogDescription>{t('cases.cancel.help')}</DialogDescription>
            </DialogHeader>
            <div className="igr:space-y-4">
                <WhileWriting c={c} news={action.news} stopped={action.stopped} />
                <Field label={t('cases.cancel.reason')} hint={t('cases.cancel.reasonHint')}>
                    {(field) => <Textarea {...field} rows={2} maxLength={2000} value={reason} placeholder={t('cases.cancel.placeholder')} onChange={(e) => setReason(e.target.value)} />}
                </Field>
                <TellNow c={c} tell={tell} onChange={setTell} />
                <Problem>{action.problem}</Problem>
            </div>
            <Foot
                action={action}
                label={t('cases.cancel.confirm')}
                tone="destructive"
                disabled={reason.trim() === ''}
                onClose={() => onOpenChange(false)}
                onRun={() =>
                    action.run({ do: 'cancel', reason: reason.trim(), tell: tell && reaches(c.route) }, () => {
                        toast.success(t('cases.cancel.done', { number: c.number }));
                        onOpenChange(false);
                    })
                }
            />
        </>
    );
}

/* --- Corregir los datos --- */

/** «Pedido 2210 · $ 185.000 · 15 dic» o «Limpieza facial · 3 ene». */
export function useAboutText(): (a: CaseAbout) => string {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (a) =>
        a.type === 'order'
            ? [t('cases.about.orderNumber', { number: a.number }), formatMoney(a.total, a.currency, workspace.locale), a.at !== null ? formatDate(a.at, workspace.locale, workspace.timezone) : null].filter(Boolean).join(' · ')
            : [a.service !== '' ? a.service : t('cases.about.appointment'), formatDate(a.at, workspace.locale, workspace.timezone)].join(' · ');
}

/** De qué pedido o de qué cita habla, entre los de esa persona. Vale `order:…`, `appointment:…` o vacío. */
export function AboutSelect({ options, value, onChange }: { options: CaseAbout[]; value: string; onChange: (value: string) => void }) {
    const { t } = useTranslation();
    const text = useAboutText();
    const orders = options.filter((o) => o.type === 'order');
    const appointments = options.filter((o) => o.type === 'appointment');
    const group = (items: CaseAbout[]) =>
        items.map((o) => (
            <option key={o.id} value={`${o.type}:${o.id}`}>
                {text(o)}
            </option>
        ));
    const both = orders.length > 0 && appointments.length > 0;
    return (
        <Field label={t(`cases.about.which.${both ? 'both' : orders.length > 0 ? 'order' : 'appointment'}`)}>
            {(field) => (
                <Select {...field} value={value} onChange={(e) => onChange(e.target.value)}>
                    <option value="">{t('cases.about.none')}</option>
                    {both ? (
                        <>
                            <optgroup label={t('cases.about.orders')}>{group(orders)}</optgroup>
                            <optgroup label={t('cases.about.appointments')}>{group(appointments)}</optgroup>
                        </>
                    ) : (
                        group(options)
                    )}
                </Select>
            )}
        </Field>
    );
}

export const aboutValue = (a: CaseAbout | null): string => (a === null ? '' : `${a.type}:${a.id}`);

/** Lo que se le manda al hub: uno de los dos, o ninguno. */
export function aboutIds(value: string): { order: string | null; appointment: string | null } {
    const [type, id = ''] = value.split(':');
    return { order: type === 'order' ? id : null, appointment: type === 'appointment' ? id : null };
}

function EditBox({ c, onOpenChange }: DialogProps) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const action = useCaseAction(c);
    const [kind, setKind] = useState<CaseKind>(c.kind);
    const [subject, setSubject] = useState(c.subject ?? '');
    const [what, setWhat] = useState(c.what);
    const [about, setAbout] = useState(aboutValue(c.about));
    const [reference, setReference] = useState(c.reference ?? '');
    // Los pedidos y las citas de esa persona, y los tipos que usa el negocio.
    const theirs = useCaseNew(workspace.id, c.contact !== null ? { contact: c.contact.id } : null);
    const list: CaseAbout[] = [...(theirs.data?.orders ?? []), ...(theirs.data?.appointments ?? [])];
    const options = c.about !== null && !list.some((o) => o.id === c.about?.id) ? [c.about, ...list] : list;
    const used = theirs.data?.kinds.map((k) => k.key);
    const kinds = CASE_KINDS.filter((k) => k === c.kind || used === undefined || used.includes(k));
    const values = {
        ...(kind !== c.kind ? { kind } : {}),
        ...(subject.trim() !== (c.subject ?? '') ? { subject: subject.trim() || null } : {}),
        ...(!c.theirs && what.trim() !== c.what ? { what: what.trim() } : {}),
        ...(about !== aboutValue(c.about) ? aboutIds(about) : {}),
        ...(reference.trim() !== (c.reference ?? '') ? { reference: reference.trim() || null } : {}),
    };
    const nothing = Object.keys(values).length === 0;
    return (
        <>
            <DialogHeader>
                <DialogTitle>{t('cases.edit.title')}</DialogTitle>
                <DialogDescription>{t('cases.edit.help')}</DialogDescription>
            </DialogHeader>
            <div className="igr:space-y-4">
                <WhileWriting c={c} news={action.news} stopped={action.stopped} />
                <Field label={t('cases.new.kind')} hint={kind !== c.kind ? t('cases.edit.kindHint') : undefined}>
                    {(field) => (
                        <Select {...field} value={kind} onChange={(e) => setKind(e.target.value as CaseKind)}>
                            {kinds.map((k) => (
                                <option key={k} value={k}>
                                    {t(`cases.kinds.${k}`)}
                                </option>
                            ))}
                        </Select>
                    )}
                </Field>
                <Field label={t('cases.new.subject')} optional hint={t('cases.new.subjectHint')}>
                    {(field) => <Input {...field} value={subject} maxLength={160} onChange={(e) => setSubject(e.target.value)} />}
                </Field>
                <Field label={t('cases.new.what')} hint={t(c.theirs ? 'cases.edit.theirs' : c.via === 'agent' ? 'cases.edit.whatHint' : 'cases.new.whatHint')}>
                    {(field) => <Textarea {...field} rows={5} value={what} maxLength={10_000} readOnly={c.theirs} className={c.theirs ? 'igr:bg-muted/50 igr:text-muted-foreground' : undefined} onChange={(e) => setWhat(e.target.value)} />}
                </Field>
                {options.length > 0 ? <AboutSelect options={options} value={about} onChange={setAbout} /> : null}
                <Field label={t('cases.new.reference')} optional hint={t('cases.new.referenceHint')}>
                    {(field) => <Input {...field} value={reference} maxLength={60} onChange={(e) => setReference(e.target.value)} />}
                </Field>
                <Problem>{action.problem}</Problem>
            </div>
            <Foot
                action={action}
                label={t('common.save')}
                disabled={nothing || (!c.theirs && what.trim() === '')}
                onClose={() => onOpenChange(false)}
                onRun={() =>
                    action.run({ do: 'edit', values }, () => {
                        toast.success(t('cases.edit.done'));
                        onOpenChange(false);
                    })
                }
            />
        </>
    );
}

const BOXES: Record<CaseDialog, (props: DialogProps) => ReactNode> = { resolve: ResolveBox, extend: ExtendBox, wait: WaitBox, reopen: ReopenBox, cancel: CancelBox, edit: EditBox };
