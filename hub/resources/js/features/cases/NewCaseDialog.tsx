import { Check, FileText, Link2, Mic, Sparkles, Video } from 'lucide-react';
import { type ReactNode, type SyntheticEvent, useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useMe } from '@/api/queries';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { InlineFold } from '@/components/ui/fold';
import { Input, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { TOUCH_TALL } from '@/components/ui/touch';
import { ContactPicker, type ContactHit } from '@/features/contacts/ContactPicker';
import { useRadioGroup } from '@/hooks/useRadioGroup';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { newClientId } from '@/lib/attempts';
import { cn } from '@/lib/cn';
import { serverProblems } from '@/lib/forms';
import { blockedByError } from '@/lib/staleQuery';
import { useToasts } from '@/stores/toast';
import { chatFileUrl, useCaseDates, useCaseIntake, useCaseNew, useOpenCase, type CaseFrom } from './api';
import { AboutSelect, aboutIds } from './CaseDialogs';
import { AttachButton, PickedList, usePickedFiles } from './CaseFiles';
import { caseDay, localMinute, mentioned, momentText, reaches, toCustomer } from './cases';
import { RouteNote } from './CaseWrite';
import { useCasePeople, useCaseTeams } from './people';
import type { CaseBrief, CaseChatFile, CaseDetail, CaseKind, CaseNew } from './types';
import { CaseStatusBadge, KIND_ICONS, useCaseClock } from './words';

export interface NewCaseProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** El chat o la persona desde donde se abre. Sin esto, primero se busca a la persona (llamó, o fue al local). */
    from?: CaseFrom;
    /** El que ya se cerró, si este es por lo mismo. */
    parent?: { id: string; number: number };
    onOpened?: (made: CaseDetail) => void;
    /** Ver uno que ya tiene: casi siempre es mejor seguir ese que abrir otro. */
    onSee?: (id: string) => void;
}

/**
 * «Abrir un caso» (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.3): de qué es, qué pasó y **el mensaje que le llega al cliente**, tal como sale. En un
 * chat, la IA propone lo primero con lo que se habló y sus fotos ya vienen marcadas; sin IA, está el último mensaje.
 */
export function NewCaseDialog({ open, onOpenChange, ...props }: NewCaseProps) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:max-w-xl igr:md:max-w-3xl" onOpenAutoFocus={props.from !== undefined ? focusItself : undefined}>
                {open ? <Start {...props} onClose={() => onOpenChange(false)} /> : null}
            </DialogContent>
        </Dialog>
    );
}

/** Mientras llega lo de la persona no hay nada que tocar: el foco queda en la ventana y no en la X. */
function focusItself(e: Event) {
    e.preventDefault();
    if (e.currentTarget instanceof HTMLElement) e.currentTarget.focus();
}

type StartProps = Omit<NewCaseProps, 'open' | 'onOpenChange'> & { onClose: () => void };

function Start({ from, parent, onOpened, onSee, onClose }: StartProps) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [person, setPerson] = useState<ContactHit | null>(null);
    const picker = useId();
    const source: CaseFrom | null = from ?? (person !== null ? { contact: person.id } : null);
    const fresh = useCaseNew(workspace.id, source);
    const canAdd = workspace.abilities.includes('editContacts') || workspace.abilities.includes('useLeads');
    const known = from !== undefined ? fresh.data?.contact : undefined;
    return (
        <>
            <DialogHeader>
                <DialogTitle>{t('cases.new.open')}</DialogTitle>
                <DialogDescription>
                    {parent !== undefined ? t('cases.new.follows', { number: parent.number }) : known !== undefined ? [known.name, known.phone].filter((x, i, all) => x && all.indexOf(x) === i).join(' · ') : t('cases.new.help')}
                </DialogDescription>
            </DialogHeader>
            {from === undefined ? (
                <div className="igr:mb-4 igr:space-y-1.5">
                    <Label htmlFor={picker}>{t('cases.new.who')}</Label>
                    <ContactPicker id={picker} value={person} onChange={setPerson} canAdd={canAdd} />
                </div>
            ) : null}
            {source === null ? (
                <DialogFooter>
                    <Button type="button" variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                </DialogFooter>
            ) : blockedByError(fresh) ? (
                <ErrorState error={fresh.error} onRetry={() => void fresh.refetch()} />
            ) : fresh.data === undefined ? (
                <div className="igr:space-y-4" aria-busy>
                    <Skeleton className="igr:h-20" />
                    <Skeleton className="igr:h-28" />
                    <Skeleton className="igr:h-24" />
                </div>
            ) : (
                <Form key={fresh.data.contact.id} data={fresh.data} source={source} parent={parent} onOpened={onOpened} onSee={onSee} onClose={onClose} />
            )}
        </>
    );
}

