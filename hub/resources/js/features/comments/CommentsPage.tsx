import { Check, Lock, MessageCircle, Sparkles } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card } from '@/components/ui/card';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { IconTile } from '@/components/ui/icon-tile';
import { Select } from '@/components/ui/input';
import { LockedState } from '@/components/ui/locked-state';
import { EmptyState, ErrorState, PageHeader, StaleNotice } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { useNow } from '@/hooks/useNow';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError, showingStale } from '@/lib/staleQuery';
import { errorMessage } from '@/features/contacts/errors';
import { ChannelIcon } from '@/features/inbox/ChannelIcon';
import { toast } from '@/stores/toast';
import { AiCards } from './AiCards';
import { AutoReplies } from './AutoReplies';
import { type CommentAccount, useComments, useSubscribeComments } from './api';
import { CommentCard } from './CommentCard';
import {
    type CommentFilters,
    failingAccounts,
    openTotal,
    parseAccount,
    parseNetwork,
    parseStatus,
    pendingAccounts,
    statusFilters,
    visibleNetworks,
} from './logic';
import { NetworkIcon } from './NetworkIcon';

/**
 * «Comentarios» (0.53.0, modulos.md M11): `comentarios?estado=&red=&cuenta=`. Los comentarios de las publicaciones de
 * Instagram y Facebook (`GET inbox/comments`): contestar en público, ocultar, marcar listo y escribirle por privado a quien
 * comentó (Meta deja un solo mensaje y hasta 7 días después), con un borrador de la IA si se quiere.
 *
 * Desde la 0.61.0: a la derecha, las respuestas automáticas por palabra clave de cada cuenta (`AutoReplies`); sin cuentas,
 * un ejemplo de cómo funciona en lugar de los filtros vacíos; cada comentario con el avatar de quien comentó.
 *
 * Desde la 0.65.0: la IA en los comentarios (`AiCards` a la derecha), el filtro «Para revisar» (lo que la IA dejó para
 * aprobar o le pasó al equipo) y, en cada comentario, lo que propone con «Enviar», «Editar» y «Descartar».
 *
 * Desde la 0.66.0: la página de LinkedIn. LinkedIn no deja escribir por privado ni ocultar comentarios ajenos, así que sus
 * tarjetas solo ofrecen responder en público y marcar listo; el filtro de redes muestra solo las conectadas.
 *
 * Desde la 0.84.0: los filtros van en una sola fila; la cuenta se elige solo si una red tiene varias; y en el celular, donde
 * los ajustes de la IA y de las palabras clave quedan debajo de la lista, «Automatizar» lleva hasta ellos. Desde la 0.86.0, lo de la IA
 * se cambia en su propia página (`CommentAiPage`).
 */
