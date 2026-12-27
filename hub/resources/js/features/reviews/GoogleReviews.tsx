import { ExternalLink, MessageCircle, Pencil, Star } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { BrandGlyph } from '@/components/ui/brand-mark';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { CopyField } from '@/components/ui/copy-field';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { PhoneMock, WaBubble } from '@/features/templates/editor/MessageMock';
import { WA_FAINT, WA_SURFACE } from '@/features/templates/waColors';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { useAudience } from '@/features/onsite/audience';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { useReviewSettings, useSaveReviewSettings } from './api';
import { settingsPayload } from './logic';
import type { ReviewSettingsResponse } from './types';

/** ¿Es un enlace https válido? (el de Google Business Profile: g.page/r/…/review o search.google.com/local/writereview). */
export function isReviewUrl(value: string): boolean {
    try {
        return new URL(value).protocol === 'https:';
    } catch {
        return false;
    }
}

/**
 * Reseñas de Google para un negocio sin tienda (modulos.md M15): el enlace de su Perfil de Empresa para pedir la reseña
 * a cada cliente después de atenderlo (por WhatsApp, en el QR del local o en la página de captura) y cómo pedirla bien.
 * Se pide a todos por igual: filtrar a los satisfechos va contra las políticas de Google.
 */
export function GoogleReviews() {
    const { workspace } = useWorkspace();
    const settings = useReviewSettings(workspace.id);
    if (blockedByError(settings)) return <ErrorState error={settings.error} onRetry={() => void settings.refetch()} />;
    if (settings.isPending) {
        return (
            <div className="igr:grid igr:gap-4 igr:lg:grid-cols-2">
                <Skeleton className="igr:h-64 igr:rounded-xl" />
                <Skeleton className="igr:h-64 igr:rounded-xl" />
            </div>
        );
    }
    return (
        <>
            <StaleLine query={settings} />
            <Panel key={settings.data.settings.google_review_url ?? ''} data={settings.data} />
        </>
    );
}

/** El texto del mensaje: a quien le compraste no se le agradece «venir» (una tienda que vende en el chat, 0.95.0). */
function useAskContext(): 'shop' | undefined {
    return useAudience().store ? 'shop' : undefined;
}

