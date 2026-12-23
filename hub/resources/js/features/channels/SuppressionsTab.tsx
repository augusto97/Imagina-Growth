import { Ban, FileUp, Plus, Search } from 'lucide-react';
import { type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { FileField } from '@/components/ui/file-field';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { EmptyState, ErrorState, FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatDate, formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type ChannelKind, type Suppression, useSuppressionMutations, useSuppressions } from './api';
import { fieldError } from './shared';

const REASONS: Suppression['reason'][] = ['bounce', 'complaint', 'unsubscribe', 'rne', 'repep', 'manual', 'wa_block', 'erased'];

/** «No reciben mensajes» (cumplimiento.md §9): quién no recibe, por qué y desde cuándo, en filas. Agregar y traer un registro van en su diálogo. */
export function SuppressionsTab() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canAdmin = useCan('manageWorkspace');
    const [params, setParams] = useState({ q: '', channel: '', reason: '', page: 1 });
    const [search, setSearch] = useState('');
    const list = useSuppressions(workspace.id, params);
    const m = useSuppressionMutations(workspace.id);
    const [adding, setAdding] = useState(false);
    const [importing, setImporting] = useState(false);
    const [removing, setRemoving] = useState<Suppression | null>(null);
    const [value, setValue] = useState({ channel: 'email' as ChannelKind, value: '' });
    const [registry, setRegistry] = useState<{ country: 'CO' | 'MX'; file: File | null }>({ country: (workspace.country === 'MX' ? 'MX' : 'CO'), file: null });

    const add = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        m.add.mutate(value, {
            onSuccess: (r) => {
                toast.success(r.added ? t('channels.suppressions.added') : t('channels.suppressions.exists'));
                setAdding(false);
                setValue({ ...value, value: '' });
            },
        });
    };
    const importRegistry = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        if (!registry.file) return;
        m.registry.mutate(
            { country: registry.country, file: registry.file },
            {
                onSuccess: (r) => {
                    toast.success(t('channels.suppressions.imported', { rows: formatNumber(r.rows), added: formatNumber(r.added) }));
                    if (r.truncated) toast.info(t('channels.suppressions.registryTitle'), t('channels.suppressions.importedPartial'));
                    setRegistry({ ...registry, file: null });
                },
                onError: (err) => toast.error(t('channels.suppressions.registryTitle'), isApiError(err) ? err.message : undefined),
            },
        );
    };

    const filtering = params.q !== '' || params.channel !== '' || params.reason !== '';
    const rows = list.data?.data ?? [];

    return (
        <div className="igr:space-y-4">
            <div className="igr:flex igr:flex-wrap igr:items-start igr:justify-between igr:gap-3">
                <p className="igr:max-w-prose igr:text-support igr:text-muted-foreground">{t('channels.suppressions.description')}</p>
                <div className="igr:flex igr:flex-wrap igr:gap-2">
                    {canAdmin ? (
                        <Button type="button" variant="outline" onClick={() => setImporting(true)}>
                            <FileUp />
                            {t('channels.suppressions.importRegistry')}
                        </Button>
                    ) : null}
                    <Button type="button" onClick={() => setAdding(true)}>
                        <Plus />
                        {t('channels.suppressions.add')}
                    </Button>
                </div>
            </div>
            {/* Sin nadie en la lista no hay nada que buscar (0.84.0, guía v5). */}
            {filtering || rows.length > 0 ? (
                <form
                    className="igr:flex igr:flex-wrap igr:gap-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        setParams({ ...params, q: search.trim(), page: 1 });
                    }}
                >
                    <div className="igr:relative igr:w-full igr:sm:max-w-xs igr:sm:flex-1">
                        <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-3 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden="true" />
                        <Input aria-label={t('channels.suppressions.search')} placeholder={t('channels.suppressions.search')} className="igr:pl-9" value={search} onChange={(e) => setSearch(e.target.value)} />
                    </div>
                    <Select aria-label={t('channels.suppressions.channel')} value={params.channel} onChange={(e) => setParams({ ...params, channel: e.target.value, page: 1 })} className="igr:w-auto igr:max-sm:flex-1">
                        <option value="">{t('channels.suppressions.allChannels')}</option>
                        {(['email', 'whatsapp', 'sms'] as const).map((c) => (
                            <option key={c} value={c}>
                                {t(`channels.tabs.${c}`)}
                            </option>
                        ))}
                    </Select>
                    <Select aria-label={t('channels.suppressions.reason')} value={params.reason} onChange={(e) => setParams({ ...params, reason: e.target.value, page: 1 })} className="igr:w-auto igr:max-w-60 igr:max-sm:flex-1">
                        <option value="">{t('channels.suppressions.allReasons')}</option>
                        {REASONS.map((r) => (
                            <option key={r} value={r}>
                                {t(`channels.suppressions.reasons.${r}`)}
                            </option>
                        ))}
                    </Select>
                </form>
            ) : null}
            <StaleLine query={list} />
            {blockedByError(list) ? (
                <ErrorState error={list.error} onRetry={() => void list.refetch()} />
            ) : list.isPending ? (
                <Skeleton className="igr:h-48 igr:rounded-xl" />
            ) : rows.length === 0 ? (
                <EmptyState
                    icon={Ban}
                    title={t(filtering ? 'channels.suppressions.noMatch' : 'channels.suppressions.empty')}
                    description={filtering ? undefined : t('channels.suppressions.emptyHelp')}
                    action={
                        filtering ? (
                            <Button
                                variant="outline"
                                onClick={() => {
                                    setSearch('');
                                    setParams({ q: '', channel: '', reason: '', page: 1 });
                                }}
                            >
                                {t('channels.suppressions.clear')}
                            </Button>
                        ) : undefined
                    }
                />
            ) : (
                <ul className="igr:divide-y igr:overflow-hidden igr:rounded-xl igr:border igr:bg-card igr:shadow-xs">
                    {rows.map((s) => (
                        <li
                            key={s.id}
                            className="igr:grid igr:grid-cols-[minmax(0,1fr)_auto] igr:items-center igr:gap-x-4 igr:gap-y-1.5 igr:px-4 igr:py-3 igr:text-support igr:md:grid-cols-[minmax(0,1fr)_minmax(0,1.4fr)_7rem_4.5rem]"
                        >
                            {s.contact ? (
                                <Link className="igr:min-w-0 igr:hover:underline" to={`/w/${workspace.id}/contactos/${s.contact.id}`}>
                                    <span className="igr:block igr:truncate igr:font-medium">{s.contact.name}</span>
                                    <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">{s.contact.value}</span>
                                </Link>
                            ) : (
                                <span className="igr:min-w-0 igr:text-muted-foreground">{t('channels.suppressions.protected')}</span>
                            )}
                            <div className="igr:min-w-0 igr:max-md:col-span-2 igr:max-md:row-start-2">
                                {/* En rojo solo lo que le hace daño a tus envíos: un rebote o una queja de spam. */}
                                <p className={cn('igr:font-medium', (s.reason === 'complaint' || s.reason === 'bounce') && 'igr:text-destructive')}>
                                    {t(`channels.suppressions.reasons.${s.reason}`)} · {t(`channels.tabs.${s.channel}`)}
                                </p>
                                {s.locked ? <p className="igr:text-caption igr:text-muted-foreground">{t(`channels.suppressions.locked.${s.locked}`)}</p> : null}
                                <p className="igr:text-caption igr:text-muted-foreground igr:md:hidden">{t('channels.suppressions.since', { date: formatDate(s.created_at, workspace.locale, workspace.timezone) })}</p>
                            </div>
                            <span className="igr:text-right igr:text-caption igr:text-muted-foreground igr:max-md:hidden">{formatDate(s.created_at, workspace.locale, workspace.timezone)}</span>
                            <div className="igr:text-right igr:max-md:row-start-1 igr:max-md:col-start-2 igr:max-md:empty:hidden">
                                {canAdmin && !s.locked ? (
                                    <Button variant="ghost" size="sm" onClick={() => setRemoving(s)}>
                                        {t('channels.suppressions.remove')}
                                    </Button>
                                ) : null}
                            </div>
                        </li>
                    ))}
                </ul>
            )}
            {list.data && list.data.meta.last_page > 1 && (
                <div className="igr:flex igr:justify-end igr:gap-2">
                    <Button variant="outline" size="sm" disabled={params.page <= 1} onClick={() => setParams({ ...params, page: params.page - 1 })}>
                        {t('common.previous')}
                    </Button>
                    <Button variant="outline" size="sm" disabled={params.page >= list.data.meta.last_page} onClick={() => setParams({ ...params, page: params.page + 1 })}>
                        {t('common.next')}
                    </Button>
                </div>
            )}
            <Dialog open={importing} onOpenChange={setImporting}>
                <DialogContent className="igr:max-w-md">
                    <DialogHeader>
                        <DialogTitle>{t('channels.suppressions.registryTitle')}</DialogTitle>
                        <DialogDescription>{t('channels.suppressions.registryHelp')}</DialogDescription>
                    </DialogHeader>
                    <form id="igr-registry-form" onSubmit={importRegistry} className="igr:space-y-4">
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="rne-country">{t('channels.suppressions.registry')}</Label>
                            <Select id="rne-country" value={registry.country} onChange={(e) => setRegistry({ ...registry, country: e.target.value as 'CO' | 'MX' })}>
                                <option value="CO">{t('channels.suppressions.reasons.rne')}</option>
                                <option value="MX">{t('channels.suppressions.reasons.repep')}</option>
                            </Select>
                        </div>
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="sup-file">{t('channels.suppressions.file')}</Label>
                            <FileField id="sup-file" accept=".csv,.txt,text/csv,text/plain" file={registry.file} onChange={(file) => setRegistry({ ...registry, file })} />
                        </div>
                    </form>
                    {list.data && list.data.imports.length > 0 ? (
                        <div className="igr:text-caption">
                            <h3 className="igr:font-medium igr:text-muted-foreground">{t('channels.suppressions.lastImports')}</h3>
                            <ul className="igr:mt-1 igr:divide-y">
                                {list.data.imports.map((i) => (
                                    <li key={i.imported_at} className="igr:flex igr:justify-between igr:gap-3 igr:py-1.5">
                                        <span>
                                            {t(`channels.suppressions.reasons.${i.country === 'CO' ? 'rne' : 'repep'}`)} · {formatDate(i.imported_at, workspace.locale, workspace.timezone)}
                                        </span>
                                        <span className="igr:text-right igr:text-muted-foreground">{t('channels.suppressions.imported', { rows: formatNumber(i.rows), added: formatNumber(i.added) })}</span>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    ) : null}
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setImporting(false)}>
                            {t('common.close')}
                        </Button>
                        <Button type="submit" form="igr-registry-form" loading={m.registry.isPending} disabled={!registry.file}>
                            {t('channels.suppressions.import')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
            {removing ? (
                <ConfirmDialog
                    open
                    onOpenChange={(o) => (o ? undefined : setRemoving(null))}
                    title={t('channels.suppressions.confirm.title', { who: removing.contact?.name ?? t('channels.suppressions.confirm.someone') })}
                    description={t(`channels.suppressions.confirm.${removing.reason}`, { channel: t(`channels.tabs.${removing.channel}`) })}
                    confirmLabel={t('channels.suppressions.remove')}
                    tone="danger"
                    loading={m.remove.isPending}
                    onConfirm={() =>
                        m.remove.mutate(removing.id, {
                            onSuccess: () => {
                                toast.success(t('channels.suppressions.removed'));
                                setRemoving(null);
                            },
                            onError: (err) => toast.error(t('channels.suppressions.removeFailed'), isApiError(err) ? err.message : undefined),
                        })
                    }
                />
            ) : null}
            <Dialog open={adding} onOpenChange={setAdding}>
                <DialogContent className="igr:max-w-md">
                    <DialogHeader>
                        <DialogTitle>{t('channels.suppressions.addTitle')}</DialogTitle>
                        <DialogDescription>{t('channels.suppressions.addHelp')}</DialogDescription>
                    </DialogHeader>
                    <form id="igr-supp-form" onSubmit={add} className="igr:grid igr:gap-4">
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="sup-channel">{t('channels.suppressions.channel')}</Label>
                            <Select id="sup-channel" value={value.channel} onChange={(e) => setValue({ ...value, channel: e.target.value as ChannelKind })}>
                                {(['email', 'whatsapp', 'sms'] as const).map((c) => (
                                    <option key={c} value={c}>
                                        {t(`channels.tabs.${c}`)}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="sup-value">{t('channels.suppressions.value')}</Label>
                            <Input id="sup-value" required value={value.value} onChange={(e) => setValue({ ...value, value: e.target.value })} />
                            <FieldError message={fieldError(m.add.error, 'value')} />
                        </div>
                    </form>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setAdding(false)}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" form="igr-supp-form" loading={m.add.isPending}>
                            {t('channels.suppressions.add')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