export function CommentsPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params, setParams] = useSearchParams();
    const allowed = useCan('useInbox');
    const canManage = useCan('manageWorkspace');
    useNow();
    const filters: CommentFilters = { status: parseStatus(params.get('estado')), network: parseNetwork(params.get('red')), account: parseAccount(params.get('cuenta')) };
    const list = useComments(workspace.id, filters, allowed);
    const set = (next: Partial<CommentFilters>) => {
        const merged = { ...filters, ...next };
        const q = new URLSearchParams(params);
        if (merged.status !== 'open') q.set('estado', merged.status);
        else q.delete('estado');
        if (merged.network) q.set('red', merged.network);
        else q.delete('red');
        if (merged.account) q.set('cuenta', merged.account);
        else q.delete('cuenta');
        setParams(q, { replace: true });
    };

    if (!allowed) {
        return (
            <div className="igr:space-y-5">
                <PageHeader title={t('comments.title')} description={t('comments.description')} />
                <LockedState title={t('comments.forbiddenTitle')} description={t('comments.forbidden')} />
            </div>
        );
    }
    const first = list.data?.pages[0];
    const meta = first?.meta;
    const rows = list.data?.pages.flatMap((p) => p.data) ?? [];
    const accounts = meta?.accounts ?? [];
    const networks = visibleNetworks(accounts, filters.network);

    const filtersBar = (
        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
            <SegmentedControl
                size="sm"
                label={t('comments.statusLabel')}
                value={filters.status}
                onChange={(status) => set({ status })}
                options={statusFilters(meta?.review ?? 0, accounts.some((a) => a.ai), filters.status).map((s) => ({
                    value: s,
                    label:
                        s === 'open' && meta
                            ? t('comments.status.openCount', { count: openTotal(meta.open) })
                            : s === 'review' && meta && meta.review > 0
                              ? t('comments.status.reviewCount', { count: meta.review })
                              : t(`comments.status.${s}`),
                }))}
            />
            {networks.length > 1 ? (
                <ChipGroup label={t('comments.networkLabel')} scroll>
                    <Chip pressed={filters.network === null} onClick={() => set({ network: null })}>
                        {t('comments.allNetworks')}
                    </Chip>
                    {networks.map((n) => (
                        <Chip key={n} pressed={filters.network === n} count={meta?.open[n] ?? undefined} onClick={() => set({ network: n })}>
                            <NetworkIcon network={n} />
                            {t(`comments.networks.${n}`)}
                        </Chip>
                    ))}
                </ChipGroup>
            ) : null}
            {accounts.length > networks.length || filters.account !== null ? (
                <Select aria-label={t('comments.accountLabel')} className="igr:h-8 igr:w-auto igr:min-w-48" value={filters.account ?? ''} onChange={(e) => set({ account: e.target.value || null })}>
                    <option value="">{t('comments.allAccounts')}</option>
                    {accounts.map((a) => (
                        <option key={a.id} value={a.id}>
                            {t(`comments.networks.${a.network}`)} · {a.name}
                        </option>
                    ))}
                </Select>
            ) : null}
        </div>
    );

    return (
        <div className="igr:space-y-5">
            <PageHeader
                title={t('comments.title')}
                description={t('comments.description')}
                actions={
                    canManage && accounts.length > 0 ? (
                        <Button asChild variant="outline" className="igr:xl:hidden">
                            <a href="#comments-ai">
                                <Sparkles className="igr:text-ai-icon" />
                                {t('comments.automate')}
                            </a>
                        </Button>
                    ) : null
                }
            />
            {showingStale(list) ? <StaleNotice className="igr:rounded-lg" /> : null}
            {blockedByError(list) ? <ErrorState error={list.error} onRetry={() => void list.refetch()} /> : null}
            {meta && accounts.length === 0 ? <NoAccounts /> : null}
            {list.isPending ? (
                <div className="igr:space-y-3" aria-busy>
                    {[0, 1, 2].map((i) => (
                        <Card key={i} className="igr:flex igr:gap-3 igr:p-4 igr:sm:p-5">
                            <Skeleton className="igr:size-9 igr:shrink-0 igr:rounded-full" />
                            <div className="igr:flex-1 igr:space-y-3">
                                <Skeleton className="igr:h-8 igr:w-40" />
                                <Skeleton className="igr:h-4 igr:max-w-96" />
                                <Skeleton className="igr:h-8 igr:w-56" />
                            </div>
                        </Card>
                    ))}
                </div>
            ) : null}
            {accounts.length > 0 ? (
                <div className="igr:grid igr:gap-6 igr:xl:grid-cols-[minmax(0,1fr)_360px] igr:xl:items-start">
                    <div className="igr:min-w-0 igr:space-y-4">
                        <SyncErrorNotice accounts={accounts} />
                        <SetupNotice accounts={accounts} />
                        {filtersBar}
                        {meta && rows.length === 0 ? (
                            <EmptyState size="compact" icon={Check} title={t(`comments.empty.${filters.status}`)} description={t('comments.emptyHint')} />
                        ) : null}
                        <ul className="igr:space-y-3" data-testid="comments-list">
                            {rows.map((c) => (
                                <li key={c.id}>
                                    <CommentCard comment={c} privateDays={meta?.private_days ?? 7} showAccount={accounts.length > 1 && filters.account === null} />
                                </li>
                            ))}
                        </ul>
                        {list.hasNextPage ? (
                            <div className="igr:flex igr:justify-center">
                                <Button variant="outline" loading={list.isFetchingNextPage} onClick={() => void list.fetchNextPage()}>
                                    {t('comments.more')}
                                </Button>
                            </div>
                        ) : null}
                    </div>
                    <aside className="igr:space-y-4 igr:xl:sticky igr:xl:top-4 igr:xl:max-h-[calc(100dvh-50px)] igr:xl:overflow-y-auto igr:xl:pb-1">
                        <AiCards />
                        <AutoReplies accounts={accounts} />
                    </aside>
                </div>
            ) : null}
        </div>
    );
}

/**
 * Sin cuentas conectadas (0.61.0): qué hace la pantalla con un ejemplo de verdad (un comentario que pregunta el precio,
 * la respuesta en público y el mensaje privado que le llega) y el botón para conectar.
 */
