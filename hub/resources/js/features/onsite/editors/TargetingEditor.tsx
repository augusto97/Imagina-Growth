import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Input, Select, Textarea } from '@/components/ui/input';
import { MoneyInput } from '@/components/ui/money-input';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';
import { linesToList } from '../model';
import { rulesSentence, type RulesSummary } from '../rules';
import { CITIES, citiesFromText, hasFrequency, isConversion, onProductPage } from '../store';
import type { OnsiteOptions, Targeting, TriggerType, WidgetKind } from '../types';
import { pageTypesFor } from '../where';
import { countryName } from '../rules';
import { Check, Field, More, MultiCheck, Section } from './fields';

const COUNTRIES = ['CO', 'MX', 'VE', 'EC', 'PE', 'CL', 'AR', 'PA', 'CR', 'GT', 'DO', 'US', 'ES'];

/** Cuándo y a quién se muestra: disparador, páginas, dispositivos, origen, país, ciudad, segmentos y frecuencia. */
export function TargetingEditor({
    kind,
    targeting,
    options,
    onChange,
    store = true,
    summary,
}: {
    kind: WidgetKind;
    targeting: Targeting;
    options: OnsiteOptions | undefined;
    onChange: (t: Targeting) => void;
    /** Sin tienda no hay carrito ni referidos: esas condiciones no se muestran. */
    store?: boolean;
    /** Las reglas en palabras, arriba de los controles (se actualizan en vivo). */
    summary?: RulesSummary;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const set = (patch: Partial<Targeting>) => onChange({ ...targeting, ...patch });
    const trigger = targeting.trigger;
    const embedded = kind === 'embedded_form';
    // El chat de la web está siempre (sin disparador ni límite de veces) y atiende también a quien ya dejó sus datos.
    const chat = kind === 'web_chat';
    // Los de conversión en la tienda (0.55.0) salen en su momento (sin disparador) y no piden datos; el botón fijo y la
    // popularidad van siempre en la ficha del producto y sin límite de veces; los sugeridos nunca salen en el carrito.
    const conversion = isConversion(kind);
    const productOnly = onProductPage(kind);
    // Lo menos usado va plegado; con algo puesto llega abierto para que no quede una condición escondida.
    const extra = targeting.countries.length > 0 || (targeting.cities ?? []).length > 0 || targeting.segments.length > 0 || targeting.referral || Object.values(targeting.utm).some((v) => Boolean(v));
    const pageTypes = pageTypesFor(options?.page_types ?? [], kind, store, targeting.page_types);

    return (
        <div className="igr:space-y-5">
            {summary ? (
                <div className="igr:rounded-lg igr:bg-muted/60 igr:px-4 igr:py-3" aria-live="polite">
                    <p className="igr:text-caption igr:text-muted-foreground">{t('onsite.rules.title')}</p>
                    <p className="igr:mt-0.5 igr:text-support igr:text-foreground">{rulesSentence(summary)}</p>
                </div>
            ) : null}
            {!embedded && !chat && !conversion ? (
                <Section title={t('onsite.targeting.trigger.title')} description={t('onsite.targeting.trigger.help')}>
                    <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                        <Field label={t('onsite.targeting.trigger.type')}>
                            {(id) => (
                                <Select
                                    id={id}
                                    value={trigger.type}
                                    onChange={(e) => set({ trigger: { type: e.target.value as TriggerType, value: e.target.value === 'time' ? 8 : e.target.value === 'scroll' ? 50 : null } })}
                                >
                                    {(options?.triggers ?? ['exit_intent', 'time', 'scroll', 'immediate', 'click']).map((tr) => (
                                        <option key={tr} value={tr}>
                                            {t(`onsite.targeting.trigger.types.${tr}`)}
                                        </option>
                                    ))}
                                </Select>
                            )}
                        </Field>
                        {trigger.type === 'time' || trigger.type === 'scroll' ? (
                            <Field label={trigger.type === 'time' ? t('onsite.targeting.trigger.seconds') : t('onsite.targeting.trigger.percent')}>
                                {(id) => (
                                    <Input
                                        id={id}
                                        type="number"
                                        min={trigger.type === 'time' ? 0 : 1}
                                        max={trigger.type === 'time' ? 600 : 100}
                                        value={Number(trigger.value ?? 0)}
                                        onChange={(e) => set({ trigger: { ...trigger, value: Number(e.target.value) } })}
                                    />
                                )}
                            </Field>
                        ) : null}
                        {trigger.type === 'click' ? (
                            <Field label={t('onsite.targeting.trigger.selector')} help={t('onsite.targeting.trigger.selectorHelp')}>
                                {(id) => (
                                    <Input id={id} value={String(trigger.value ?? '')} placeholder=".abrir-quiz" onChange={(e) => set({ trigger: { ...trigger, value: e.target.value || null } })} />
                                )}
                            </Field>
                        ) : null}
                    </div>
                </Section>
            ) : null}

            <Section title={t('onsite.targeting.pages.title')} description={t('onsite.targeting.pages.help')}>
                {productOnly ? (
                    <div className="igr:rounded-lg igr:bg-muted/60 igr:px-3 igr:py-2.5" data-fixed-pages>
                        <p className="igr:text-support igr:font-medium">{t('onsite.targeting.pages.productOnly')}</p>
                        <p className="igr:text-support igr:text-muted-foreground">{t('onsite.targeting.pages.productOnlyHelp')}</p>
                    </div>
                ) : (
                    <Field label={t('onsite.targeting.pages.types')} help={kind === 'cart_suggest' ? t('onsite.targeting.pages.cartSuggestHelp') : undefined}>
                        {() => <MultiCheck values={pageTypes} selected={targeting.page_types} onChange={(page_types) => set({ page_types })} label={(v) => t(`onsite.pageTypes.${v}`)} />}
                    </Field>
                )}
                <More title={t('onsite.targeting.pages.more')} open={targeting.pages.include.length > 0 || targeting.pages.exclude.length > 0}>
                    <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                        <Field label={t('onsite.targeting.pages.include')} help={t('onsite.targeting.pages.patternHelp')}>
                            {(id) => (
                                <Textarea
                                    id={id}
                                    rows={3}
                                    defaultValue={targeting.pages.include.join('\n')}
                                    placeholder="/tienda/*"
                                    onBlur={(e) => set({ pages: { ...targeting.pages, include: linesToList(e.target.value) } })}
                                />
                            )}
                        </Field>
                        <Field label={t('onsite.targeting.pages.exclude')}>
                            {(id) => (
                                <Textarea
                                    id={id}
                                    rows={3}
                                    defaultValue={targeting.pages.exclude.join('\n')}
                                    placeholder="/mi-cuenta*"
                                    onBlur={(e) => set({ pages: { ...targeting.pages, exclude: linesToList(e.target.value) } })}
                                />
                            )}
                        </Field>
                    </div>
                </More>
            </Section>

            <Section title={t('onsite.targeting.audience.title')}>
                <Field label={t('onsite.targeting.audience.devices')} help={t('onsite.targeting.audience.allIfNone')}>
                    {() => (
                        <MultiCheck
                            values={options?.devices ?? ['mobile', 'desktop', 'tablet']}
                            selected={targeting.devices}
                            onChange={(devices) => set({ devices })}
                            label={(v) => t(`onsite.devices.${v}`)}
                        />
                    )}
                </Field>
                <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                    <Field label={t('onsite.targeting.audience.visitors')}>
                        {(id) => (
                            <Select
                                id={id}
                                value={targeting.new_visitors === null ? 'all' : targeting.new_visitors ? 'new' : 'returning'}
                                onChange={(e) => set({ new_visitors: e.target.value === 'all' ? null : e.target.value === 'new' })}
                            >
                                <option value="all">{t('onsite.targeting.audience.visitorsAll')}</option>
                                <option value="new">{t('onsite.targeting.audience.visitorsNew')}</option>
                                <option value="returning">{t('onsite.targeting.audience.visitorsReturning')}</option>
                            </Select>
                        )}
                    </Field>
                    {store ? (
                        <Field label={t('onsite.targeting.audience.cart')} help={t('onsite.targeting.audience.cartHelp')}>
                            {(id) => (
                                <MoneyInput
                                    id={id}
                                    currency={workspace.currency}
                                    locale={workspace.locale}
                                    value={targeting.cart_value_min}
                                    onValueChange={(v) => set({ cart_value_min: v === '' ? null : v })}
                                />
                            )}
                        </Field>
                    ) : null}
                </div>
                {!chat && !conversion ? (
                    <Check checked={targeting.hide_for_subscribers} onChange={(v) => set({ hide_for_subscribers: v })} help={t('onsite.targeting.audience.hideHelp')}>
                        {t('onsite.targeting.audience.hide')}
                    </Check>
                ) : null}
                <More title={t('onsite.targeting.audience.more')} open={extra}>
                    <Field label={t('onsite.targeting.audience.countries')} help={t('onsite.targeting.audience.countriesHelp')}>
                        {() => <MultiCheck values={COUNTRIES} selected={targeting.countries} onChange={(countries) => set({ countries })} label={(v) => countryName(v, workspace.locale)} />}
                    </Field>
                    <CitiesField cities={targeting.cities ?? []} onChange={(cities) => set({ cities })} />
                    <div className="igr:grid igr:gap-3 igr:sm:grid-cols-3">
                        {(['source', 'medium', 'campaign'] as const).map((k) => (
                            <Field key={k} label={t(`onsite.targeting.audience.utm.${k}`)}>
                                {(id) => <Input id={id} value={targeting.utm[k] ?? ''} onChange={(e) => set({ utm: { ...targeting.utm, [k]: e.target.value } })} />}
                            </Field>
                        ))}
                    </div>
                    <Field label={t('onsite.targeting.audience.segments')} help={t('onsite.targeting.audience.segmentsHelp')}>
                        {() =>
                            (options?.segments ?? []).length === 0 ? (
                                <p className="igr:text-support igr:text-muted-foreground">{t('onsite.targeting.audience.noSegments')}</p>
                            ) : (
                                <div className="igr:max-h-48 igr:space-y-2 igr:overflow-y-auto igr:rounded-lg igr:border igr:p-3 igr:pointer-coarse:space-y-4">
                                    {(options?.segments ?? []).map((s) => (
                                        <Check
                                            key={s.id}
                                            checked={targeting.segments.includes(s.id)}
                                            onChange={(on) => set({ segments: on ? [...targeting.segments, s.id] : targeting.segments.filter((x) => x !== s.id) })}
                                        >
                                            {s.name} <span className="igr:text-muted-foreground igr:tabular-nums">({formatNumber(s.member_count, workspace.locale)})</span>
                                        </Check>
                                    ))}
                                </div>
                            )
                        }
                    </Field>
                    {store || targeting.referral ? (
                        <Check checked={targeting.referral} onChange={(v) => set({ referral: v })} help={t('onsite.targeting.audience.referralHelp')}>
                            {t('onsite.targeting.audience.referral')}
                        </Check>
                    ) : null}
                </More>
            </Section>

            {hasFrequency(kind) ? (
                <Section title={t('onsite.targeting.frequency.title')} description={t('onsite.targeting.frequency.help')}>
                    <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                        <Field label={t('onsite.targeting.frequency.maxViews')} help={t('onsite.targeting.frequency.zero')}>
                            {(id) => (
                                <Input
                                    id={id}
                                    type="number"
                                    min={0}
                                    max={50}
                                    value={targeting.frequency.max_views}
                                    onChange={(e) => set({ frequency: { ...targeting.frequency, max_views: Number(e.target.value) } })}
                                />
                            )}
                        </Field>
                        <Field label={t('onsite.targeting.frequency.cooldown')}>
                            {(id) => (
                                <Input
                                    id={id}
                                    type="number"
                                    min={0}
                                    max={365}
                                    value={targeting.frequency.cooldown_days}
                                    onChange={(e) => set({ frequency: { ...targeting.frequency, cooldown_days: Number(e.target.value) } })}
                                />
                            )}
                        </Field>
                    </div>
                </Section>
            ) : null}
        </div>
    );
}

/**
 * Por ciudad (0.55.0): una por línea (o separadas por comas), hasta 30. Se escribe libre y, al salir del campo, queda la
 * lista limpia (sin vacías ni repetidas, sin importar mayúsculas ni tildes), la misma que guarda el hub.
 */
function CitiesField({ cities, onChange }: { cities: string[]; onChange: (cities: string[]) => void }) {
    const { t } = useTranslation();
    const saved = cities.join('\n');
    const [text, setText] = useState(saved);
    // Lo guardado cambió por fuera (guardar, otro widget): el campo vuelve a mostrar eso.
    const [from, setFrom] = useState(saved);
    if (from !== saved) {
        setFrom(saved);
        setText(saved);
    }
    const count = citiesFromText(text, Infinity).length;
    return (
        <Field label={t('onsite.targeting.audience.cities')} help={t('onsite.targeting.audience.citiesHelp')}>
            {(id) => (
                <>
                    <Textarea
                        id={id}
                        rows={3}
                        value={text}
                        placeholder={t('onsite.targeting.audience.citiesPlaceholder')}
                        onChange={(e) => setText(e.target.value)}
                        onBlur={() => {
                            const next = citiesFromText(text);
                            setText(next.join('\n'));
                            if (next.join('\n') !== saved) onChange(next);
                        }}
                    />
                    {count > CITIES.max ? (
                        <p className="igr:text-support igr:font-medium igr:text-warning">{t('onsite.targeting.audience.citiesTooMany', { count, max: CITIES.max })}</p>
                    ) : count > 0 ? (
                        <p className="igr:text-right igr:text-caption igr:text-muted-foreground igr:tabular-nums">{t('onsite.targeting.audience.citiesCount', { count, max: CITIES.max })}</p>
                    ) : null}
                </>
            )}
        </Field>
    );
}