const FIELDS = ['kind', 'what', 'subject', 'reference', 'received', 'files'] as const;

function Form({ data, source, parent, onOpened, onSee, onClose }: StartProps & { data: CaseNew; source: CaseFrom }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const clock = useCaseClock();
    const make = useOpenCase(workspace.id);
    // Uno por ventana: si la red falló y se vuelve a tocar «Abrir», el hub contesta el que ya se abrió.
    const [clientId] = useState(newClientId);
    const [kind, setKind] = useState<CaseKind | null>(data.kinds.length === 1 ? (data.kinds[0]?.key ?? null) : null);
    const intake = useCaseIntake(workspace.id, source, data.ai && parent === undefined);
    const reading = intake.isFetching;
    // Lo que escribió la persona del equipo manda: la propuesta que llega después no lo pisa.
    const [what, setWhat] = useState(data.ai && parent === undefined ? '' : parent === undefined ? (data.text ?? '') : '');
    const [typed, setTyped] = useState(false);
    const [proposed, setProposed] = useState<string | null>(null);
    const [subject, setSubject] = useState('');
    const [about, setAbout] = useState(() => (parent === undefined ? mentioned(data.text ?? '', data.orders) : ''));
    const [reference, setReference] = useState('');
    const [received, setReceived] = useState(data.said_at ?? '');
    const [owner, setOwner] = useState('');
    const [tell, setTell] = useState(true);
    const [chosen, setChosen] = useState(() => data.files.filter((f) => f.chosen).map((f) => f.id));
    const [tried, setTried] = useState(false);
    const [read, setRead] = useState(false);
    if (data.ai && parent === undefined && !read && !reading && intake.isFetched) {
        setRead(true);
        const found = intake.data ?? null;
        if (!typed) {
            setWhat(found?.what ?? data.text ?? '');
            setProposed(found?.what ?? null);
        }
        if (found !== null) {
            if (kind === null && found.kind !== null && data.kinds.some((k) => k.key === found.kind)) setKind(found.kind);
            if (subject === '') setSubject(found.subject);
            if (found.order !== null && data.orders.some((o) => o.id === found.order)) setAbout((was) => (was === '' ? `order:${found.order}` : was));
        }
    }

    const dates = useCaseDates(workspace.id, source, received === (data.said_at ?? '') ? null : received);
    const kinds = dates.data?.kinds ?? data.kinds;
    const route = dates.data?.route ?? data.route;
    const option = kinds.find((k) => k.key === kind);
    // Si todos dan la misma fecha, el mensaje es el mismo y se ve desde el principio.
    const message = option?.message ?? (new Set(kinds.map((k) => k.message)).size === 1 ? (kinds[0]?.message ?? null) : null);
    const fromChat = data.files.filter((f) => chosen.includes(f.id));
    const picked = usePickedFiles(
        data.limits,
        [],
        fromChat.map((f) => ({ name: f.name ?? '', type: f.mime ?? '', size: 0 })),
    );
    const problems = serverProblems(make.error, FIELDS, t('errors.generic'));
    const wrongDate = serverProblems(dates.error, ['received'], t('errors.generic'));
    const empty = what.trim() === '';
    const lands = reaches(route);
    const who = toCustomer({ contact: { name: data.contact.name } }, t);
    const options = [...data.orders, ...data.appointments];

    const save = (e: SyntheticEvent) => {
        e.preventDefault();
        setTried(true);
        if (kind === null || empty || picked.busy) return;
        const { order, appointment } = aboutIds(about);
        const [to, whom] = owner.split(':');
        make.mutate(
            {
                from: source,
                files: picked.files,
                values: {
                    kind,
                    what: what.trim(),
                    tell: tell && lands,
                    client_id: clientId,
                    ...(subject.trim() !== '' ? { subject: subject.trim() } : {}),
                    ...(order !== null ? { order } : {}),
                    ...(appointment !== null ? { appointment } : {}),
                    ...(reference.trim() !== '' ? { reference: reference.trim() } : {}),
                    ...(received !== '' ? { received } : {}),
                    ...(to === 'owner' ? { owner: whom } : {}),
                    ...(to === 'team' ? { team: whom } : {}),
                    ...(parent !== undefined ? { parent: parent.id } : {}),
                    ...(chosen.length > 0 ? { attachments: chosen } : {}),
                },
            },
            {
                onSuccess: (made) => {
                    onClose();
                    onOpened?.(made);
                    // Si no se abre solo (en el chat se sigue conversando), el aviso trae cómo verlo.
                    useToasts.getState().push({
                        title: t('cases.new.done', { number: made.number }),
                        description: tell && lands ? t('cases.new.doneTold', { who }) : undefined,
                        tone: 'success',
                        action: onOpened === undefined && onSee !== undefined ? { label: t('cases.new.see'), onClick: () => onSee(made.id) } : undefined,
                    });
                },
            },
        );
    };

    return (
        <form onSubmit={save} noValidate>
            <div className="igr:space-y-4">
                <Already data={data} parent={parent} onSee={onSee} onClose={onClose} />
                {/* En el computador el mensaje va a un lado, a la vista mientras se escribe; en el celular, al final, sobre el botón que lo manda. */}
                <div className="igr:grid igr:items-start igr:gap-x-6 igr:gap-y-4 igr:md:grid-cols-[minmax(0,1fr)_17rem]">
                    <div className="igr:min-w-0 igr:space-y-4">
                        <Kinds value={kind} kinds={kinds.map((k) => k.key)} onChange={setKind} error={tried && kind === null ? t('cases.new.kindMissing') : problems.field.kind}>
                            {option !== undefined ? (
                                <>
                                    {t(`cases.kindHelp.${option.key}`)} {t('cases.new.due', { day: caseDay(option.due_on, clock) })}
                                    {received !== '' ? ` ${t('cases.new.since', { day: caseDay(received.slice(0, 10), clock) })}` : ''}
                                </>
                            ) : null}
                        </Kinds>
                        <Field label={t('cases.new.what')} error={tried && empty && !reading ? t('cases.new.whatMissing') : problems.field.what} hint={what !== '' && what === proposed ? undefined : t('cases.new.whatHint')}>
                            {(field) => (
                                <Textarea
                                    {...field}
                                    rows={4}
                                    maxLength={10_000}
                                    value={what}
                                    placeholder={reading ? t('cases.new.reading') : t('cases.new.whatPlaceholder')}
                                    className="igr:max-h-60 igr:min-h-24 igr:[field-sizing:content]"
                                    onChange={(e) => {
                                        setTyped(true);
                                        setWhat(e.target.value);
                                    }}
                                    {...picked.drop}
                                />
                            )}
                        </Field>
                        {reading || (what !== '' && what === proposed) ? (
                            <p role="status" className="igr:-mt-2.5 igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:text-ai">
                                <Sparkles className={cn('igr:size-3.5', reading && 'igr:animate-pulse')} aria-hidden />
                                {t(reading ? 'cases.new.reading' : 'cases.new.proposed')}
                            </p>
                        ) : null}
                        <div className="igr:space-y-2">
                            {data.files.length > 0 ? <ChatFiles files={data.files} chosen={chosen} full={picked.full} onChange={setChosen} /> : null}
                            <PickedList picked={picked} />
                            <AttachButton picked={picked} disabled={picked.full} className="igr:-ml-2.5">
                                {t(data.files.length > 0 ? 'cases.files.more' : 'cases.files.attach')}
                            </AttachButton>
                            {/* Lo escrito es para el equipo; los archivos, no. */}
                            {picked.files.length > 0 ? <p className="igr:text-caption igr:text-muted-foreground">{t('cases.new.filesSeen')}</p> : null}
                            <FieldError message={problems.field.files} />
                        </div>
                        {options.length > 0 ? <AboutSelect options={options} value={about} onChange={setAbout} /> : null}
                        <InlineFold label={t('cases.new.more')} defaultOpen={problems.field.subject !== undefined || problems.field.reference !== undefined || problems.field.received !== undefined}>
                            <div className="igr:mt-3 igr:space-y-4">
                                <Field label={t('cases.new.subject')} optional hint={t('cases.new.subjectHint')} error={problems.field.subject}>
                                    {(field) => <Input {...field} value={subject} maxLength={160} onChange={(e) => setSubject(e.target.value)} />}
                                </Field>
                                <div className="igr:grid igr:gap-4 igr:sm:grid-cols-2">
                                    <Field label={t('cases.new.received')} optional hint={t('cases.new.receivedHint')} error={wrongDate.field.received ?? wrongDate.general ?? problems.field.received}>
                                        {(field) => <Input {...field} type="datetime-local" max={localMinute(clock)} value={received} onChange={(e) => setReceived(e.target.value)} />}
                                    </Field>
                                    <Field label={t('cases.new.reference')} optional hint={t('cases.new.referenceHint')} error={problems.field.reference}>
                                        {(field) => <Input {...field} value={reference} maxLength={60} onChange={(e) => setReference(e.target.value)} />}
                                    </Field>
                                </div>
                                <OwnerField data={data} value={owner} onChange={setOwner} />
                            </div>
                        </InlineFold>
                    </div>
                    <Preview message={message} tell={tell} onTell={setTell} who={who} lands={lands}>
                        <RouteNote c={{ route, link: null, contact: { id: data.contact.id, name: data.contact.name, phone: data.contact.phone, can_open: true }, email: null }} stays={t('cases.new.untold')} />
                    </Preview>
                </div>
                {problems.general !== undefined ? <Callout tone="danger">{problems.general}</Callout> : null}
            </div>
            <DialogFooter>
                <Button type="button" variant="ghost" onClick={onClose}>
                    {t('common.cancel')}
                </Button>
                <Button type="submit" loading={make.isPending} disabled={picked.busy}>
                    {tell && lands ? t('cases.new.saveTell', { who }) : t('cases.new.save')}
                </Button>
            </DialogFooter>
        </form>
    );
}