function Panel({ data }: { data: ReviewSettingsResponse }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const context = useAskContext();
    const canEdit = useCan('manageMarketing');
    const save = useSaveReviewSettings(workspace.id);
    const saved = data.settings.google_review_url ?? '';
    const [editing, setEditing] = useState(saved === '');
    const [url, setUrl] = useState(saved);
    const invalid = url.trim() !== '' && !isReviewUrl(url.trim());
    const serverError = isApiError(save.error) ? save.error.fieldErrors.google_review_url : undefined;
    const share = `https://wa.me/?text=${encodeURIComponent(`${t('reviews.google.shareText', { context })} ${saved}`)}`;
    const base = `/w/${workspace.id}`;

    return (
        <div className="igr:grid igr:items-start igr:gap-4 igr:xl:grid-cols-[minmax(0,1fr)_22rem]">
            <div className="igr:grid igr:min-w-0 igr:items-start igr:gap-4 igr:2xl:grid-cols-2">
                <Card className="igr:min-w-0">
                    <CardHeader>
                        <CardTitle className="igr:flex igr:items-center igr:gap-2">
                            <BrandGlyph brand="google" className="igr:size-4" />
                            {t('reviews.google.title')}
                        </CardTitle>
                        <CardDescription>{t('reviews.google.description')}</CardDescription>
                    </CardHeader>
                    <CardContent className="igr:space-y-4">
                        {!editing && saved !== '' ? (
                            <>
                                <CopyField label={t('reviews.google.link')} value={saved} hint={t('reviews.google.linkHint')} />
                                <div className="igr:flex igr:flex-wrap igr:gap-2">
                                    <Button asChild>
                                        <a href={share} target="_blank" rel="noopener noreferrer">
                                            <MessageCircle aria-hidden />
                                            {t('reviews.google.shareWhatsapp')}
                                        </a>
                                    </Button>
                                    <Button asChild variant="ghost">
                                        <a href={saved} target="_blank" rel="noopener noreferrer">
                                            <ExternalLink aria-hidden />
                                            {t('reviews.google.open')}
                                        </a>
                                    </Button>
                                </div>
                            </>
                        ) : (
                            <form
                                className="igr:space-y-3"
                                onSubmit={(e) => {
                                    e.preventDefault();
                                    if (invalid) return;
                                    save.mutate(settingsPayload({ ...data.settings, google_review_url: url.trim() === '' ? null : url.trim() }), {
                                        onSuccess: () => {
                                            toast.success(t('reviews.google.saved'));
                                            setEditing(false);
                                        },
                                        onError: (err) => toast.error(errorMessage(err, t)),
                                    });
                                }}
                            >
                                <fieldset disabled={!canEdit} className="igr:space-y-1.5">
                                    <Label htmlFor="google-review-url">{t('reviews.google.link')}</Label>
                                    <Input
                                        id="google-review-url"
                                        type="url"
                                        inputMode="url"
                                        placeholder="https://g.page/r/…/review"
                                        value={url}
                                        aria-invalid={invalid || undefined}
                                        onChange={(e) => setUrl(e.target.value)}
                                    />
                                    <p className="igr:text-caption igr:text-muted-foreground">{t('reviews.google.howToGet')}</p>
                                    <FieldError message={invalid ? t('reviews.google.invalid') : serverError} />
                                </fieldset>
                                {canEdit ? (
                                    <div className="igr:flex igr:flex-wrap igr:gap-2">
                                        <Button type="submit" loading={save.isPending} disabled={url.trim() === '' || invalid}>
                                            {t('reviews.google.save')}
                                        </Button>
                                        {saved !== '' ? (
                                            <Button type="button" variant="ghost" onClick={() => setEditing(false)}>
                                                {t('common.cancel')}
                                            </Button>
                                        ) : null}
                                    </div>
                                ) : null}
                            </form>
                        )}
                    </CardContent>
                    {!editing && saved !== '' && canEdit ? (
                        <CardFooter>
                            <Button size="sm" variant="ghost" onClick={() => setEditing(true)}>
                                <Pencil aria-hidden />
                                {t('reviews.google.change')}
                            </Button>
                        </CardFooter>
                    ) : null}
                </Card>
                <Card className="igr:min-w-0">
                    <CardHeader>
                        <CardTitle>{t('reviews.google.tipsTitle')}</CardTitle>
                        <CardDescription>{t('reviews.google.tipsDescription', { context })}</CardDescription>
                    </CardHeader>
                    <CardContent className="igr:space-y-3">
                        <ol className="igr:space-y-2.5 igr:text-support">
                            {(['tip1', 'tip2', 'tip3'] as const).map((key, i) => (
                                <li key={key} className="igr:flex igr:gap-2.5">
                                    <span className="igr:flex igr:size-5 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-brand-soft igr:text-caption igr:font-semibold igr:text-brand-soft-foreground igr:tabular-nums">
                                        {i + 1}
                                    </span>
                                    <span className="igr:text-muted-foreground">{t(`reviews.google.${key}`)}</span>
                                </li>
                            ))}
                        </ol>
                        <div className="igr:flex igr:flex-wrap igr:gap-2">
                            <Button asChild size="sm" variant="outline">
                                <Link to={`${base}/whatsapp-qr`}>{t('reviews.google.toQr')}</Link>
                            </Button>
                            <Button asChild size="sm" variant="outline">
                                <Link to={`${base}/campanas`}>{t('reviews.google.toCampaign')}</Link>
                            </Button>
                        </div>
                        <p className="igr:text-support igr:text-muted-foreground">{t('reviews.google.policy')}</p>
                    </CardContent>
                </Card>
            </div>
            <AskPreview link={saved} />
        </div>
    );
}

/** Así le llega el pedido de reseña a tu cliente por WhatsApp (0.61.0): el texto del botón «Enviarlo por WhatsApp» con tu enlace. */
function AskPreview({ link }: { link: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const context = useAskContext();
    const example = link === '';
    return (
        <div className="igr:space-y-3">
            <div>
                <p className="igr:flex igr:items-center igr:gap-2 igr:text-support igr:font-semibold">
                    {t('reviews.google.previewTitle')}
                    {example ? <Badge variant="outline">{t('reviews.preview.example')}</Badge> : null}
                </p>
                <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">{t('reviews.google.previewHelp')}</p>
            </div>
            <div role="img" aria-label={t('reviews.google.previewTitle')}>
                <PhoneMock business={workspace.name}>
                    <WaBubble body={`${t('reviews.google.shareText', { context })} ${example ? 'https://g.page/r/…/review' : link}`} />
                    <div className={cn('igr:mt-1 igr:max-w-[88%] igr:self-start igr:overflow-hidden igr:rounded-lg igr:shadow-[0_1px_0.5px_rgba(11,20,26,0.13)]', WA_SURFACE)}>
                        <div className="igr:flex igr:items-center igr:gap-2.5 igr:bg-black/[0.03] igr:px-3 igr:py-2.5 igr:dark:bg-white/[0.04]">
                            <span className="igr:grid igr:size-9 igr:shrink-0 igr:place-items-center igr:rounded-md igr:bg-white igr:shadow-sm igr:dark:bg-white/10" aria-hidden>
                                <Star className="igr:size-4 igr:fill-amber-400 igr:text-amber-400" />
                            </span>
                            <div className="igr:min-w-0 igr:text-caption igr:leading-tight">
                                <p className="igr:truncate igr:font-semibold">{workspace.name}</p>
                                <p className={cn('igr:mt-0.5', WA_FAINT)}>{t('reviews.google.previewCard')}</p>
                                <p className={cn('igr:mt-0.5 igr:truncate', WA_FAINT)}>g.page</p>
                            </div>
                        </div>
                    </div>
                </PhoneMock>
            </div>
        </div>
    );
}
