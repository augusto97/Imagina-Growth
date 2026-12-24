import { Ban, Check, ChevronDown, ExternalLink, FileDown, Link2, MessageCircle, Pencil, RotateCcw, SearchX, ShieldQuestion, Star, UserCheck, UserRound, Users, UserX, X } from 'lucide-react';
import { type ReactNode, useId, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { useMe } from '@/api/queries';
import { StaleLine } from '@/components/StaleLine';
import { Avatar } from '@/components/ui/avatar';
import { StatusDot } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { copyText } from '@/components/ui/copy-field';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Checkbox } from '@/components/ui/input';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { MoreMenu } from '@/components/ui/more-menu';
import { Sheet, SheetBody, SheetContent, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { SIDE_SECTIONS, SideSection } from '@/components/ui/side-section';
import { Skeleton } from '@/components/ui/skeleton';
import { TOUCH_LINE, TOUCH_TALL } from '@/components/ui/touch';
import { errorMessage } from '@/features/contacts/errors';
import { PersonStatusLine } from '@/features/inbox/StatusMark';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { casePdfUrl, useCase, useCaseStep, useSeenCase, type CaseStepInput } from './api';
import { CaseDialogs, CasePolicy, useAboutText, type CaseDialog } from './CaseDialogs';
import { CaseFileList } from './CaseFiles';
import { CaseHistory } from './CaseHistory';
import { caseDay, checkText, customerName, dayOf, isOpen, momentText, statusKey, stepsLeft, type StatusKey } from './cases';
import { CaseDoors, CaseWrite, type WriteDoor } from './CaseWrite';
import { arrived, eventText } from './history';
import { LazyNewCaseDialog } from './lazy';
import { onlineIn, useCasePeople, useCaseTeams } from './people';
import type { CaseBrief, CaseDetail, CaseRow, CaseStep } from './types';
import { CaseDeadline, CaseStatusBadge, KIND_ICONS, LongText, useCaseClock } from './words';

export interface CaseSheetProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    id: string | null;
    /** Lo que ya se sabe de él (la fila de la lista, la franja): la cabecera se pinta de una vez. */
    row?: CaseRow | CaseBrief;
    /** Ir a otro sin cerrar la hoja: del que viene, el que se abrió por lo mismo. */
    onGo: (id: string) => void;
    /** El chat que se está mirando: ahí no se ofrece abrirlo. */
    chat?: string;
}

/**
 * Un caso a un lado (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.4), sobre la lista o sobre el chat: arriba, en qué va, para cuándo y quién lo tiene;
 * en el medio, qué pasó, sus pasos y su historia; abajo, dónde escribir y «Resolver». Cerrarla no pierde lo escrito: queda en su borrador.
 */
export function CaseSheet({ open, onOpenChange, id, row, onGo, chat }: CaseSheetProps) {
    const [writing, setWriting] = useState<{ id: string; door: WriteDoor } | null>(null);
    const door = writing !== null && writing.id === id ? writing.door : null;
    const shut = () => {
        const from = door;
        setWriting(null);
        // El foco vuelve a la puerta por la que se entró, que ya está otra vez en su lugar.
        if (from !== null) window.setTimeout(() => document.getElementById(`case-door-${from}`)?.focus(), 0);
    };
    return (
        <Sheet
            open={open && id !== null}
            onOpenChange={(next) => {
                if (!next) setWriting(null);
                onOpenChange(next);
            }}
        >
            <SheetContent
                side="right"
                className="igr:max-w-xl"
                aria-describedby={undefined}
                dirty={false}
                onEscapeKeyDown={(e) => {
                    // Escape sale primero de la caja donde se escribe.
                    if (!(e.target instanceof Element) || e.target.closest('[data-case-write]') === null) return;
                    e.preventDefault();
                    shut();
                }}
            >
                {id !== null ? (
                    <Content key={id} id={id} row={row !== undefined && row.id === id ? (row as CaseRow) : undefined} door={door} chat={chat} onDoor={(next) => (next === null ? shut() : setWriting({ id, door: next }))} onClose={() => onOpenChange(false)} onGo={onGo} />
                ) : null}
            </SheetContent>
        </Sheet>
    );
}

