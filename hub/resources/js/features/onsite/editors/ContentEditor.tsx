import { Plus, X } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Input, Select, Textarea } from '@/components/ui/input';
import { cn } from '@/lib/cn';
import { addVariant, removeVariant } from '../model';
import type { FieldKey, OnsiteOptions, WaContent, WidgetContent, WidgetDesign, WidgetDraft, WidgetField, WidgetKind, WidgetStep, WidgetTheme } from '../types';
import { Check, Field, Section } from './fields';
import { ClaimSection, DeclineField } from './PopupExtras';
import { ImageField, StylePicker } from './DesignStyle';
import { usesImage, usesStyle, withStyle } from '../design';
import { WaButtonEditor } from './WaButtonEditor';
import { WaWidgetEditor } from './WaWidgetEditor';

const FIELD_KEYS: FieldKey[] = ['email', 'phone', 'first_name', 'last_name'];
const POSITIONS: Partial<Record<WidgetKind, string[]>> = {
    popup: ['center', 'corner', 'fullscreen'],
    two_step: ['center', 'corner', 'fullscreen'],
    spin_wheel: ['center', 'corner', 'fullscreen'],
    referral_welcome: ['center', 'corner', 'fullscreen'],
    quiz: ['center', 'corner', 'fullscreen'],
    bar: ['top', 'bottom'],
    teaser: ['left', 'right'],
    wa_widget: ['right', 'left'],
};

interface Props {
    kind: WidgetKind;
    draft: WidgetDraft;
    variant: number;
    onVariant: (index: number) => void;
    onChange: (draft: WidgetDraft) => void;
    /** 0.30.0 (W3): hay un WhatsApp conectado para «Recíbelo por WhatsApp». */
    hasWhatsapp?: boolean;
    /** El botón de WhatsApp usa el horario y los colores de las opciones (0.30.0, W9). */
    options?: OnsiteOptions;
    /** 0.34.0 (W11): el widget al que se sube la imagen; sin él, solo el enlace. */
    widgetId?: string;
    /** Quien puede cambiar el widget sube imágenes (manageMarketing). */
    canManage?: boolean;
}

/**
 * Textos, campos y diseño de cada variante, con las variantes A/B. El botón de WhatsApp tiene su editor desde la 0.59.0
 * (`WaWidgetEditor`: forma, tamaño, color, posición por dispositivo y aparición).
 */
export function ContentEditor(props: Props) {
    return props.kind === 'wa_widget' ? <WaWidgetEditor draft={props.draft} variant={props.variant} options={props.options} onChange={props.onChange} /> : <ContentFields {...props} />;
}

