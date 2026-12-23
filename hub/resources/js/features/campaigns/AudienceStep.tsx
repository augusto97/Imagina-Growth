import { Search } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { FxNote } from '@/components/ui/fx-note';
import { Checkbox, Input } from '@/components/ui/input';
import { businessKind } from '@/features/flows/business';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatMoney, formatNumber } from '@/lib/format';
import { useCampaignActions } from './api';
import { type AudienceForm, audienceToForm, formToAudience, type Group, groupChoices } from './audience';
import { CHANNEL_ICON } from './labels';
import { useStepGuard } from './stepGuard';
import { DisclosureRow, RadioRow, StepActions, StepButtons, type StepProps } from './WizardParts';
import type { Audience, AudienceReach, CampaignChannel, CampaignOptions } from './types';

/*
 * «¿A quién?»: todos o algunos grupos, a quién se quita y, al lado, cuántas personas la pueden recibir por cada canal.
 * Solo salen los grupos del tipo de negocio (0.84.0).
 */

const CHANNELS: CampaignChannel[] = ['whatsapp', 'email', 'sms'];
/** Cuántos grupos se ven sin pedir más, y desde cuántos se ofrece buscar. */
const VISIBLE = 8;

export function AudienceStep({ campaign, options, canManage, guard, moving, onLeave }: StepProps) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [form, setForm] = useState<AudienceForm>(() => audienceToForm(campaign.audience));
    const audience = useMemo(() => formToAudience(form, campaign.channel), [form, campaign.channel]);
    const actions = useCampaignActions(workspace.id, campaign.id);
    const counter = actions.count;
    const serialized = JSON.stringify(audience);
    const saved = JSON.stringify(formToAudience(audienceToForm(campaign.audience), campaign.channel));
    const defined = form.all || form.include.length > 0;
    const reached = counter.data?.by_channel?.[campaign.channel]?.consented;

    useStepGuard(guard, {
        dirty: canManage && serialized !== saved,
        save: async () => {
            await actions.update.mutateAsync({ audience });
            return true;
        },
    });

    useEffect(() => {
        if (!defined) return;
        const id = window.setTimeout(() => counter.mutate(JSON.parse(serialized) as Audience), 400);
        return () => window.clearTimeout(id);
        // eslint-disable-next-line react-hooks/exhaustive-deps -- solo cuando cambia la audiencia
    }, [serialized, defined]);

    const toggle = (key: 'include' | 'exclude') => (id: string) => setForm((f) => ({ ...f, [key]: f[key].includes(id) ? f[key].filter((x) => x !== id) : [...f[key], id] }));

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                if (defined) onLeave('content');
            }}
        >
            <div className="igr:grid igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_300px] igr:lg:items-start">
                <Card className="igr:overflow-hidden">
                    <CardHeading className="igr:grid-cols-1" title={t('campaigns.audience.title')} description={t('campaigns.audience.help')} />
                    <div role="radiogroup" aria-label={t('campaigns.audience.title')} className={CARD_ROWS}>
                        <RadioRow
                            name="audience"
                            checked={form.all}
                            onChange={() => setForm((f) => ({ ...f, all: true }))}
                            disabled={!canManage}
                            title={t('campaigns.audience.all')}
                            help={t('campaigns.audience.allHelp')}
                        />
                        <RadioRow
                            name="audience"
                            checked={!form.all}
                            onChange={() => setForm((f) => ({ ...f, all: false }))}
                            disabled={!canManage}
                            title={t('campaigns.audience.some')}
                            help={t('campaigns.audience.someHelp')}
                        />
                    </div>
                    {!form.all ? <GroupPicker options={options} selected={form.include} onToggle={toggle('include')} disabled={!canManage} label={t('campaigns.audience.include')} /> : null}
                    <Exclusions campaign={campaign} options={options} form={form} setForm={setForm} onToggle={toggle('exclude')} canManage={canManage} />
                </Card>
                <div className="igr:lg:sticky igr:lg:top-4">
                    <ReachPanel reach={counter.data} loading={counter.isPending} defined={defined} selected={campaign.channel} />
                </div>
            </div>
            <StepActions
                note={
                    defined && reached !== undefined ? (
                        // En el computador ya está al lado; en el celular el panel queda más abajo.
                        <span className="igr:tabular-nums igr:lg:hidden">{t('campaigns.audience.reachShort', { count: reached, n: formatNumber(reached, workspace.locale) })}</span>
                    ) : undefined
                }
            >
                <StepButtons saving={moving === 'content'} canManage={canManage} disabled={!defined || moving !== null} />
            </StepActions>
        </form>
    );
}