interface ContentProps {
    id: string;
    row: CaseRow | undefined;
    door: WriteDoor | null;
    chat: string | undefined;
    onDoor: (door: WriteDoor | null) => void;
    onClose: () => void;
    onGo: (id: string) => void;
}

function Content({ id, row, door, chat, onDoor, onClose, onGo }: ContentProps) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useCase(workspace.id, id);
    const c = query.data;
    const since = useSeenCase(workspace.id, c);
    const [dialog, setDialog] = useState<CaseDialog | null>(null);
    const [again, setAgain] = useState(false);
    const body = useRef<HTMLDivElement>(null);

    if (blockedByError(query)) {
        const gone = isApiError(query.error) && [403, 404].includes(query.error.status);
        return (
            <SheetBody>
                <SheetTitle className="igr:sr-only">{t('cases.sheet.loading')}</SheetTitle>
                {gone ? <EmptyState icon={SearchX} title={t('cases.sheet.goneTitle')} description={t('cases.sheet.gone')} /> : <ErrorState error={query.error} onRetry={() => void query.refetch()} />}
            </SheetBody>
        );
    }
    const head = c ?? row;
    if (head === undefined || c === undefined) {
        return (
            <>
                {head !== undefined ? (
                    <Head c={head} />
                ) : (
                    <SheetHeader>
                        <SheetTitle>{t('cases.sheet.loading')}</SheetTitle>
                    </SheetHeader>
                )}
                <SheetBody aria-busy className="igr:space-y-4">
                    <Skeleton className="igr:h-28" />
                    <Skeleton className="igr:h-16" />
                    <Skeleton className="igr:h-40" />
                </SheetBody>
            </>
        );
    }
    const open = isOpen(c.status);
    return (
        <>
            <StaleLine query={query} className="igr:m-3 igr:mr-14 igr:mb-0" />
            <Head
                c={c}
                menu={<Menu c={c} onDialog={setDialog} />}
                extend={
                    open && c.contact !== null ? (
                        <Button type="button" variant="link" size="sm" className="igr:h-auto igr:p-0" onClick={() => setDialog('extend')}>
                            {t('cases.extend.open')}
                        </Button>
                    ) : null
                }
            >
                {open && c.contact !== null ? <Controls c={c} onDialog={setDialog} onGone={onClose} /> : null}
            </Head>
            <SheetBody ref={body} className={cn(SIDE_SECTIONS, 'igr:p-0 igr:text-support igr:[&>*]:px-5')}>
                <News c={c} since={since} />
                <What c={c} onGo={onGo} />
                <Who c={c} chat={chat} />
                <Steps c={c} />
                <Answer c={c} />
                <History c={c} since={since} />
            </SheetBody>
            {/* Pegado abajo: «Le escribiste a Ana» sube para no tapar los botones (`lib/keepClear.ts`). */}
            <div data-igr-footer className="igr:sticky igr:bottom-0 igr:z-10 igr:shrink-0 igr:bg-popover">
                {c.contact === null ? (
                    <p className="igr:border-t igr:px-5 igr:py-3 igr:text-support igr:text-muted-foreground">{t('cases.sheet.erased')}</p>
                ) : door !== null ? (
                    <CaseWrite
                        key={door}
                        c={c}
                        door={door}
                        onClose={() => onDoor(null)}
                        onSent={() => {
                            onDoor(null);
                            // Lo que se acaba de escribir quedó de primero en la historia.
                            body.current?.querySelector('[data-case-history]')?.scrollIntoView({ block: 'start', behavior: 'smooth' });
                        }}
                    />
                ) : (
                    <CaseDoors c={c} onOpen={onDoor}>
                        {open ? (
                            <Button type="button" className="igr:flex-1 igr:sm:ml-auto igr:sm:flex-none" onClick={() => setDialog('resolve')}>
                                <Check aria-hidden />
                                {t('cases.resolve.open')}
                            </Button>
                        ) : c.status === 'resolved' ? (
                            <Button type="button" variant="outline" className="igr:flex-1 igr:sm:ml-auto igr:sm:flex-none" onClick={() => (c.reopen_until !== null ? setDialog('reopen') : setAgain(true))}>
                                <RotateCcw aria-hidden />
                                {t(c.reopen_until !== null ? 'cases.reopen.open' : 'cases.new.again')}
                            </Button>
                        ) : null}
                    </CaseDoors>
                )}
            </div>
            <CaseDialogs c={c} open={dialog} onOpenChange={(next) => (next ? undefined : setDialog(null))} />
            {c.contact !== null ? <LazyNewCaseDialog open={again} onOpenChange={setAgain} from={{ contact: c.contact.id }} parent={{ id: c.id, number: c.number }} onOpened={(made) => onGo(made.id)} /> : null}
        </>
    );
}