/** Ya tiene uno abierto, o uno que se respondió hace poco y se puede volver a abrir. */
function Already({ data, parent, onSee, onClose }: { data: CaseNew; parent: NewCaseProps['parent']; onSee: NewCaseProps['onSee']; onClose: () => void }) {
    const { t } = useTranslation();
    const line = (c: CaseBrief, solved: boolean) => (
        <li key={c.number} className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
            <span className="igr:min-w-0 igr:text-foreground">
                {t('cases.number', { number: c.number })} · {t(`cases.kinds.${c.kind}`)}
            </span>
            <CaseStatusBadge c={c} />
            {c.id !== null && onSee !== undefined ? (
                <Button
                    type="button"
                    variant="link"
                    size="sm"
                    className="igr:h-auto igr:p-0"
                    onClick={() => {
                        const id = c.id;
                        onClose();
                        if (id !== null) onSee(id);
                    }}
                >
                    {t(solved ? 'cases.new.seeReopen' : 'cases.new.see')}
                </Button>
            ) : null}
        </li>
    );
    const solved = data.solved.filter((c) => c.number !== parent?.number);
    if (data.open.length === 0 && solved.length === 0) return null;
    return (
        <Callout tone="info" title={data.open.length > 0 ? t('cases.new.already', { count: data.open.length }) : t('cases.new.recent')}>
            <ul className="igr:mt-1 igr:space-y-1">
                {data.open.map((c) => line(c, false))}
                {data.open.length === 0 ? solved.map((c) => line(c, true)) : null}
            </ul>
        </Callout>
    );
}