/** Los grupos con su casilla y cuántas personas tienen: los ya elegidos arriba, los del negocio después y los vacíos aparte. */
function GroupPicker({
    options,
    selected,
    onToggle,
    disabled,
    label,
    titled = false,
}: {
    options: CampaignOptions;
    selected: string[];
    onToggle: (id: string) => void;
    disabled: boolean;
    label: string;
    /** El nombre de la lista a la vista (los grupos que se quitan); si no, solo para el lector de pantalla. */
    titled?: boolean;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const kind = businessKind(workspace);
    const [q, setQ] = useState('');
    const [all, setAll] = useState(false);
    const [withEmpty, setWithEmpty] = useState(false);
    // Los elegidos al abrir van arriba; marcar o quitar uno no lo mueve de su lugar.
    const [first] = useState(selected);
    const { list, empty } = groupChoices(options.segments, kind, first, q);
    const searching = q.trim() !== '';
    const chosen = (g: Group) => selected.includes(g.id);
    const shown = all || searching ? list : list.filter((g, i) => i < VISIBLE || chosen(g));
    const shownEmpty = searching || withEmpty ? empty : empty.filter(chosen);
    const hidden = list.length - shown.length;
    const hiddenEmpty = empty.length - shownEmpty.length;

    return (
        <div role="group" aria-label={label} className="igr:border-t">
            {titled ? (
                <p className="igr:px-4 igr:pt-3 igr:text-support igr:font-medium igr:sm:px-5" aria-hidden>
                    {label}
                </p>
            ) : null}
            {list.length + empty.length > VISIBLE || searching ? (
                <div className="igr:relative igr:px-4 igr:pt-3 igr:sm:px-5">
                    <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-7 igr:mt-1.5 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground igr:sm:left-8" aria-hidden />
                    <Input
                        type="search"
                        value={q}
                        onChange={(e) => setQ(e.target.value)}
                        onKeyDown={(e) => e.key === 'Enter' && e.preventDefault()}
                        placeholder={t('campaigns.audience.searchSegments')}
                        aria-label={t('campaigns.audience.searchSegments')}
                        className="igr:pl-9"
                    />
                </div>
            ) : null}
            <ul className="igr:py-1.5">
                {[...shown, ...shownEmpty].map((g) => (
                    <GroupRow key={g.id} group={g} checked={chosen(g)} onToggle={onToggle} disabled={disabled} />
                ))}
                {shown.length + shownEmpty.length === 0 ? (
                    <li className="igr:px-4 igr:py-2 igr:text-support igr:text-muted-foreground igr:sm:px-5">{searching ? t('campaigns.audience.noSegments') : t('campaigns.audience.noPeople')}</li>
                ) : null}
            </ul>
            {hidden + hiddenEmpty > 0 ? (
                <div className="igr:flex igr:flex-wrap igr:gap-1 igr:px-2 igr:pb-2 igr:sm:px-3">
                    {hidden > 0 ? (
                        <Button type="button" variant="ghost" size="sm" onClick={() => setAll(true)}>
                            {t('campaigns.audience.moreGroups', { count: hidden, n: formatNumber(hidden, workspace.locale) })}
                        </Button>
                    ) : null}
                    {hiddenEmpty > 0 ? (
                        <Button type="button" variant="ghost" size="sm" className="igr:text-muted-foreground" onClick={() => setWithEmpty(true)}>
                            {t('campaigns.audience.emptyGroups', { count: hiddenEmpty, n: formatNumber(hiddenEmpty, workspace.locale) })}
                        </Button>
                    ) : null}
                </div>
            ) : null}
        </div>
    );
}

function GroupRow({ group, checked, onToggle, disabled }: { group: Group; checked: boolean; onToggle: (id: string) => void; disabled: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const people = formatNumber(group.member_count, workspace.locale);
    return (
        <li>
            <label
                className={cn(
                    'igr:flex igr:min-h-10 igr:items-center igr:gap-3 igr:px-4 igr:py-1.5 igr:text-body igr:transition-colors igr:sm:px-5 igr:has-[:focus-visible]:ring-2 igr:has-[:focus-visible]:ring-ring igr:has-[:focus-visible]:ring-inset',
                    disabled ? 'igr:cursor-default' : 'igr:cursor-pointer igr:hover:bg-accent/60',
                )}
            >
                <Checkbox checked={checked} onChange={() => onToggle(group.id)} disabled={disabled} />
                <span className={cn('igr:min-w-0 igr:flex-1', checked && 'igr:font-medium')}>{group.name}</span>
                <span className="igr:shrink-0 igr:text-support igr:tabular-nums igr:text-muted-foreground">{t('campaigns.audience.people', { count: group.member_count, n: people })}</span>
            </label>
        </li>
    );
}

/** «Quitar a algunas personas»: plegado, con lo elegido en una línea. */
function Exclusions({
    campaign,
    options,
    form,
    setForm,
    onToggle,
    canManage,
}: {
    campaign: StepProps['campaign'];
    options: CampaignOptions;
    form: AudienceForm;
    setForm: (fn: (f: AudienceForm) => AudienceForm) => void;
    onToggle: (id: string) => void;
    canManage: boolean;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const store = businessKind(workspace) !== 'services';
    const channel = t(`campaigns.channelInline.${campaign.channel}`);
    const summary = [
        ...(form.excludeBuyersDays !== null ? [t('campaigns.audience.summary.buyers', { count: form.excludeBuyersDays })] : []),
        ...(form.excludeMessagedDays !== null ? [t('campaigns.audience.summary.messaged', { count: form.excludeMessagedDays })] : []),
        ...(form.onlyNeverPurchased ? [t('campaigns.audience.summary.purchased')] : []),
        ...(form.onlyConsent ? [t('campaigns.audience.summary.noConsent', { channel })] : []),
        ...form.exclude.map((id) => options.segments.find((s) => s.id === id)?.name ?? '…'),
    ];
    const days = (id: string, value: number | null, set: (v: number | null) => void, label: string) => (
        <div className="igr:flex igr:min-h-10 igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
            <label htmlFor={id} className="igr:flex igr:items-center igr:gap-3 igr:text-body">
                <Checkbox id={id} checked={value !== null} onChange={(e) => set(e.target.checked ? 7 : null)} disabled={!canManage} />
                {label}
            </label>
            {/* El número siempre a la vista (apagado sin marcar): la frase no queda cortada en «en los últimos». */}
            <span className="igr:flex igr:items-center igr:gap-2 igr:pl-7 igr:text-body igr:sm:pl-0">
                <Input
                    type="number"
                    min={1}
                    max={730}
                    value={value ?? 7}
                    onChange={(e) => set(Math.max(1, Number(e.target.value) || 1))}
                    className="igr:h-8 igr:w-16"
                    aria-label={`${label}: ${t('campaigns.audience.days')}`}
                    disabled={!canManage || value === null}
                />
                {t('campaigns.audience.days')}
            </span>
        </div>
    );
    const only = (checked: boolean, set: (v: boolean) => void, label: string) => (
        <label className="igr:flex igr:min-h-10 igr:items-center igr:gap-3 igr:text-body">
            <Checkbox checked={checked} onChange={(e) => set(e.target.checked)} disabled={!canManage} />
            {label}
        </label>
    );

    return (
        <div className="igr:border-t">
            <DisclosureRow title={t('campaigns.audience.exclude')} summary={summary.length > 0 ? summary.join(' · ') : t('campaigns.audience.excludeHelp')}>
                <div className="igr:px-4 igr:pb-3 igr:sm:px-5">
                    {store ? days('r-buyers', form.excludeBuyersDays, (v) => setForm((f) => ({ ...f, excludeBuyersDays: v })), t('campaigns.audience.excludeBuyers')) : null}
                    {days('r-messaged', form.excludeMessagedDays, (v) => setForm((f) => ({ ...f, excludeMessagedDays: v })), t('campaigns.audience.excludeMessaged'))}
                    {store ? only(form.onlyNeverPurchased, (v) => setForm((f) => ({ ...f, onlyNeverPurchased: v })), t('campaigns.audience.excludePurchased')) : null}
                    {only(form.onlyConsent, (v) => setForm((f) => ({ ...f, onlyConsent: v })), t('campaigns.audience.excludeNoConsent', { channel }))}
                </div>
                <GroupPicker options={options} selected={form.exclude} onToggle={onToggle} disabled={!canManage} label={t('campaigns.audience.excludeGroups')} titled />
            </DisclosureRow>
        </div>
    );
}

/** Cuántas la pueden recibir: quienes aceptaron el canal de la campaña, de cuántas personas, los demás canales y el costo aproximado. */
export function ReachPanel({ reach, loading, defined, selected }: { reach: AudienceReach | undefined; loading: boolean; defined: boolean; selected?: CampaignChannel }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const total = reach?.count ?? 0;
    const main = selected ? reach?.by_channel?.[selected] : undefined;
    const others = CHANNELS.filter((c) => c !== selected);
    const cost = reach?.whatsapp_cost;

    return (
        <Card className="igr:overflow-hidden" aria-live="polite">
            <div className="igr:p-4 igr:sm:p-5">
                <p className="igr:text-support igr:font-medium igr:text-muted-foreground">
                    {selected ? t('campaigns.audience.canReceive', { channel: t(`campaigns.channelInline.${selected}`) }) : t('campaigns.audience.count')}
                </p>
                <p className="igr:mt-1 igr:text-figure igr:font-semibold igr:tabular-nums">{!defined ? '—' : loading && !reach ? '…' : formatNumber(main ? main.consented : total, workspace.locale)}</p>
                <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">
                    {!defined ? t('campaigns.audience.pickToCount') : main ? t('campaigns.audience.ofPeople', { count: total, n: formatNumber(total, workspace.locale) }) : null}
                </p>
                {main && !main.connected ? <p className="igr:mt-2 igr:text-support igr:text-warning">{t('campaigns.audience.notConnectedYet')}</p> : null}
            </div>
            <dl className={CARD_ROWS}>
                {others.map((c) => {
                    const Icon = CHANNEL_ICON[c];
                    const row = reach?.by_channel?.[c];
                    return (
                        <div key={c} className="igr:flex igr:items-center igr:gap-2 igr:px-4 igr:py-2.5 igr:text-support igr:sm:px-5">
                            <dt className="igr:flex igr:min-w-0 igr:flex-1 igr:items-center igr:gap-2 igr:text-muted-foreground">
                                <Icon className="igr:size-3.5 igr:shrink-0" aria-hidden />
                                {t('campaigns.audience.byChannel', { channel: t(`campaigns.channelInline.${c}`) })}
                                {row && !row.connected ? <span className="igr:text-caption">· {t('campaigns.audience.notConnected')}</span> : null}
                            </dt>
                            <dd className="igr:tabular-nums">{defined && row ? formatNumber(row.consented, workspace.locale) : '—'}</dd>
                        </div>
                    );
                })}
            </dl>
            <div className="igr:space-y-2 igr:border-t igr:px-4 igr:py-3 igr:text-caption igr:text-muted-foreground igr:sm:px-5">
                <p>{t('campaigns.audience.reachHelp')}</p>
                {cost ? (
                    <p>
                        {t('campaigns.audience.waCost', {
                            amount: cost.local !== null && cost.currency !== 'USD' ? formatMoney(cost.local, cost.currency, workspace.locale) : formatMoney(cost.usd, 'USD', workspace.locale),
                        })}
                        {cost.local !== null && cost.currency !== 'USD' ? <FxNote meta={cost.fx} locale={workspace.locale} as="span" className="igr:mt-1 igr:block" /> : null}
                    </p>
                ) : null}
            </div>
        </Card>
    );
}
