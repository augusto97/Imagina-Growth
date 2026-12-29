import { Archive, ArchiveRestore, ChevronDown, ChevronUp, Layers, Pencil, Plus, RefreshCw } from 'lucide-react';
import { type ReactNode, useState, type SyntheticEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { HelpTip } from '@/components/ui/help-tip';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { MoneyInput } from '@/components/ui/money-input';
import { MoreMenu } from '@/components/ui/more-menu';
import { Skeleton } from '@/components/ui/skeleton';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber } from '@/lib/format';
import { plusTax } from '@/lib/plusTax';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type PlanInput, type PlatformPlan, usePlanArchive, usePlatformPlans, useSavePlan } from './api';
import { useSyncPlans } from './settings-api';

/** Planes de la plataforma: crear, editar, archivar y restaurar (no se borran: hay cuentas y facturas que los nombran). */
export function PlansTab() {
    const { t } = useTranslation();
    const plans = usePlatformPlans();
    const archive = usePlanArchive();
    const sync = useSyncPlans();
    const [editing, setEditing] = useState<PlatformPlan | 'new' | null>(null);
    const [showArchived, setShowArchived] = useState(false);
    const phone = useMedia(PHONE_QUERY);

    if (blockedByError(plans)) return <ErrorState error={plans.error} onRetry={() => void plans.refetch()} />;
    if (plans.isPending) return <Skeleton className="igr:h-64" />;

    const archivedCount = plans.data.plans.filter((p) => p.archived).length;
    const toggleArchive = (plan: PlatformPlan) =>
        archive.mutate(
            { plan: plan.id, archive: !plan.archived },
            {
                onSuccess: () => toast.success(t(plan.archived ? 'platform.plans.restored' : 'platform.plans.archivedToast')),
                onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
            },
        );

    const shown = showArchived ? plans.data.plans : plans.data.plans.filter((p) => !p.archived);
    const props = (plan: PlatformPlan): PlanRowProps => ({ plan, onEdit: () => setEditing(plan), onArchive: () => toggleArchive(plan) });

    return (
        <div className="igr:space-y-3">
            <StaleLine query={plans} />
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-3">
                <p className="igr:min-w-64 igr:flex-1 igr:text-body igr:text-muted-foreground">{t('platform.plans.help')}</p>
                <div className="igr:flex igr:flex-wrap igr:gap-2">
                    <Button
                        variant="outline"
                        loading={sync.isPending}
                        onClick={() =>
                            sync.mutate(undefined, {
                                onSuccess: (r) => toast.success(r.created > 0 ? t('platformSettings.plansSync.done', { count: r.created }) : t('platformSettings.plansSync.none')),
                                onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
                            })
                        }
                    >
                        <RefreshCw />
                        {t('platformSettings.plansSync.button')}
                    </Button>
                    <Button onClick={() => setEditing('new')}>
                        <Plus />
                        {t('platform.plans.new')}
                    </Button>
                </div>
            </div>
            {plans.data.plans.length === 0 ? (
                <EmptyState icon={Layers} title={t('platform.plans.empty')} />
            ) : (
                <Card className="igr:overflow-hidden">
                    {phone ? (
                        <ul aria-label={t('platform.tabs.plans')} className="igr:divide-y">
                            {shown.map((p) => (
                                <PlanItem key={p.id} {...props(p)} />
                            ))}
                        </ul>
                    ) : (
                        <Table aria-label={t('platform.tabs.plans')}>
                            <THead>
                                <TR>
                                    <TH>{t('platform.plans.name')}</TH>
                                    <TH>{t('platform.plans.included')}</TH>
                                    <TH>{t('platform.plans.modules')}</TH>
                                    <TH className="igr:text-right">{t('platform.plans.price')}</TH>
                                    <TH className="igr:text-right">{t('platform.plans.accounts')}</TH>
                                    <TH>
                                        <span className="igr:sr-only">{t('platform.accounts.actions')}</span>
                                    </TH>
                                </TR>
                            </THead>
                            <TBody>
                                {shown.map((p) => (
                                    <PlanRow key={p.id} {...props(p)} />
                                ))}
                            </TBody>
                        </Table>
                    )}
                    {archivedCount > 0 ? (
                        <div className="igr:border-t igr:p-2">
                            <Button variant="ghost" size="sm" aria-expanded={showArchived} onClick={() => setShowArchived((v) => !v)}>
                                {showArchived ? <ChevronUp /> : <ChevronDown />}
                                {t('platform.plans.archivedCount', { count: archivedCount })}
                            </Button>
                        </div>
                    ) : null}
                </Card>
            )}
            {editing !== null && <PlanDialog plan={editing === 'new' ? null : editing} modules={plans.data.modules} onClose={() => setEditing(null)} />}
        </div>
    );
}