function NoAccounts() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Card className="igr:overflow-hidden">
            <div className="igr:grid igr:gap-8 igr:p-6 igr:md:p-8 igr:lg:grid-cols-[minmax(0,1fr)_minmax(0,420px)] igr:lg:items-center">
                <div className="igr:space-y-4">
                    <IconTile icon={MessageCircle} tone="indigo" size="lg" />
                    <div>
                        <h2 className="igr:text-title igr:font-semibold">{t('comments.noAccountsTitle')}</h2>
                        <p className="igr:mt-1 igr:max-w-prose igr:text-body igr:text-muted-foreground">{t('comments.noAccounts')}</p>
                    </div>
                    <ul className="igr:space-y-2 igr:text-support">
                        {(['one', 'two', 'three'] as const).map((k) => (
                            <li key={k} className="igr:flex igr:items-start igr:gap-2">
                                <Check className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success-icon" aria-hidden />
                                {t(`comments.benefits.${k}`)}
                            </li>
                        ))}
                    </ul>
                    <div className="igr:flex igr:flex-wrap igr:gap-2">
                        <Button asChild>
                            <Link to={`/w/${workspace.id}/conexiones?tarjeta=meta`}>{t('comments.connect')}</Link>
                        </Button>
                        <Button asChild variant="outline">
                            <Link to={`/w/${workspace.id}/conexiones?tarjeta=linkedin`}>
                                <NetworkIcon network="linkedin" />
                                {t('comments.connectLinkedIn')}
                            </Link>
                        </Button>
                    </div>
                </div>
                <figure aria-label={t('comments.example.label')} className="igr:space-y-3 igr:rounded-xl igr:bg-muted/60 igr:p-4 igr:md:p-5">
                    <figcaption className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('comments.example.label')}</figcaption>
                    <div className="igr:flex igr:items-start igr:gap-2.5">
                        <Avatar name={t('comments.example.author')} size="sm" className="igr:mt-0.5" />
                        <div className="igr:min-w-0 igr:rounded-xl igr:rounded-tl-sm igr:bg-card igr:px-3 igr:py-2 igr:shadow-xs">
                            <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:font-semibold">
                                <ChannelIcon channel="instagram" />
                                {t('comments.example.author')}
                            </p>
                            <p className="igr:text-support">{t('comments.example.comment')}</p>
                        </div>
                    </div>
                    <div className="igr:ml-10 igr:border-l-2 igr:border-border-strong igr:pl-3">
                        <p className="igr:text-caption igr:text-muted-foreground">{t('comments.example.publicLabel')}</p>
                        <p className="igr:text-support">{t('comments.example.public')}</p>
                    </div>
                    <div className="igr:ml-10 igr:space-y-1">
                        <p className="igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                            <Lock className="igr:size-3" aria-hidden />
                            {t('comments.example.privateLabel')}
                        </p>
                        <p className="igr:rounded-xl igr:rounded-tl-sm igr:bg-success-soft igr:px-3 igr:py-2 igr:text-support">{t('comments.example.private')}</p>
                    </div>
                </figure>
            </div>
        </Card>
    );
}

/** Las cuentas conectadas antes de la 0.53.0: sus comentarios no llegan hasta activarlos. */
function SetupNotice({ accounts }: { accounts: CommentAccount[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageWorkspace');
    const subscribe = useSubscribeComments(workspace.id);
    const pending = pendingAccounts(accounts);
    if (pending.length === 0) return null;
    return (
        <Callout tone="info" title={t('comments.setup.title')}>
            <p>{t('comments.setup.body')}</p>
            <ul className="igr:mt-2 igr:space-y-1.5">
                {pending.map((a) => (
                    <li key={a.id} className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                        <NetworkIcon network={a.network} />
                        <span className="igr:font-medium">{a.name}</span>
                        {canManage ? (
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={subscribe.isPending}
                                onClick={() =>
                                    subscribe.mutate(a.id, {
                                        onSuccess: () => toast.success(t('comments.setup.done', { name: a.name })),
                                        onError: (e) => toast.error(errorMessage(e, t)),
                                    })
                                }
                            >
                                {t('comments.setup.activate')}
                            </Button>
                        ) : (
                            <span className="igr:text-muted-foreground">{t('comments.setup.askAdmin')}</span>
                        )}
                    </li>
                ))}
            </ul>
        </Callout>
    );
}

/** LinkedIn se consulta cada 5 minutos: si la última vez falló, el motivo y a dónde ir a arreglarlo. */
function SyncErrorNotice({ accounts }: { accounts: CommentAccount[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageWorkspace');
    const failing = failingAccounts(accounts);
    if (failing.length === 0) return null;
    return (
        <Callout
            tone="warning"
            title={t('comments.syncError.title')}
            action={
                canManage ? (
                    <Button asChild size="sm" variant="outline">
                        <Link to={`/w/${workspace.id}/conexiones?tarjeta=linkedin`}>{t('comments.syncError.go')}</Link>
                    </Button>
                ) : null
            }
        >
            <ul className="igr:space-y-1.5">
                {failing.map((a) => (
                    <li key={a.id} className="igr:flex igr:items-start igr:gap-2">
                        <NetworkIcon network={a.network} className="igr:mt-0.5 igr:shrink-0" />
                        <span>
                            <span className="igr:font-medium igr:text-foreground">{a.name}:</span> {a.error}
                        </span>
                    </li>
                ))}
            </ul>
            <p className="igr:mt-1.5">{t('comments.syncError.body')}</p>
        </Callout>
    );
}
