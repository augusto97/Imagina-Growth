import { ArrowRight, ImageUp, Monitor, Moon, RotateCcw, Sun, Trash2 } from 'lucide-react';
import { useId, useMemo, useRef, useState, type DragEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { BRAND_ASSETS, type BrandAssetKind, type BrandingValues, type PlatformBranding, usePlatformBranding, useRemoveBrandAsset, useResetBranding, useSaveBranding, useUploadBrandAsset } from './brand-api';
import {
    ACCEPT,
    adjustments,
    cleanDraft,
    displayName,
    draftFrom,
    fileProblem,
    invalidHex,
    MAX_BYTES,
    normalizeHex,
    previewPalette,
    RADIUS_OPTIONS,
    sameDraft,
    sizeLabel,
    SUGGESTED_COLORS,
    THEME_OPTIONS,
    type ColorAdjustment,
} from './brand-model';
import { BrandPreview } from './BrandPreview';

/**
 * Plataforma → Marca (hub/CLAUDE.md §16): el nombre, los logos, el ícono, el favicon y los estilos del panel, con la
 * vista previa en claro y en oscuro antes de guardar. Lo que ven los clientes finales (widgets, chat de la web, correos
 * de sus clientes) no cambia; la marca blanca de una agencia va encima de esta en los paneles de sus clientes.
 */
export function PlatformBrandTab() {
    const query = usePlatformBranding();
    if (query.isError) return <ErrorState error={query.error} onRetry={() => void query.refetch()} />;
    if (query.isPending) return <Skeleton className="igr:h-96" />;
    return <BrandEditor branding={query.data.branding} />;
}

function BrandEditor({ branding }: { branding: PlatformBranding }) {
    const { t } = useTranslation();
    const saved = draftFrom(branding);
    const [draft, setDraft] = useState<BrandingValues>(saved);
    const [confirmReset, setConfirmReset] = useState(false);
    const save = useSaveBranding();
    const reset = useResetBranding();

    const clean = cleanDraft(draft, branding.factory_name);
    const invalid = invalidHex(draft.primary_color) || invalidHex(draft.accent_color);
    // Un color a medio escribir también es un cambio: la barra dice qué falta en lugar de desaparecer.
    const dirty = invalid || !sameDraft(clean, saved);
    const palette = useMemo(() => previewPalette(draft), [draft]);
    const adjusted = adjustments(draft, palette);
    const name = displayName(draft, branding.factory_name);
    const set = (patch: Partial<BrandingValues>) => setDraft((d) => ({ ...d, ...patch }));

    const onSave = () =>
        save.mutate(clean, {
            onSuccess: (data) => {
                setDraft(draftFrom(data.branding));
                toast.success(t('platformBrand.saved'), t('platformBrand.savedHelp'));
            },
            onError: (e) => toast.error(t('platformBrand.saveError'), isApiError(e) ? (Object.values(e.fieldErrors)[0] ?? e.message) : undefined),
        });

    const onReset = () =>
        reset.mutate(undefined, {
            onSuccess: (data) => {
                setDraft(draftFrom(data.branding));
                setConfirmReset(false);
                toast.success(t('platformBrand.reset.done'));
            },
            onError: () => toast.error(t('platformBrand.saveError')),
        });

    return (
        <div className="igr:space-y-4">
            <div className="igr:flex igr:flex-wrap igr:items-start igr:justify-between igr:gap-2">
                <div className="igr:space-y-1">
                    <h2 className="igr:text-sm igr:font-semibold">{t('platformBrand.title')}</h2>
                    <p className="igr:max-w-2xl igr:text-[13px] igr:text-muted-foreground">{t('platformBrand.description')}</p>
                </div>
                {branding.factory ? <Badge variant="secondary">{t('platformBrand.factoryBadge')}</Badge> : <Badge variant="brand">{t('platformBrand.customBadge')}</Badge>}
            </div>

            <div className="igr:grid igr:items-start igr:gap-4 igr:xl:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
                <div className="igr:min-w-0 igr:space-y-4">
                    <NameCard value={draft.name} factoryName={branding.factory_name} onChange={(v) => set({ name: v })} />
                    <AssetsCard branding={branding} />
                    <ColorsCard draft={draft} factoryPrimary={branding.factory_primary} adjusted={adjusted} onChange={set} />
                    <ShapeCard draft={draft} onChange={set} />
                </div>

                <div className="igr:min-w-0 igr:space-y-4 igr:xl:sticky igr:xl:top-4">
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('platformBrand.preview.title')}</CardTitle>
                            <CardDescription>{dirty ? t('platformBrand.preview.unsaved') : t('platformBrand.preview.help')}</CardDescription>
                        </CardHeader>
                        <CardContent>
                            <BrandPreview
                                palette={invalid ? previewPalette(saved) : palette}
                                radius={draft.radius}
                                name={name}
                                customName={clean.name !== null}
                                logoLight={branding.assets.logo_light}
                                logoDark={branding.assets.logo_dark}
                                icon={branding.assets.icon}
                            />
                            <p className="igr:mt-3 igr:text-caption igr:text-muted-foreground">{t('platformBrand.preview.scope')}</p>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('platformBrand.reset.title')}</CardTitle>
                            <CardDescription>{t('platformBrand.reset.help', { name: branding.factory_name })}</CardDescription>
                        </CardHeader>
                        <CardContent>
                            <Button type="button" variant="outline" onClick={() => setConfirmReset(true)} disabled={branding.factory && !dirty}>
                                <RotateCcw />
                                {t('platformBrand.reset.action')}
                            </Button>
                        </CardContent>
                    </Card>
                </div>
            </div>

            {dirty ? (
                <div
                    role="region"
                    aria-label={t('platformBrand.unsavedLabel')}
                    className="igr:sticky igr:bottom-3 igr:z-10 igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2 igr:rounded-xl igr:border igr:border-border igr:bg-card igr:p-3 igr:shadow-lg"
                >
                    <p className="igr:text-support igr:font-medium">{invalid ? t('platformBrand.colors.invalid') : t('platformBrand.unsaved')}</p>
                    <div className="igr:flex igr:gap-2">
                        <Button type="button" variant="ghost" onClick={() => setDraft(saved)} disabled={save.isPending}>
                            {t('platformBrand.discard')}
                        </Button>
                        <Button type="button" onClick={onSave} loading={save.isPending} disabled={invalid || save.isPending}>
                            {t('platformBrand.save')}
                        </Button>
                    </div>
                </div>
            ) : null}

            <ConfirmDialog
                open={confirmReset}
                onOpenChange={setConfirmReset}
                title={t('platformBrand.reset.confirmTitle')}
                description={t('platformBrand.reset.confirmText', { name: branding.factory_name })}
                confirmLabel={t('platformBrand.reset.action')}
                tone="danger"
                loading={reset.isPending}
                onConfirm={onReset}
            />
        </div>
    );
}

