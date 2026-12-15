import { CalendarClock, Clock, Timer, Truck, type LucideIcon } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Input, Select } from '@/components/ui/input';
import { PluginDownloadButton } from '@/features/sites/PluginDownload';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDateTime } from '@/lib/format';
import {
    conversionOldSites,
    POPULARITY_METRICS,
    popularityMetric,
    popularityMin,
    SHIP_DAYS,
    STORE_BAR_MODES,
    STORE_LIMITS,
    storeBarMode,
    storeBarProblem,
    suggestLimit,
    switchPopularityMetric,
    switchStoreBarMode,
    toggleShipDay,
    DEFAULT_CUTOFF,
    DEFAULT_SHIP_DAYS,
    type StoreBarTexts,
} from '../store';
import type { OnsiteOptions, PopularityMetric, StoreBarMode, WidgetContent, WidgetDesign, WidgetDraft, WidgetKind } from '../types';
import { ThemeColors } from './ContentEditor';
import { Check, Field, Section } from './fields';

/*
 * Editor de los widgets de conversión en la tienda (0.55.0, modulos.md M12): la barra de la tienda, el botón de compra
 * fijo, los sugeridos al agregar al carrito y la popularidad. No tienen campos, consentimiento, cupón ni variantes A/B
 * (no hay envíos con qué elegir una ganadora): solo sus textos, sus opciones y los colores. La lógica está en `store.ts`.
 */

const MODE_ICON: Record<StoreBarMode, LucideIcon> = { free_shipping: Truck, ships_today: Clock, countdown: Timer };

interface Props {
    kind: WidgetKind;
    draft: WidgetDraft;
    variant: number;
    onChange: (draft: WidgetDraft) => void;
    /** Llevar a «Programación»: la cuenta regresiva necesita la fecha de fin del widget. */
    onSchedule?: () => void;
}

export function StoreEditor({ kind, draft, variant, onChange, onSchedule }: Props) {
    const { t } = useTranslation();
    const current = draft.variants[variant] ?? draft.variants[0];
    if (!current) return null;
    const update = (patch: { content?: Partial<WidgetContent>; design?: Partial<WidgetDesign> }) =>
        onChange({
            ...draft,
            variants: draft.variants.map((v, i) => (i === variant ? { ...v, content: { ...v.content, ...patch.content }, design: { ...v.design, ...patch.design } } : v)),
        });
    const setContent = (content: Partial<WidgetContent>) => update({ content });
    const c = current.content;
    const theme = current.design.theme;

    return (
        <div className="igr:space-y-5">
            {kind === 'store_bar' ? <StoreBarFields content={c} endsAt={draft.ends_at} onChange={setContent} onSchedule={onSchedule} /> : null}
            {kind === 'sticky_buy' ? <StickyBuyFields content={c} onChange={setContent} /> : null}
            {kind === 'cart_suggest' ? <CartSuggestFields content={c} onChange={setContent} /> : null}
            {kind === 'popularity' ? <PopularityFields content={c} onChange={setContent} /> : null}

            <Section title={t('onsite.editor.design.title')} description={kind === 'store_bar' ? t('onsite.store.bar.accentHelp') : undefined}>
                {kind === 'store_bar' ? (
                    <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                        <Field label={t('onsite.editor.design.position')}>
                            {(id) => (
                                <Select id={id} value={current.design.position === 'bottom' ? 'bottom' : 'top'} onChange={(e) => update({ design: { position: e.target.value } })}>
                                    {(['top', 'bottom'] as const).map((p) => (
                                        <option key={p} value={p}>
                                            {t(`onsite.editor.design.positions.${p}`)}
                                        </option>
                                    ))}
                                </Select>
                            )}
                        </Field>
                    </div>
                ) : null}
                <ThemeColors theme={theme} onChange={(patch) => update({ design: { theme: { ...theme, ...patch } } })} />
            </Section>
        </div>
    );
}

