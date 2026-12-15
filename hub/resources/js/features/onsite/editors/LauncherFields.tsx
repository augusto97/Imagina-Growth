import { useTranslation } from 'react-i18next';
import { Callout } from '@/components/ui/callout';
import { Input } from '@/components/ui/input';
import { SegmentedControl } from '@/components/ui/segmented';
import { PluginDownloadButton } from '@/features/sites/PluginDownload';
import { cn } from '@/lib/cn';
import { type AppearMode, type AutoOpenMode, clamp, LAUNCHER_ANIMATIONS, LAUNCHER_SHADOWS, LAUNCHER_SHAPES, type LauncherSettings, launcherOldSites, RANGE, usesNewLauncher } from '../launcher';
import type { OnsiteOptions, WidgetContent, WidgetDesign, WidgetKind } from '../types';
import { Field } from './fields';

/*
 * Las piezas del editor que comparten el chat de la web y el botón de WhatsApp (0.59.0, chat-web.md §8): forma, tamaño,
 * sombra, animación, posición por dispositivo, cuándo aparece y el aviso del plugin anterior al 0.1.21.
 */

type DesignPatch = (patch: Partial<WidgetDesign>) => void;

/** Elegir entre 2 a 5 opciones a la vista, con su nombre arriba (control segmentado). */
export function Choice<T extends string>({ label, help, value, onChange, options }: { label: string; help?: string; value: T; onChange: (v: T) => void; options: { value: T; label: string }[] }) {
    return (
        <div className="igr:min-w-0 igr:space-y-1.5">
            <p className="igr:text-[13px] igr:font-medium" aria-hidden>
                {label}
            </p>
            <SegmentedControl size="sm" label={label} value={value} onChange={onChange} options={options} />
            {help ? <p className="igr:text-xs igr:text-muted-foreground">{help}</p> : null}
        </div>
    );
}

/** Un color propio o «Automático» (null): el cuadro de color con el código y el botón para volver a lo de fábrica. */
export function ColorPick({ label, value, fallback, onChange }: { label: string; value: string | null; fallback: string; onChange: (v: string | null) => void }) {
    const { t } = useTranslation();
    return (
        <Field label={label}>
            {(id) => (
                <div className="igr:flex igr:h-8 igr:items-center igr:gap-2">
                    <input
                        id={id}
                        type="color"
                        value={(value ?? fallback).toLowerCase()}
                        onChange={(e) => onChange(e.target.value.toUpperCase())}
                        className="igr:h-8 igr:w-10 igr:shrink-0 igr:cursor-pointer igr:rounded igr:border"
                    />
                    <span className={cn('igr:font-mono igr:text-xs', value ? 'igr:text-foreground' : 'igr:text-muted-foreground')}>{value ?? t('onsiteLauncher.colors.auto')}</span>
                    {value ? (
                        <button type="button" className="igr:text-xs igr:font-medium igr:text-primary igr:underline-offset-2 igr:hover:underline" onClick={() => onChange(null)}>
                            {t('onsiteLauncher.colors.auto')}
                        </button>
                    ) : null}
                </div>
            )}
        </Field>
    );
}

/** Un número dentro de su rango; con `optional`, vacío es null (lo de fábrica, que se ve como marcador). */
export function NumberField({
    label,
    value,
    range,
    fallback,
    onChange,
    optional = false,
    placeholder,
}: {
    label: string;
    value: number | null;
    range: { min: number; max: number };
    fallback: number;
    onChange: (v: number | null) => void;
    optional?: boolean;
    placeholder?: string;
}) {
    return (
        <Field label={label}>
            {(id) => (
                <Input
                    id={id}
                    type="number"
                    inputMode="numeric"
                    min={range.min}
                    max={range.max}
                    value={value ?? ''}
                    placeholder={placeholder}
                    onChange={(e) => onChange(optional && e.target.value.trim() === '' ? null : clamp(e.target.value, range, fallback))}
                />
            )}
        </Field>
    );
}

/** Forma del botón: círculo con ícono, cuadrado redondeado con ícono o píldora con texto. */
export function ShapeField({ value, onChange, help }: { value: LauncherSettings['shape']; onChange: DesignPatch; help?: string }) {
    const { t } = useTranslation();
    return (
        <Choice
            label={t('onsiteLauncher.shape.label')}
            help={help}
            value={value}
            onChange={(launcher) => onChange({ launcher })}
            options={LAUNCHER_SHAPES.map((s) => ({ value: s, label: t(`onsiteLauncher.shape.options.${s}`) }))}
        />
    );
}