interface PlanRowProps {
    plan: PlatformPlan;
    onEdit: () => void;
    onArchive: () => void;
}

function PlanName({ plan: p, onEdit }: Pick<PlanRowProps, 'plan' | 'onEdit'>) {
    const { t } = useTranslation();
    return (
        <>
            <span className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                <button
                    type="button"
                    onClick={onEdit}
                    className="igr:rounded-sm igr:text-left igr:font-medium igr:text-foreground igr:underline-offset-4 igr:hover:underline igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                >
                    {p.name}
                </button>
                {p.archived ? <Badge variant="outline">{t('platform.plans.archived')}</Badge> : null}
                {p.no_plan ? (
                    <span className="igr:inline-flex igr:items-center igr:gap-1">
                        <Badge variant="outline">{t('platform.plans.defaultBadge')}</Badge>
                        <HelpTip label={t('platform.plans.defaultBadge')} content={t('platform.plans.defaultHelp')} />
                    </span>
                ) : !p.public && !p.archived ? (
                    <Badge variant="outline">{t('platform.plans.private')}</Badge>
                ) : null}
            </span>
            <code className="igr:text-caption igr:text-muted-foreground">{p.id}</code>
        </>
    );
}

/** El tope del mes y, en los de agencia, los clientes que trae. */
function PlanIncludes({ plan: p }: { plan: PlatformPlan }) {
    const { t } = useTranslation();
    return (
        <>
            {p.included <= 0
                ? t('platform.plans.noCap')
                : p.metric === 'either'
                  ? t('platform.plans.metric.either', { orders: formatNumber(p.included), contacts: formatNumber(p.included_contacts ?? 0) })
                  : t(`platform.plans.metric.${p.metric}`, { count: p.included, value: formatNumber(p.included) })}
            {p.clients_included != null ? (
                <span className="igr:block igr:text-caption igr:text-muted-foreground">
                    {t('platform.plans.agencyLine', {
                        count: p.clients_included,
                        price: plusTax(p.extra_client_cop != null ? formatMoney(Number(p.extra_client_cop), 'COP') : formatMoney(Number(p.extra_client_usd ?? 0), 'USD'), p.plus_tax),
                    })}
                </span>
            ) : null}
        </>
    );
}

/** Dos módulos se leen en la fila; quince la volvían un párrafo: se dice cuántos son y el «?» los nombra. */
function PlanModules({ plan: p }: { plan: PlatformPlan }) {
    const { t } = useTranslation();
    if (p.modules.length === 0) return <>{t('platform.plans.coreOnly')}</>;
    const names = p.modules.map((m) => t(`billing.module.${m}`)).join(', ');
    if (p.modules.length <= 2) return <>{names}</>;
    return (
        <span className="igr:inline-flex igr:items-center igr:gap-1.5 igr:whitespace-nowrap">
            {t('platform.plans.modulesCount', { count: p.modules.length })}
            <HelpTip label={t('platform.plans.modulesOf', { name: p.name })} content={names} />
        </span>
    );
}

function PlanPrice({ plan: p }: { plan: PlatformPlan }) {
    return (
        <span className="igr:block igr:text-right igr:whitespace-nowrap igr:tabular-nums">
            {p.price_cop !== null ? <span className="igr:block igr:font-medium">{plusTax(formatMoney(Number(p.price_cop), 'COP'), p.plus_tax, p.price_cop)}</span> : null}
            <span className={cn('igr:block', p.price_cop !== null && 'igr:text-caption igr:text-muted-foreground')}>{plusTax(formatMoney(Number(p.price_usd), 'USD'), p.plus_tax, p.price_usd)}</span>
        </span>
    );
}

