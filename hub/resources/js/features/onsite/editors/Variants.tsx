import { FlaskConical, Plus, X } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { SegmentedControl } from '@/components/ui/segmented';
import { addVariant, removeVariant } from '../model';
import type { WidgetDraft, WidgetVariant } from '../types';
import { Check, Section } from './fields';

/*
 * Prueba A/B (0.59.0): con una sola versión es un botón al final del contenido, no una sección arriba; con varias,
 * `VariantPicker` dice arriba del contenido y del diseño cuál se está editando.
 */

/** Qué versión se edita, solo si hay más de una. */
export function VariantPicker({ variants, variant, onVariant }: { variants: WidgetVariant[]; variant: number; onVariant: (index: number) => void }) {
    const { t } = useTranslation();
    if (variants.length < 2) return null;
    return (
        <div className="igr:flex igr:items-center igr:gap-2">
            <p className="igr:text-support igr:text-muted-foreground">{t('onsite.editor.variants.editing')}</p>
            <SegmentedControl
                size="sm"
                label={t('onsite.editor.variants.editing')}
                value={String(variant)}
                onChange={(v) => onVariant(Number(v))}
                options={variants.map((v, i) => ({ value: String(i), label: t('onsite.editor.variants.short', { key: v.key.toUpperCase(), weight: v.weight }) }))}
            />
        </div>
    );
}

/** Las versiones con su peso, agregar o quitar una y elegir la ganadora sola. */
export function VariantsSection({ draft, variant, onVariant, onChange }: { draft: WidgetDraft; variant: number; onVariant: (index: number) => void; onChange: (draft: WidgetDraft) => void }) {
    const { t } = useTranslation();
    const total = draft.variants.reduce((s, v) => s + v.weight, 0);
    const add = () => {
        onChange({ ...draft, variants: addVariant(draft.variants) });
        onVariant(draft.variants.length);
    };
    if (draft.variants.length < 2) {
        return (
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2 igr:rounded-lg igr:bg-muted/60 igr:px-3 igr:py-2.5">
                <p className="igr:text-support igr:text-muted-foreground">{t('onsite.editor.variants.pitch')}</p>
                <Button type="button" variant="outline" size="sm" onClick={add}>
                    <FlaskConical />
                    {t('onsite.editor.variants.start')}
                </Button>
            </div>
        );
    }
    return (
        <Section title={t('onsite.editor.variants.title')} description={t('onsite.editor.variants.help')}>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                {draft.variants.map((v, i) => (
                    <div key={v.key} className={i === variant ? 'igr:flex igr:items-center igr:gap-1 igr:rounded-md igr:border igr:border-primary igr:bg-primary/5 igr:py-1 igr:pr-1 igr:pl-2' : 'igr:flex igr:items-center igr:gap-1 igr:rounded-md igr:border igr:py-1 igr:pr-1 igr:pl-2'}>
                        <button type="button" className="igr:text-support igr:font-medium" onClick={() => onVariant(i)} aria-pressed={i === variant}>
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
                        <span className="igr:text-caption igr:text-muted-foreground">%</span>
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
                    </div>
                ))}
                {draft.variants.length < 4 ? (
                    <Button type="button" variant="outline" size="sm" onClick={add}>
                        <Plus />
                        {t('onsite.editor.variants.add')}
                    </Button>
                ) : null}
            </div>
            {total !== 100 ? <p className="igr:text-caption igr:text-warning">{t('onsite.editor.variants.total', { total })}</p> : null}
            <Check checked={draft.ab_auto_winner} onChange={(v) => onChange({ ...draft, ab_auto_winner: v })} help={t('onsite.editor.variants.autoHelp')}>
                {t('onsite.editor.variants.auto')}
            </Check>
        </Section>
    );
}