function Kinds({ value, kinds, onChange, error, children }: { value: CaseKind | null; kinds: CaseKind[]; onChange: (kind: CaseKind) => void; error: string | undefined; children: ReactNode }) {
    const { t } = useTranslation();
    const id = useId();
    const radios = useRadioGroup({ value, options: kinds, onChange });
    return (
        <div className="igr:space-y-1.5">
            <p id={id} className="igr:text-support igr:font-medium">
                {t('cases.new.kind')}
            </p>
            <div {...radios.group} aria-labelledby={id} aria-describedby={`${id}-help`} className="igr:flex igr:flex-wrap igr:gap-1.5">
                {kinds.map((k) => {
                    const Icon = KIND_ICONS[k];
                    return (
                        <button
                            key={k}
                            {...radios.option(k)}
                            className={cn(
                                'igr:inline-flex igr:h-8 igr:items-center igr:gap-1.5 igr:rounded-full igr:border igr:px-3 igr:text-support igr:font-medium igr:transition-colors igr:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                                TOUCH_TALL,
                                value === k ? 'igr:border-primary/35 igr:bg-brand-soft igr:text-brand-soft-foreground' : 'igr:bg-card igr:text-muted-foreground igr:hover:bg-accent igr:hover:text-foreground',
                            )}
                        >
                            <Icon className="igr:size-3.5 igr:shrink-0" aria-hidden />
                            {t(`cases.kinds.${k}`)}
                        </button>
                    );
                })}
            </div>
            <FieldError message={error} htmlFor={id} />
            <p id={`${id}-help`} className="igr:text-caption igr:text-muted-foreground">
                {children ?? t('cases.new.kindHint')}
            </p>
        </div>
    );
}

