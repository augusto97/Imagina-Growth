import type { TFunction } from 'i18next';
import { Archive, ArchiveRestore, Gift, Pencil, Plus } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { IconTile } from '@/components/ui/icon-tile';
import { MoreMenu } from '@/components/ui/more-menu';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { MoneyInput } from '@/components/ui/money-input';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { readableOn } from '@/lib/brand';
import { formatMoney, formatNumber, formatPercent } from '@/lib/format';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useCatalogSearch } from '@/features/recommendations/api';
import { ProductPicker } from '@/features/recommendations/ProductPicker';
import { useLoyaltyMutations } from './api';
import { unitOf } from './pointsName';
import { type RewardDraft, rewardReturn, toProgramDraft, toRewardDraft, toRewardPayload } from './program';
import { REWARD_ICON } from './visuals';
import { rewardTemplates, suggestedRewardName } from './wizard';
import { REWARD_KINDS, type LoyaltyOverview, type Reward } from './types';

/**
 * Catálogo de canje: cada recompensa se entrega como cupón único de WooCommerce o como saldo. Tarjetas con su tipo, lo
 * que cuesta y cuánto devuelve de lo comprado; sin recompensas, plantillas para empezar con un clic (0.61.0).
 */
export function RewardsTab({ data }: { data: LoyaltyOverview }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canEdit = useCan('manageMarketing');
    const { archiveReward } = useLoyaltyMutations(workspace.id);
    const [editing, setEditing] = useState<Reward | RewardDraft | 'new' | null>(null);
    const [archiving, setArchiving] = useState<Reward | null>(null);
    const active = [...data.rewards.filter((r) => r.status === 'active')].sort((a, b) => a.points_cost - b.points_cost);
    const archived = data.rewards.filter((r) => r.status === 'archived');
    const program = toProgramDraft(data.program);
    const money = (v: number) => formatMoney(v, data.currency, workspace.locale);
    const templates = rewardTemplates(program).map((tpl) => ({ ...tpl, name: suggestedRewardName(t, tpl, money) }));

    return (
        <div className="igr:space-y-4">
            <div className="igr:flex igr:flex-wrap igr:items-end igr:justify-between igr:gap-3">
                <div className="igr:min-w-0 igr:max-w-2xl">
                    <h3 className="igr:text-[15px] igr:font-semibold">{t('loyalty.rewards.title', { count: active.length })}</h3>
                    <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t('loyalty.rewards.help')}</p>
                </div>
                {canEdit && active.length > 0 ? (
                    <Button onClick={() => setEditing('new')}>
                        <Plus />
                        {t('loyalty.rewards.add')}
                    </Button>
                ) : null}
            </div>
            {active.length === 0 ? (
                <div className="igr:rounded-xl igr:border igr:bg-card igr:p-5">
                    <div className="igr:flex igr:items-start igr:gap-3">
                        <IconTile icon={Gift} tone="brand" />
                        <div>
                            <p className="igr:text-[15px] igr:font-semibold">{t('loyalty.rewards.emptyTitle')}</p>
                            <p className="igr:text-support igr:text-muted-foreground">{t('loyalty.rewards.emptyHelp')}</p>
                        </div>
                    </div>
                    <ul className="igr:mt-4 igr:grid igr:gap-3 igr:sm:grid-cols-2 igr:2xl:grid-cols-4">
                        {templates.map((tpl) => {
                            const { icon, tone } = REWARD_ICON[tpl.kind];
                            return (
                                <li key={tpl.kind} className="igr:flex igr:flex-col igr:rounded-xl igr:border igr:p-4">
                                    <div className="igr:flex igr:items-center igr:gap-2.5">
                                        <IconTile icon={icon} tone={tone} size="sm" />
                                        <p className="igr:min-w-0 igr:truncate igr:text-[14px] igr:font-semibold">{tpl.name}</p>
                                    </div>
                                    <p className="igr:mt-2 igr:text-[13px] igr:text-muted-foreground">
                                        {t('loyalty.rewards.templateCost', { points: formatNumber(Number(tpl.points_cost), workspace.locale), name: unitOf(data.program, Number(tpl.points_cost)) })}
                                    </p>
                                    {canEdit ? (
                                        <Button variant="soft" size="sm" className="igr:mt-3 igr:self-start" onClick={() => setEditing(tpl)}>
                                            {t('loyalty.rewards.useTemplate')}
                                        </Button>
                                    ) : null}
                                </li>
                            );
                        })}
                    </ul>
                </div>
            ) : (
                <ul className="igr:grid igr:gap-3 igr:md:grid-cols-2 igr:2xl:grid-cols-3">
                    {active.map((r) => {
                        const { icon, tone } = REWARD_ICON[r.kind];
                        const back = rewardReturn(program, { points_cost: String(r.points_cost), value: r.kind === 'coupon_percent' || r.kind === 'free_shipping' ? '0' : r.value });
                        return (
                            <li key={r.id} className="igr:flex igr:flex-col igr:rounded-xl igr:border igr:bg-card igr:p-4 igr:shadow-xs igr:transition-shadow igr:hover:shadow-sm">
                                <div className="igr:flex igr:items-start igr:gap-3">
                                    <IconTile icon={icon} tone={tone} />
                                    <div className="igr:min-w-0 igr:flex-1">
                                        <p className="igr:truncate igr:text-[14px] igr:font-semibold">{r.name}</p>
                                        <p className="igr:truncate igr:text-caption igr:text-muted-foreground">{rewardValue(t, r, data.currency, workspace.locale)}</p>
                                    </div>
                                    {canEdit ? (
                                        <MoreMenu label={t('loyalty.rewards.more', { name: r.name })} size="sm">
                                            <DropdownMenuItem onSelect={() => setEditing(r)}>
                                                <Pencil />
                                                {t('loyalty.rewards.edit')}
                                            </DropdownMenuItem>
                                            <DropdownMenuItem onSelect={() => setArchiving(r)} className="igr:text-destructive">
                                                <Archive />
                                                {t('loyalty.rewards.archive')}
                                            </DropdownMenuItem>
                                        </MoreMenu>
                                    ) : null}
                                </div>
                                <div className="igr:mt-4 igr:flex igr:items-end igr:justify-between igr:gap-2">
                                    <p className="igr:text-[22px] igr:font-semibold igr:leading-none igr:tabular-nums">
                                        {formatNumber(r.points_cost, workspace.locale)}{' '}
                                        <span className="igr:text-[12px] igr:font-normal igr:text-muted-foreground">{unitOf(data.program, r.points_cost)}</span>
                                    </p>
                                    {back > 0 ? (
                                        <Badge variant="secondary" className="igr:shrink-0">
                                            {t('loyalty.rewards.returns', { pct: formatPercent(back, workspace.locale, 1) })}
                                        </Badge>
                                    ) : null}
                                </div>
                                <div className="igr:mt-3 igr:flex igr:items-center igr:justify-between igr:gap-2 igr:border-t igr:pt-3 igr:text-caption igr:text-muted-foreground">
                                    <span>{t('loyalty.rewards.redeemed', { count: r.redeemed ?? 0, n: formatNumber(r.redeemed ?? 0, workspace.locale) })}</span>
                                    {canEdit ? (
                                        <Button variant="ghost" size="sm" className="igr:-mr-2" onClick={() => setEditing(r)}>
                                            <Pencil />
                                            {t('loyalty.rewards.edit')}
                                        </Button>
                                    ) : null}
                                </div>
                            </li>
                        );
                    })}
                </ul>
            )}
            {archived.length > 0 ? <ArchivedRewards rewards={archived} data={data} canEdit={canEdit} /> : null}
            {editing !== null ? (
                <RewardDialog
                    reward={editing === 'new' || !('id' in editing) ? null : editing}
                    initial={editing !== 'new' && !('id' in editing) ? editing : undefined}
                    data={data}
                    onClose={() => setEditing(null)}
                />
            ) : null}
            <ConfirmDialog
                open={archiving !== null}
                onOpenChange={(open) => !open && setArchiving(null)}
                title={t('loyalty.rewards.archiveTitle', { name: archiving?.name ?? '' })}
                description={t('loyalty.rewards.archiveHelp')}
                confirmLabel={t('loyalty.rewards.archive')}
                tone="danger"
                loading={archiveReward.isPending}
                onConfirm={() =>
                    archiving &&
                    archiveReward.mutate(archiving.id, {
                        onSuccess: () => {
                            toast.success(t('loyalty.rewards.archived'));
                            setArchiving(null);
                        },
                        onError: (e) => toast.error(errorMessage(e, t)),
                    })
                }
            />
        </div>
    );
}

