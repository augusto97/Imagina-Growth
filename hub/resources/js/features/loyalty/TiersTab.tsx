import { ArrowDown, ArrowUp, Check, Crown, Gift as GiftIcon, type LucideIcon, Plus, Sparkles, Trash2, Truck, Zap } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { EmptyState } from '@/components/ui/misc';
import { MoneyInput } from '@/components/ui/money-input';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatNumber, formatPercent } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { PluginDownloadButton } from '@/features/sites/PluginDownload';
import { useLoyaltyMutations } from './api';
import { singularOf } from './pointsName';
import { previewProgram } from './preview';
import { presetTiers, type TierDraft, tierProblems, toProgramDraft, toTierDrafts, toTiersPayload } from './program';
import type { LoyaltyOverview, ThresholdType } from './types';
import { TierMedal, tierColor } from './visuals';
import { LoyaltyWidgetPreview, PreviewAside } from './WidgetPreview';

const TYPES: ThresholdType[] = ['spend_12m', 'points_12m', 'orders_12m'];
const MAX_TIERS = 8;

/**
 * Niveles VIP: cómo se miden, umbrales de menor a mayor, beneficios y rol de WooCommerce. Cada nivel es una tarjeta con
 * su medalla y cuántos clientes tiene; a la derecha, el nivel como lo ve el cliente en «Mis recompensas» (0.61.0).
 */
