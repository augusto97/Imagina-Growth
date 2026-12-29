import { Archive, ArchiveRestore, ClipboardPen, MoreHorizontal, Pause, Pencil, Play, Plus, Send, Ticket, Trash2, Users } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import type { Service } from '@/features/agenda/types';
import { errorMessage } from '@/features/contacts/errors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { plusTax } from '@/lib/plusTax';
import { toast } from '@/stores/toast';
import { usePackageMutations, usePackages } from './api';
import { LazySellDialogs } from './LazyPackages';
import { PackageEditor } from './PackageEditor';
import { PackageIssueNote } from './PackageIssueNote';
import { SoldList } from './SoldList';
import type { PackageAction, SessionPackage } from './types';

/**
 * Agenda → Paquetes (0.83.0, docs/diseno/paquetes-sesiones.md §2 y §5): «Tus paquetes», lo que se vende, y «Vendidos», lo que compró cada
 * persona (`?ver=vendidos`). Sin paquetes solo explica para qué sirven y ofrece crear el primero.
 */
export function PackagesTab({ services, onOpen }: { services: Service[]; onOpen: (purchase: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [params, setParams] = useSearchParams();
    const packages = usePackages(workspace.id);
    const canInbox = useCan('useInbox');
    const canLeads = useCan('useLeads');
    const canSell = canInbox && canLeads;
    const [editing, setEditing] = useState<SessionPackage | 'new' | null>(null);
    const [selling, setSelling] = useState<{ mode: 'sell' | 'register'; packageId: string | null } | null>(null);
    const [mode, setMode] = useState<'sell' | 'register'>('sell');
    const view = params.get('ver') === 'vendidos' || params.has('paquete') ? 'sold' : 'mine';
    const show = (next: 'mine' | 'sold', of = '') => {
        const p = new URLSearchParams(params);
        ['ver', 'estado', 'de', 'q'].forEach((k) => p.delete(k));
        if (next === 'sold') p.set('ver', 'vendidos');
        if (of !== '') p.set('de', of);
        setParams(p, { replace: true });
    };
    const sell = (next: 'sell' | 'register', packageId: string | null = null) => {
        setMode(next);
        setSelling({ mode: next, packageId });
    };

    if (blockedByError(packages)) return <ErrorState error={packages.error} onRetry={() => void packages.refetch()} />;
    if (packages.data === undefined) return <Skeleton className="igr:h-56 igr:rounded-xl" />;
    const { data: items, currency, can_manage: manage } = packages.data;
    const canCreate = manage && services.some((s) => s.active);
    const create = (
        <Button size="sm" onClick={() => setEditing('new')}>
            <Plus aria-hidden />
            {t('packages.list.new')}
        </Button>
    );

    return (
        <div className="igr:space-y-3">
            <StaleLine query={packages} />
            {items.length === 0 ? (
                <EmptyState
                    bordered={false}
                    icon={Ticket}
                    title={t('packages.list.emptyTitle')}
                    description={
                        <>
                            {t('packages.list.emptyHelp')}
                            {manage ? null : ` ${t('packages.list.emptyViewer')}`}
                        </>
                    }
                    // Sin servicios activos no hay qué empaquetar: la agenda ya ofrece crear el primero, arriba.
                    action={canCreate ? create : undefined}
                />
            ) : (
                <>
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                        <SegmentedControl
                            label={t('packages.views.label')}
                            value={view}
                            onChange={(v) => show(v)}
                            options={[
                                { value: 'mine', label: t('packages.views.mine') },
                                { value: 'sold', label: t('packages.views.sold') },
                            ]}
                        />
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                            {canSell ? (
                                <>
                                    <Button size="sm" variant="outline" onClick={() => sell('register')}>
                                        <ClipboardPen aria-hidden />
                                        {t('packages.register')}
                                    </Button>
                                    <Button size="sm" variant="outline" onClick={() => sell('sell')}>
                                        <Send aria-hidden />
                                        {t('packages.sell')}
                                    </Button>
                                </>
                            ) : null}
                            {canCreate && view === 'mine' ? create : null}
                        </div>
                    </div>
                    {view === 'sold' ? (
                        <SoldList packages={items} onOpen={onOpen} />
                    ) : (
                        <PackageList items={items} manage={manage} onEdit={setEditing} onSold={(p) => show('sold', p.id)} onSell={canSell ? sell : null} />
                    )}
                </>
            )}
            {editing !== null ? <PackageEditor item={editing === 'new' ? null : editing} services={services} currency={currency} onClose={() => setEditing(null)} /> : null}
            <LazySellDialogs
                mode={mode}
                open={selling !== null}
                onOpenChange={(o) => !o && setSelling(null)}
                contact={null}
                packageId={selling?.packageId ?? null}
                onSold={(p) => {
                    // Lo registrado se abre para revisarlo; el enlace de una venta se queda a la mano para copiarlo.
                    if (selling?.mode === 'register') onOpen(p.id);
                }}
            />
        </div>
    );
}

function PackageList({ items, manage, onEdit, onSold, onSell }: { items: SessionPackage[]; manage: boolean; onEdit: (p: SessionPackage) => void; onSold: (p: SessionPackage) => void; onSell: ((mode: 'sell' | 'register', id: string) => void) | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { state, remove } = usePackageMutations(workspace.id);
    const [removing, setRemoving] = useState<SessionPackage | null>(null);
    const [archivedOpen, setArchivedOpen] = useState(false);
    const current = items.filter((p) => p.state !== 'archived');
    const archived = items.filter((p) => p.state === 'archived');
    const failed = (e: unknown) => toast.error(errorMessage(e, t));
    const change = (p: SessionPackage, next: PackageAction) => state.mutate({ id: p.id, state: next }, { onSuccess: () => toast.success(t(`packages.list.done.${next}`)), onError: failed });
    const row = (p: SessionPackage) => (
        <PackageRow key={p.id} item={p} manage={manage} busy={state.isPending} onEdit={() => onEdit(p)} onSold={() => onSold(p)} onSell={onSell !== null ? (mode) => onSell(mode, p.id) : null} onChange={(next) => change(p, next)} onRemove={() => setRemoving(p)} />
    );
    return (
        <>
            <p className="igr:text-support igr:text-muted-foreground">{t('packages.list.help')}</p>
            {current.length > 0 ? <ul className="igr:divide-y igr:overflow-hidden igr:rounded-xl igr:border igr:bg-card">{current.map(row)}</ul> : null}
            {archived.length > 0 ? (
                <div className="igr:space-y-2">
                    <Button variant="ghost" size="sm" className="igr:-ml-2" aria-expanded={archivedOpen} onClick={() => setArchivedOpen(!archivedOpen)}>
                        <Archive aria-hidden />
                        {t('packages.list.archivedTitle', { count: archived.length })}
                    </Button>
                    {archivedOpen ? <ul className="igr:divide-y igr:overflow-hidden igr:rounded-xl igr:border igr:bg-card">{archived.map(row)}</ul> : null}
                </div>
            ) : null}
            <ConfirmDialog
                open={removing !== null}
                onOpenChange={(open) => (!open ? setRemoving(null) : undefined)}
                title={t('packages.list.deleteTitle', { name: removing?.name ?? '' })}
                description={t('packages.list.deleteHelp')}
                confirmLabel={t('packages.list.deleteConfirm')}
                tone="danger"
                loading={remove.isPending}
                onConfirm={() =>
                    removing &&
                    remove.mutate(removing.id, {
                        // Si alguien lo compró mientras tanto, el servidor lo archiva y dice por qué.
                        onSuccess: (r) => {
                            toast.success(r.deleted ? t('packages.list.done.deleted') : (r.message ?? t('packages.list.done.archive')));
                            setRemoving(null);
                        },
                        onError: failed,
                    })
                }
            />
        </>
    );
}

function PackageRow({
    item: p,
    manage,
    busy,
    onEdit,
    onSold,
    onSell,
    onChange,
    onRemove,
}: {
    item: SessionPackage;
    manage: boolean;
    busy: boolean;
    onEdit: () => void;
    onSold: () => void;
    onSell: ((mode: 'sell' | 'register') => void) | null;
    onChange: (next: PackageAction) => void;
    onRemove: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const money = (v: string) => formatMoney(v, p.currency, workspace.locale);
    return (
        <li className="igr:relative igr:flex igr:items-start igr:gap-3 igr:px-4 igr:py-3 igr:transition-colors igr:hover:bg-accent/40">
            <div className="igr:min-w-0 igr:flex-1">
                <div className="igr:flex igr:min-w-0 igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
                    {manage && p.state !== 'archived' ? (
                        <button
                            type="button"
                            onClick={onEdit}
                            className="igr:min-w-0 igr:text-left igr:text-body igr:font-medium igr:break-words igr:after:absolute igr:after:inset-0 igr:focus-visible:underline igr:focus-visible:outline-none"
                        >
                            {p.name}
                        </button>
                    ) : (
                        <span className="igr:min-w-0 igr:text-body igr:font-medium igr:break-words">{p.name}</span>
                    )}
                    {p.state !== 'on_sale' ? (
                        <Badge variant="outline" className="igr:shrink-0">
                            {t(`packages.list.${p.state}`)}
                        </Badge>
                    ) : null}
                </div>
                <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                    {[t('packages.sessions', { count: p.sessions }), plusTax(money(p.price), p.plus_tax, p.price), t('packages.perSession', { amount: money(p.per_session) }), p.valid_days === null ? t('packages.noExpiry') : t('packages.list.validDays', { days: p.valid_days })].join(' · ')}
                </p>
                {p.sold > 0 ? (
                    <button type="button" onClick={onSold} className="igr:relative igr:z-10 igr:mt-1 igr:inline-flex igr:items-center igr:gap-1.5 igr:py-1 igr:text-caption igr:font-medium igr:text-primary igr:tabular-nums igr:hover:underline">
                        <Users className="igr:size-3.5" aria-hidden />
                        {t('packages.list.sold', { count: p.sold })} · {t('packages.list.inUse', { count: p.in_use })}
                    </button>
                ) : null}
                {p.issue !== null ? <PackageIssueNote issue={p.issue} /> : null}
            </div>
            {manage || onSell !== null ? (
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <Button variant="ghost" size="icon" className="igr:relative igr:z-10 igr:shrink-0" aria-label={t('packages.list.more', { name: p.name })}>
                            <MoreHorizontal />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                        {onSell !== null && p.state === 'on_sale' ? (
                            <DropdownMenuItem onSelect={() => onSell('sell')}>
                                <Send />
                                {t('packages.sell')}
                            </DropdownMenuItem>
                        ) : null}
                        {onSell !== null ? (
                            <DropdownMenuItem onSelect={() => onSell('register')}>
                                <ClipboardPen />
                                {t('packages.register')}
                            </DropdownMenuItem>
                        ) : null}
                        {manage ? (
                            <>
                                {onSell !== null ? <DropdownMenuSeparator /> : null}
                                {p.state !== 'archived' ? (
                                    <>
                                        <DropdownMenuItem onSelect={onEdit}>
                                            <Pencil />
                                            {t('packages.list.edit')}
                                        </DropdownMenuItem>
                                        <DropdownMenuItem disabled={busy} onSelect={() => onChange(p.state === 'on_sale' ? 'pause' : 'resume')}>
                                            {p.state === 'on_sale' ? <Pause /> : <Play />}
                                            {t(p.state === 'on_sale' ? 'packages.list.pause' : 'packages.list.resume')}
                                        </DropdownMenuItem>
                                        <DropdownMenuItem disabled={busy} onSelect={() => onChange('archive')}>
                                            <Archive />
                                            {t('packages.list.archive')}
                                        </DropdownMenuItem>
                                    </>
                                ) : (
                                    <DropdownMenuItem disabled={busy} onSelect={() => onChange('restore')}>
                                        <ArchiveRestore />
                                        {t('packages.list.restore')}
                                    </DropdownMenuItem>
                                )}
                                {/* Si alguien lo compró no se borra: se archiva. */}
                                {p.sold === 0 ? (
                                    <DropdownMenuItem onSelect={onRemove} className="igr:text-destructive">
                                        <Trash2 />
                                        {t('packages.list.delete')}
                                    </DropdownMenuItem>
                                ) : null}
                            </>
                        ) : null}
                    </DropdownMenuContent>
                </DropdownMenu>
            ) : null}
        </li>
    );
}
