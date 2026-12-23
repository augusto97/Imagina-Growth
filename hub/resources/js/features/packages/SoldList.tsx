import { ChevronRight, Download, Search, Ticket } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { Avatar } from '@/components/ui/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Chip, ChipGroup } from '@/components/ui/chip';
import { Input, Select } from '@/components/ui/input';
import { EmptyState, ErrorState, StaleNotice } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useDebounced } from '@/hooks/useDebounced';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatDate, formatNumber } from '@/lib/format';
import { blockedByError, showingStale } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { purchasesExportUrl, usePurchases } from './api';
import { expiryText, leftText, linkWorks, parsePurchaseState, purchaseBadge, visibleStates } from './logic';
import type { PackagePurchase, PurchaseFilters, SessionPackage } from './types';

/**
 * «Vendidos» (0.83.0): quién compró, cuándo, cuánto le queda y cuándo vence, con sus filtros en la dirección (`estado`, `de` y `q`) y la
 * descarga con esos mismos filtros. El servidor solo manda los de las personas que puede ver quien mira.
 */
export function SoldList({ packages, onOpen }: { packages: SessionPackage[]; onOpen: (id: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canExport = useCan('exportContacts');
    const [params, setParams] = useSearchParams();
    const [text, setText] = useState(params.get('q') ?? '');
    const q = useDebounced(text.trim(), 350);
    const filters: PurchaseFilters = { state: parsePurchaseState(params.get('estado')), package: params.get('de') ?? '', q };
    const list = usePurchases(workspace.id, filters);
    const set = (key: 'estado' | 'de' | 'q', value: string) =>
        setParams(
            (before) => {
                const p = new URLSearchParams(before);
                if (value === '' || (key === 'estado' && value === 'active')) p.delete(key);
                else p.set(key, value);
                return p;
            },
            { replace: true },
        );
    useEffect(() => {
        if ((params.get('q') ?? '') !== q) set('q', q);
        // Solo cuando cambia lo buscado: la dirección la escribe esta pantalla.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [q]);

    const counts = list.data?.pages[0]?.counts;
    const rows = list.data?.pages.flatMap((p) => p.data) ?? [];
    const filtered = filters.q !== '' || filters.package !== '';
    const never = counts !== undefined && !filtered && counts.all === 0 && counts.pending === 0;

    if (blockedByError(list)) return <ErrorState error={list.error} onRetry={() => void list.refetch()} />;
    if (never) return <EmptyState bordered={false} icon={Ticket} title={t('packages.sold.none')} description={t('packages.sold.noneHelp')} />;

    return (
        <div className="igr:space-y-3">
            {showingStale(list) ? <StaleNotice className="igr:rounded-lg" /> : null}
            <div className="igr:flex igr:flex-col igr:gap-2 igr:sm:flex-row">
                <div className="igr:relative igr:flex-1">
                    <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-3 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                    <Input type="search" className="igr:pl-9" aria-label={t('packages.sold.search')} placeholder={t('packages.sold.search')} maxLength={120} value={text} onChange={(e) => setText(e.target.value)} />
                </div>
                {packages.length > 1 ? (
                    <Select aria-label={t('packages.sold.packageLabel')} className="igr:sm:w-56" value={filters.package} onChange={(e) => set('de', e.target.value)}>
                        <option value="">{t('packages.sold.allPackages')}</option>
                        {packages.map((p) => (
                            <option key={p.id} value={p.id}>
                                {p.name}
                            </option>
                        ))}
                    </Select>
                ) : null}
                {canExport && rows.length > 0 ? (
                    <Button asChild variant="outline">
                        <a href={purchasesExportUrl(workspace.id, filters)} download onClick={() => toast.success(t('packages.sold.exporting'))}>
                            <Download aria-hidden />
                            {t('packages.sold.export')}
                        </a>
                    </Button>
                ) : null}
            </div>
            <ChipGroup label={t('packages.sold.stateLabel')} scroll>
                {visibleStates(counts, filters.state).map((s) => (
                    <Chip key={s} pressed={filters.state === s} count={counts ? formatNumber(counts[s], workspace.locale) : undefined} onClick={() => set('estado', s)}>
                        {t(`packages.sold.states.${s}`)}
                    </Chip>
                ))}
            </ChipGroup>
            {list.isPending ? <Skeleton className="igr:h-48 igr:rounded-xl" /> : null}
            {list.data && rows.length === 0 ? <EmptyState size="compact" icon={Ticket} title={filtered ? t('packages.sold.noResults') : t(`packages.sold.empty.${filters.state}`)} /> : null}
            {rows.length > 0 ? (
                <ul className="igr:divide-y igr:overflow-hidden igr:rounded-xl igr:border igr:bg-card" data-testid="sold-list">
                    {rows.map((p) => (
                        <li key={p.id}>
                            <SoldRow purchase={p} onOpen={() => onOpen(p.id)} />
                        </li>
                    ))}
                </ul>
            ) : null}
            {list.hasNextPage ? (
                <div className="igr:flex igr:justify-center">
                    <Button variant="outline" loading={list.isFetchingNextPage} onClick={() => void list.fetchNextPage()}>
                        {t('packages.sold.more')}
                    </Button>
                </div>
            ) : null}
        </div>
    );
}

function SoldRow({ purchase: p, onOpen }: { purchase: PackagePurchase; onOpen: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [now] = useState(() => Date.now());
    const badge = purchaseBadge(p);
    const name = p.contact?.name ?? p.contact?.phone ?? p.contact?.email ?? t('packages.someone');
    const state = p.status === 'pending' ? t(linkWorks(p, now) ? 'packages.waiting' : 'packages.linkOver') : [leftText(p, t), expiryText(p, workspace, t)].filter((x) => x !== null).join(' · ');
    return (
        <button type="button" onClick={onOpen} className="igr:flex igr:w-full igr:items-center igr:gap-3 igr:px-4 igr:py-3 igr:text-left igr:transition-colors igr:hover:bg-accent/40 igr:focus-visible:bg-accent/40 igr:focus-visible:outline-none">
            <Avatar name={name} seed={p.contact?.id} size="sm" className="igr:max-sm:hidden" />
            <span className="igr:min-w-0 igr:flex-1">
                <span className="igr:block igr:truncate igr:text-body igr:font-medium">{name}</span>
                <span className="igr:block igr:text-support igr:break-words igr:text-muted-foreground">{p.name}</span>
                <span className="igr:block igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                    <span className="igr:font-medium igr:text-foreground">{state}</span>
                    {p.paid_at !== null ? ` · ${t('packages.bought', { date: formatDate(p.paid_at, workspace.locale, workspace.timezone) })}` : null}
                </span>
            </span>
            <Badge variant={badge.tone} className="igr:shrink-0">
                {t(`packages.status.${badge.key}`)}
            </Badge>
            <ChevronRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
        </button>
    );
}
