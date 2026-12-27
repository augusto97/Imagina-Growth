import { Send } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Navigate, useParams, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROWS } from '@/components/ui/card';
import { Fold } from '@/components/ui/fold';
import { EmptyState, ErrorState, PageHeader } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { dateTimeFormat } from '@/lib/intlCache';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { useRolloutAct, useRolloutTable, useSide } from './api';
import { CarryDialog } from './CarryDialog';
import { ClientDetailSheet } from './ClientDetailSheet';
import { ClientsTable } from './ClientsTable';
import { type Choice, choicesFor, countsText, type Decisions, decide, MANY, pending, picksOf, planOf, tally, toReview } from './model';
import { ImprovementNotice, LookalikeNotice } from './Notices';
import { RolloutCard } from './RolloutCard';
import type { RolloutClient, RolloutHead } from './types';
import { WhatChanges } from './WhatChanges';
import { tallyText } from './words';

/** «Llevar a mis clientes» (M22, 0.94.0, docs/diseno/para-la-agencia.md §2): qué cambia en cada cliente, antes de tocar nada. */
export function RolloutPage() {
    const { templateId = '' } = useParams();
    return useCan('viewAgency') ? <TemplateRollout key={templateId} id={templateId} /> : <Navigate to=".." replace />;
}

function TemplateRollout({ id }: { id: string }) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const table = useRolloutTable(workspace.id, id);
    const act = useRolloutAct(workspace.id);
    const side = useSide(workspace.id);
    const [params, setParams] = useSearchParams();
    const [decisions, setDecisions] = useState<Decisions>({});
    const [seen, setSeen] = useState<string[]>([]);
    const [carrying, setCarrying] = useState(false);
    // Al llevarla o abrir un envío de antes, la vista y el foco van a cómo va: está arriba y la persona viene de más abajo.
    const card = useRef<HTMLDivElement>(null);
    const bar = useRef<HTMLDivElement>(null);
    const [jump, setJump] = useState(0);
    useEffect(() => {
        if (jump === 0) return;
        const frame = requestAnimationFrame(() => {
            card.current?.focus({ preventScroll: true });
            (card.current as Partial<HTMLElement> | null)?.scrollIntoView?.({ block: 'start', behavior: 'smooth' });
        });
        return () => cancelAnimationFrame(frame);
    }, [jump]);
    // Lo que se eligió mirando a cada cliente cuesta volver a hacerlo; marcar o desmarcar, no.
    useUnsaved(Object.values(decisions).some((d) => d.units !== undefined));

    const data = table.data;
    const rollouts = data?.rollouts ?? [];
    const found = params.get('envio') ?? pending(rollouts)?.id ?? null;
    // El que se está mirando sigue a la vista al terminar de publicarlo o deshacerlo: ahí se lee en qué quedó.
    const [last, setLast] = useState<string | null>(null);
    if (found !== null && found !== last) setLast(found);
    const sent = found ?? last;
    const clients = useMemo(() => data?.clients ?? [], [data]);
    const picks = useMemo(() => picksOf(clients, decisions), [clients, decisions]);
    if (blockedByError(table)) {
        return <ErrorState error={table.error} onRetry={() => void table.refetch()} />;
    }

    const kit = data?.template.kind === 'kit';
    const home = `/w/${workspace.id}/agencia`;
    const crumbs = [
        { label: t('agency.title'), to: home },
        { label: t(kit ? 'agency.tabs.kits' : 'agency.tabs.templates'), to: `${home}?tab=${kit ? 'kits' : 'plantillas'}` },
    ];
    if (!data) {
        return (
            <div aria-busy>
                <PageHeader title={t('agencyRollout.loading')} breadcrumb={crumbs} />
                <div className="igr:space-y-4">
                    <Skeleton className="igr:h-36 igr:w-full igr:rounded-xl" />
                    <Skeleton className="igr:h-80 igr:w-full igr:rounded-xl" />
                </div>
            </div>
        );
    }

    const { template } = data;
    const set = (key: 'cliente' | 'envio', value: string | null) =>
        setParams(
            (now) => {
                now.delete(key);
                if (value !== null) now.set(key, value);
                return now;
            },
            { replace: true },
        );
    const day = (iso: string) => dateTimeFormat(i18n.language, { day: 'numeric', month: 'long', year: 'numeric' }).format(new Date(iso));
    const open = clients.find((c) => c.id === params.get('cliente')) ?? null;
    const review = toReview(clients).filter((c) => c.id !== open?.id && !seen.includes(c.id));
    const choices = open ? Object.fromEntries(planOf(open, decisions).map((p) => [p.unit.unit, p.choice])) : {};
    const show = (client: RolloutClient | null) => {
        if (open) setSeen((s) => [...s, open.id]);
        set('cliente', client?.id ?? null);
    };
    const fails = (e: unknown) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined);
    const publish = (client: RolloutClient) => {
        const rollout = client.units.find((u) => u.state === 'draft' && u.rollout !== null)?.rollout;
        if (!rollout) return;
        act.mutate({ rollout, verb: 'publish', clients: [client.id] }, { onSuccess: () => set('envio', rollout), onError: fails });
    };
    /** Lo mismo que se eligió aquí, en los que también la cambiaron y nadie ha mirado. */
    const same = () => {
        if (!open) return;
        const changed = open.units.filter((u) => u.state === 'changed');
        const base = changed[0] ? choices[changed[0].unit] : undefined;
        if (base === undefined) return;
        setDecisions((now) =>
            review.reduce(
                (d, c) => decide(d, c, Object.fromEntries(c.units.filter((u) => u.state === 'changed').map((u) => [u.unit, choices[u.unit] !== undefined && choicesFor(u).includes(choices[u.unit] as Choice) ? (choices[u.unit] as Choice) : base]))),
                now,
            ),
        );
        toast.success(t('agencyRollout.sheet.sameDone', { count: review.length, what: t(`agencyRollout.choices.${base}.title`) }));
        setSeen((s) => [...s, ...review.map((c) => c.id)]);
        set('cliente', null);
    };
    const { clients: count, by } = tally(picks);

    return (
        <div>
            <PageHeader
                title={t('agencyRollout.title', { name: template.name })}
                breadcrumb={crumbs}
                description={[
                    t('agencyRollout.meta.version', { kind: kit ? t('agencyRollout.meta.kit') : t(`agency.templates.kinds.${template.kind}`), version: template.version }),
                    template.saved_at ? t('agencyRollout.meta.saved', { date: day(template.saved_at) }) : null,
                    template.source ? t('agencyRollout.meta.from', { client: template.source.name }) : null,
                ]
                    .filter(Boolean)
                    .join(' · ')}
            />
            <div className="igr:space-y-4">
                <StaleLine query={table} className="igr:mb-0" />
                {sent !== null ? (
                    <div ref={card} tabIndex={-1} className="igr:scroll-mt-4 igr:rounded-xl igr:outline-none">
                        <RolloutCard key={sent} id={sent} />
                    </div>
                ) : null}
                <ImprovementNotice template={template} />
                <LookalikeNotice template={template} clients={clients} />
                <WhatChanges data={data} />
                {/* Con el teclado, de una vez a «Llevar» sin pasar por cada cliente. */}
                {count > 0 && clients.length > MANY ? (
                    <Button size="sm" className="igr:sr-only igr:focus:not-sr-only igr:focus:mb-4 igr:focus:inline-flex igr:focus:px-3 igr:focus:py-2" onClick={() => bar.current?.focus()}>
                        {t('agencyRollout.bar.skip')}
                    </Button>
                ) : null}
                {clients.length === 0 ? (
                    <EmptyState icon={Send} title={t('agencyRollout.clients.empty')} description={t('agencyRollout.clients.emptyHelp')} />
                ) : (
                    <ClientsTable
                        clients={clients}
                        kit={kit}
                        decisions={decisions}
                        onDecisions={setDecisions}
                        onOpen={show}
                        onPublish={publish}
                        onAttach={(c) => side.mutate({ template: template.id, client: c.id, away: false }, { onSuccess: () => toast.success(t('agencyRollout.sheet.attached', { client: c.name })), onError: fails })}
                        busy={act.isPending ? (act.variables.clients?.[0] ?? null) : side.isPending ? side.variables.client : null}
                    />
                )}
                {count > 0 ? (
                    <div
                        ref={bar}
                        tabIndex={-1}
                        role="region"
                        aria-label={t('agencyRollout.bar.label')}
                        className="igr:sticky igr:bottom-3 igr:z-10 igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2 igr:rounded-xl igr:border igr:bg-popover igr:px-3 igr:py-2 igr:shadow-lg igr:focus:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                    >
                        <p className="igr:min-w-0 igr:flex-1 igr:basis-56 igr:text-support igr:text-muted-foreground">{tallyText(t, by)}</p>
                        <Button onClick={() => setCarrying(true)} className="igr:max-sm:w-full">
                            <Send aria-hidden />
                            {t('agencyRollout.bar.carry', { count })}
                        </Button>
                    </div>
                ) : null}
                <History rollouts={rollouts} shown={sent} onSee={(r) => (set('envio', r), setJump((n) => n + 1))} />
            </div>
            <ClientDetailSheet
                template={template}
                client={open}
                choices={choices}
                onChoose={(unit, choice) => open && setDecisions((now) => decide(now, open, { [unit]: choice }))}
                onPublish={() => open && publish(open)}
                publishing={act.isPending}
                others={review.length}
                onSame={same}
                next={open?.state === 'changed' ? (review[0] ?? null) : null}
                onNext={() => show(review[0] ?? null)}
                onClose={() => show(null)}
            />
            {carrying ? (
                <CarryDialog
                    template={template}
                    clients={clients}
                    picks={picks}
                    onClose={() => setCarrying(false)}
                    onDone={(rollout) => {
                        setCarrying(false);
                        setDecisions({});
                        setSeen([]);
                        set('envio', rollout.id);
                        setJump((n) => n + 1);
                    }}
                />
            ) : null}
        </div>
    );
}