function ContentFields({ kind, draft, variant, onVariant, onChange, hasWhatsapp, options, widgetId, canManage = false }: Props) {
    const { t } = useTranslation();
    const current = draft.variants[variant] ?? draft.variants[0];
    if (!current) return null;
    const setContent = (patch: Partial<WidgetContent>) =>
        onChange({ ...draft, variants: draft.variants.map((v, i) => (i === variant ? { ...v, content: { ...v.content, ...patch } } : v)) });
    const setDesign = (patch: Partial<WidgetDesign>) => onChange({ ...draft, variants: draft.variants.map((v, i) => (i === variant ? { ...v, design: { ...v.design, ...patch } } : v)) });
    const setTheme = (patch: Partial<WidgetTheme>) => setDesign({ theme: { ...current.design.theme, ...patch } });
    const c = current.content;
    // El botón de WhatsApp guarda todo junto en `wa`: cambiar el número no borra el color ni el saludo.
    const setWa = (patch: Partial<WaContent>) => setContent({ wa: { number: '', text: '', ...c.wa, ...patch } });
    const total = draft.variants.reduce((s, v) => s + v.weight, 0);

    return (
        <div className="igr:space-y-5">
            {kind !== 'wa_widget' ? (
                <Section title={t('onsite.editor.variants.title')} description={t('onsite.editor.variants.help')}>
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                        {draft.variants.map((v, i) => (
                            <div key={v.key} className={cn('igr:flex igr:items-center igr:gap-1 igr:rounded-md igr:border igr:py-1 igr:pr-1 igr:pl-2', i === variant && 'igr:border-primary igr:bg-primary/5')}>
                                <button type="button" className="igr:text-[13px] igr:font-medium" onClick={() => onVariant(i)} aria-pressed={i === variant}>
                                    {t('onsite.editor.variants.name', { key: v.key.toUpperCase() })}
                                </button>
                                <Input
                                    type="number"
                                    min={0}
                                    max={100}
                                    value={v.weight}
                                    aria-label={t('onsite.editor.variants.weight', { key: v.key.toUpperCase() })}
                                    className="igr:h-7 igr:w-16"
                                    onChange={(e) => onChange({ ...draft, variants: draft.variants.map((x, j) => (j === i ? { ...x, weight: Number(e.target.value) || 0 } : x)) })}
                                />
                                <span className="igr:text-xs igr:text-muted-foreground">%</span>
                                {draft.variants.length > 1 ? (
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        className="igr:size-7"
                                        aria-label={t('onsite.editor.variants.remove', { key: v.key.toUpperCase() })}
                                        onClick={() => {
                                            onChange({ ...draft, variants: removeVariant(draft.variants, i) });
                                            onVariant(0);
                                        }}
                                    >
                                        <X />
                                    </Button>
                                ) : null}
                            </div>
                        ))}
                        {draft.variants.length < 4 ? (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() => {
                                    onChange({ ...draft, variants: addVariant(draft.variants) });
                                    onVariant(draft.variants.length);
                                }}
                            >
                                <Plus />
                                {t('onsite.editor.variants.add')}
                            </Button>
                        ) : null}
                    </div>
                    {total !== 100 && draft.variants.length > 1 ? <p className="igr:text-xs igr:text-warning">{t('onsite.editor.variants.total', { total })}</p> : null}
                    {draft.variants.length > 1 ? (
                        <Check checked={draft.ab_auto_winner} onChange={(v) => onChange({ ...draft, ab_auto_winner: v })} help={t('onsite.editor.variants.autoHelp')}>
                            {t('onsite.editor.variants.auto')}
                        </Check>
                    ) : null}
                </Section>
            ) : null}

            <Section title={t('onsite.editor.content.title')}>
                {kind === 'teaser' ? (
                    <Field label={t('onsite.editor.content.teaser')} help={t('onsite.editor.content.teaserHelp')}>
                        {(id) => <Input id={id} value={c.teaser ?? ''} maxLength={60} onChange={(e) => setContent({ teaser: e.target.value })} />}
                    </Field>
                ) : null}
                <Field label={kind === 'wa_widget' ? t('onsite.editor.content.bubble') : t('onsite.editor.content.heading')}>
                    {(id) => <Input id={id} value={c.title} maxLength={200} onChange={(e) => setContent({ title: e.target.value })} />}
                </Field>
                {kind !== 'wa_widget' && kind !== 'bar' ? (
                    <Field label={t('onsite.editor.content.body')}>{(id) => <Textarea id={id} rows={2} value={c.body} maxLength={600} onChange={(e) => setContent({ body: e.target.value })} />}</Field>
                ) : null}
                {kind === 'wa_widget' ? (
                    <>
                        <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                            <Field label={t('onsite.editor.content.waNumber')} help={t('onsite.editor.content.waNumberHelp')}>
                                {(id) => <Input id={id} inputMode="tel" value={c.wa?.number ?? ''} onChange={(e) => setWa({ number: e.target.value })} placeholder={t('onsite.editor.content.waNumberPlaceholder')} />}
                            </Field>
                            <Field label={t('onsite.editor.content.waText')} help={t('onsite.editor.content.waTextHelp')}>
                                {(id) => <Input id={id} value={c.wa?.text ?? ''} maxLength={300} onChange={(e) => setWa({ text: e.target.value })} />}
                            </Field>
                        </div>
                        <WaButtonEditor wa={c.wa} options={options} onChange={setWa} />
                    </>
                ) : (
                    <>
                        <FieldsEditor fields={c.fields} onChange={(fields) => setContent({ fields })} />
                        {kind === 'bar' ? (
                            <Field label={t('onsite.editor.content.url')} help={t('onsite.editor.content.urlHelp')}>
                                {(id) => <Input id={id} value={c.url ?? ''} placeholder="https://" maxLength={500} onChange={(e) => setContent({ url: e.target.value })} />}
                            </Field>
                        ) : null}
                        <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                            <Field label={kind === 'quiz' ? t('onsite.editor.content.ctaQuiz') : t('onsite.editor.content.cta')}>
                                {(id) => <Input id={id} value={c.cta} maxLength={60} onChange={(e) => setContent({ cta: e.target.value })} />}
                            </Field>
                            {kind === 'quiz' ? (
                                <Field label={t('onsite.editor.content.start')}>{(id) => <Input id={id} value={c.start ?? ''} maxLength={60} onChange={(e) => setContent({ start: e.target.value })} />}</Field>
                            ) : null}
                        </div>
                        <Field label={t('onsite.editor.content.success')} help={kind === 'spin_wheel' ? t('onsite.editor.content.successWheelHelp', { prize: '{{premio}}', code: '{{codigo}}' }) : t('onsite.editor.content.successHelp', { code: '{{codigo}}' })}>
                            {(id) => <Input id={id} value={c.success} maxLength={300} onChange={(e) => setContent({ success: e.target.value })} />}
                        </Field>
                        {kind === 'spin_wheel' ? (
                            <Field label={t('onsite.editor.content.lose')}>{(id) => <Input id={id} value={c.lose ?? ''} maxLength={300} onChange={(e) => setContent({ lose: e.target.value })} />}</Field>
                        ) : null}
                        {kind === 'quiz' ? (
                            <Check checked={Boolean(c.contact_optional)} onChange={(v) => setContent({ contact_optional: v })} help={t('onsite.editor.content.contactOptionalHelp')}>
                                {t('onsite.editor.content.contactOptional')}
                            </Check>
                        ) : null}
                        <Field label={t('onsite.editor.content.footer')} help={t('onsite.editor.content.footerHelp')}>
                            {(id) => <Input id={id} value={c.footer} maxLength={300} onChange={(e) => setContent({ footer: e.target.value })} />}
                        </Field>
                        <DeclineField kind={kind} content={c} onChange={setContent} />
                    </>
                )}
            </Section>

            <ClaimSection kind={kind} draft={draft} content={c} hasWhatsapp={hasWhatsapp} onChange={setContent} />

            {kind === 'two_step' && c.step2 ? <StepEditor step={c.step2} onChange={(step2) => setContent({ step2 })} /> : null}

            <Section title={t('onsite.editor.design.title')}>
                <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                    {POSITIONS[kind] ? (
                        <Field label={t('onsite.editor.design.position')}>
                            {(id) => (
                                <Select id={id} value={current.design.position ?? ''} onChange={(e) => setDesign({ position: e.target.value })}>
                                    {(POSITIONS[kind] ?? []).map((p) => (
                                        <option key={p} value={p}>
                                            {t(`onsite.editor.design.positions.${p}`)}
                                        </option>
                                    ))}
                                </Select>
                            )}
                        </Field>
                    ) : null}
                    {kind === 'quiz' ? (
                        <Field label={t('onsite.editor.design.display')} help={t('onsite.editor.design.displayHelp')}>
                            {(id) => (
                                <Select id={id} value={current.design.display ?? 'popup'} onChange={(e) => setDesign({ display: e.target.value === 'embedded' ? 'embedded' : 'popup' })}>
                                    <option value="popup">{t('onsite.editor.design.displays.popup')}</option>
                                    <option value="embedded">{t('onsite.editor.design.displays.embedded')}</option>
                                </Select>
                            )}
                        </Field>
                    ) : null}
                    {['popup', 'two_step', 'referral_welcome', 'embedded_form'].includes(kind) ? (
                        <>
                            <Field label={t('onsite.editor.design.layout')}>
                                {(id) => (
                                    <Select id={id} value={current.design.layout ?? 'text_only'} onChange={(e) => setDesign({ layout: e.target.value as WidgetDesign['layout'] })}>
                                        {(['text_only', 'image_top', 'image_left'] as const).map((l) => (
                                            <option key={l} value={l}>
                                                {t(`onsite.editor.design.layouts.${l}`)}
                                            </option>
                                        ))}
                                    </Select>
                                )}
                            </Field>
                            {usesImage(kind, options) ? <ImageField value={current.design.image_url} onChange={(image_url) => setDesign({ image_url })} widgetId={widgetId} canUpload={canManage} /> : null}
                        </>
                    ) : null}
                </div>
                {usesStyle(kind, options) ? (
                    <StylePicker
                        design={current.design}
                        options={options}
                        siteId={draft.site_id}
                        onChange={(style) => onChange({ ...draft, variants: draft.variants.map((v, i) => (i === variant ? { ...v, design: withStyle(v.design, style) } : v)) })}
                    />
                ) : null}
                {/* El botón de WhatsApp no usa estos colores: va con el verde de WhatsApp o tu marca (arriba). */}
                {kind !== 'wa_widget' ? <ThemeColors theme={current.design.theme} onChange={setTheme} /> : null}
            </Section>
        </div>
    );
}