/** La barra: el modo, lo que necesita cada uno, sus textos y el botón opcional. */
function StoreBarFields({ content: c, endsAt, onChange, onSchedule }: { content: WidgetContent; endsAt: string | null; onChange: (patch: Partial<WidgetContent>) => void; onSchedule?: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [now] = useState(() => Date.now());
    const mode = storeBarMode(c);
    const texts = (m: StoreBarMode) => ({ text: t(`onsite.store.bar.defaults.${m}.text`), done_text: t(`onsite.store.bar.defaults.${m}.done_text`) });
    const defaults: StoreBarTexts = { free_shipping: texts('free_shipping'), ships_today: texts('ships_today'), countdown: texts('countdown') };
    const problem = storeBarProblem(c, endsAt, now);
    const days = c.ship_days ?? DEFAULT_SHIP_DAYS;
    const warn = (key: string) => <p className="igr:text-xs igr:font-medium igr:text-warning">{t(key)}</p>;

    return (
        <Section title={t('onsite.store.content')}>
            <fieldset className="igr:space-y-2">
                <legend className="igr:mb-1 igr:text-[13px] igr:font-medium">{t('onsite.store.bar.mode')}</legend>
                <div className="igr:grid igr:gap-2 igr:lg:grid-cols-3">
                    {STORE_BAR_MODES.map((m) => (
                        <ChoiceCard
                            key={m}
                            size="sm"
                            name="store-bar-mode"
                            value={m}
                            checked={mode === m}
                            icon={MODE_ICON[m]}
                            title={t(`onsite.store.bar.modes.${m}.title`)}
                            description={t(`onsite.store.bar.modes.${m}.help`)}
                            onChange={() => onChange(switchStoreBarMode(c, m, defaults))}
                        />
                    ))}
                </div>
                <p className="igr:text-xs igr:text-muted-foreground">{t('onsite.store.bar.modeHelp')}</p>
            </fieldset>

            {mode === 'free_shipping' ? (
                <Field label={t('onsite.store.bar.amount', { currency: workspace.currency })} help={t('onsite.store.bar.amountHelp')}>
                    {(id) => (
                        <>
                            <Input
                                id={id}
                                type="number"
                                min={0}
                                step="any"
                                inputMode="decimal"
                                className="igr:sm:w-56"
                                value={c.amount ?? ''}
                                onChange={(e) => onChange({ amount: e.target.value === '' ? null : e.target.value })}
                            />
                            {problem === 'amount' ? warn('onsite.store.bar.amountMissing') : null}
                        </>
                    )}
                </Field>
            ) : null}

            {mode === 'ships_today' ? (
                <>
                    <Field label={t('onsite.store.bar.cutoff')} help={t('onsite.store.bar.cutoffHelp', { tz: workspace.timezone })}>
                        {(id) => (
                            <>
                                <Input id={id} type="time" className="igr:sm:w-40" value={c.cutoff ?? DEFAULT_CUTOFF} onChange={(e) => onChange({ cutoff: e.target.value })} />
                                {problem === 'cutoff' ? warn('onsite.store.bar.cutoffMissing') : null}
                            </>
                        )}
                    </Field>
                    <fieldset className="igr:space-y-1.5">
                        <legend className="igr:mb-1 igr:text-[13px] igr:font-medium">{t('onsite.store.bar.days')}</legend>
                        <div className="igr:flex igr:flex-wrap igr:gap-x-4 igr:gap-y-1.5">
                            {SHIP_DAYS.map((d) => (
                                <Check key={d} checked={days.includes(d)} onChange={(on) => onChange({ ship_days: toggleShipDay(days, d, on) })}>
                                    {t(`onsite.store.days.${d}`)}
                                </Check>
                            ))}
                        </div>
                        <p className="igr:text-xs igr:text-muted-foreground">{t('onsite.store.bar.daysHelp')}</p>
                        {problem === 'days' ? warn('onsite.store.bar.daysMissing') : null}
                    </fieldset>
                </>
            ) : null}

            {mode === 'countdown' ? (
                <Callout
                    tone={problem === null ? 'neutral' : 'warning'}
                    icon={CalendarClock}
                    action={
                        problem !== null && onSchedule ? (
                            <Button type="button" size="sm" variant="outline" onClick={onSchedule}>
                                {t('onsite.store.bar.setEnds')}
                            </Button>
                        ) : undefined
                    }
                >
                    <p>{t('onsite.store.bar.countdownNote')}</p>
                    <p className="igr:mt-1 igr:font-medium igr:text-foreground">
                        {problem === 'ends'
                            ? t('onsite.store.bar.endsMissing')
                            : problem === 'ended'
                              ? t('onsite.store.bar.endsPast')
                              : t('onsite.store.bar.endsAt', { date: formatDateTime(endsAt, workspace.locale, workspace.timezone) })}
                    </p>
                </Callout>
            ) : null}

            <Field label={t('onsite.store.bar.text')} help={t(`onsite.store.bar.textHelp.${mode}`)}>
                {(id) => <Input id={id} value={c.text ?? ''} maxLength={STORE_LIMITS.barText} onChange={(e) => onChange({ text: e.target.value })} />}
            </Field>
            {mode !== 'countdown' ? (
                <Field label={t(`onsite.store.bar.doneText.${mode}`)} help={t(`onsite.store.bar.doneHelp.${mode}`)}>
                    {(id) => <Input id={id} value={c.done_text ?? ''} maxLength={STORE_LIMITS.barText} onChange={(e) => onChange({ done_text: e.target.value })} />}
                </Field>
            ) : null}
            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                <Field label={t('onsite.store.bar.cta')}>
                    {(id) => <Input id={id} value={c.cta} maxLength={STORE_LIMITS.barCta} onChange={(e) => onChange({ cta: e.target.value })} />}
                </Field>
                <Field label={t('onsite.store.bar.url')} help={t('onsite.store.bar.ctaHelp')}>
                    {(id) => <Input id={id} value={c.url ?? ''} placeholder="https://" maxLength={500} onChange={(e) => onChange({ url: e.target.value })} />}
                </Field>
            </div>
        </Section>
    );
}

/** El botón de compra fijo: su texto y si muestra el precio. */
function StickyBuyFields({ content: c, onChange }: { content: WidgetContent; onChange: (patch: Partial<WidgetContent>) => void }) {
    const { t } = useTranslation();
    return (
        <Section title={t('onsite.store.content')} description={t('onsite.store.sticky.note')}>
            <Field label={t('onsite.store.sticky.cta')}>
                {(id) => <Input id={id} value={c.cta} maxLength={STORE_LIMITS.stickyCta} className="igr:sm:w-72" onChange={(e) => onChange({ cta: e.target.value })} />}
            </Field>
            <Check checked={c.show_price ?? true} onChange={(show_price) => onChange({ show_price })} help={t('onsite.store.sticky.showPriceHelp')}>
                {t('onsite.store.sticky.showPrice')}
            </Check>
        </Section>
    );
}

/** Los sugeridos al agregar al carrito: título, botón y cuántos productos. */
function CartSuggestFields({ content: c, onChange }: { content: WidgetContent; onChange: (patch: Partial<WidgetContent>) => void }) {
    const { t } = useTranslation();
    return (
        <Section title={t('onsite.store.content')} description={t('onsite.store.suggest.note')}>
            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                <Field label={t('onsite.store.suggest.title')}>
                    {(id) => <Input id={id} value={c.title} maxLength={STORE_LIMITS.suggestTitle} onChange={(e) => onChange({ title: e.target.value })} />}
                </Field>
                <Field label={t('onsite.store.suggest.cta')}>
                    {(id) => <Input id={id} value={c.cta} maxLength={STORE_LIMITS.suggestCta} onChange={(e) => onChange({ cta: e.target.value })} />}
                </Field>
                <Field label={t('onsite.store.suggest.limit')}>
                    {(id) => (
                        <Select id={id} value={suggestLimit(c.limit)} onChange={(e) => onChange({ limit: suggestLimit(e.target.value) })}>
                            {Array.from({ length: STORE_LIMITS.limitMax }, (_, i) => i + 1).map((n) => (
                                <option key={n} value={n}>
                                    {t('onsite.store.suggest.limitOption', { count: n })}
                                </option>
                            ))}
                        </Select>
                    )}
                </Field>
            </div>
        </Section>
    );
}

/** La popularidad: qué cifra, desde cuánto se muestra y el texto con {n}. */
function PopularityFields({ content: c, onChange }: { content: WidgetContent; onChange: (patch: Partial<WidgetContent>) => void }) {
    const { t } = useTranslation();
    const metric = popularityMetric(c);
    const defaults = { sold_30d: t('onsite.store.popularity.defaults.sold_30d'), sold_7d: t('onsite.store.popularity.defaults.sold_7d'), views_30d: t('onsite.store.popularity.defaults.views_30d') };
    // El mínimo se escribe libre: un valor válido (3 a 1000) se guarda al momento y uno fuera de rango se ajusta al salir.
    const saved = popularityMin(c.min);
    const [min, setMin] = useState(String(saved));
    const [from, setFrom] = useState(saved);
    if (from !== saved) {
        setFrom(saved);
        setMin(String(saved));
    }
    const text = c.text ?? '';
    return (
        <Section title={t('onsite.store.content')} description={t('onsite.store.popularity.note')}>
            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                <Field label={t('onsite.store.popularity.metric')}>
                    {(id) => (
                        <Select id={id} value={metric} onChange={(e) => onChange(switchPopularityMetric(c, e.target.value as PopularityMetric, defaults))}>
                            {POPULARITY_METRICS.map((m) => (
                                <option key={m} value={m}>
                                    {t(`onsite.store.popularity.metrics.${m}`)}
                                </option>
                            ))}
                        </Select>
                    )}
                </Field>
                <Field label={t('onsite.store.popularity.min')} help={t('onsite.store.popularity.minHelp')}>
                    {(id) => (
                        <Input
                            id={id}
                            type="number"
                            min={STORE_LIMITS.minFloor}
                            max={STORE_LIMITS.minMax}
                            value={min}
                            onChange={(e) => {
                                setMin(e.target.value);
                                const n = Number(e.target.value);
                                if (e.target.value !== '' && Number.isInteger(n) && n >= STORE_LIMITS.minFloor && n <= STORE_LIMITS.minMax) onChange({ min: n });
                            }}
                            onBlur={() => {
                                const next = popularityMin(min);
                                setMin(String(next));
                                if (next !== c.min) onChange({ min: next });
                            }}
                        />
                    )}
                </Field>
            </div>
            <Field label={t('onsite.store.popularity.text')} help={t('onsite.store.popularity.textHelp')}>
                {(id) => (
                    <>
                        <Input id={id} value={text} maxLength={STORE_LIMITS.popularityText} onChange={(e) => onChange({ text: e.target.value })} />
                        {!text.includes('{n}') ? <p className="igr:text-xs igr:font-medium igr:text-warning">{t('onsite.store.popularity.textMissingN')}</p> : null}
                    </>
                )}
            </Field>
        </Section>
    );
}

/**
 * El aviso de plugin viejo de estos widgets: llegan con el plugin 0.1.18 (`conversion_widgets` de las opciones) y, con
 * uno anterior, `widgets.json` no los publica. Con un sitio elegido solo cuenta ese.
 */
export function StoreOldPlugin({ options, siteId }: { options: OnsiteOptions | undefined; siteId: string | null }) {
    const { t } = useTranslation();
    const notice = conversionOldSites(options, siteId);
    if (!notice) return null;
    return (
        <Callout tone="warning" className="igr:mb-4" title={t('onsite.store.plugin.title', { version: notice.plugin })} action={<PluginDownloadButton size="sm" />}>
            <p>{t('onsite.store.plugin.body', { count: notice.sites.length })}</p>
            <ul className="igr:mt-1 igr:list-disc igr:pl-4">
                {notice.sites.map((s) => (
                    <li key={s.id}>{s.plugin_version ? t('onsite.webChat.outdated.site', { name: s.name, version: s.plugin_version }) : t('onsite.webChat.outdated.siteUnknown', { name: s.name })}</li>
                ))}
            </ul>
        </Callout>
    );
}