/** Lo que ya se llevó de esta plantilla: se puede volver a abrir para deshacerlo. */
function History({ rollouts, shown, onSee }: { rollouts: RolloutHead[]; shown: string | null; onSee: (id: string) => void }) {
    const { t, i18n } = useTranslation();
    const past = rollouts.filter((r) => r.id !== shown);
    if (past.length === 0) {
        return null;
    }
    return (
        <Card className="igr:overflow-hidden">
            <Fold label={t('agencyRollout.history.title', { count: past.length })}>
                <ul className={CARD_ROWS}>
                    {past.map((r) => (
                        <li key={r.id} className={cn(CARD_ROW, 'igr:flex-wrap')}>
                            <div className="igr:min-w-0 igr:flex-1 igr:basis-56">
                                <p className="igr:text-support igr:font-medium">
                                    {t('agencyRollout.history.row', { version: r.version, date: dateTimeFormat(i18n.language, { day: 'numeric', month: 'long' }).format(new Date(r.created_at)) })}
                                </p>
                                <p className="igr:text-caption igr:text-muted-foreground">{countsText(t, r)}</p>
                            </div>
                            <Button size="sm" variant="ghost" onClick={() => onSee(r.id)}>
                                {t('agencyRollout.act.see')}
                            </Button>
                        </li>
                    ))}
                </ul>
            </Fold>
        </Card>
    );
}
