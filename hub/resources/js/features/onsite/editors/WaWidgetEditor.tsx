import { useTranslation } from 'react-i18next';
import { Input } from '@/components/ui/input';
import { launcherSettings } from '../launcher';
import type { OnsiteOptions, WaContent, WidgetContent, WidgetDesign, WidgetDraft } from '../types';
import { Field, Section } from './fields';
import { PlacementFields, RuleField, ShadowAndAnimation, ShapeField, SizeField } from './LauncherFields';
import { WaButtonEditor, WaColorField } from './WaButtonEditor';

/**
 * Editor del botón flotante de WhatsApp (`wa_widget`): el número, el mensaje y el texto; el aspecto con las mismas piezas
 * del botón del chat de la web (forma, tamaño, color, sombra y animación; 0.59.0, plugin 0.1.21); la posición por
 * dispositivo y cuándo aparece; y el saludo según tu horario, el mensaje de la ficha y «Llamar por WhatsApp».
 */
export function WaWidgetEditor({ draft, variant, options, onChange }: { draft: WidgetDraft; variant: number; options: OnsiteOptions | undefined; onChange: (draft: WidgetDraft) => void }) {
    const { t } = useTranslation();
    const current = draft.variants[variant] ?? draft.variants[0];
    if (!current) return null;
    const set = (patch: { content?: Partial<WidgetContent>; design?: Partial<WidgetDesign> }) =>
        onChange({
            ...draft,
            variants: draft.variants.map((v, i) => (i === variant ? { ...v, content: { ...v.content, ...patch.content }, design: { ...v.design, ...patch.design } } : v)),
        });
    const c = current.content;
    const setDesign = (design: Partial<WidgetDesign>) => set({ design });
    // Todo lo del botón va junto en `wa`: cambiar el número no borra el color ni el saludo.
    const waWith = (patch: Partial<WaContent>): WaContent => ({ number: '', text: '', ...c.wa, ...patch });
    const setWa = (patch: Partial<WaContent>) => set({ content: { wa: waWith(patch) } });
    const l = launcherSettings('wa_widget', current.design);

    return (
        <div className="igr:space-y-5">
            <Section title={t('onsiteLauncher.wa.button')} description={t('onsiteLauncher.wa.buttonHelp')}>
                <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                    <Field label={t('onsite.editor.content.waNumber')} help={t('onsite.editor.content.waNumberHelp')}>
                        {(id) => <Input id={id} inputMode="tel" value={c.wa?.number ?? ''} onChange={(e) => setWa({ number: e.target.value })} placeholder={t('onsite.editor.content.waNumberPlaceholder')} />}
                    </Field>
                    <Field label={t('onsite.editor.content.waText')} help={t('onsite.editor.content.waTextHelp')}>
                        {(id) => <Input id={id} value={c.wa?.text ?? ''} maxLength={300} onChange={(e) => setWa({ text: e.target.value })} />}
                    </Field>
                </div>
                <Field label={t('onsite.editor.content.bubble')}>{(id) => <Input id={id} value={c.title} maxLength={200} onChange={(e) => set({ content: { title: e.target.value } })} />}</Field>
            </Section>

            <Section title={t('onsiteLauncher.wa.look')} description={t('onsiteLauncher.wa.lookHelp')}>
                <div className="igr:grid igr:gap-4 igr:sm:grid-cols-2">
                    <ShapeField value={l.shape} onChange={setDesign} help={l.shape === 'label' ? t('onsiteLauncher.shape.waLabelHelp') : undefined} />
                    <SizeField value={l.size} onChange={setDesign} />
                </div>
                <WaColorField wa={c.wa} design={current.design} options={options} onChange={(p) => set({ content: p.wa ? { wa: waWith(p.wa) } : undefined, design: p.design })} />
                <ShadowAndAnimation s={l} onChange={setDesign} />
            </Section>

            <Section title={t('onsiteLauncher.wa.place')} description={t('onsiteLauncher.wa.placeHelp')}>
                <PlacementFields s={l} side={current.design.position === 'left' ? 'left' : 'right'} onChange={setDesign} />
                <RuleField
                    label={t('onsiteLauncher.behavior.appear')}
                    mode={l.appear}
                    value={l.appearAfter}
                    options={(['load', 'time', 'scroll'] as const).map((v) => ({ value: v, label: t(`onsiteLauncher.behavior.appearOptions.${v}`) }))}
                    secondsLabel={t('onsiteLauncher.behavior.seconds')}
                    percentLabel={t('onsiteLauncher.behavior.percent')}
                    onChange={(appear, appear_after) => setDesign({ appear, appear_after })}
                />
            </Section>

            <Section title={t('onsiteLauncher.wa.extras')}>
                <WaButtonEditor wa={c.wa} options={options} onChange={setWa} />
            </Section>
        </div>
    );
}