/** El tamaño del botón con una barra (44 a 76 px). */
export function SizeField({ value, onChange }: { value: number; onChange: DesignPatch }) {
    const { t } = useTranslation();
    return (
        <Field label={t('onsiteLauncher.size.label')}>
            {(id) => (
                <div className="igr:flex igr:h-8 igr:items-center igr:gap-3">
                    <input
                        id={id}
                        type="range"
                        min={RANGE.size.min}
                        max={RANGE.size.max}
                        step={2}
                        value={value}
                        onChange={(e) => onChange({ launcher_size: clamp(e.target.value, RANGE.size, value) })}
                        className="igr:min-w-0 igr:flex-1 igr:accent-primary"
                    />
                    <span className="igr:w-12 igr:shrink-0 igr:text-right igr:font-mono igr:text-xs igr:text-muted-foreground">{t('onsiteLauncher.size.value', { px: value })}</span>
                </div>
            )}
        </Field>
    );
}

/** Sombra y animación del botón (la animación con sus segundos). */
export function ShadowAndAnimation({ s, onChange }: { s: LauncherSettings; onChange: DesignPatch }) {
    const { t } = useTranslation();
    return (
        <>
            <Choice
                label={t('onsiteLauncher.shadow.label')}
                value={s.shadow}
                onChange={(launcher_shadow) => onChange({ launcher_shadow })}
                options={LAUNCHER_SHADOWS.map((v) => ({ value: v, label: t(`onsiteLauncher.shadow.options.${v}`) }))}
            />
            <div className="igr:flex igr:flex-wrap igr:items-end igr:gap-3">
                <Choice
                    label={t('onsiteLauncher.animation.label')}
                    value={s.animation}
                    onChange={(launcher_animation) => onChange({ launcher_animation })}
                    options={LAUNCHER_ANIMATIONS.map((v) => ({ value: v, label: t(`onsiteLauncher.animation.options.${v}`) }))}
                />
                {s.animation !== 'none' ? (
                    <div className="igr:w-32">
                        <NumberField
                            label={t('onsiteLauncher.animation.delay')}
                            value={s.animationDelay}
                            range={RANGE.delay}
                            fallback={RANGE.delay.default}
                            onChange={(v) => onChange({ launcher_animation_delay: v ?? RANGE.delay.default })}
                        />
                    </div>
                ) : null}
            </div>
            {s.animation !== 'none' ? <p className="igr:-mt-1 igr:text-xs igr:text-muted-foreground">{t('onsiteLauncher.animation.help')}</p> : null}
        </>
    );
}

/** Cuándo aparece el botón o cuándo se abre solo el chat: el modo y sus segundos o su porcentaje. */
export function RuleField<T extends AppearMode | AutoOpenMode>({
    label,
    help,
    mode,
    value,
    options,
    secondsLabel,
    percentLabel,
    onChange,
}: {
    label: string;
    help?: string;
    mode: T;
    value: number;
    options: { value: T; label: string }[];
    secondsLabel: string;
    percentLabel: string;
    onChange: (mode: T, value: number) => void;
}) {
    const scroll = mode === 'scroll';
    const timed = mode === 'time';
    return (
        <div className="igr:space-y-1.5">
            <div className="igr:flex igr:flex-wrap igr:items-end igr:gap-3">
                <Choice label={label} value={mode} onChange={(m) => onChange(m, m === 'scroll' ? RANGE.percent.default : value > 0 && !scroll ? value : RANGE.seconds.default)} options={options} />
                {timed || scroll ? (
                    <div className="igr:w-44">
                        <NumberField
                            label={scroll ? percentLabel : secondsLabel}
                            value={value}
                            range={scroll ? RANGE.percent : RANGE.seconds}
                            fallback={scroll ? RANGE.percent.default : RANGE.seconds.default}
                            onChange={(v) => onChange(mode, v ?? 0)}
                        />
                    </div>
                ) : null}
            </div>
            {help ? <p className="igr:text-xs igr:text-muted-foreground">{help}</p> : null}
        </div>
    );
}

/**
 * La posición por dispositivo: el lado y la separación en el computador y, en el celular, otro lado y otra separación
 * (vacía, la misma del computador).
 */