function NameCard({ value, factoryName, onChange }: { value: string | null; factoryName: string; onChange: (value: string | null) => void }) {
    const { t } = useTranslation();
    const id = useId();
    const length = (value ?? '').length;
    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('platformBrand.name.title')}</CardTitle>
                <CardDescription>{t('platformBrand.name.help')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:space-y-1.5">
                <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-2">
                    <Label htmlFor={id}>{t('platformBrand.name.label')}</Label>
                    <span className="igr:text-caption igr:tabular-nums igr:text-muted-foreground">{t('platformBrand.name.count', { count: length, max: 60 })}</span>
                </div>
                <Input id={id} value={value ?? ''} maxLength={60} placeholder={factoryName} autoComplete="off" onChange={(e) => onChange(e.target.value === '' ? null : e.target.value)} />
                <p className="igr:text-caption igr:text-muted-foreground">{t('platformBrand.name.where')}</p>
            </CardContent>
        </Card>
    );
}

function AssetsCard({ branding }: { branding: PlatformBranding }) {
    const { t } = useTranslation();
    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('platformBrand.assets.title')}</CardTitle>
                <CardDescription>{t('platformBrand.assets.help')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                {BRAND_ASSETS.map((kind) => (
                    <AssetTile key={kind} kind={kind} branding={branding} />
                ))}
            </CardContent>
        </Card>
    );
}