export function TiersTab({ data }: { data: LoyaltyOverview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canEdit = useCan('manageMarketing');
    const { saveTiers, resolveFreeShipping } = useLoyaltyMutations(workspace.id);
    const type0: ThresholdType = data.tiers[0]?.threshold_type ?? 'spend_12m';
    const [type, setType] = useState<ThresholdType>(type0);
    const [drafts, setDrafts] = useState<TierDraft[]>(() => toTierDrafts(data.tiers));
    const [showErrors, setShowErrors] = useState(false);
    const bad = tierProblems(drafts);
    // «Acceso anticipado» ya no se ofrece: solo se ve donde ya estaba guardado, y dice que lo aplica el dueño (0.78.0).
    const early = new Set(data.tiers.filter((x) => x.benefits.early_access).map((x) => x.id));
    // «Envío gratis» de antes de la 0.78.0: ahora la tienda puede darlo en el pago, pero lo decide el dueño porque lo paga él.
    const pending = data.tiers.filter((x) => x.free_shipping_pending);
    const isPending = (d: TierDraft) => pending.some((x) => x.id === d.id);
    const givesShipping = drafts.some((d) => d.free_shipping && !isPending(d));
    const members = new Map(data.tiers.map((x) => [x.id, x.members ?? 0]));
    const readOnly = !canEdit;
    const update = (i: number, patch: Partial<TierDraft>) => setDrafts(drafts.map((d, j) => (j === i ? { ...d, ...patch } : d)));
    const move = (i: number, by: -1 | 1) => {
        const next = [...drafts];
        const [item] = next.splice(i, 1);
        if (item) next.splice(i + by, 0, item);
        setDrafts(next);
    };
    const names: [string, string, string] = [t('loyalty.tiers.presetNames.0'), t('loyalty.tiers.presetNames.1'), t('loyalty.tiers.presetNames.2')];

    const save = () => {
        if (bad.length > 0) {
            setShowErrors(true);
            return;
        }
        saveTiers.mutate(toTiersPayload(drafts, type), {
            onSuccess: () => {
                setShowErrors(false);
                toast.success(t('loyalty.tiers.saved'));
            },
            onError: (error) => toast.error(errorMessage(error, t)),
        });
    };

    const decideShipping = (give: boolean) =>
        resolveFreeShipping.mutate(give, {
            onSuccess: () => {
                // Lo que se esté editando sigue ahí: solo cambia el envío de esos niveles.
                if (!give) setDrafts((now) => now.map((d) => (isPending(d) ? { ...d, free_shipping: false } : d)));
                toast.success(t(give ? 'loyalty.tiers.shippingPending.given' : 'loyalty.tiers.shippingPending.removed'));
            },
            onError: (error) => toast.error(errorMessage(error, t)),
        });

    // Sin `uid` (solo sirve de llave en la lista): JSON.stringify omite lo que vale undefined.
    const initial = JSON.stringify([type0, toTierDrafts(data.tiers).map((d) => ({ ...d, uid: undefined }))]);
    const dirty = JSON.stringify([type, drafts.map((d) => ({ ...d, uid: undefined }))]) !== initial;
    const totalMembers = data.tiers.reduce((a, x) => a + (x.members ?? 0), 0);
    const preview = previewProgram({ ...toProgramDraft(data.program), rewards: data.rewards.filter((r) => r.status === 'active'), tiers: drafts });

    return (
        <div className="igr:grid igr:items-start igr:gap-5 igr:xl:grid-cols-[minmax(0,1fr)_24rem]">
            <div className="igr:min-w-0 igr:overflow-hidden igr:rounded-xl igr:border igr:bg-card igr:shadow-xs">
                <div className="igr:flex igr:flex-wrap igr:items-end igr:justify-between igr:gap-3 igr:border-b igr:px-4 igr:py-4 igr:sm:px-5">
                    <div className="igr:min-w-0 igr:max-w-xl">
                        <h3 className="igr:text-[15px] igr:font-semibold">{t('loyalty.tiers.title')}</h3>
                        <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t('loyalty.tiers.help')}</p>
                    </div>
                    <div className="igr:space-y-1">
                        <Label htmlFor="tier-type">{t('loyalty.tiers.measure')}</Label>
                        <Select id="tier-type" value={type} disabled={readOnly} onChange={(e) => setType(e.target.value as ThresholdType)}>
                            {TYPES.map((x) => (
                                <option key={x} value={x}>
                                    {t(`loyalty.tiers.types.${x}`)}
                                </option>
                            ))}
                        </Select>
                    </div>
                </div>
                <div className="igr:space-y-3 igr:px-4 igr:py-4 igr:sm:px-5">
                    {canEdit && pending.length > 0 ? (
                        <Callout
                            tone="warning"
                            icon={Truck}
                            title={t('loyalty.tiers.shippingPending.title')}
                            action={
                                <>
                                    <Button size="sm" disabled={resolveFreeShipping.isPending} onClick={() => decideShipping(true)}>
                                        {t('loyalty.tiers.shippingPending.give')}
                                    </Button>
                                    <Button size="sm" variant="outline" disabled={resolveFreeShipping.isPending} onClick={() => decideShipping(false)}>
                                        {t('loyalty.tiers.shippingPending.remove')}
                                    </Button>
                                </>
                            }
                        >
                            {t('loyalty.tiers.shippingPending.body', { count: pending.length, tiers: pending.map((x) => x.name).join(', ') })}
                        </Callout>
                    ) : null}
                    {drafts.length === 0 ? (
                        <EmptyState
                            icon={Crown}
                            title={t('loyalty.tiers.emptyTitle')}
                            description={t('loyalty.tiers.emptyHelp')}
                            action={
                                canEdit ? (
                                    <Button onClick={() => setDrafts(presetTiers(type, names))}>
                                        <Sparkles />
                                        {t('loyalty.tiers.usePreset')}
                                    </Button>
                                ) : undefined
                            }
                        />
                    ) : (
                        <ol className="igr:space-y-3">
                            {drafts.map((d, i) => {
                                const count = d.id ? (members.get(d.id) ?? 0) : null;
                                const share = count !== null && totalMembers > 0 ? count / totalMembers : null;
                                return (
                                    <li
                                        key={d.uid}
                                        className={cn(
                                            'igr:relative igr:rounded-xl igr:border igr:p-4 igr:transition-colors',
                                            showErrors && bad.includes(i) ? 'igr:border-destructive' : 'igr:hover:border-primary/30',
                                        )}
                                        style={{ borderLeftWidth: 4, borderLeftColor: showErrors && bad.includes(i) ? undefined : tierColor(i, drafts.length) }}
                                    >
                                        <div className="igr:flex igr:items-center igr:gap-3">
                                            <TierMedal index={i} count={drafts.length} />
                                            <div className="igr:min-w-0 igr:flex-1">
                                                <Label htmlFor={`tier-name-${d.uid}`} className="igr:sr-only">
                                                    {t('loyalty.tiers.name')}
                                                </Label>
                                                <Input
                                                    id={`tier-name-${d.uid}`}
                                                    className="igr:h-8 igr:max-w-60 igr:border-transparent igr:bg-transparent igr:px-1.5 igr:text-[15px] igr:font-semibold igr:shadow-none igr:hover:border-input igr:focus-visible:border-input"
                                                    maxLength={80}
                                                    placeholder={t('loyalty.tiers.name')}
                                                    value={d.name}
                                                    readOnly={readOnly}
                                                    onChange={(e) => update(i, { name: e.target.value })}
                                                />
                                                <p className="igr:px-1.5 igr:text-caption igr:text-muted-foreground">
                                                    {count !== null
                                                        ? t('loyalty.tiers.membersShare', {
                                                              count,
                                                              n: formatNumber(count, workspace.locale),
                                                              pct: share !== null ? formatPercent(share, workspace.locale, 0) : '—',
                                                          })
                                                        : t('loyalty.tiers.newTier')}
                                                </p>
                                            </div>
                                            {!readOnly ? (
                                                <div className="igr:flex igr:shrink-0 igr:gap-0.5">
                                                    <Button variant="ghost" size="icon" disabled={i === 0} aria-label={t('loyalty.tiers.up')} onClick={() => move(i, -1)}>
                                                        <ArrowUp />
                                                    </Button>
                                                    <Button variant="ghost" size="icon" disabled={i === drafts.length - 1} aria-label={t('loyalty.tiers.down')} onClick={() => move(i, 1)}>
                                                        <ArrowDown />
                                                    </Button>
                                                    <Button variant="ghost" size="icon" aria-label={t('loyalty.tiers.remove')} onClick={() => setDrafts(drafts.filter((_, j) => j !== i))}>
                                                        <Trash2 />
                                                    </Button>
                                                </div>
                                            ) : null}
                                        </div>
                                        <div className="igr:mt-3 igr:grid igr:gap-3 igr:sm:grid-cols-3">
                                            <div className="igr:space-y-1">
                                                <Label htmlFor={`tier-th-${d.uid}`}>{t(`loyalty.tiers.thresholdLabel.${type}`, { currency: data.currency })}</Label>
                                                <MoneyInput
                                                    id={`tier-th-${d.uid}`}
                                                    className="igr:tabular-nums"
                                                    currency={type === 'spend_12m' ? data.currency : null}
                                                    locale={workspace.locale}
                                                    value={d.threshold}
                                                    readOnly={readOnly}
                                                    onValueChange={(threshold) => update(i, { threshold })}
                                                />
                                            </div>
                                            <div className="igr:space-y-1">
                                                <Label htmlFor={`tier-mult-${d.uid}`}>{t('loyalty.tiers.multiplier')}</Label>
                                                <MoneyInput
                                                    id={`tier-mult-${d.uid}`}
                                                    className="igr:tabular-nums"
                                                    currency={null}
                                                    percent
                                                    value={d.multiplier}
                                                    readOnly={readOnly}
                                                    onValueChange={(multiplier) => update(i, { multiplier })}
                                                />
                                            </div>
                                            <div className="igr:space-y-1">
                                                <Label htmlFor={`tier-role-${d.uid}`}>{t('loyalty.tiers.role')}</Label>
                                                <Input
                                                    id={`tier-role-${d.uid}`}
                                                    placeholder="cliente_vip"
                                                    maxLength={60}
                                                    value={d.wc_role}
                                                    readOnly={readOnly}
                                                    onChange={(e) => update(i, { wc_role: e.target.value.toLowerCase() })}
                                                />
                                            </div>
                                        </div>
                                        <div className="igr:mt-3 igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                                            <PerkToggle
                                                checked={d.free_shipping}
                                                disabled={readOnly}
                                                onChange={(v) => update(i, { free_shipping: v })}
                                                icon={Truck}
                                                label={t('loyalty.tiers.freeShipping')}
                                            />
                                            {d.id && early.has(d.id) ? (
                                                <PerkToggle
                                                    checked={d.early_access}
                                                    disabled={readOnly}
                                                    onChange={(v) => update(i, { early_access: v })}
                                                    icon={Zap}
                                                    label={t('loyalty.tiers.earlyAccess')}
                                                />
                                            ) : null}
                                            <div className="igr:relative igr:min-w-48 igr:flex-1">
                                                <GiftIcon
                                                    className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-2.5 igr:size-3.5 igr:-translate-y-1/2 igr:text-muted-foreground"
                                                    aria-hidden
                                                />
                                                <Input
                                                    aria-label={t('loyalty.tiers.gifts')}
                                                    placeholder={t('loyalty.tiers.gifts')}
                                                    className="igr:h-8 igr:pl-8 igr:text-[13px]"
                                                    maxLength={120}
                                                    value={d.gifts}
                                                    readOnly={readOnly}
                                                    onChange={(e) => update(i, { gifts: e.target.value })}
                                                />
                                            </div>
                                        </div>
                                    </li>
                                );
                            })}
                        </ol>
                    )}
                    {showErrors && bad.length > 0 ? <p className="igr:text-xs igr:text-destructive">{t('loyalty.tiers.errors')}</p> : null}
                    {givesShipping ? <p className="igr:text-xs igr:text-muted-foreground">{t('loyalty.tiers.shippingHelp')}</p> : null}
                    {givesShipping && data.vip_shipping.old_sites.length > 0 ? (
                        <Callout tone="warning" action={<PluginDownloadButton size="sm" />}>
                            {t('loyalty.tiers.shippingOldPlugin', { version: data.vip_shipping.version, sites: data.vip_shipping.old_sites.map((s) => s.name).join(', ') })}
                        </Callout>
                    ) : null}
                    {drafts.length > 0 ? <p className="igr:text-xs igr:text-muted-foreground">{t('loyalty.tiers.roleHelp')}</p> : null}
                    {canEdit && drafts.length > 0 ? (
                        <Button
                            variant="outline"
                            size="sm"
                            disabled={drafts.length >= MAX_TIERS}
                            onClick={() =>
                                setDrafts([...drafts, { uid: `n${Date.now()}`, id: null, name: '', threshold: '', multiplier: '1', free_shipping: false, early_access: false, gifts: '', wc_role: '' }])
                            }
                        >
                            <Plus />
                            {t('loyalty.tiers.add')}
                        </Button>
                    ) : null}
                </div>
                {canEdit && (drafts.length > 0 || dirty) ? (
                    <div className="igr:sticky igr:bottom-0 igr:z-10 igr:flex igr:items-center igr:justify-end igr:gap-2 igr:border-t igr:bg-card/95 igr:px-4 igr:py-3 igr:backdrop-blur igr:sm:px-5">
                        {dirty ? <span className="igr:mr-auto igr:text-caption igr:text-muted-foreground">{t('loyalty.rules.unsaved')}</span> : null}
                        {dirty ? (
                            <Button
                                variant="ghost"
                                disabled={saveTiers.isPending}
                                onClick={() => {
                                    setType(type0);
                                    setDrafts(toTierDrafts(data.tiers));
                                    setShowErrors(false);
                                }}
                            >
                                {t('loyalty.rules.discard')}
                            </Button>
                        ) : null}
                        <Button onClick={save} loading={saveTiers.isPending} disabled={!dirty}>
                            {t('loyalty.tiers.save')}
                        </Button>
                    </div>
                ) : null}
            </div>
            <PreviewAside title={t('loyalty.preview.title')} description={t('loyalty.tiers.previewHelp')} views={false}>
                {({ device }) => (
                    <LoyaltyWidgetPreview
                        program={preview}
                        names={{ plural: data.program.currency_name, singular: singularOf(data.program) }}
                        position={data.storefront.position}
                        view="panel"
                        device={device}
                    />
                )}
            </PreviewAside>
        </div>
    );
}

/** Un beneficio que se prende o se apaga, como una pastilla con su icono. */
function PerkToggle({ checked, disabled, onChange, icon: Icon, label }: { checked: boolean; disabled: boolean; onChange: (v: boolean) => void; icon: LucideIcon; label: string }) {
    return (
        <label
            className={cn(
                'igr:inline-flex igr:h-8 igr:cursor-pointer igr:items-center igr:gap-1.5 igr:rounded-full igr:border igr:px-3 igr:text-[12px] igr:font-medium igr:transition-colors igr:has-[:focus-visible]:ring-2 igr:has-[:focus-visible]:ring-ring',
                checked ? 'igr:border-primary/40 igr:bg-brand-soft igr:text-foreground' : 'igr:text-muted-foreground igr:hover:bg-muted',
                disabled && 'igr:cursor-default igr:opacity-70',
            )}
        >
            <input type="checkbox" className="igr:sr-only" checked={checked} disabled={disabled} onChange={(e) => onChange(e.target.checked)} />
            {checked ? <Check className="igr:size-3.5" aria-hidden /> : <Icon className="igr:size-3.5" aria-hidden />}
            {label}
        </label>
    );
}