export function PlacementFields({ s, side, onChange, sideHelp }: { s: LauncherSettings; side: 'left' | 'right'; onChange: DesignPatch; sideHelp?: string }) {
    const { t } = useTranslation();
    const sides = (['right', 'left'] as const).map((p) => ({ value: p, label: t(`onsite.editor.design.positions.${p}`) }));
    return (
        <div className="igr:grid igr:gap-4 igr:lg:grid-cols-2">
            <fieldset className="igr:min-w-0 igr:space-y-3">
                <legend className="igr:mb-2 igr:text-xs igr:font-medium igr:uppercase igr:tracking-wide igr:text-muted-foreground">{t('onsiteLauncher.behavior.desktop')}</legend>
                <Choice label={t('onsite.editor.webChat.side')} help={sideHelp} value={side} onChange={(position) => onChange({ position })} options={sides} />
                <div className="igr:grid igr:grid-cols-2 igr:gap-3">
                    <NumberField
                        label={t('onsite.editor.webChat.offsetBottom')}
                        value={s.offsetBottom}
                        range={RANGE.offset}
                        fallback={RANGE.offset.default}
                        onChange={(v) => onChange({ offset_bottom: v ?? RANGE.offset.default })}
                    />
                    <NumberField
                        label={t('onsite.editor.webChat.offsetSide')}
                        value={s.offsetSide}
                        range={RANGE.offset}
                        fallback={RANGE.offset.default}
                        onChange={(v) => onChange({ offset_side: v ?? RANGE.offset.default })}
                    />
                </div>
            </fieldset>
            <fieldset className="igr:min-w-0 igr:space-y-3">
                <legend className="igr:mb-2 igr:text-xs igr:font-medium igr:uppercase igr:tracking-wide igr:text-muted-foreground">{t('onsiteLauncher.behavior.mobile')}</legend>
                <Choice
                    label={t('onsiteLauncher.behavior.mobileSide')}
                    value={s.mobilePosition ?? 'same'}
                    onChange={(v) => onChange({ mobile_position: v === 'same' ? null : v })}
                    options={(['same', 'right', 'left'] as const).map((v) => ({ value: v, label: t(`onsiteLauncher.behavior.mobileSides.${v}`) }))}
                />
                <div className="igr:grid igr:grid-cols-2 igr:gap-3">
                    <NumberField
                        optional
                        label={t('onsiteLauncher.behavior.mobileBottom')}
                        value={s.mobileOffsetBottom}
                        range={RANGE.offset}
                        fallback={RANGE.offset.default}
                        placeholder={String(s.offsetBottom)}
                        onChange={(v) => onChange({ mobile_offset_bottom: v })}
                    />
                    <NumberField
                        optional
                        label={t('onsiteLauncher.behavior.mobileSideOffset')}
                        value={s.mobileOffsetSide}
                        range={RANGE.offset}
                        fallback={RANGE.offset.default}
                        placeholder={String(s.offsetSide)}
                        onChange={(v) => onChange({ mobile_offset_side: v })}
                    />
                </div>
                <p className="igr:text-xs igr:text-muted-foreground">{t('onsiteLauncher.behavior.mobileHelp')}</p>
            </fieldset>
        </div>
    );
}

/** Los sitios con un plugin anterior al 0.1.21, solo si el widget usa algo que pinta el nuevo (lo demás sale igual). */
export function LauncherOldPlugin({
    kind,
    design,
    content,
    options,
    siteId,
}: {
    kind: WidgetKind;
    design: WidgetDesign | undefined;
    content: WidgetContent | undefined;
    options: OnsiteOptions | undefined;
    siteId: string | null;
}) {
    const { t } = useTranslation();
    const sites = launcherOldSites(kind, options, siteId);
    if (!design || sites.length === 0 || !usesNewLauncher(kind, design, content)) return null;
    const version = (kind === 'web_chat' ? options?.web_chat?.style_plugin : options?.wa_button?.style_plugin) ?? '';
    return (
        <Callout tone="info" className="igr:mb-4" title={t('onsiteLauncher.oldPlugin.title', { version })} action={<PluginDownloadButton size="sm" />}>
            <p>{t(kind === 'web_chat' ? 'onsiteLauncher.oldPlugin.chat' : 'onsiteLauncher.oldPlugin.wa', { count: sites.length })}</p>
            <ul className="igr:mt-1 igr:list-disc igr:pl-4">
                {sites.map((s) => (
                    <li key={s.id}>{t('onsite.webChat.outdated.site', { name: s.name, version: s.plugin_version })}</li>
                ))}
            </ul>
        </Callout>
    );
}
