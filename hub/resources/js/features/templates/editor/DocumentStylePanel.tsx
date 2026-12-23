import { Palette, RotateCcw } from 'lucide-react';
import { useId, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Select } from '@/components/ui/input';
import { SegmentedControl } from '@/components/ui/segmented';
import { cn } from '@/lib/cn';
import { DOC_DEFAULTS, type DocStyle, EMAIL_FONTS, WIDTH_MAX, WIDTH_MIN, WIDTH_PRESETS, fontOf, fontStack, isHexColor, normalizeColor } from './documentStyle';

/*
 * «Estilo del correo» (0.63.0): se ve en la pestaña «Estilo» cuando no hay un bloque elegido. Cambia todo el correo a la
 * vez (`documentStyle.ts`); cada cambio se aplica al soltar el control (los colores, un momento después de dejar de
 * moverlos), así el lienzo no se vuelve a pintar con cada píxel.
 */

interface Props {
    value: DocStyle;
    brand: string | null;
    onChange: (next: DocStyle) => void;
}

const RADIUS_OPTIONS = [
    { value: '0', radius: 0 },
    { value: '8', radius: 8 },
    { value: '24', radius: 24 },
] as const;

function Group({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section className="igr:flex igr:flex-col igr:gap-3 igr:border-b igr:px-4 igr:py-4 igr:last:border-b-0">
            <h3 className="igr:text-caption igr:font-medium igr:text-muted-foreground">{title}</h3>
            {children}
        </section>
    );
}

/** Un color: el cuadro que abre el selector del sistema y el código para escribirlo o pegarlo. */
function ColorRow({ label, value, onChange }: { label: string; value: string; onChange: (v: string) => void }) {
    const id = useId();
    // Lo que se escribe en el código mientras no se confirma; sin borrador se ve el color actual.
    const [draft, setDraft] = useState<string | null>(null);
    const text = draft ?? value;
    const commit = (raw: string) => {
        const v = normalizeColor(raw.startsWith('#') ? raw : `#${raw}`);
        setDraft(null);
        // Al salir del campo sin cambiarlo no se manda nada: un cambio repetido justo antes de «Deshacer» lo anulaba.
        if (isHexColor(v) && v !== normalizeColor(value)) onChange(v);
    };
    return (
        <div className="igr:flex igr:items-center igr:justify-between igr:gap-3">
            <label htmlFor={id} className="igr:min-w-0 igr:text-support igr:text-foreground">
                {label}
            </label>
            <div className="igr:flex igr:shrink-0 igr:items-center igr:gap-1.5 igr:rounded-md igr:border igr:bg-card igr:p-1 igr:shadow-xs igr:focus-within:border-ring">
                <input
                    type="color"
                    aria-label={label}
                    value={value}
                    onChange={(e) => onChange(e.target.value.toLowerCase())}
                    className="igr-doc-swatch igr:size-6 igr:shrink-0 igr:cursor-pointer igr:rounded igr:border-0 igr:bg-transparent igr:p-0"
                />
                <input
                    id={id}
                    value={text}
                    spellCheck={false}
                    maxLength={7}
                    onChange={(e) => setDraft(e.target.value)}
                    onBlur={(e) => commit(e.target.value.trim())}
                    onKeyDown={(e) => {
                        if (e.key === 'Enter') commit((e.target as HTMLInputElement).value.trim());
                    }}
                    className="igr:w-[68px] igr:bg-transparent igr:font-mono igr:text-caption igr:uppercase igr:text-foreground igr:outline-none"
                />
            </div>
        </div>
    );
}

