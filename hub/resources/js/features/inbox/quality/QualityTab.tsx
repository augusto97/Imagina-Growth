import { ChevronLeft, MessageSquareText, SearchX, Star } from 'lucide-react';
import { type ReactNode, useCallback, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { useMe } from '@/api/queries';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { SkeletonCard } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import type { MetricsPeriod } from '../metricsPeriod';
import { PeriodPicker, useMetricsPeriod } from '../PeriodPicker';
import { useMyComments, usePersonChats, useSavePeopleSee, useTeamQuality } from './api';
import { leaveFrom, TITLE_ID, useComeBack, useForgetPlace } from './comeBack';
import { PersonCard } from './PersonCard';
import { type QualityView, type ScoreRow, TEAM_VIEW, type TeamQuality, viewFrom, withView } from './quality';
import { ScoreItem } from './ScoreItem';

/**
 * «Calidad» (0.88.0, docs/diseno/equipo-en-orden.md §7): qué le sale bien a cada persona y en qué ayudarle, con los chats que lo explican.
 * Sirve para ayudar, no para comparar: en orden alfabético, sin puestos, y una nota injusta se quita del promedio. Quien administra ve a
 * todo el equipo; los demás, lo suyo si el dueño lo prendió, y siempre los comentarios que les dejaron.
 */
export function QualityTab() {
    const { workspace } = useWorkspace();
    const [period, setPeriod] = useMetricsPeriod();
    const [params, setParams] = useSearchParams();
    const text = params.toString();
    const view = useMemo(() => viewFrom(new URLSearchParams(text)), [text]);
    const query = useTeamQuality(workspace.id, period);
    const me = useMe().data?.user.id;
    useForgetPlace();
    // Abrir a una persona se deshace con «Atrás»; un filtro, no.
    const go = useCallback((next: QualityView, replace = false) => setParams((now) => withView(now, next), { replace }), [setParams]);
    if (blockedByError(query)) return <ErrorState error={query.error} onRetry={() => void query.refetch()} />;
    if (query.data === undefined || me === undefined) {
        return (
            <div className={PEOPLE} aria-busy>
                {Array.from({ length: 3 }, (_, i) => (
                    <SkeletonCard key={i} lines={4} />
                ))}
            </div>
        );
    }
    const data = query.data;
    const person = data.manages ? view.person : me;
    const picker = <PeriodPicker period={period} onChange={setPeriod} />;
    return (
        <div>
            <StaleLine query={query} />
            {person === null ? (
                <Team data={data} me={me} picker={picker} onOpen={go} />
            ) : (
                <Person key={person} id={person} mine={person === me} data={data} period={period} picker={picker} view={view} onView={(patch) => go({ ...view, ...patch }, true)} />
            )}
        </div>
    );
}

const PEOPLE = 'igr:grid igr:gap-4 igr:md:grid-cols-2 igr:xl:grid-cols-3';

function Heading({ title, about, back, children }: { title: string; about: ReactNode; back?: ReactNode; children?: ReactNode }) {
    return (
        <div className="igr:flex igr:flex-wrap igr:items-end igr:justify-between igr:gap-3">
            <div className="igr:max-w-3xl igr:min-w-0">
                {back}
                <h2 id={TITLE_ID} className="igr:text-section igr:font-semibold igr:tracking-tight">
                    {title}
                </h2>
                <p className="igr:text-support igr:text-pretty igr:text-muted-foreground">{about}</p>
            </div>
            {children}
        </div>
    );
}

/** Todo el equipo, para quien administra. Lo que espera por él va primero. */
function Team({ data, me, picker, onOpen }: { data: TeamQuality; me: string; picker: ReactNode; onOpen: (view: QualityView) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    useComeBack(null);
    const open = (person: string, patch: Partial<QualityView> = {}) => {
        leaveFrom(person, true);
        onOpen({ ...TEAM_VIEW, person, ...patch });
    };
    const scoring = `/w/${workspace.id}/bandeja/agente?seccion=calidad`;
    return (
        <div className="igr:space-y-5">
            <Heading title={t('inboxQuality.title')} about={t('inboxQuality.about')}>
                {picker}
            </Heading>
            {data.comments.open > 0 ? (
                <Callout
                    tone="brand"
                    className="igr:items-center"
                    icon={MessageSquareText}
                    title={t('inboxQuality.mine.open', { count: data.comments.open })}
                    action={
                        <Button size="sm" variant="outline" onClick={() => open(me, { list: 'comments' })}>
                            {t('inboxQuality.mine.read', { count: data.comments.open })}
                        </Button>
                    }
                />
            ) : null}
            {data.pending > 0 ? <Callout tone="neutral">{t('inboxQuality.naming')}</Callout> : null}
            {!data.scoring && data.people.length > 0 ? (
                <Callout
                    tone="neutral"
                    action={
                        <Button asChild size="sm" variant="outline">
                            <Link to={scoring}>{t('inboxQuality.off.go')}</Link>
                        </Button>
                    }
                >
                    {t('inboxQuality.off.still')}
                </Callout>
            ) : null}
            {data.rechecks.length > 0 ? (
                <Card className="igr:overflow-hidden">
                    <CardHeading as="h3" title={t('inboxQuality.rechecks.title')} description={t('inboxQuality.rechecks.about')} />
                    <Rows rows={data.rechecks} named className={CARD_ROWS} />
                </Card>
            ) : null}
            {data.people.length > 0 ? (
                <div className={PEOPLE}>
                    {data.people.map((p) => (
                        <PersonCard key={p.id} p={p} min={data.min_chats} onTopic={(topic) => open(p.id, { topic })} onSee={() => open(p.id)} />
                    ))}
                </div>
            ) : (
                <EmptyState
                    icon={Star}
                    as="h2"
                    title={t(data.scoring ? 'inboxQuality.empty.title' : 'inboxQuality.off.title')}
                    description={t(data.scoring ? 'inboxQuality.empty.body' : 'inboxQuality.off.body')}
                    action={
                        data.scoring ? undefined : (
                            <Button asChild>
                                <Link to={scoring}>{t('inboxQuality.off.go')}</Link>
                            </Button>
                        )
                    }
                />
            )}
            {data.people.length > 0 && data.without.length > 0 ? (
                <p className="igr:text-support igr:text-muted-foreground">{t('inboxQuality.without', { names: new Intl.ListFormat(workspace.locale, { type: 'conjunction' }).format(data.without.map((p) => p.name)) })}</p>
            ) : null}
            <PeopleSee data={data} />
        </div>
    );
}

function PeopleSee({ data }: { data: TeamQuality }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSavePeopleSee(workspace.id);
    return (
        <Card className="igr:p-4 igr:sm:p-5">
            <Switch
                checked={save.isPending ? save.variables : data.people_see}
                onCheckedChange={(on) => save.mutate(on)}
                disabled={!data.can_change || save.isPending}
                label={t('inboxQuality.see.label')}
                description={
                    <>
                        {t('inboxQuality.see.help')}
                        {data.can_change ? null : ` ${t('inboxQuality.see.owner')}`}
                    </>
                }
            />
        </Card>
    );
}

/** Una persona: su tarjeta, sus chats y, si es uno mismo, los comentarios que le dejaron. */
function Person({
    id,
    mine,
    data,
    period,
    picker,
    view,
    onView,
}: {
    id: string;
    mine: boolean;
    data: TeamQuality;
    period: MetricsPeriod;
    picker: ReactNode;
    view: QualityView;
    onView: (patch: Partial<QualityView>) => void;
}) {
    const { t } = useTranslation();
    const [params] = useSearchParams();
    useComeBack(id);
    const card = data.people.find((p) => p.id === id);
    // Las notas propias se ven si el dueño lo prendió; los comentarios, siempre.
    const sees = data.manages || data.people_see;
    // Al abrir, primero lo que espera respuesta; al contestar lo último, la lista no cambia debajo de la persona.
    const [first] = useState<'chats' | 'comments'>(data.comments.open > 0 ? 'comments' : 'chats');
    const list = !sees ? 'comments' : mine && data.comments.total > 0 ? (view.list ?? first) : 'chats';
    const title = !sees ? t('inboxQuality.mine.comments') : mine ? t('inboxQuality.mine.title') : ((card ?? data.without.find((p) => p.id === id))?.name ?? t('inboxQuality.person'));
    return (
        <div className="igr:space-y-5">
            <Heading
                title={title}
                about={t(!sees ? 'inboxQuality.mine.commentsAbout' : mine && !data.manages ? 'inboxQuality.mine.about' : 'inboxQuality.personAbout')}
                back={
                    data.manages ? (
                        <Button asChild size="sm" variant="ghost" className="igr:-ml-2.5 igr:text-muted-foreground">
                            <Link to={`?${withView(params, TEAM_VIEW).toString()}`}>
                                <ChevronLeft aria-hidden />
                                {t('inboxQuality.team')}
                            </Link>
                        </Button>
                    ) : undefined
                }
            >
                {list === 'chats' ? picker : null}
            </Heading>
            {sees && mine && data.comments.total > 0 ? (
                <SegmentedControl
                    label={t('inboxQuality.lists.label')}
                    value={list}
                    onChange={(next) => onView({ list: next, topic: null, low: false })}
                    options={[
                        { value: 'chats', label: t('inboxQuality.lists.chats') },
                        { value: 'comments', label: data.comments.open > 0 ? t('inboxQuality.lists.commentsOpen', { count: data.comments.open }) : t('inboxQuality.lists.comments') },
                    ]}
                />
            ) : null}
            {list === 'comments' ? (
                <Comments />
            ) : (
                <>
                    {card ? <PersonCard p={card} min={data.min_chats} topic={view.topic} onTopic={(topic) => onView({ topic: topic === view.topic ? null : topic, low: false })} wide /> : null}
                    <Chats id={id} low={card?.low ?? 0} names={[...(card?.help ?? []), ...(card?.good ?? [])]} period={period} view={view} onView={onView} />
                </>
            )}
        </div>
    );
}

function Chats({ id, low, names, period, view, onView }: { id: string; low: number; names: { id: string; name: string }[]; period: MetricsPeriod; view: QualityView; onView: (patch: Partial<QualityView>) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = usePersonChats(workspace.id, id, period, view);
    const filtered = view.low || view.topic !== null;
    const all = () => onView({ low: false, topic: null });
    return (
        <div className="igr:space-y-3">
            <ChipGroup label={t('inboxQuality.filters.label')}>
                <Chip pressed={!filtered} onClick={all}>
                    {t('inboxQuality.filters.all')}
                </Chip>
                {low > 0 || view.low ? (
                    <Chip pressed={view.low} count={low} onClick={() => onView({ low: !view.low, topic: null })}>
                        {t('inboxQuality.filters.low')}
                    </Chip>
                ) : null}
                {view.topic !== null ? (
                    <Chip pressed onClick={all}>
                        {names.find((x) => x.id === view.topic)?.name ?? query.data?.[0]?.topic ?? t('inboxQuality.filters.topic')}
                    </Chip>
                ) : null}
            </ChipGroup>
            <Pages
                query={query}
                empty={
                    <EmptyState
                        size="compact"
                        icon={SearchX}
                        title={t(filtered ? 'inboxQuality.none.filtered' : 'inboxQuality.none.chats')}
                        description={filtered ? undefined : t('inboxQuality.none.chatsHelp')}
                        action={
                            filtered ? (
                                <Button size="sm" variant="outline" onClick={all}>
                                    {t('inboxQuality.none.all')}
                                </Button>
                            ) : undefined
                        }
                    />
                }
            />
        </div>
    );
}

function Comments() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useMyComments(workspace.id);
    return <Pages query={query} empty={<EmptyState size="compact" icon={MessageSquareText} title={t('inboxQuality.none.comments')} description={t('inboxQuality.none.commentsHelp')} />} />;
}

/** Las notas por páginas, con «Ver más». */
function Pages({ query, empty }: { query: ReturnType<typeof useMyComments>; empty: ReactNode }) {
    const { t } = useTranslation();
    if (blockedByError(query)) return <ErrorState error={query.error} onRetry={() => void query.refetch()} />;
    if (query.data === undefined) return <SkeletonCard lines={6} />;
    if (query.data.length === 0) return <>{empty}</>;
    return (
        <Card className={cn('igr:overflow-hidden igr:transition-opacity', query.isPlaceholderData && 'igr:opacity-60')} aria-busy={query.isPlaceholderData}>
            <Rows rows={query.data} className="igr:divide-y" />
            {query.hasNextPage ? (
                <div className="igr:border-t igr:p-1.5 igr:text-center">
                    <Button size="sm" variant="ghost" loading={query.isFetchingNextPage} onClick={() => void query.fetchNextPage()}>
                        {t('inboxQuality.more')}
                    </Button>
                </div>
            ) : null}
        </Card>
    );
}

function Rows({ rows, named = false, className }: { rows: ScoreRow[]; named?: boolean; className: string }) {
    return (
        <ul className={className}>
            {rows.map((row) => (
                <li key={row.id} className="igr:p-4 igr:sm:px-5">
                    <ScoreItem row={row} named={named} />
                </li>
            ))}
        </ul>
    );
}