function AssetTile({ kind, branding }: { kind: BrandAssetKind; branding: PlatformBranding }) {
    const { t } = useTranslation();
    const input = useRef<HTMLInputElement>(null);
    const upload = useUploadBrandAsset();
    const remove = useRemoveBrandAsset();
    const [error, setError] = useState<string | null>(null);
    const [warnings, setWarnings] = useState<string[]>([]);
    const [over, setOver] = useState(false);
    const url = branding.assets[kind];
    const busy = upload.isPending || remove.isPending;
    const titleId = useId();

    const send = (file: File | undefined) => {
        if (!file) return;
        const problem = fileProblem(kind, file);
        if (problem) {
            setError(t(`platformBrand.assets.problems.${problem}`, { max: sizeLabel(MAX_BYTES[kind]) }));
            return;
        }
        setError(null);
        setWarnings([]);
        upload.mutate(
            { kind, file },
            {
                onSuccess: (data) => {
                    setWarnings(data.warnings);
                    toast.success(t('platformBrand.assets.uploaded', { what: t(`platformBrand.assets.kinds.${kind}.title`) }));
                },
                onError: (e) => setError(isApiError(e) ? (e.fieldErrors.file ?? e.message) : t('platformBrand.assets.problems.network')),
            },
        );
    };

    const onDrop = (e: DragEvent<HTMLDivElement>) => {
        e.preventDefault();
        setOver(false);
        send(e.dataTransfer.files[0]);
    };

    return (
        <div
            className={cn('igr:flex igr:min-w-0 igr:flex-col igr:gap-3 igr:rounded-lg igr:bg-muted/60 igr:p-3 igr:transition-shadow', over ? 'igr:ring-2 igr:ring-ring' : null)}
            onDragOver={(e) => {
                e.preventDefault();
                setOver(true);
            }}
            onDragLeave={() => setOver(false)}
            onDrop={onDrop}
            role="group"
            aria-labelledby={titleId}
        >
            <AssetPreview kind={kind} url={url} branding={branding} />
            <div className="igr:min-w-0 igr:space-y-0.5">
                <p id={titleId} className="igr:text-support igr:font-medium">
                    {t(`platformBrand.assets.kinds.${kind}.title`)}
                </p>
                <p className="igr:text-caption igr:text-muted-foreground">{t(`platformBrand.assets.kinds.${kind}.help`, { max: sizeLabel(MAX_BYTES[kind]) })}</p>
            </div>
            <div className="igr:mt-auto igr:flex igr:flex-wrap igr:gap-1.5">
                <input ref={input} type="file" accept={ACCEPT[kind]} className="igr:sr-only" tabIndex={-1} aria-hidden onChange={(e) => {
                    send(e.target.files?.[0]);
                    e.target.value = '';
                }} />
                <Button type="button" size="sm" variant="outline" onClick={() => input.current?.click()} loading={upload.isPending} disabled={busy}>
                    <ImageUp />
                    {url ? t('platformBrand.assets.replace') : t('platformBrand.assets.upload')}
                </Button>
                {url ? (
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        onClick={() => {
                            setWarnings([]);
                            setError(null);
                            remove.mutate(kind, { onSuccess: () => toast.success(t('platformBrand.assets.removed')) });
                        }}
                        disabled={busy}
                        aria-label={t('platformBrand.assets.removeNamed', { what: t(`platformBrand.assets.kinds.${kind}.title`) })}
                    >
                        <Trash2 />
                        {t('platformBrand.assets.remove')}
                    </Button>
                ) : null}
            </div>
            {error ? (
                <p role="alert" className="igr:text-caption igr:font-medium igr:text-destructive">
                    {error}
                </p>
            ) : null}
            {warnings.map((w) => (
                <p key={w} className="igr:text-caption igr:text-warning">
                    {w}
                </p>
            ))}
        </div>
    );
}