/* --- La cabecera --- */

function Head({ c, menu, extend, children }: { c: CaseRow; menu?: ReactNode; extend?: ReactNode; children?: ReactNode }) {
    const { t } = useTranslation();
    const clock = useCaseClock();
    const Icon = KIND_ICONS[c.kind];
    const open = isOpen(c.status);
    const day =
        c.status === 'cancelled'
            ? null
            : c.resolved_at !== null
              ? t('cases.sheet.answeredOn', { day: caseDay(dayOf(c.resolved_at, clock.timeZone), clock) })
              : t(c.tone === 'late' ? 'cases.sheet.was' : 'cases.sheet.until', { day: caseDay(c.due_on, clock) });
    return (
        <SheetHeader className="igr:gap-2">
            <div className="igr:flex igr:min-h-7 igr:items-center igr:justify-between igr:gap-2">
                <p className="igr:flex igr:min-w-0 igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                    <Icon className="igr:size-3.5 igr:shrink-0" aria-hidden />
                    <span className="igr:truncate">
                        {t('cases.number', { number: c.number })} · {t(`cases.kinds.${c.kind}`)}
                    </span>
                    {open ? null : <CaseStatusBadge c={c} className="igr:shrink-0" />}
                </p>
                {menu}
            </div>
            <SheetTitle className="igr:line-clamp-3 igr:break-words">{c.title}</SheetTitle>
            {/* En el celular, la fecha en su renglón y lo que falta debajo. */}
            <div className="igr:flex igr:flex-col igr:text-support igr:sm:flex-row igr:sm:flex-wrap igr:sm:gap-x-1">
                {day !== null ? (
                    <p>
                        {day}
                        <span className="igr:hidden igr:sm:inline"> ·</span>
                    </p>
                ) : null}
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2.5">
                    <CaseDeadline c={c} />
                    {extend}
                </div>
            </div>
            {children}
        </SheetHeader>
    );
}

/** El mismo color de la etiqueta de la lista: ámbar es solo lo que pide atención. */
const STATUS_DOT: Record<StatusKey, 'info' | 'brand' | 'muted' | 'success'> = { received: 'info', reviewing: 'brand', waiting_customer: 'muted', waiting_other: 'muted', resolved: 'success', cancelled: 'muted' };