/** Los cuatro colores del widget: fondo, texto, botón y texto del botón (también los usan los de conversión, 0.55.0). */
export function ThemeColors({ theme, onChange }: { theme: WidgetTheme; onChange: (patch: Partial<WidgetTheme>) => void }) {
    const { t } = useTranslation();
    return (
        <div className="igr:grid igr:grid-cols-2 igr:gap-3 igr:sm:grid-cols-4">
            {(['background', 'text', 'accent', 'accent_text'] as const).map((k) => (
                <Field key={k} label={t(`onsite.editor.design.colors.${k}`)}>
                    {(id) => (
                        <div className="igr:flex igr:items-center igr:gap-2">
                            <input id={id} type="color" value={theme[k]} onChange={(e) => onChange({ [k]: e.target.value.toUpperCase() })} className="igr:h-8 igr:w-10 igr:cursor-pointer igr:rounded igr:border" />
                            <span className="igr:font-mono igr:text-xs igr:text-muted-foreground">{theme[k]}</span>
                        </div>
                    )}
                </Field>
            ))}
        </div>
    );
}

function StepEditor({ step, onChange }: { step: WidgetStep; onChange: (s: WidgetStep) => void }) {
    const { t } = useTranslation();
    const set = (patch: Partial<WidgetStep>) => onChange({ ...step, ...patch });
    return (
        <Section title={t('onsite.editor.step2.title')} description={t('onsite.editor.step2.help')}>
            <Field label={t('onsite.editor.content.heading')}>{(id) => <Input id={id} value={step.title} maxLength={200} onChange={(e) => set({ title: e.target.value })} />}</Field>
            <Field label={t('onsite.editor.content.body')}>{(id) => <Textarea id={id} rows={2} value={step.body} maxLength={600} onChange={(e) => set({ body: e.target.value })} />}</Field>
            <FieldsEditor fields={step.fields} onChange={(fields) => set({ fields })} />
            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-3">
                <Field label={t('onsite.editor.content.cta')}>{(id) => <Input id={id} value={step.cta} maxLength={60} onChange={(e) => set({ cta: e.target.value })} />}</Field>
                <Field label={t('onsite.editor.step2.skip')}>{(id) => <Input id={id} value={step.skip ?? ''} maxLength={60} onChange={(e) => set({ skip: e.target.value })} />}</Field>
                <Field label={t('onsite.editor.content.success')}>{(id) => <Input id={id} value={step.success} maxLength={300} onChange={(e) => set({ success: e.target.value })} />}</Field>
            </div>
        </Section>
    );
}