function PlanMenu({ plan: p, onArchive, children }: Pick<PlanRowProps, 'plan' | 'onArchive'> & { children?: ReactNode }) {
    const { t } = useTranslation();
    return (
        <MoreMenu size="sm" label={t('platform.plans.moreFor', { name: p.name })}>
            {children}
            <DropdownMenuItem onSelect={onArchive}>
                {p.archived ? <ArchiveRestore /> : <Archive />}
                {t(p.archived ? 'platform.plans.restore' : 'platform.plans.archive')}
            </DropdownMenuItem>
        </MoreMenu>
    );
}

function PlanRow({ plan: p, onEdit, onArchive }: PlanRowProps) {
    const { t } = useTranslation();
    return (
        <TR className={p.archived ? 'igr:opacity-60' : undefined}>
            <TD className="igr:min-w-40">
                <PlanName plan={p} onEdit={onEdit} />
            </TD>
            <TD className="igr:min-w-48">
                <PlanIncludes plan={p} />
            </TD>
            <TD className="igr:min-w-32 igr:text-muted-foreground">
                <PlanModules plan={p} />
            </TD>
            <TD>
                <PlanPrice plan={p} />
            </TD>
            <TD className="igr:text-right igr:tabular-nums">{formatNumber(p.accounts ?? 0)}</TD>
            <TD>
                <div className="igr:flex igr:justify-end igr:gap-1.5">
                    <Button size="sm" variant="soft" onClick={onEdit} aria-label={t('platform.plans.editFor', { name: p.name })}>
                        {t('platform.plans.edit')}
                    </Button>
                    <PlanMenu plan={p} onArchive={onArchive} />
                </div>
            </TD>
        </TR>
    );
}

/** Un plan en el celular: el nombre y su precio arriba, lo que incluye debajo y las acciones en «Más». */
function PlanItem({ plan: p, onEdit, onArchive }: PlanRowProps) {
    const { t } = useTranslation();
    return (
        <li className={cn('igr:flex igr:items-start igr:gap-3 igr:p-4 igr:text-support', p.archived && 'igr:opacity-60')}>
            <div className="igr:min-w-0 igr:flex-1">
                <PlanName plan={p} onEdit={onEdit} />
                <div className="igr:mt-1.5">
                    <PlanIncludes plan={p} />
                </div>
                <div className="igr:mt-0.5 igr:flex igr:flex-wrap igr:items-center igr:gap-x-1.5 igr:text-caption igr:text-muted-foreground">
                    <PlanModules plan={p} />
                    <span aria-hidden>·</span>
                    {t('platform.plans.clientsCount', { count: p.accounts ?? 0 })}
                </div>
            </div>
            <PlanPrice plan={p} />
            <PlanMenu plan={p} onArchive={onArchive}>
                <DropdownMenuItem onSelect={onEdit}>
                    <Pencil />
                    {t('platform.plans.edit')}
                </DropdownMenuItem>
            </PlanMenu>
        </li>
    );
}

/** Los mismos de `PlatformPlansController::LIMITS`: guardar un plan sin uno lo borra. */
const LIMITS = ['emails', 'users', 'ai_budget_usd', 'ai_agents', 'api_requests_per_minute'] as const;