const FILE_ICONS: Record<string, typeof FileText> = { audio: Mic, video: Video };

/** Lo que mandó en el chat, para llevarlo al caso: las fotos ya vienen marcadas. */
function ChatFiles({ files, chosen, full, onChange }: { files: CaseChatFile[]; chosen: string[]; full: boolean; onChange: (ids: string[]) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const clock = useCaseClock();
    const title = useId();
    return (
        <div className="igr:space-y-1.5">
            <p id={title} className="igr:text-support igr:font-medium">
                {t('cases.files.fromChat')}
            </p>
            <ul aria-labelledby={title} className="igr:flex igr:flex-wrap igr:gap-2">
                {files.map((f) => {
                    const on = chosen.includes(f.id);
                    const Icon = FILE_ICONS[f.kind] ?? FileText;
                    return (
                        <li key={f.id}>
                            <label
                                className={cn(
                                    'igr:relative igr:flex igr:size-16 igr:cursor-pointer igr:items-center igr:justify-center igr:overflow-hidden igr:rounded-lg igr:border igr:bg-muted igr:transition-[box-shadow,opacity] igr:has-[:focus-visible]:ring-2 igr:has-[:focus-visible]:ring-ring igr:has-[:focus-visible]:ring-offset-2 igr:has-[:focus-visible]:ring-offset-background',
                                    on ? 'igr:border-primary igr:ring-1 igr:ring-primary' : 'igr:opacity-60 igr:hover:opacity-100',
                                    !on && full && 'igr:cursor-not-allowed',
                                )}
                                title={f.name ?? undefined}
                            >
                                <input
                                    type="checkbox"
                                    className="igr:sr-only"
                                    checked={on}
                                    disabled={!on && full}
                                    onChange={() => onChange(on ? chosen.filter((x) => x !== f.id) : [...chosen, f.id])}
                                    aria-label={t(`cases.files.of.${f.kind === 'image' || f.kind === 'audio' || f.kind === 'video' ? f.kind : 'file'}`, { when: f.at !== null ? momentText(f.at, clock) : '', name: f.name ?? '' })}
                                />
                                {f.kind === 'image' ? <img src={chatFileUrl(workspace.id, f.id)} alt="" loading="lazy" className="igr:size-full igr:object-cover" /> : <Icon className="igr:size-5 igr:text-muted-foreground" aria-hidden />}
                                <span aria-hidden className={cn('igr:absolute igr:top-1 igr:right-1 igr:flex igr:size-4.5 igr:items-center igr:justify-center igr:rounded-full igr:border igr:shadow-xs', on ? 'igr:border-primary igr:bg-primary igr:text-primary-foreground' : 'igr:bg-card')}>
                                    {on ? <Check className="igr:size-3" strokeWidth={3} /> : null}
                                </span>
                            </label>
                        </li>
                    );
                })}
            </ul>
        </div>
    );
}

/** Quién lo atiende. Sin elegir, el de los ajustes o quien lo abre. */
function OwnerField({ data, value, onChange }: { data: CaseNew; value: string; onChange: (value: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const seesAll = useCan('viewAllContacts');
    const me = useMe().data?.user.id;
    const agents = useCasePeople(workspace.id);
    const teams = useCaseTeams(workspace.id);
    const usual = data.owner?.name ?? data.team?.name ?? null;
    const people = (agents.data?.data ?? []).filter((a) => a.id !== data.owner?.id && (seesAll || a.id === me));
    const groups = (teams.data?.data ?? []).filter((g) => g.id !== data.team?.id);
    return (
        <Field label={t('cases.cols.owner')}>
            {(field) => (
                <Select {...field} value={value} onChange={(e) => onChange(e.target.value)}>
                    <option value="">{usual ?? t('cases.unassigned')}</option>
                    {people.length > 0 ? (
                        <optgroup label={t('cases.owner.people')}>
                            {people.map((a) => (
                                <option key={a.id} value={`owner:${a.id}`}>
                                    {a.name}
                                </option>
                            ))}
                        </optgroup>
                    ) : null}
                    {groups.length > 0 ? (
                        <optgroup label={t('cases.owner.teams')}>
                            {groups.map((g) => (
                                <option key={g.id} value={`team:${g.id}`}>
                                    {g.name}
                                </option>
                            ))}
                        </optgroup>
                    ) : null}
                </Select>
            )}
        </Field>
    );
}

/** El mensaje, tal como le va a llegar. `message` null: la fecha depende de qué es. Si no hay por dónde mandárselo, por qué y qué se puede hacer. */
function Preview({ message, tell, onTell, who, lands, children }: { message: string | null; tell: boolean; onTell: (tell: boolean) => void; who: string; lands: boolean; children: ReactNode }) {
    const { t } = useTranslation();
    if (!lands) return <div className="igr:rounded-xl igr:border igr:border-warning-line igr:bg-warning-soft igr:px-3.5 igr:py-3">{children}</div>;
    const parts = message?.split('{enlace}') ?? [];
    return (
        <div className="igr:space-y-2.5 igr:rounded-xl igr:border igr:bg-muted/50 igr:p-3.5">
            <Switch checked={tell} onCheckedChange={onTell} label={t('cases.new.tell', { who })} />
            {!tell ? (
                <p className="igr:text-caption igr:text-muted-foreground">{t('cases.new.untold')}</p>
            ) : message === null ? (
                <p className="igr:text-caption igr:text-muted-foreground">{t('cases.new.messageLater')}</p>
            ) : (
                <>
                    <p className="igr:rounded-2xl igr:rounded-tl-md igr:border igr:bg-card igr:px-3.5 igr:py-2.5 igr:text-support igr:break-words igr:whitespace-pre-line igr:shadow-xs">
                        {parts.map((part, i) => (
                            <span key={i}>
                                {part}
                                {i < parts.length - 1 ? (
                                    <span className="igr:inline-flex igr:items-center igr:gap-1 igr:rounded-md igr:bg-brand-soft igr:px-1.5 igr:py-px igr:text-caption igr:font-medium igr:text-brand-soft-foreground">
                                        <Link2 className="igr:size-3" aria-hidden />
                                        {t('cases.new.link')}
                                    </span>
                                ) : null}
                            </span>
                        ))}
                    </p>
                    {children}
                </>
            )}
        </div>
    );
}