/** Qué datos pide el formulario (correo, WhatsApp, nombre, apellido) y cuáles son obligatorios. */
function FieldsEditor({ fields, onChange }: { fields: WidgetField[]; onChange: (f: WidgetField[]) => void }) {
    const { t } = useTranslation();
    return (
        <fieldset className="igr:space-y-2">
            <legend className="igr:mb-1 igr:text-[13px] igr:font-medium">{t('onsite.editor.fields.title')}</legend>
            {FIELD_KEYS.map((key) => {
                const field = fields.find((f) => f.key === key);
                return (
                    <div key={key} className="igr:grid igr:grid-cols-[140px_1fr_auto] igr:items-center igr:gap-2">
                        <label className="igr:flex igr:items-center igr:gap-2 igr:text-[13px]">
                            <input
                                type="checkbox"
                                checked={field !== undefined}
                                onChange={(e) => onChange(e.target.checked ? [...fields, { key, required: key === 'email' || key === 'phone', label: t(`onsite.fields.${key}`) }] : fields.filter((f) => f.key !== key))}
                            />
                            {t(`onsite.fields.${key}`)}
                        </label>
                        <Input
                            value={field?.label ?? ''}
                            disabled={field === undefined}
                            aria-label={t('onsite.editor.fields.label', { field: t(`onsite.fields.${key}`) })}
                            placeholder={t('onsite.editor.fields.labelPlaceholder')}
                            maxLength={80}
                            className="igr:h-8"
                            onChange={(e) => onChange(fields.map((f) => (f.key === key ? { ...f, label: e.target.value } : f)))}
                        />
                        <label className="igr:flex igr:items-center igr:gap-1.5 igr:text-xs igr:text-muted-foreground">
                            <input type="checkbox" disabled={field === undefined} checked={field?.required ?? false} onChange={(e) => onChange(fields.map((f) => (f.key === key ? { ...f, required: e.target.checked } : f)))} />
                            {t('onsite.editor.fields.required')}
                        </label>
                    </div>
                );
            })}
        </fieldset>
    );
}