/** Cómo se ve cada archivo donde va: el logo en el menú claro u oscuro, el ícono y el favicon en una pestaña. */
function AssetPreview({ kind, url, branding }: { kind: BrandAssetKind; url: string | null; branding: PlatformBranding }) {
    const { t } = useTranslation();
    if (kind === 'logo_light' || kind === 'logo_dark') {
        return (
            <div
                className={cn(
                    kind === 'logo_dark' ? 'dark' : 'igr-theme-light',
                    'igr:flex igr:h-16 igr:items-center igr:rounded-md igr:border igr:border-border/70 igr:bg-sidebar igr:px-3 igr:text-foreground',
                )}
            >
                {url ? (
                    <img src={url} alt={t(`platformBrand.assets.kinds.${kind}.title`)} className="igr:h-7 igr:max-w-full igr:object-contain igr:object-left" />
                ) : (
                    <span className="igr:text-caption igr:text-muted-foreground">{t('platformBrand.assets.noLogo')}</span>
                )}
            </div>
        );
    }
    if (kind === 'icon') {
        return (
            <div className="igr:flex igr:h-16 igr:items-center igr:gap-3">
                {url ? (
                    <img src={url} alt={t('platformBrand.assets.kinds.icon.title')} className="igr:size-14 igr:rounded-xl igr:border igr:border-border/70 igr:bg-card igr:object-cover" />
                ) : (
                    <span className="igr:flex igr:size-14 igr:items-center igr:justify-center igr:rounded-xl igr:border igr:border-dashed igr:border-input-strong igr:text-caption igr:text-muted-foreground">
                        512
                    </span>
                )}
                {url && !branding.icon_sizes['512'] ? <span className="igr:text-caption igr:text-muted-foreground">{t('platformBrand.assets.svgIcon')}</span> : null}
            </div>
        );
    }
    // Favicon: una pestaña del navegador con el que se usa (el subido, el ícono o el generado).
    return (
        <div className="igr:flex igr:h-16 igr:items-end">
            <div className="igr:flex igr:max-w-full igr:items-center igr:gap-2 igr:rounded-t-lg igr:border igr:border-b-0 igr:border-border/70 igr:bg-card igr:px-3 igr:py-2 igr:shadow-xs">
                <img src={branding.favicon_url} alt="" className="igr:size-4 igr:shrink-0" />
                <span className="igr:truncate igr:text-caption igr:font-medium">{branding.display_name}</span>
                {!url ? <span className="igr:shrink-0 igr:text-[11px] igr:text-muted-foreground">· {t('platformBrand.assets.autoFavicon')}</span> : null}
            </div>
        </div>
    );
}

function ColorsCard({
    draft,
    factoryPrimary,
    adjusted,
    onChange,
}: {
    draft: BrandingValues;
    factoryPrimary: string;
    adjusted: { primary: ColorAdjustment | null; accent: ColorAdjustment | null };
    onChange: (patch: Partial<BrandingValues>) => void;
}) {
    const { t } = useTranslation();
    const changes = [adjusted.primary ? { key: 'primary', ...adjusted.primary } : null, adjusted.accent ? { key: 'accent', ...adjusted.accent } : null].filter((c) => c !== null);
    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('platformBrand.colors.title')}</CardTitle>
                <CardDescription>{t('platformBrand.colors.help')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:space-y-5">
                <ColorField
                    label={t('platformBrand.colors.primary')}
                    help={t('platformBrand.colors.primaryHelp')}
                    value={draft.primary_color}
                    fallback={factoryPrimary}
                    clearLabel={t('platformBrand.colors.factory')}
                    suggestions
                    onChange={(v) => onChange({ primary_color: v })}
                />
                <ColorField
                    label={t('platformBrand.colors.accent')}
                    help={t('platformBrand.colors.accentHelp')}
                    value={draft.accent_color}
                    fallback={null}
                    clearLabel={t('platformBrand.colors.noAccent')}
                    onChange={(v) => onChange({ accent_color: v })}
                />
                {changes.length > 0 ? (
                    <Callout tone="warning" title={t('platformBrand.colors.adjustedTitle')}>
                        <ul className="igr:space-y-1.5">
                            {changes.map((c) => (
                                <li key={c.key} className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                                    <span>{t(`platformBrand.colors.adjusted.${c.key}`)}</span>
                                    <Swatch color={c.chosen} />
                                    <ArrowRight className="igr:size-3.5 igr:text-muted-foreground" aria-label={t('platformBrand.colors.becomes')} />
                                    <Swatch color={c.shown} />
                                </li>
                            ))}
                        </ul>
                        <p className="igr:mt-1.5">{t('platformBrand.colors.adjustedHelp')}</p>
                    </Callout>
                ) : null}
            </CardContent>
        </Card>
    );
}

function Swatch({ color }: { color: string }) {
    return (
        <span className="igr:inline-flex igr:items-center igr:gap-1 igr:rounded-md igr:bg-card igr:px-1.5 igr:py-0.5 igr:font-mono igr:text-caption igr:shadow-xs">
            <span className="igr:size-3 igr:rounded-sm igr:border igr:border-black/10" style={{ background: color }} aria-hidden />
            {color}
        </span>
    );
}