/** En qué va y quién lo tiene: se cambian de un toque. Esperar no detiene el plazo, y se dice. */
function Controls({ c, onDialog, onGone }: { c: CaseDetail; onDialog: (dialog: CaseDialog) => void; onGone: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const clock = useCaseClock();
    const step = useCaseStep(workspace.id, c.id);
    const run = (input: CaseStepInput, done?: (now: CaseDetail | null) => void) => step.mutate(input, { onSuccess: ({ data }) => done?.(data), onError: (e) => toast.error(errorMessage(e, t)) });
    const key = statusKey(c);
    const check = c.status === 'waiting' && c.check_on !== null ? checkText(c.check_on, clock) : null;
    const label = t(`cases.status.${key}`);
    const options: { key: StatusKey; label: string; pick: () => void }[] = [
        { key: 'reviewing', label: t('cases.status.reviewing'), pick: () => run({ do: 'review' }) },
        { key: 'waiting_customer', label: t('cases.status.waiting_customer'), pick: () => run({ do: 'wait', on: 'customer', check_on: null }) },
        { key: 'waiting_other', label: t(key === 'waiting_other' ? 'cases.wait.change' : 'cases.wait.pick'), pick: () => onDialog('wait') },
    ];
    return (
        <>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <Button type="button" size="sm" variant="outline" className="igr:max-w-full" loading={step.isPending && step.variables.do !== 'assign'} aria-label={`${t('cases.sheet.status')}: ${label}`}>
                            <StatusDot tone={STATUS_DOT[key]} />
                            <span className="igr:truncate">{label}</span>
                            <ChevronDown className="igr:size-3.5 igr:opacity-60" aria-hidden />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="start" className="igr:max-w-72">
                        <DropdownMenuLabel>{t('cases.sheet.status')}</DropdownMenuLabel>
                        {options.map((o) => (
                            <DropdownMenuItem key={o.key} role="menuitemradio" aria-checked={o.key === key} onSelect={() => (o.key === key && o.key !== 'waiting_other' ? undefined : o.pick())}>
                                <Check className={cn('igr:size-4', o.key !== key && 'igr:opacity-0')} aria-hidden />
                                {o.label}
                            </DropdownMenuItem>
                        ))}
                        <DropdownMenuSeparator />
                        <p className="igr:px-2 igr:py-1.5 igr:text-caption igr:text-muted-foreground">{t('cases.wait.clock')}</p>
                    </DropdownMenuContent>
                </DropdownMenu>
                <OwnerMenu
                    c={c}
                    busy={step.isPending && step.variables.do === 'assign'}
                    onAssign={(owner, team, said) =>
                        run({ do: 'assign', owner, team }, (now) => {
                            // Con eso pudo dejar de verlo: la hoja se cierra y se dice por qué.
                            toast.success(said, now === null ? t('cases.owner.gone') : undefined);
                            if (now === null) onGone();
                        })
                    }
                />
            </div>
            {check !== null ? <p className={cn('igr:text-caption', check.due ? 'igr:font-medium igr:text-warning' : 'igr:text-muted-foreground')}>{check.text}</p> : null}
            {c.owner !== null && !c.owner.here ? <p className="igr:text-caption igr:font-medium igr:text-warning">{t('cases.owner.notHere', { name: c.owner.name ?? t('cases.someone') })}</p> : null}
        </>
    );
}

/** A quién se le pasa: uno mismo, una persona (con su estado, 0.88.0), un equipo, o nadie. La misma regla del chat. */
function OwnerMenu({ c, busy, onAssign }: { c: CaseDetail; busy: boolean; onAssign: (owner: string | null, team: string | null, said: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const seesAll = useCan('viewAllContacts');
    const me = useMe().data?.user.id;
    const [open, setOpen] = useState(false);
    const agents = useCasePeople(workspace.id, open);
    const teams = useCaseTeams(workspace.id, open);
    const people = seesAll ? (agents.data?.data ?? []).filter((a) => a.id !== me) : [];
    const groups = teams.data?.data ?? [];
    const team = c.team?.id ?? null;
    const mine = c.owner !== null && c.owner.id === me;
    const who = c.owner !== null ? (mine ? t('cases.owner.you') : (c.owner.name ?? t('cases.someone'))) : (c.team?.name ?? t('cases.unassigned'));
    const change = (next: boolean) => {
        setOpen(next);
        if (next && !agents.isFetching) void agents.refetch();
    };
    const take = me !== undefined ? () => onAssign(me, team, t('cases.owner.taken')) : null;
    const menu = (
        <DropdownMenu open={open} onOpenChange={change}>
            <DropdownMenuTrigger asChild>
                <Button type="button" size="sm" variant="outline" className="igr:max-w-56" loading={busy} aria-label={`${t('cases.cols.owner')}: ${who}`}>
                    {c.owner !== null ? <Avatar name={c.owner.name} seed={c.owner.id} size="xs" /> : c.team !== null ? <Users aria-hidden /> : <UserRound aria-hidden />}
                    <span className="igr:truncate">{who}</span>
                    <ChevronDown className="igr:size-3.5 igr:opacity-60" aria-hidden />
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" className="igr:w-64">
                <DropdownMenuLabel>{t('cases.cols.owner')}</DropdownMenuLabel>
                {take !== null && !mine ? (
                    <DropdownMenuItem onSelect={take}>
                        <UserCheck aria-hidden />
                        {t('cases.owner.take')}
                    </DropdownMenuItem>
                ) : null}
                {people.map((a) => (
                    <DropdownMenuItem key={a.id} onSelect={() => (c.owner?.id === a.id ? undefined : onAssign(a.id, team, t('cases.owner.passed', { name: a.name })))}>
                        <Avatar name={a.name} seed={a.id} size="xs" />
                        <span className="igr:min-w-0 igr:flex-1">
                            <span className="igr:block igr:truncate">{a.name}</span>
                            <PersonStatusLine person={a} />
                        </span>
                        {c.owner?.id === a.id ? <Check className="igr:text-primary" aria-hidden /> : null}
                    </DropdownMenuItem>
                ))}
                {groups.length > 0 ? (
                    <>
                        <DropdownMenuSeparator />
                        <DropdownMenuLabel>{t('cases.owner.teams')}</DropdownMenuLabel>
                        {groups.map((g) => (
                            <DropdownMenuItem key={g.id} onSelect={() => (c.owner === null && team === g.id ? undefined : onAssign(null, g.id, t('cases.owner.passed', { name: g.name })))}>
                                <Users aria-hidden />
                                <span className="igr:min-w-0 igr:flex-1 igr:truncate">{g.name}</span>
                                <span className="igr:text-caption igr:text-muted-foreground">{t('cases.owner.online', { count: onlineIn(g) })}</span>
                                {c.owner === null && team === g.id ? <Check className="igr:text-primary" aria-hidden /> : null}
                            </DropdownMenuItem>
                        ))}
                    </>
                ) : null}
                {c.owner !== null || c.team !== null ? (
                    <>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem onSelect={() => onAssign(null, null, t('cases.owner.left'))}>
                            {c.owner !== null ? <UserX aria-hidden /> : <X aria-hidden />}
                            {t('cases.owner.leave')}
                        </DropdownMenuItem>
                    </>
                ) : null}
            </DropdownMenuContent>
        </DropdownMenu>
    );
    if (take === null || c.owner?.here === true) return menu;
    // Sin nadie a cargo, lo primero es que alguien lo tome: de un toque, sin abrir el menú.
    return (
        <>
            {menu}
            <Button type="button" variant="link" size="sm" className="igr:h-auto igr:p-0" onClick={() => (busy ? undefined : take())}>
                {t('cases.owner.take')}
            </Button>
        </>
    );
}

function Menu({ c, onDialog }: { c: CaseDetail; onDialog: (dialog: CaseDialog) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const open = isOpen(c.status) && c.contact !== null;
    const copy = () => {
        if (c.link !== null) void copyText(c.link).then((ok) => (ok ? toast.success(t('cases.route.copied')) : undefined));
    };
    return (
        <MoreMenu label={t('cases.more')} size="sm">
            {open ? (
                <DropdownMenuItem onSelect={() => onDialog('edit')}>
                    <Pencil aria-hidden />
                    {t('cases.edit.title')}
                </DropdownMenuItem>
            ) : null}
            {c.link !== null ? (
                <DropdownMenuItem onSelect={copy}>
                    <Link2 aria-hidden />
                    {t('cases.route.copyFor')}
                </DropdownMenuItem>
            ) : null}
            <DropdownMenuSeparator />
            <DropdownMenuLabel>{t('cases.pdf.title')}</DropdownMenuLabel>
            {([false, true] as const).map((notes) => (
                <DropdownMenuItem key={String(notes)} asChild>
                    <a href={casePdfUrl(workspace.id, c.id, notes)} download onClick={() => toast.success(t('cases.pdf.going'))}>
                        <FileDown aria-hidden />
                        <span>
                            {t(notes ? 'cases.pdf.full' : 'cases.pdf.share')}
                            <span className="igr:block igr:text-caption igr:text-muted-foreground">{t(notes ? 'cases.pdf.fullHelp' : 'cases.pdf.shareHelp')}</span>
                        </span>
                    </a>
                </DropdownMenuItem>
            ))}
            {open ? (
                <>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem onSelect={() => onDialog('cancel')}>
                        <Ban aria-hidden />
                        {t('cases.cancel.open')}
                    </DropdownMenuItem>
                </>
            ) : null}
        </MoreMenu>
    );
}

/* --- El cuerpo --- */

/** Lo que el cliente agregó y nadie había visto va de primero: es lo que cambia lo que hay que hacer. */
function News({ c, since }: { c: CaseDetail; since: string | null }) {
    const { t } = useTranslation();
    const clock = useCaseClock();
    const fresh = since === null ? [] : c.history.filter((e) => arrived(e) && e.at >= since && (e.kind === 'added' || e.kind === 'reopened'));
    if (fresh.length === 0) return null;
    const name = customerName(c, t);
    return (
        <div>
            <Callout tone="info" icon={MessageCircle} title={t('cases.sheet.fresh', { name: name.charAt(0).toUpperCase() + name.slice(1) })}>
                <ul className="igr:space-y-2.5">
                    {fresh.map((e) => (
                        <li key={e.id}>
                            <p className="igr:text-caption">
                                {e.kind === 'reopened' ? `${eventText(e, c.via, clock)} · ` : ''}
                                <time dateTime={e.at}>{momentText(e.at, clock)}</time>
                            </p>
                            {e.body !== null ? <LongText text={e.body} className="igr:text-foreground" /> : null}
                            <CaseFileList id={c.id} files={e.files} className="igr:mt-1.5" />
                        </li>
                    ))}
                </ul>
            </Callout>
        </div>
    );
}

function What({ c, onGo }: { c: CaseDetail; onGo: (id: string) => void }) {
    const { t } = useTranslation();
    const clock = useCaseClock();
    const title = useId();
    const opened = c.history.find((e) => e.kind === 'opened');
    // Lo que resumió el agente (0.93.0): si la persona lo confirmó o si el equipo lo cambió después, que ya no es lo que confirmó.
    const corrected = c.history.some((e) => e.kind === 'edited' && e.fields.includes('what'));
    const by = t(`cases.sheet.by.${c.via !== 'agent' ? c.via : corrected ? 'corrected' : c.reads ? 'confirmed' : 'agent'}`, { name: c.by ?? t('cases.someone') });
    return (
        <SideSection title={t('cases.new.what')} titleId={title}>
            <LongText text={c.what} className="igr:text-body" />
            <CaseFileList id={c.id} files={opened?.files ?? []} className="igr:mt-2.5" />
            <p className="igr:mt-2 igr:text-caption igr:text-muted-foreground">
                {by} · <time dateTime={c.received_at}>{momentText(c.received_at, clock)}</time>
            </p>
            {c.first_due_on !== null ? <p className="igr:text-caption igr:text-muted-foreground">{t('cases.sheet.before', { day: caseDay(c.first_due_on, clock) })}</p> : null}
            {c.parent !== null ? <Other text={t('cases.sheet.from', { number: c.parent.number })} id={c.parent.id} onGo={onGo} /> : null}
            {c.next.map((n) => (
                <Other key={n.number} text={t('cases.sheet.next', { number: n.number })} id={n.id} onGo={onGo} />
            ))}
        </SideSection>
    );
}

/** Otro caso de la misma persona. Si lo lleva alguien más, se dice su número y no se abre. */
function Other({ text, id, onGo }: { text: string; id: string | null; onGo: (id: string) => void }) {
    if (id === null) return <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{text}</p>;
    return (
        <p className="igr:mt-1">
            <button type="button" onClick={() => onGo(id)} className={cn(TOUCH_LINE, 'igr:rounded-sm igr:text-caption igr:font-medium igr:text-primary igr:underline-offset-2 igr:outline-none igr:hover:underline igr:focus-visible:ring-2 igr:focus-visible:ring-ring')}>
                {text}
            </button>
        </p>
    );
}

/** De quién es, de qué habla y lo que escribió en la página pública, que nadie ha comprobado. */
function Who({ c, chat }: { c: CaseDetail; chat: string | undefined }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const title = useId();
    const aboutText = useAboutText();
    const base = `/w/${workspace.id}`;
    const reach = [c.contact?.phone, c.email].filter((x): x is string => typeof x === 'string' && x !== '');
    const typed = c.sender !== null ? [c.sender.name, c.sender.email, c.sender.phone].filter((x): x is string => typeof x === 'string' && x !== '') : [];
    const aboutTo = c.about === null || !c.contact?.can_open ? null : c.about.type === 'order' ? `${base}/contactos/${c.contact.id}?tab=pedidos` : `${base}/agenda?cita=${c.about.id}`;
    return (
        <SideSection title={t('cases.cols.customer')} titleId={title}>
            {c.contact === null ? (
                <p className="igr:text-muted-foreground">{t('cases.erased')}</p>
            ) : (
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2">
                    <Avatar name={c.contact.name} seed={c.contact.id} size="sm" />
                    <div className="igr:min-w-0 igr:flex-1 igr:basis-40">
                        {c.contact.can_open ? (
                            <Link to={`${base}/contactos/${c.contact.id}`} className={cn(TOUCH_LINE, 'igr:block igr:w-fit igr:max-w-full igr:truncate igr:font-medium igr:hover:underline')}>
                                {c.contact.name ?? c.contact.phone}
                            </Link>
                        ) : (
                            <p className="igr:truncate igr:font-medium">{c.contact.name ?? c.contact.phone}</p>
                        )}
                        {reach.length > 0 ? <p className="igr:truncate igr:text-caption igr:text-muted-foreground">{reach.join(' · ')}</p> : null}
                    </div>
                    {c.conversation_id !== null && c.conversation_id !== chat ? (
                        <Button asChild size="sm" variant="outline">
                            <Link to={`${base}/bandeja/${c.conversation_id}`}>
                                <MessageCircle aria-hidden />
                                {t('cases.sheet.chat')}
                            </Link>
                        </Button>
                    ) : null}
                </div>
            )}
            {typed.length > 0 && !c.known ? (
                <Callout tone="warning" icon={ShieldQuestion} title={t('cases.sheet.unknown')} className="igr:mt-3">
                    <span className="igr:break-words igr:text-foreground">{typed.join(' · ')}</span>
                    <span className="igr:mt-0.5 igr:block">{t('cases.sheet.unknownHelp')}</span>
                </Callout>
            ) : null}
            {c.about !== null || c.reference !== null ? (
                <dl className="igr:mt-3 igr:space-y-1">
                    {c.about !== null ? (
                        <Fact label={t('cases.sheet.about')}>
                            {aboutTo !== null ? (
                                <Link to={aboutTo} className={cn(TOUCH_LINE, 'igr:inline-flex igr:max-w-full igr:items-center igr:gap-1 igr:font-medium igr:text-primary igr:hover:underline')}>
                                    <span className="igr:truncate">{aboutText(c.about)}</span>
                                    <ExternalLink className="igr:size-3 igr:shrink-0" aria-hidden />
                                </Link>
                            ) : (
                                aboutText(c.about)
                            )}
                        </Fact>
                    ) : null}
                    {c.reference !== null ? <Fact label={t('cases.new.reference')}>{c.reference}</Fact> : null}
                </dl>
            ) : null}
        </SideSection>
    );
}

function Fact({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="igr:flex igr:flex-wrap igr:gap-x-2">
            <dt className="igr:text-muted-foreground">{label}</dt>
            <dd className="igr:min-w-0 igr:break-words">{children}</dd>
        </div>
    );
}

/** Los pasos de una devolución o una garantía: se marcan de un toque y el cliente ve en cuál va. */
function Steps({ c }: { c: CaseDetail }) {
    const { t } = useTranslation();
    const title = useId();
    if (c.checklist.length === 0) return null;
    return (
        <SideSection title={t('cases.steps.title')} titleId={title} meta={<span className="igr:text-caption igr:text-muted-foreground">{t('cases.steps.of', { done: c.checklist.length - stepsLeft(c.checklist), total: c.checklist.length })}</span>}>
            <ul className="igr:-mx-2">
                {c.checklist.map((s) => (
                    <OneStep key={s.key} c={c} s={s} />
                ))}
            </ul>
            <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{t('cases.steps.help')}</p>
        </SideSection>
    );
}

function OneStep({ c, s }: { c: CaseDetail; s: CaseStep }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const clock = useCaseClock();
    const step = useCaseStep(workspace.id, c.id);
    // Se ve marcado de una vez; si no se pudo, vuelve a como estaba y se dice por qué.
    const done = step.isPending && step.variables.do === 'step' ? step.variables.done : s.done_at !== null;
    return (
        <li>
            <label className={cn(TOUCH_TALL, 'igr:flex igr:items-center igr:gap-2.5 igr:rounded-md igr:px-2 igr:py-1.5', isOpen(c.status) ? 'igr:cursor-pointer igr:hover:bg-muted/60' : 'igr:cursor-default')}>
                <Checkbox checked={done} disabled={!isOpen(c.status) || c.contact === null} onChange={(e) => step.mutate({ do: 'step', key: s.key, done: e.target.checked }, { onError: (error) => toast.error(errorMessage(error, t)) })} />
                <span className="igr:min-w-0 igr:flex-1">
                    <span className={cn('igr:block igr:break-words', done && 'igr:text-muted-foreground')}>{s.label}</span>
                    {s.done_at !== null ? <span className="igr:block igr:text-caption igr:text-muted-foreground">{[s.by, momentText(s.done_at, clock)].filter(Boolean).join(' · ')}</span> : null}
                </span>
            </label>
        </li>
    );
}

/** Lo que se le respondió y cómo le pareció; de uno anulado, por qué. */
function Answer({ c }: { c: CaseDetail }) {
    const { t } = useTranslation();
    const clock = useCaseClock();
    const title = useId();
    if (c.status === 'cancelled') {
        return (
            <SideSection title={t('cases.sheet.why')} titleId={title}>
                <LongText text={c.cancel_reason ?? ''} />
            </SideSection>
        );
    }
    if (c.answer === null) return isOpen(c.status) && c.policy !== null && c.kind !== 'request' && c.kind !== 'suggestion' ? <div><CasePolicy c={c} /></div> : null;
    const files = [...c.history].reverse().find((e) => e.kind === 'resolved')?.files ?? [];
    return (
        <SideSection title={t('cases.sheet.answer')} titleId={title}>
            <LongText text={c.answer} className="igr:rounded-lg igr:border igr:border-success-line igr:bg-success-soft igr:px-3 igr:py-2" />
            <CaseFileList id={c.id} files={files} className="igr:mt-2" />
            {c.rating !== null ? (
                <p className="igr:mt-2 igr:flex igr:items-center igr:gap-1.5">
                    <span className="igr:flex" aria-hidden>
                        {[1, 2, 3, 4, 5].map((n) => (
                            <Star key={n} className={cn('igr:size-3.5', n <= (c.rating ?? 0) ? 'igr:fill-warning-icon igr:text-warning-icon' : 'igr:text-muted-foreground/40')} />
                        ))}
                    </span>
                    {t('cases.sheet.rated', { rating: c.rating })}
                </p>
            ) : null}
            {c.reopen_until !== null ? <p className="igr:mt-1.5 igr:text-caption igr:text-muted-foreground">{t('cases.sheet.reopenUntil', { day: caseDay(c.reopen_until, clock) })}</p> : null}
        </SideSection>
    );
}

function History({ c, since }: { c: CaseDetail; since: string | null }) {
    const { t } = useTranslation();
    const title = useId();
    return (
        <SideSection title={t('cases.history.title')} titleId={title} data-case-history>
            <CaseHistory c={c} since={since} />
        </SideSection>
    );
}
