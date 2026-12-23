import { Globe, ImageUp, Paintbrush, RefreshCw, Trash2 } from 'lucide-react';
import { useId, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { readableOn } from '@/lib/brand';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import {
    canUseWebLogo,
    kitNotice,
    logoFileProblem,
    normalizeHex,
    swatches,
    useBrandKit,
    useConfirmBrandKit,
    useDetectBrandKit,
    useRemoveBrandLogo,
    useSaveBrandColor,
    useUploadBrandLogo,
} from './brandKit';

/**
 * Tu logo y tus colores (Configuración → Tu negocio, 0.30.0): el logo (subido, sin metadatos) y el color que usan por
 * defecto el chat de la web, los popups nuevos y los correos de la biblioteca. Si se tomó de la web al conectarla, el
 * aviso «Tomado de tu web» pide confirmarlo o cambiarlo.
 */
export function BrandKitCard() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageWorkspace');
    const canSee = useCan('viewDashboards');
    const kit = useBrandKit(workspace.id, canSee);
    const saveColor = useSaveBrandColor(workspace.id);
    const upload = useUploadBrandLogo(workspace.id);
    const remove = useRemoveBrandLogo(workspace.id);
    const confirm = useConfirmBrandKit(workspace.id);
    const detect = useDetectBrandKit(workspace.id);
    const file = useRef<HTMLInputElement>(null);
    const colorId = useId();
    const [draft, setDraft] = useState<string | null>(null);
    const [fileError, setFileError] = useState<string | null>(null);
    const saved = kit.data?.color ?? null;
    if (!canSee) return null;

    const value = draft ?? saved ?? '';
    const color = normalizeHex(value);
    const dirty = draft !== null && (normalizeHex(draft) ?? (draft === '' ? null : 'bad')) !== saved;
    const notice = kitNotice(kit.data);
    const hasSite = workspace.connections?.site === 'connected';
    const colorErrors = isApiError(saveColor.error, 'validation') ? saveColor.error.fieldErrors : {};
    const logoErrors = isApiError(upload.error, 'validation') ? upload.error.fieldErrors : {};
    const detectErrors = isApiError(detect.error, 'validation') ? detect.error.fieldErrors : {};
    const busy = upload.isPending || remove.isPending;

    const send = (picked: File | undefined) => {
        if (!picked) return;
        const problem = logoFileProblem(picked);
        setFileError(problem ? t(`business.kit.logoProblem.${problem}`) : null);
        if (problem) return;
        upload.mutate(picked, { onSuccess: () => toast.success(t('business.kit.logoSaved')) });
    };

    return (
        <Card>
            <CardHeader className="igr:flex-row igr:items-start igr:gap-3">
                <IconTile icon={Paintbrush} tone="violet" />
                <div className="igr:min-w-0">
                    <CardTitle>{t('business.kit.title')}</CardTitle>
                    <CardDescription className="igr:mt-0.5">{t('business.kit.description')}</CardDescription>
                </div>
            </CardHeader>
            <CardContent className="igr:space-y-5 igr:pt-3">
                <StaleLine query={kit} />
                {blockedByError(kit) ? (
                    <ErrorState error={kit.error} onRetry={() => void kit.refetch()} />
                ) : kit.isPending ? (
                    <Skeleton className="igr:h-40" />
                ) : (
                    <>
                        {notice === 'running' ? <Callout tone="info" title={t('business.kit.running')} /> : null}
                        {notice === 'review' ? (
                            <Callout
                                tone="brand"
                                icon={Globe}
                                title={t('business.kit.reviewTitle')}
                                action={
                                    canManage ? (
                                        <div className="igr:flex igr:flex-wrap igr:gap-2">
                                            <Button size="sm" loading={confirm.isPending} onClick={() => confirm.mutate(undefined, { onSuccess: () => toast.success(t('business.kit.confirmed')) })}>
                                                {t('business.kit.confirm')}
                                            </Button>
                                            <Button size="sm" variant="outline" onClick={() => document.getElementById(colorId)?.focus()}>
                                                {t('business.kit.change')}
                                            </Button>
                                        </div>
                                    ) : undefined
                                }
                            >
                                {t('business.kit.reviewBody', { host: hostOf(kit.data.detected?.url) })}
                            </Callout>
                        ) : null}
                        {notice === 'failed' ? <Callout tone="warning" title={t('business.kit.failed')}>{t('business.kit.failedBody')}</Callout> : null}

                        <fieldset disabled={!canManage} className="igr:grid igr:gap-6 igr:md:grid-cols-2">
                            <div className="igr:space-y-2">
                                <p className="igr:text-support igr:font-medium">{t('business.kit.logo')}</p>
                                <div className="igr:flex igr:h-20 igr:items-center igr:justify-center igr:rounded-lg igr:bg-muted/60 igr:p-3">
                                    {kit.data.logo_url !== '' ? (
                                        <img src={kit.data.logo_url} alt={t('business.kit.logoAlt')} className="igr:max-h-14 igr:max-w-full igr:object-contain" />
                                    ) : (
                                        <span className="igr:text-support igr:text-muted-foreground">{t('business.kit.noLogo')}</span>
                                    )}
                                </div>
                                <input
                                    ref={file}
                                    type="file"
                                    accept="image/png,image/jpeg,image/webp,image/gif"
                                    className="igr:sr-only"
                                    tabIndex={-1}
                                    aria-hidden
                                    onChange={(e) => {
                                        send(e.target.files?.[0]);
                                        e.target.value = '';
                                    }}
                                />
                                <div className="igr:flex igr:flex-wrap igr:gap-1.5">
                                    <Button type="button" size="sm" variant="outline" loading={upload.isPending} disabled={busy} onClick={() => file.current?.click()}>
                                        <ImageUp />
                                        {kit.data.logo_uploaded ? t('business.kit.replace') : t('business.kit.upload')}
                                    </Button>
                                    {canUseWebLogo(kit.data) ? (
                                        <Button type="button" size="sm" variant="ghost" disabled={busy} onClick={() => upload.mutate('detected', { onSuccess: () => toast.success(t('business.kit.logoSaved')) })}>
                                            <Globe />
                                            {t('business.kit.useWebLogo')}
                                        </Button>
                                    ) : null}
                                    {kit.data.logo_uploaded ? (
                                        <Button type="button" size="sm" variant="ghost" disabled={busy} loading={remove.isPending} onClick={() => remove.mutate(undefined)}>
                                            <Trash2 />
                                            {t('business.kit.removeLogo')}
                                        </Button>
                                    ) : null}
                                </div>
                                <FieldError message={fileError ?? logoErrors.logo ?? logoErrors.from} />
                                <p className="igr:text-caption igr:text-muted-foreground">{t('business.kit.logoHelp')}</p>
                            </div>

                            <div className="igr:space-y-2">
                                <Label htmlFor={colorId}>{t('business.kit.color')}</Label>
                                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                                    <input
                                        type="color"
                                        value={(color ?? '#4F46E5').toLowerCase()}
                                        onChange={(e) => setDraft(e.target.value.toUpperCase())}
                                        aria-label={t('business.kit.pick')}
                                        className="igr:h-9 igr:w-12 igr:cursor-pointer igr:rounded-md igr:border igr:border-input igr:bg-card igr:p-1 igr:pointer-coarse:h-10"
                                    />
                                    <Input
                                        id={colorId}
                                        className="igr:w-32 igr:font-mono igr:uppercase"
                                        maxLength={7}
                                        value={value}
                                        placeholder="#4F46E5"
                                        spellCheck={false}
                                        autoComplete="off"
                                        onChange={(e) => setDraft(e.target.value)}
                                    />
                                    {saved !== null || draft ? (
                                        <Button type="button" size="sm" variant="ghost" onClick={() => setDraft('')}>
                                            {t('business.kit.clearColor')}
                                        </Button>
                                    ) : null}
                                </div>
                                {swatches(kit.data, color).length > 0 ? (
                                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                                        <span className="igr:text-caption igr:text-muted-foreground">{t('business.kit.fromWeb')}</span>
                                        {swatches(kit.data, color).map((c) => (
                                            <button
                                                key={c}
                                                type="button"
                                                onClick={() => setDraft(c)}
                                                className="igr:size-7 igr:rounded-md igr:border igr:border-black/10 igr:transition-transform igr:hover:scale-110"
                                                style={{ background: c }}
                                                aria-label={t('business.kit.useColor', { color: c })}
                                                title={c}
                                            />
                                        ))}
                                    </div>
                                ) : null}
                                <div className="igr:flex igr:items-center igr:gap-3 igr:rounded-lg igr:bg-muted/60 igr:p-3">
                                    <span
                                        className="igr:inline-flex igr:h-9 igr:items-center igr:rounded-md igr:px-4 igr:text-support igr:font-semibold"
                                        style={{ background: color ?? '#4F46E5', color: color ? readableOn(color) : '#FFFFFF' }}
                                    >
                                        {t(workspace.business_type === 'services' ? 'business.kit.sampleButtonServices' : 'business.kit.sampleButton')}
                                    </span>
                                    <span className="igr:text-caption igr:text-muted-foreground">{color ? t('business.kit.sampleHelp') : t('business.kit.noColor')}</span>
                                </div>
                                <FieldError message={colorErrors.color ?? (draft !== null && draft !== '' && color === null ? t('business.kit.badColor') : undefined)} />
                            </div>
                        </fieldset>
                        <p className="igr:text-caption igr:text-muted-foreground">{t('business.kit.uses')}</p>
                        <FieldError message={detectErrors.site} />
                    </>
                )}
            </CardContent>
            {canManage && kit.data ? (
                <CardFooter className="igr:flex-wrap igr:justify-between igr:gap-2">
                    {hasSite ? (
                        <Button
                            type="button"
                            variant="ghost"
                            loading={detect.isPending}
                            disabled={kit.data.detected?.running === true}
                            onClick={() => detect.mutate(undefined)}
                        >
                            <RefreshCw />
                            {t('business.kit.detect')}
                        </Button>
                    ) : (
                        <span />
                    )}
                    <Button
                        type="button"
                        loading={saveColor.isPending}
                        disabled={!dirty || (draft !== '' && color === null)}
                        onClick={() =>
                            saveColor.mutate(draft === '' ? null : color, {
                                onSuccess: () => {
                                    setDraft(null);
                                    toast.success(t('business.kit.colorSaved'));
                                },
                            })
                        }
                    >
                        {t('business.kit.saveColor')}
                    </Button>
                </CardFooter>
            ) : null}
        </Card>
    );
}

function hostOf(url: string | null | undefined): string {
    if (!url) return '';
    try {
        return new URL(url).host;
    } catch {
        return url;
    }
}