function ColorField({
    label,
    help,
    value,
    fallback,
    clearLabel,
    suggestions = false,
    onChange,
}: {
    label: string;
    help: string;
    value: string | null;
    /** El color que rige sin uno propio (null: no hay, como el acento). */
    fallback: string | null;
    clearLabel: string;
    suggestions?: boolean;
    onChange: (value: string | null) => void;
}) {
    const { t } = useTranslation();
    const id = useId();
    const current = normalizeHex(value) ?? fallback ?? '#888888';
    const bad = invalidHex(value);
    return (
        <div className="igr:space-y-1.5">
            <Label htmlFor={id}>{label}</Label>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <input
                    type="color"
                    value={current.toLowerCase()}
                    onChange={(e) => onChange(e.target.value.toUpperCase())}
                    aria-label={t('platformBrand.colors.pick', { label })}
                    className="igr:h-9 igr:w-12 igr:cursor-pointer igr:rounded-md igr:border igr:border-input igr:bg-card igr:p-1"
                />
                <Input
                    id={id}
                    className="igr:w-32 igr:font-mono igr:uppercase"
                    maxLength={7}
                    value={value ?? ''}
                    placeholder={fallback ?? t('platformBrand.colors.none')}
                    spellCheck={false}
                    autoComplete="off"
                    onChange={(e) => onChange(e.target.value === '' ? null : e.target.value)}
                    aria-invalid={bad || undefined}
                    aria-describedby={`${id}-help`}
                />
                {value ? (
                    <Button type="button" size="sm" variant="ghost" onClick={() => onChange(null)}>
                        {clearLabel}
                    </Button>
                ) : null}
            </div>
            {suggestions ? (
                <div className="igr:flex igr:flex-wrap igr:gap-1.5" role="group" aria-label={t('platformBrand.colors.suggestions')}>
                    {SUGGESTED_COLORS.map((c) => {
                        const active = (normalizeHex(value) ?? fallback) === c;
                        return (
                            <button
                                key={c}
                                type="button"
                                onClick={() => onChange(c === fallback ? null : c)}
                                aria-pressed={active}
                                aria-label={c}
                                title={c}
                                className={cn(
                                    'igr:size-6 igr:rounded-full igr:border igr:border-black/10 igr:transition-transform igr:hover:scale-110 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:ring-offset-2 igr:focus-visible:ring-offset-card',
                                    active ? 'igr:ring-2 igr:ring-foreground/70 igr:ring-offset-2 igr:ring-offset-card' : null,
                                )}
                                style={{ background: c }}
                            />
                        );
                    })}
                </div>
            ) : null}
            <p id={`${id}-help`} className={cn('igr:text-caption', bad ? 'igr:font-medium igr:text-destructive' : 'igr:text-muted-foreground')}>
                {bad ? t('platformBrand.colors.invalid') : help}
            </p>
        </div>
    );
}

function ShapeCard({ draft, onChange }: { draft: BrandingValues; onChange: (patch: Partial<BrandingValues>) => void }) {
    const { t } = useTranslation();
    const themeIcons = { light: Sun, dark: Moon, system: Monitor } as const;
    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('platformBrand.shape.title')}</CardTitle>
                <CardDescription>{t('platformBrand.shape.help')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:space-y-5">
                <div className="igr:space-y-1.5">
                    <p className="igr:text-support igr:font-medium">{t('platformBrand.shape.radius')}</p>
                    <SegmentedControl
                        label={t('platformBrand.shape.radius')}
                        value={draft.radius}
                        onChange={(radius) => onChange({ radius })}
                        options={RADIUS_OPTIONS.map((r) => ({ value: r, label: t(`platformBrand.shape.radii.${r}`) }))}
                    />
                </div>
                <div className="igr:space-y-1.5">
                    <p className="igr:text-support igr:font-medium">{t('platformBrand.shape.theme')}</p>
                    <SegmentedControl
                        label={t('platformBrand.shape.theme')}
                        value={draft.default_theme}
                        onChange={(default_theme) => onChange({ default_theme })}
                        options={THEME_OPTIONS.map((m) => ({ value: m, label: t(`platformBrand.shape.themes.${m}`), icon: themeIcons[m] }))}
                    />
                    <p className="igr:text-caption igr:text-muted-foreground">{t('platformBrand.shape.themeHelp')}</p>
                </div>
            </CardContent>
        </Card>
    );
}