/** Las recompensas archivadas (0.81.0): cuáles son y volver a ponerlas en el catálogo. */
function ArchivedRewards({ rewards, data, canEdit }: { rewards: Reward[]; data: LoyaltyOverview; canEdit: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { updateReward } = useLoyaltyMutations(workspace.id);
    const [open, setOpen] = useState(false);
    return (
        <div className="igr:space-y-2">
            <Button variant="ghost" size="sm" className="igr:-ml-2 igr:text-muted-foreground" aria-expanded={open} onClick={() => setOpen(!open)}>
                <Archive />
                {t('loyalty.rewards.archivedCount', { count: rewards.length })}
            </Button>
            {open ? (
                <ul className="igr:divide-y igr:rounded-xl igr:border igr:bg-card">
                    {rewards.map((r) => (
                        <li key={r.id} className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2 igr:px-4 igr:py-2.5">
                            <div className="igr:min-w-0">
                                <p className="igr:truncate igr:text-[13px] igr:font-medium">{r.name}</p>
                                <p className="igr:text-caption igr:text-muted-foreground">
                                    {rewardValue(t, r, data.currency, workspace.locale)} · {formatNumber(r.points_cost, workspace.locale)} {unitOf(data.program, r.points_cost)}
                                </p>
                            </div>
                            {canEdit ? (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    aria-label={t('loyalty.rewards.restoreNamed', { name: r.name })}
                                    loading={updateReward.isPending && updateReward.variables.id === r.id}
                                    onClick={() =>
                                        updateReward.mutate(
                                            { id: r.id, data: { status: 'active' } },
                                            { onSuccess: () => toast.success(t('loyalty.rewards.restored', { name: r.name })), onError: (e) => toast.error(errorMessage(e, t)) },
                                        )
                                    }
                                >
                                    <ArchiveRestore />
                                    {t('loyalty.rewards.restore')}
                                </Button>
                            ) : null}
                        </li>
                    ))}
                </ul>
            ) : null}
        </div>
    );
}

export function rewardValue(t: TFunction, r: Pick<Reward, 'kind' | 'value'>, currency: string, locale: string): string {
    switch (r.kind) {
        case 'coupon_percent':
            return t('loyalty.rewards.valuePercent', { pct: Number(r.value) });
        case 'free_shipping':
            return t('loyalty.rewards.valueShipping');
        case 'wallet':
            return t('loyalty.rewards.valueWallet', { amount: formatMoney(r.value, currency, locale) });
        case 'free_product':
            return t('loyalty.rewards.valueProduct', { amount: formatMoney(r.value, currency, locale) });
        default:
            return t('loyalty.rewards.valueFixedText', { amount: formatMoney(r.value, currency, locale) });
    }
}

/** El producto se busca por nombre; de uno ya guardado solo se tiene su ID, así que el nombre sale del catálogo (0.78.0). */
function RewardProduct({ id, onChange }: { id: string; onChange: (id: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const saved = useCatalogSearch(workspace.id, null, id);
    const [picked, setPicked] = useState<{ id: string; name: string } | null>(null);
    const name = (picked?.id === id ? picked : saved.data?.data.find((p) => p.id === id))?.name ?? t('loyalty.rewards.productSaved');
    return (
        <ProductPicker
            site={null}
            value={id === '' ? null : { id, name }}
            onChange={(p) => {
                setPicked(p);
                onChange(p?.id ?? '');
            }}
            label={t('loyalty.rewards.product')}
        />
    );
}

function RewardDialog({ reward, initial, data, onClose }: { reward: Reward | null; initial?: RewardDraft; data: LoyaltyOverview; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { createReward, updateReward } = useLoyaltyMutations(workspace.id);
    const [draft, setDraft] = useState<RewardDraft>(() => initial ?? toRewardDraft(reward ?? undefined));
    const mutation = reward ? updateReward : createReward;
    const brand = workspace.brand_kit?.color ?? '#4F46E5';
    const server = isApiError(mutation.error) ? mutation.error.fieldErrors : {};
    const set = (patch: Partial<RewardDraft>) => setDraft({ ...draft, ...patch });
    const submit = () => {
        const payload = toRewardPayload(draft);
        const options = {
            onSuccess: () => {
                toast.success(t('loyalty.rewards.saved'));
                onClose();
            },
        };
        if (reward) updateReward.mutate({ id: reward.id, data: payload }, options);
        else createReward.mutate(payload, options);
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{reward ? t('loyalty.rewards.editTitle') : t('loyalty.rewards.newTitle')}</DialogTitle>
                    <DialogDescription>{t('loyalty.rewards.dialogHelp')}</DialogDescription>
                </DialogHeader>
                <div className="igr:space-y-3">
                    <div className="igr:space-y-1">
                        <Label htmlFor="rw-name">{t('loyalty.rewards.name')}</Label>
                        <Input id="rw-name" maxLength={120} value={draft.name} onChange={(e) => set({ name: e.target.value })} />
                        <FieldError message={server.name} />
                    </div>
                    <div className="igr:grid igr:grid-cols-2 igr:gap-3">
                        <div className="igr:space-y-1">
                            <Label htmlFor="rw-kind">{t('loyalty.rewards.kind')}</Label>
                            <Select id="rw-kind" value={draft.kind} onChange={(e) => set({ kind: e.target.value as RewardDraft['kind'] })}>
                                {REWARD_KINDS.map((k) => (
                                    <option key={k} value={k}>
                                        {t(`loyalty.rewards.kinds.${k}`)}
                                    </option>
                                ))}
                            </Select>
                        </div>
                        <div className="igr:space-y-1">
                            <Label htmlFor="rw-cost">{t('loyalty.rewards.cost')}</Label>
                            <Input id="rw-cost" inputMode="numeric" value={draft.points_cost} onChange={(e) => set({ points_cost: e.target.value.replace(/[^0-9]/g, '') })} />
                            <FieldError message={server.points_cost} />
                        </div>
                        {draft.kind !== 'free_shipping' ? (
                            <div className="igr:space-y-1">
                                <Label htmlFor="rw-value">{draft.kind === 'coupon_percent' ? t('loyalty.rewards.valuePct') : t('loyalty.rewards.valueFixed', { currency: data.currency })}</Label>
                                <MoneyInput id="rw-value" currency={data.currency} locale={workspace.locale} percent={draft.kind === 'coupon_percent'} value={draft.value} onValueChange={(value) => set({ value })} />
                                <FieldError message={server.value} />
                            </div>
                        ) : null}
                        {draft.kind === 'free_product' ? (
                            <div className="igr:col-span-2 igr:space-y-1">
                                <p className="igr:text-[13px] igr:font-medium">{t('loyalty.rewards.product')}</p>
                                <RewardProduct id={draft.product_id} onChange={(product_id) => set({ product_id })} />
                                <FieldError message={server['config.product_id']} />
                            </div>
                        ) : null}
                        {draft.kind !== 'wallet' ? (
                            <>
                                <div className="igr:space-y-1">
                                    <Label htmlFor="rw-min">{t('loyalty.rewards.minOrder', { currency: data.currency })}</Label>
                                    <MoneyInput id="rw-min" currency={data.currency} locale={workspace.locale} value={draft.min_order} onValueChange={(min_order) => set({ min_order })} />
                                </div>
                                <div className="igr:space-y-1">
                                    <Label htmlFor="rw-days">{t('loyalty.rewards.expires')}</Label>
                                    <Input
                                        id="rw-days"
                                        inputMode="numeric"
                                        placeholder={String(data.program.redeem_rules.coupon_expiry_days)}
                                        value={draft.expires_in_days}
                                        onChange={(e) => set({ expires_in_days: e.target.value.replace(/[^0-9]/g, '') })}
                                    />
                                </div>
                            </>
                        ) : null}
                    </div>
                    {Object.keys(server).length === 0 && mutation.isError ? <FieldError message={errorMessage(mutation.error, t)} /> : null}
                    <div className="igr:rounded-lg igr:bg-muted/60 igr:p-3">
                        <p className="igr:mb-2 igr:text-caption igr:font-semibold igr:uppercase igr:tracking-wide igr:text-muted-foreground">{t('loyalty.rewards.previewTitle')}</p>
                        <div
                            className="igr:flex igr:items-center igr:justify-between igr:gap-3 igr:rounded-lg igr:border igr:border-[#e5e7eb] igr:bg-white igr:px-3 igr:py-2.5 igr:text-[#111827]"
                            data-testid="reward-preview"
                        >
                            <span className="igr:min-w-0">
                                <strong className="igr:block igr:truncate igr:text-[13px]">{draft.name.trim() || t('loyalty.rewards.name')}</strong>
                                <span className="igr:text-[12px] igr:text-[#4b5563]">
                                    {formatNumber(Number(draft.points_cost) || 0, workspace.locale)} {unitOf(data.program, Number(draft.points_cost) || 0)}
                                </span>
                            </span>
                            <span className="igr:shrink-0 igr:rounded-md igr:px-2.5 igr:py-1 igr:text-[12px] igr:font-semibold" style={{ background: brand, color: readableOn(brand) }}>
                                {t('loyalty.preview.redeemButton')}
                            </span>
                        </div>
                    </div>
                </div>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button onClick={submit} loading={mutation.isPending} disabled={draft.name.trim() === ''}>
                        {t('loyalty.rewards.save')}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