function PlanDialog({ plan, modules, onClose }: { plan: PlatformPlan | null; modules: string[]; onClose: () => void }) {
    const { t } = useTranslation();
    const save = useSavePlan();
    const [form, setForm] = useState<PlanInput>(() => ({
        id: plan?.id ?? '',
        name: plan?.name ?? '',
        metric: plan?.metric ?? 'orders',
        included: plan?.included ?? 500,
        included_contacts: plan?.included_contacts ?? null,
        clients_included: plan?.clients_included ?? null,
        extra_client_usd: plan?.extra_client_usd != null ? Number(plan.extra_client_usd) : null,
        extra_client_cop: plan?.extra_client_cop != null ? Number(plan.extra_client_cop) : null,
        ai_by_consumption: plan?.ai_by_consumption ?? false,
        modules: plan?.modules ?? [],
        limits: Object.fromEntries(LIMITS.map((k) => [k, plan?.limits[k] ?? null])),
        price_usd: plan ? Number(plan.price_usd) : 0,
        price_cop: plan?.price_cop != null ? Number(plan.price_cop) : null,
        plus_tax: plan?.plus_tax ?? true,
        public: plan?.public ?? true,
    }));
    const [errors, setErrors] = useState<Record<string, string>>({});
    const set = <K extends keyof PlanInput>(key: K, value: PlanInput[K]) => setForm((f) => ({ ...f, [key]: value }));
    const num = (v: string): number | null => (v.trim() === '' ? null : Number(v));

    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        const body: PlanInput = { ...form };
        if (plan !== null) delete body.id;
        save.mutate(
            { editing: plan?.id ?? null, plan: body },
            {
                onSuccess: () => {
                    toast.success(t('platform.plans.saved'));
                    onClose();
                },
                onError: (err) => {
                    if (isApiError(err) && Object.keys(err.fieldErrors).length > 0) setErrors(err.fieldErrors);
                    else toast.error(t('errors.title'), isApiError(err) ? err.message : undefined);
                },
            },
        );
    };
    const fieldError = (key: string) => errors[key];

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="igr:max-w-2xl">
                <form onSubmit={submit}>
                    <DialogHeader>
                        <DialogTitle>
                            {plan
                                ? t('platform.plans.editTitle', {
                                      name: plan.name,
                                  })
                                : t('platform.plans.newTitle')}
                        </DialogTitle>
                        <DialogDescription>{t('platform.plans.dialogHelp')}</DialogDescription>
                    </DialogHeader>
                    <div className="igr:grid igr:max-h-[60vh] igr:gap-4 igr:overflow-y-auto igr:py-4 igr:sm:grid-cols-2">
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="plan-name">{t('platform.plans.name')}</Label>
                            <Input id="plan-name" required value={form.name} onChange={(e) => set('name', e.target.value)} placeholder={t('platform.plans.namePlaceholder')} />
                            {fieldError('name') && <p className="igr:text-caption igr:text-destructive">{fieldError('name')}</p>}
                        </div>
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="plan-id">{t('platform.plans.id')}</Label>
                            <Input
                                id="plan-id"
                                required
                                disabled={plan !== null}
                                value={form.id ?? ''}
                                onChange={(e) => set('id', e.target.value.toLowerCase().replace(/[^a-z0-9_]/g, '_'))}
                                placeholder="tienda_pro"
                            />
                            <p className="igr:text-caption igr:text-muted-foreground">{t('platform.plans.idHelp')}</p>
                            {fieldError('id') && <p className="igr:text-caption igr:text-destructive">{fieldError('id')}</p>}
                        </div>
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="plan-metric">{t('platform.plans.metricLabel')}</Label>
                            <Select id="plan-metric" value={form.metric} onChange={(e) => set('metric', e.target.value as PlanInput['metric'])}>
                                <option value="orders">{t('platform.plans.metricOrders')}</option>
                                <option value="contacts">{t('platform.plans.metricContacts')}</option>
                                <option value="either">{t('platform.plans.metricEither')}</option>
                            </Select>
                        </div>
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="plan-included">{t(form.metric === 'either' ? 'platform.plans.includedOrders' : 'platform.plans.includedLabel')}</Label>
                            <MoneyInput id="plan-included" currency={null} required value={form.included} onValueChange={(v) => set('included', Number(v))} />
                        </div>
                        {form.metric === 'either' ? (
                            <div className="igr:space-y-1.5 igr:sm:col-start-2">
                                <Label htmlFor="plan-included-contacts">{t('platform.plans.includedContacts')}</Label>
                                <MoneyInput
                                    id="plan-included-contacts"
                                    currency={null}
                                    required
                                    value={form.included_contacts}
                                    onValueChange={(v) => set('included_contacts', num(v))}
                                />
                            </div>
                        ) : null}
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="plan-cop">{t('platform.plans.priceCop')}</Label>
                            <MoneyInput id="plan-cop" currency="COP" value={form.price_cop} onValueChange={(v) => set('price_cop', num(v))} />
                        </div>
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="plan-usd">{t('platform.plans.priceUsd')}</Label>
                            <MoneyInput id="plan-usd" currency="USD" required value={form.price_usd} onValueChange={(v) => set('price_usd', Number(v))} />
                        </div>
                        {form.price_usd > 0 ? (
                            <label className="igr:flex igr:items-start igr:gap-2 igr:text-body igr:sm:col-span-2">
                                <input type="checkbox" className="igr:mt-1" checked={form.plus_tax} onChange={(e) => set('plus_tax', e.target.checked)} />
                                <span>
                                    {t('platform.plans.plusTax')}
                                    <span className="igr:block igr:text-caption igr:text-muted-foreground">{t('platform.plans.plusTaxHelp')}</span>
                                </span>
                            </label>
                        ) : null}
                        <fieldset className="igr:grid igr:gap-3 igr:sm:col-span-2 igr:sm:grid-cols-3">
                            <legend className="igr:text-body igr:font-medium">{t('platform.plans.agency')}</legend>
                            <p className="igr:text-caption igr:text-muted-foreground igr:sm:col-span-3">{t('platform.plans.agencyHelp')}</p>
                            <div className="igr:space-y-1.5">
                                <Label htmlFor="plan-clients">{t('platform.plans.clientsIncluded')}</Label>
                                <Input id="plan-clients" type="number" min={1} value={form.clients_included ?? ''} onChange={(e) => set('clients_included', num(e.target.value))} />
                            </div>
                            {form.clients_included !== null ? (
                                <>
                                    <div className="igr:space-y-1.5">
                                        <Label htmlFor="plan-extra-cop">{t('platform.plans.extraCop')}</Label>
                                        <MoneyInput id="plan-extra-cop" currency="COP" value={form.extra_client_cop} onValueChange={(v) => set('extra_client_cop', num(v))} />
                                    </div>
                                    <div className="igr:space-y-1.5">
                                        <Label htmlFor="plan-extra-usd">{t('platform.plans.extraUsd')}</Label>
                                        <MoneyInput id="plan-extra-usd" currency="USD" required value={form.extra_client_usd} onValueChange={(v) => set('extra_client_usd', num(v))} />
                                    </div>
                                </>
                            ) : null}
                        </fieldset>
                        <fieldset className="igr:space-y-2 igr:sm:col-span-2">
                            <legend className="igr:text-body igr:font-medium">{t('platform.plans.modules')}</legend>
                            <p className="igr:text-caption igr:text-muted-foreground">{t('platform.plans.modulesHelp')}</p>
                            <div className="igr:grid igr:gap-1.5 igr:sm:grid-cols-2">
                                {modules.map((m) => (
                                    <label key={m} className="igr:flex igr:items-center igr:gap-2 igr:text-body">
                                        <input
                                            type="checkbox"
                                            checked={form.modules.includes(m)}
                                            onChange={(e) => set('modules', e.target.checked ? [...form.modules, m] : form.modules.filter((x) => x !== m))}
                                        />
                                        {t(`billing.module.${m}`)}
                                    </label>
                                ))}
                            </div>
                        </fieldset>
                        <fieldset className="igr:grid igr:gap-3 igr:sm:col-span-2 igr:sm:grid-cols-2">
                            <legend className="igr:pb-1 igr:text-body igr:font-medium">{t('platform.plans.limits')}</legend>
                            {LIMITS.map((k) => (
                                <div key={k} className="igr:space-y-1.5">
                                    <Label htmlFor={`plan-limit-${k}`}>{t(`platform.plans.limit.${k}`)}</Label>
                                    <MoneyInput
                                        id={`plan-limit-${k}`}
                                        currency={k === 'ai_budget_usd' ? 'USD' : null}
                                        value={form.limits[k]}
                                        placeholder={t('platform.plans.unlimited')}
                                        onValueChange={(v) =>
                                            set('limits', {
                                                ...form.limits,
                                                [k]: num(v),
                                            })
                                        }
                                    />
                                </div>
                            ))}
                        </fieldset>
                        <label className="igr:flex igr:items-center igr:gap-2 igr:text-body igr:sm:col-span-2">
                            <input type="checkbox" checked={form.ai_by_consumption} onChange={(e) => set('ai_by_consumption', e.target.checked)} />
                            {t('platform.plans.aiByConsumption')}
                        </label>
                        <label className="igr:flex igr:items-center igr:gap-2 igr:text-body igr:sm:col-span-2">
                            <input type="checkbox" checked={form.public} onChange={(e) => set('public', e.target.checked)} />
                            {t('platform.plans.publicLabel')}
                        </label>
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={save.isPending}>
                            {t('platform.plans.save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