export function DocumentStylePanel({ value, brand, onChange }: Props) {
    const { t } = useTranslation();
    const fontId = useId();
    const widthId = useId();
    // El ancho se mueve con la barra y se aplica al soltarla.
    const [dragWidth, setDragWidth] = useState<number | null>(null);
    const width = dragWidth ?? value.width;
    const set = (patch: Partial<DocStyle>) => onChange({ ...value, ...patch });
    const commitWidth = () => {
        setDragWidth(null);
        if (width !== value.width) set({ width });
    };
    const web = fontOf(value.font)?.href !== undefined;
    const brandColor = brand && isHexColor(brand) ? normalizeColor(brand) : null;
    const usesBrand = brandColor !== null && normalizeColor(value.button) === brandColor && normalizeColor(value.link) === brandColor;

    return (
        <div className="igr:flex igr:flex-col">
            <div className="igr:flex igr:items-start igr:gap-3 igr:border-b igr:bg-muted/40 igr:px-4 igr:py-3">
                <span className="igr:mt-0.5 igr:flex igr:size-7 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-lg igr:bg-brand-soft igr:text-brand-soft-foreground">
                    <Palette className="igr:size-4" aria-hidden />
                </span>
                <div className="igr:min-w-0">
                    <p className="igr:text-support igr:font-semibold igr:text-foreground">{t('templates.editor.doc.title')}</p>
                    <p className="igr:text-caption igr:leading-relaxed igr:text-muted-foreground">{t('templates.editor.doc.help')}</p>
                </div>
            </div>

            {brandColor && !usesBrand ? (
                <div className="igr:border-b igr:px-4 igr:py-3">
                    <Button type="button" variant="outline" size="sm" className="igr:w-full igr:justify-start igr:gap-2" onClick={() => set({ button: brandColor, link: brandColor })}>
                        <span className="igr:size-3.5 igr:rounded-full igr:ring-1 igr:ring-black/10" style={{ background: brandColor }} aria-hidden />
                        {t('templates.editor.doc.useBrand')}
                    </Button>
                </div>
            ) : null}

            <Group title={t('templates.editor.doc.layout')}>
                <div className="igr:flex igr:flex-col igr:gap-2">
                    <div className="igr:flex igr:items-center igr:justify-between">
                        <label htmlFor={widthId} className="igr:text-support igr:text-foreground">
                            {t('templates.editor.doc.width')}
                        </label>
                        <span className="igr:font-mono igr:text-caption igr:text-muted-foreground">{t('templates.editor.doc.px', { n: width })}</span>
                    </div>
                    <input
                        id={widthId}
                        type="range"
                        min={WIDTH_MIN}
                        max={WIDTH_MAX}
                        step={10}
                        value={width}
                        onChange={(e) => setDragWidth(Number(e.target.value))}
                        onPointerUp={commitWidth}
                        onKeyUp={commitWidth}
                        onBlur={commitWidth}
                        className="igr:w-full igr:accent-primary"
                    />
                    <div className="igr:flex igr:gap-1">
                        {WIDTH_PRESETS.map((w) => (
                            <button
                                key={w}
                                type="button"
                                onClick={() => set({ width: w })}
                                className={cn(
                                    'igr:flex-1 igr:rounded-md igr:border igr:py-1 igr:text-caption igr:transition-colors',
                                    value.width === w ? 'igr:border-primary igr:bg-brand-soft igr:font-medium igr:text-brand-soft-foreground' : 'igr:text-muted-foreground igr:hover:bg-muted',
                                )}
                            >
                                {w}
                            </button>
                        ))}
                    </div>
                    <p className="igr:text-caption igr:leading-relaxed igr:text-muted-foreground">{t('templates.editor.doc.widthHelp')}</p>
                </div>
                <ColorRow label={t('templates.editor.doc.backdrop')} value={value.backdrop} onChange={(backdrop) => set({ backdrop })} />
                <ColorRow label={t('templates.editor.doc.paper')} value={value.paper} onChange={(paper) => set({ paper })} />
            </Group>

            <Group title={t('templates.editor.doc.typography')}>
                <div className="igr:flex igr:flex-col igr:gap-1.5">
                    <label htmlFor={fontId} className="igr:text-support igr:text-foreground">
                        {t('templates.editor.doc.font')}
                    </label>
                    <Select id={fontId} value={fontOf(value.font) ? value.font : ''} onChange={(e) => set({ font: e.target.value })} style={{ fontFamily: fontStack(value.font) }}>
                        {fontOf(value.font) ? null : <option value="">{value.font}</option>}
                        <optgroup label={t('templates.editor.doc.fontSafe')}>
                            {EMAIL_FONTS.filter((f) => !f.href || f.key === 'inter').map((f) => (
                                <option key={f.key} value={f.key} style={{ fontFamily: f.stack }}>
                                    {f.label}
                                </option>
                            ))}
                        </optgroup>
                        <optgroup label={t('templates.editor.doc.fontWeb')}>
                            {EMAIL_FONTS.filter((f) => f.href && f.key !== 'inter').map((f) => (
                                <option key={f.key} value={f.key} style={{ fontFamily: f.stack }}>
                                    {f.label}
                                </option>
                            ))}
                        </optgroup>
                    </Select>
                    {web ? <p className="igr:text-caption igr:leading-relaxed igr:text-muted-foreground">{t('templates.editor.doc.fontWebHelp', { fallback: fontStack(value.font).split(',')[1]?.trim().replace(/'/g, '') ?? 'Arial' })}</p> : null}
                </div>
                <ColorRow label={t('templates.editor.doc.text')} value={value.text} onChange={(text) => set({ text })} />
                <ColorRow label={t('templates.editor.doc.muted')} value={value.muted} onChange={(muted) => set({ muted })} />
                <ColorRow label={t('templates.editor.doc.link')} value={value.link} onChange={(link) => set({ link })} />
            </Group>

            <Group title={t('templates.editor.doc.buttons')}>
                <ColorRow label={t('templates.editor.doc.button')} value={value.button} onChange={(button) => set({ button })} />
                <div className="igr:flex igr:items-center igr:justify-between igr:gap-3">
                    <span className="igr:text-support igr:text-foreground">{t('templates.editor.doc.corners')}</span>
                    <SegmentedControl
                        size="sm"
                        label={t('templates.editor.doc.corners')}
                        value={String(RADIUS_OPTIONS.reduce((best, o) => (Math.abs(o.radius - value.radius) < Math.abs(best.radius - value.radius) ? o : best)).radius)}
                        onChange={(v) => set({ radius: Number(v) })}
                        options={RADIUS_OPTIONS.map((o) => ({ value: o.value, label: t(`templates.editor.doc.corner${o.radius}`) }))}
                    />
                </div>
            </Group>

            <div className="igr:px-4 igr:py-3">
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    className="igr:gap-1.5 igr:text-muted-foreground"
                    onClick={() => onChange({ ...DOC_DEFAULTS, ...(brandColor ? { button: brandColor } : {}) })}
                >
                    <RotateCcw className="igr:size-3.5" aria-hidden />
                    {t('templates.editor.doc.reset')}
                </Button>
            </div>
        </div>
    );
}
