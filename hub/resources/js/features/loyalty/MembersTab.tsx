import { Search, Users } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Avatar } from '@/components/ui/avatar';
import { Card } from '@/components/ui/card';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { Input, Select } from '@/components/ui/input';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useDebounced } from '@/hooks/useDebounced';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { useLoyaltyMembers } from './api';
import type { LoyaltyOverview } from './types';
import { TierMedal } from './visuals';

/** Miembros del programa con sus saldos y su nivel (filtro por nivel con su conteo); cada fila abre la pestaña Fidelización del perfil. */
export function MembersTab({ data }: { data: LoyaltyOverview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [q, setQ] = useState('');
    const [tier, setTier] = useState('');
    const [sort, setSort] = useState('points');
    const [page, setPage] = useState(1);
    const search = useDebounced(q.trim(), 300);
    const members = useLoyaltyMembers(workspace.id, { q: search, tier, sort, page });
    const tiers = [...data.tiers].sort((a, b) => a.rank - b.rank);
    const tierIndex = new Map(tiers.map((x, i) => [x.id, i]));

    return (
        <div className="igr:space-y-3">
            {data.tiers.length > 0 ? (
                <ChipGroup label={t('loyalty.members.tier')} scroll>
                    <Chip
                        pressed={tier === ''}
                        onClick={() => {
                            setTier('');
                            setPage(1);
                        }}
                    >
                        {t('loyalty.members.allTiers')}
                    </Chip>
                    {tiers.map((x, i) => (
                        <Chip
                            key={x.id}
                            pressed={tier === x.id}
                            onClick={() => {
                                setTier(x.id);
                                setPage(1);
                            }}
                        >
                            <TierMedal index={i} count={tiers.length} size="sm" className="igr:-ml-1.5 igr:size-5 igr:ring-0 igr:[&_svg]:size-3" />
                            {x.name}
                        </Chip>
                    ))}
                </ChipGroup>
            ) : null}
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                {/* Una sola fila desde la tableta (0.59.0): la búsqueda crece y los filtros toman su ancho. */}
                <div className="igr:relative igr:w-full igr:sm:w-80">
                    <Search className="igr:absolute igr:top-1/2 igr:left-2.5 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" />
                    <Input
                        aria-label={t('loyalty.members.search')}
                        placeholder={t('loyalty.members.search')}
                        className="igr:w-full igr:pl-8"
                        value={q}
                        onChange={(e) => {
                            setQ(e.target.value);
                            setPage(1);
                        }}
                    />
                </div>
                <Select
                    aria-label={t('loyalty.members.sort')}
                    className="igr:w-auto"
                    value={sort}
                    onChange={(e) => {
                        setSort(e.target.value);
                        setPage(1);
                    }}
                >
                    {['points', 'wallet', 'recent'].map((s) => (
                        <option key={s} value={s}>
                            {t(`loyalty.members.sortBy.${s}`)}
                        </option>
                    ))}
                </Select>
            </div>
            <StaleLine query={members} />
            {blockedByError(members) ? (
                <ErrorState error={members.error} onRetry={() => void members.refetch()} />
            ) : members.isPending ? (
                <Card className="igr:divide-y igr:overflow-hidden" aria-busy>
                    {[0, 1, 2, 3, 4, 5].map((i) => (
                        <div key={i} className="igr:flex igr:items-center igr:gap-3 igr:px-4 igr:py-3">
                            <Skeleton className="igr:size-9 igr:rounded-full" />
                            <div className="igr:flex-1 igr:space-y-1.5">
                                <Skeleton className="igr:h-3.5 igr:w-40" />
                                <Skeleton className="igr:h-3 igr:w-56" />
                            </div>
                            <Skeleton className="igr:h-5 igr:w-16 igr:rounded-full" />
                            <Skeleton className="igr:h-4 igr:w-14" />
                        </div>
                    ))}
                </Card>
            ) : members.data.data.length === 0 ? (
                <EmptyState icon={Users} title={t('loyalty.members.emptyTitle')} description={search !== '' || tier !== '' ? t('loyalty.members.emptyFiltered') : t('loyalty.members.emptyHelp')} />
            ) : (
                <Card className="igr:overflow-hidden">
                    <Table>
                        <THead>
                            <TR>
                                <TH>{t('loyalty.members.contact')}</TH>
                                <TH>{t('loyalty.members.tier')}</TH>
                                <TH className="igr:text-right">{data.program.currency_name}</TH>
                                <TH className="igr:text-right">{t('loyalty.members.wallet')}</TH>
                                <TH>{t('loyalty.members.expiring')}</TH>
                                <TH className="igr:text-right">{t('loyalty.members.orders')}</TH>
                            </TR>
                        </THead>
                        <TBody>
                            {members.data.data.map((m) => (
                                <TR key={m.id}>
                                    <TD>
                                        <div className="igr:flex igr:min-w-0 igr:items-center igr:gap-2.5">
                                            <Avatar name={m.name !== '' ? m.name : null} seed={m.id} size="sm" />
                                            <div className="igr:min-w-0">
                                                <Link to={`/w/${workspace.id}/contactos/${m.id}?tab=fidelizacion`} className="igr:block igr:truncate igr:font-medium igr:hover:underline">
                                                    {m.name !== '' ? m.name : t('loyalty.members.noName')}
                                                </Link>
                                                {m.email ? <p className="igr:truncate igr:text-caption igr:text-muted-foreground">{m.email}</p> : null}
                                            </div>
                                        </div>
                                    </TD>
                                    <TD>
                                        {m.tier ? (
                                            <span className="igr:inline-flex igr:items-center igr:gap-1.5 igr:whitespace-nowrap igr:text-support">
                                                <TierMedal index={Math.max(0, tierIndex.get(m.tier.id) ?? 0)} count={tiers.length} size="sm" className="igr:size-5 igr:ring-0 igr:[&_svg]:size-3" />
                                                {m.tier.name}
                                            </span>
                                        ) : (
                                            <span className="igr:text-muted-foreground">—</span>
                                        )}
                                    </TD>
                                    <TD className="igr:text-right igr:font-medium igr:tabular-nums">{formatNumber(m.points, workspace.locale)}</TD>
                                    <TD className="igr:text-right igr:tabular-nums">{formatMoney(m.wallet, data.currency, workspace.locale)}</TD>
                                    <TD className="igr:text-caption igr:text-muted-foreground">
                                        {m.points_expiring > 0 && m.points_expiring_at
                                            ? t('loyalty.members.expiringOn', { points: formatNumber(m.points_expiring, workspace.locale), date: formatDate(m.points_expiring_at, workspace.locale) })
                                            : '—'}
                                    </TD>
                                    <TD className="igr:text-right igr:tabular-nums">{formatNumber(m.orders_count, workspace.locale)}</TD>
                                </TR>
                            ))}
                        </TBody>
                    </Table>
                </Card>
            )}
            {members.data && members.data.meta.total > 0 ? (
                <div className="igr:flex igr:items-center igr:justify-between igr:text-caption igr:text-muted-foreground">
                    <span>{t('loyalty.members.total', { count: members.data.meta.total, n: formatNumber(members.data.meta.total, workspace.locale) })}</span>
                    <div className={cn('igr:flex igr:gap-2', members.data.meta.last_page <= 1 && 'igr:hidden')}>
                        <Button variant="outline" size="sm" disabled={page <= 1} onClick={() => setPage(page - 1)}>
                            {t('loyalty.members.prev')}
                        </Button>
                        <Button variant="outline" size="sm" disabled={page >= members.data.meta.last_page} onClick={() => setPage(page + 1)}>
                            {t('loyalty.members.next')}
                        </Button>
                    </div>
                </div>
            ) : null}
        </div>
    );
}
