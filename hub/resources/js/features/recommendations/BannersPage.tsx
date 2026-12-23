import { Monitor, MousePointerClick, Pause, Play, Plus, ShoppingCart, Smartphone, Star, Trash2, UserRoundX, Users } from 'lucide-react';
import { type ReactNode, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { StoreOnly } from '@/components/StoreOnly';
import { Badge, StatusDot } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { ChoiceCard } from '@/components/ui/choice-card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CopyField } from '@/components/ui/copy-field';
import { DeviceFrame } from '@/components/ui/device-frame';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenuItem, DropdownMenuSeparator } from '@/components/ui/dropdown-menu';
import { Input, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState, FieldError, PageHeader } from '@/components/ui/misc';
import { MoreMenu } from '@/components/ui/more-menu';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { ScaleToFit } from '@/features/onsite/ScaleToFit';
import { BANNER_SHORTCODES } from '@/features/onsite/where';
import { useAudience } from '@/features/onsite/audience';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { formatNumber, formatPercent } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type Banner, type BannerAudience, type BannerStats, type BannersResponse, type BannerStyle, bannerColors, type StoreColor, useBanners, useBannerStats, useDeleteBanner, useSaveBanner } from './api';
import { BannerScene, SCENE_WIDTH, type SceneDevice } from './BannerScene';
import {
    BANNER_STARTERS,
    type BannerForm,
    type BannerSession,
    type BannerStarter,
    bannerFigures,
    bannerInput,
    bannerProblems,
    ctaWithoutLink,
    formFrom,
    formFromStarter,
    insertVariable,
    sceneCta,
    sceneText,
    sortBanners,
} from './banners';
import { OnsiteResults } from './OnsiteResults';

const AUDIENCES: { value: BannerAudience; icon: typeof Star }[] = [
    { value: 'points', icon: Star },
    { value: 'pending_cart', icon: ShoppingCart },
    { value: 'at_risk', icon: UserRoundX },
    { value: 'segment', icon: Users },
];
const STYLES: BannerStyle[] = ['brand', 'info', 'success', 'warning'];
const VARIABLES = ['nombre', 'puntos', 'carrito_items'] as const;
/** Los textos de ayuda muestran las variables tal cual ({{nombre}}), no las interpolan. */
const VARIABLE_NAMES = { nombre: '{{nombre}}', puntos: '{{puntos}}', carrito_items: '{{carrito_items}}' };

/** Los datos de ejemplo de la vista previa: Ana, con 1.250 puntos y 2 productos en el carrito. */
function useSample() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return { nombre: t('onsiteCommerce.banners.sample.name'), puntos: formatNumber(1250, workspace.locale), carrito_items: '2' };
}

/** Lo que pinta la escena para un formulario: el texto con datos de ejemplo, el botón como lo muestra la tienda y los colores. */
function useScene(form: BannerForm, session: BannerSession, store: StoreColor | null | undefined) {
    const { t } = useTranslation();
    const sample = useSample();
    return {
        text: sceneText(form, session, sample),
        cta: sceneCta(form, t('onsiteCommerce.banners.ctaFallback')),
        colors: bannerColors(form.style, store),
    };
}

/**
 * Banners personalizados por segmento (M16; rediseño de la 0.61.0). Sin banners, la galería de ideas con la tienda de
 * ejemplo; con banners, la lista con el banner como se ve, sus cifras de 30 días y el editor con la vista previa en vivo
 * (escritorio o celular, con sesión o sin sesión). Se cargan por JS y solo muestran datos personales con sesión.
 */
export function BannersPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const canView = useCan('viewDashboards');
    const { store } = useAudience();
    const banners = useBanners(workspace.id);
    const has = (banners.data?.data.length ?? 0) > 0;
    const stats = useBannerStats(workspace.id, 30, canView && has);
    const [editing, setEditing] = useState<{ banner: Banner | null; form: BannerForm } | null>(null);
    const [deleting, setDeleting] = useState<Banner | null>(null);
    const remove = useDeleteBanner(workspace.id);
    const save = useSaveBanner(workspace.id);
    const siteUrl = banners.data?.sites[0]?.url ?? null;

    const starterForm = (starter: BannerStarter) => formFromStarter(starter, starterTexts(t, starter), siteUrl);
    const toggle = (b: Banner) =>
        save.mutate(
            { id: b.id, input: { status: b.status === 'active' ? 'paused' : 'active' } },
            {
                onSuccess: () => toast.success(b.status === 'active' ? t('onsiteCommerce.banners.pausedToast') : t('onsiteCommerce.banners.activatedToast')),
                onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
            },
        );

    return (
        <>
            <PageHeader
                title={t('onsiteCommerce.banners.title')}
                description={t('onsiteCommerce.banners.description')}
                actions={
                    canManage && has ? (
                        <Button onClick={() => setEditing({ banner: null, form: formFrom(null) })}>
                            <Plus />
                            {t('onsiteCommerce.banners.new')}
                        </Button>
                    ) : null
                }
            />
            <StaleLine query={banners} />
            {!store && !has ? (
                <StoreOnly />
            ) : banners.isPending ? (
                <div className="igr:grid igr:gap-4 igr:sm:grid-cols-2 igr:xl:grid-cols-4">
                    {[0, 1, 2, 3].map((i) => (
                        <Skeleton key={i} className="igr:h-80 igr:rounded-xl" />
                    ))}
                </div>
            ) : blockedByError(banners) ? (
                <ErrorState error={banners.error} onRetry={() => void banners.refetch()} />
            ) : !has ? (
                <StarterGallery
                    store={banners.data.store_color}
                    canManage={canManage}
                    starterForm={starterForm}
                    onUse={(form) => setEditing({ banner: null, form })}
                    onBlank={() => setEditing({ banner: null, form: formFrom(null) })}
                />
            ) : (
                <div className="igr:space-y-6">
                    <BannerList
                        banners={banners.data.data}
                        store={banners.data.store_color}
                        stats={canView ? stats.data : undefined}
                        statsPending={canView && stats.isPending}
                        canManage={canManage}
                        onEdit={(b) => setEditing({ banner: b, form: formFrom(b) })}
                        onToggle={toggle}
                        onDelete={setDeleting}
                    />
                    <OnsiteResults scope="banners" />
                    <BannerWhere />
                </div>
            )}
            {editing !== null && banners.data ? (
                <BannerEditor
                    key={editing.banner?.id ?? 'new'}
                    banner={editing.banner}
                    initial={editing.form}
                    options={banners.data}
                    starterForm={starterForm}
                    onClose={() => setEditing(null)}
                />
            ) : null}
            <ConfirmDialog
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
                title={t('onsiteCommerce.banners.deleteConfirm', { name: deleting?.name ?? '' })}
                description={t('onsiteCommerce.banners.deleteBody')}
                confirmLabel={t('onsiteCommerce.banners.delete')}
                tone="danger"
                loading={remove.isPending}
                onConfirm={() =>
                    deleting &&
                    remove.mutate(deleting.id, {
                        onSuccess: () => {
                            setDeleting(null);
                            toast.success(t('onsiteCommerce.banners.deleted'));
                        },
                    })
                }
            />
        </>
    );
}

type TFn = ReturnType<typeof useTranslation>['t'];

function starterTexts(t: TFn, starter: BannerStarter) {
    const k = `onsiteCommerce.banners.starters.${starter.key}`;
    return { name: t(`${k}.name`), text: t(`${k}.text`), textPublic: starter.public ? t(`${k}.textPublic`) : '', cta: t(`${k}.cta`) };
}

/** La tienda de ejemplo achicada con el banner encima: en el celular, para que el texto se lea en la miniatura. */
function SceneThumb({ form, store, height, label }: { form: BannerForm; store: StoreColor | null | undefined; height: number; label: string }) {
    const { workspace } = useWorkspace();
    const scene = useScene(form, 'session', store);
    return (
        <ScaleToFit virtualWidth={SCENE_WIDTH.mobile} height={height} label={label} className="igr:bg-white">
            <BannerScene placement={form.placement} text={scene.text} cta={scene.cta} colors={scene.colors} device="mobile" business={workspace.name} />
        </ScaleToFit>
    );
}

/** Sin banners: cuatro ideas listas, cada una con su miniatura real, a un clic del editor. */
function StarterGallery({
    store,
    canManage,
    starterForm,
    onUse,
    onBlank,
}: {
    store: StoreColor | null | undefined;
    canManage: boolean;
    starterForm: (s: BannerStarter) => BannerForm;
    onUse: (form: BannerForm) => void;
    onBlank: () => void;
}) {
    const { t } = useTranslation();
    return (
        <section className="igr:space-y-5" aria-labelledby="banner-ideas">
            <div className="igr:flex igr:flex-wrap igr:items-end igr:justify-between igr:gap-3">
                <div className="igr:min-w-0">
                    <h2 id="banner-ideas" className="igr:text-section igr:font-semibold">
                        {t('onsiteCommerce.banners.gallery.title')}
                    </h2>
                    <p className="igr:text-support igr:text-muted-foreground">{t('onsiteCommerce.banners.gallery.description')}</p>
                </div>
                {canManage ? (
                    <Button variant="outline" onClick={onBlank}>
                        <Plus />
                        {t('onsiteCommerce.banners.blank')}
                    </Button>
                ) : null}
            </div>
            <ul className="igr:grid igr:gap-4 igr:sm:grid-cols-2 igr:xl:grid-cols-4">
                {BANNER_STARTERS.map((starter) => {
                    const form = starterForm(starter);
                    const k = `onsiteCommerce.banners.starters.${starter.key}`;
                    return (
                        <li key={starter.key} className="igr:flex igr:flex-col igr:overflow-hidden igr:rounded-xl igr:border igr:bg-card igr:shadow-xs">
                            <div className="igr:border-b igr:bg-muted/50 igr:p-3 igr:pb-0">
                                <div className="igr:overflow-hidden igr:rounded-t-lg igr:border igr:border-b-0 igr:shadow-xs">
                                    <SceneThumb form={form} store={store} height={200} label={t('onsiteCommerce.banners.gallery.thumb', { name: form.name })} />
                                </div>
                            </div>
                            <div className="igr:flex igr:flex-1 igr:flex-col igr:gap-3 igr:p-4">
                                <div className="igr:space-y-1">
                                    <p className="igr:text-body igr:font-semibold">{form.name}</p>
                                    <p className="igr:text-support igr:text-muted-foreground">{t(`${k}.why`)}</p>
                                </div>
                                <div className="igr:flex igr:flex-wrap igr:gap-1.5">
                                    <Badge variant="secondary">{t(`onsiteCommerce.banners.audience.${starter.audience}`)}</Badge>
                                    <Badge variant="outline">{t(`onsiteCommerce.banners.placement.${starter.placement}`)}</Badge>
                                </div>
                                {canManage ? (
                                    <Button variant="soft" className="igr:mt-auto igr:w-full" aria-label={t('onsiteCommerce.banners.gallery.useNamed', { name: form.name })} onClick={() => onUse(form)}>
                                        {t('onsiteCommerce.banners.gallery.use')}
                                    </Button>
                                ) : null}
                            </div>
                        </li>
                    );
                })}
            </ul>
            <ol className="igr:grid igr:gap-3 igr:rounded-xl igr:bg-muted/60 igr:p-4 igr:md:grid-cols-3">
                {[1, 2, 3].map((n) => (
                    <li key={n} className="igr:flex igr:gap-3 igr:text-support">
                        <span className="igr:grid igr:size-6 igr:shrink-0 igr:place-items-center igr:rounded-full igr:bg-card igr:text-caption igr:font-semibold igr:shadow-xs">{n}</span>
                        <span className="igr:text-muted-foreground">{t(`onsiteCommerce.banners.empty.step${n}`)}</span>
                    </li>
                ))}
            </ol>
        </section>
    );
}

/** Dónde va en la página, en chiquito: una franja arriba o una caja dentro de Mi cuenta, con los colores del banner. */
function PlacementGlyph({ placement, colors }: { placement: Banner['placement']; colors: { background: string } }) {
    return (
        <span aria-hidden className="igr:relative igr:flex igr:h-11 igr:w-16 igr:shrink-0 igr:flex-col igr:overflow-hidden igr:rounded-md igr:border igr:bg-white igr:dark:bg-slate-100">
            {placement === 'top' ? <span className="igr:h-2.5 igr:w-full" style={{ background: colors.background }} /> : null}
            <span className="igr:h-2 igr:w-full igr:border-b igr:border-slate-200" />
            {placement === 'account' ? (
                <span className="igr:flex igr:flex-1 igr:gap-1 igr:p-1">
                    <span className="igr:w-3 igr:rounded-sm igr:bg-slate-200" />
                    <span className="igr:flex igr:flex-1 igr:flex-col igr:gap-1">
                        <span className="igr:h-2.5 igr:rounded-sm" style={{ background: colors.background }} />
                        <span className="igr:h-1.5 igr:rounded-sm igr:bg-slate-200" />
                    </span>
                </span>
            ) : (
                <span className="igr:m-1 igr:flex-1 igr:rounded-sm igr:bg-slate-100" />
            )}
        </span>
    );
}

function BannerList({
    banners,
    store,
    stats,
    statsPending,
    canManage,
    onEdit,
    onToggle,
    onDelete,
}: {
    banners: Banner[];
    store: StoreColor | null | undefined;
    stats: BannerStats | undefined;
    statsPending: boolean;
    canManage: boolean;
    onEdit: (b: Banner) => void;
    onToggle: (b: Banner) => void;
    onDelete: (b: Banner) => void;
}) {
    const { t } = useTranslation();
    return (
        <Card>
            <ul className="igr:divide-y">
                {sortBanners(banners).map((b) => (
                    <BannerRow
                        key={b.id}
                        banner={b}
                        store={store}
                        stats={stats}
                        statsPending={statsPending}
                        canManage={canManage}
                        onEdit={() => onEdit(b)}
                        onToggle={() => onToggle(b)}
                        onDelete={() => onDelete(b)}
                    />
                ))}
            </ul>
            <p className="igr:border-t igr:px-5 igr:py-3 igr:text-caption igr:text-muted-foreground">{t('onsiteCommerce.banners.listHelp')}</p>
        </Card>
    );
}

function BannerRow({
    banner,
    store,
    stats,
    statsPending,
    canManage,
    onEdit,
    onToggle,
    onDelete,
}: {
    banner: Banner;
    store: StoreColor | null | undefined;
    stats: BannerStats | undefined;
    statsPending: boolean;
    canManage: boolean;
    onEdit: () => void;
    onToggle: () => void;
    onDelete: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const form = formFrom(banner);
    const scene = useScene(form, 'session', store);
    const figures = bannerFigures(stats, banner.id);
    const audience = banner.audience === 'segment' && banner.segment ? t('onsiteCommerce.banners.audienceSegment', { name: banner.segment.name ?? '' }) : t(`onsiteCommerce.banners.audience.${banner.audience}`);
    const n = (v: number) => formatNumber(v, workspace.locale);

    return (
        <li className="igr:flex igr:flex-col igr:gap-4 igr:px-5 igr:py-4 igr:lg:flex-row igr:lg:items-center">
            <div className="igr:flex igr:min-w-0 igr:flex-1 igr:gap-4">
                <PlacementGlyph placement={banner.placement} colors={scene.colors} />
                <div className="igr:min-w-0 igr:flex-1 igr:space-y-2">
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
                        <span className="igr:truncate igr:text-body igr:font-semibold">{banner.name}</span>
                        <Badge variant={banner.live ? 'success' : 'outline'}>
                            <StatusDot tone={banner.live ? 'success' : 'muted'} />
                            {banner.live ? t('onsiteCommerce.banners.live') : t('onsiteCommerce.banners.paused')}
                        </Badge>
                        <span className="igr:text-caption igr:text-muted-foreground">
                            {audience} · {t(`onsiteCommerce.banners.placement.${banner.placement}`)}
                            {banner.text_public ? '' : ` · ${t('onsiteCommerce.banners.onlySession')}`}
                        </span>
                    </div>
                    {scene.text !== null ? (
                        <div
                            data-testid="banner-preview"
                            className="igr:flex igr:max-w-3xl igr:min-w-0 igr:items-center igr:justify-center igr:gap-3 igr:rounded-md igr:px-3 igr:py-1.5 igr:text-support"
                            style={scene.colors}
                        >
                            <span className="igr:line-clamp-2 igr:min-w-0">{scene.text}</span>
                            {scene.cta ? <span className="igr:shrink-0 igr:font-bold igr:underline">{scene.cta}</span> : null}
                        </div>
                    ) : null}
                </div>
            </div>
            <div className="igr:flex igr:items-center igr:gap-4 igr:pl-20 igr:lg:pl-0">
                <dl className="igr:flex igr:gap-5 igr:text-right">
                    {statsPending ? (
                        <Skeleton className="igr:h-9 igr:w-48" />
                    ) : figures && figures.views + figures.clicks > 0 ? (
                        <>
                            <Figure label={t('onsiteCommerce.results.views')} value={n(figures.views)} />
                            <Figure label={t('onsiteCommerce.results.clicks')} value={n(figures.clicks)} />
                            <Figure label={t('onsiteCommerce.results.ctrShort')} value={figures.ctr === null ? '—' : formatPercent(figures.ctr / 100, workspace.locale, 1)} />
                        </>
                    ) : stats ? (
                        <p className="igr:max-w-48 igr:text-caption igr:text-muted-foreground">{banner.live ? t('onsiteCommerce.banners.noViews') : t('onsiteCommerce.banners.noViewsPaused')}</p>
                    ) : null}
                </dl>
                {canManage ? (
                    <div className="igr:ml-auto igr:flex igr:shrink-0 igr:items-center igr:gap-1.5">
                        <Button variant="soft" size="sm" onClick={onEdit} aria-label={t('onsiteCommerce.banners.editNamed', { name: banner.name })}>
                            {t('onsiteCommerce.banners.editShort')}
                        </Button>
                        <MoreMenu size="sm" label={t('onsiteCommerce.banners.moreNamed', { name: banner.name })}>
                            <DropdownMenuItem onSelect={onToggle}>
                                {banner.status === 'active' ? <Pause /> : <Play />}
                                {banner.status === 'active' ? t('onsiteCommerce.banners.pause') : t('onsiteCommerce.banners.activate')}
                            </DropdownMenuItem>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem onSelect={onDelete} className="igr:text-destructive igr:[&_svg]:text-destructive-icon">
                                <Trash2 />
                                {t('onsiteCommerce.banners.delete')}
                            </DropdownMenuItem>
                        </MoreMenu>
                    </div>
                ) : null}
            </div>
        </li>
    );
}

function Figure({ label, value }: { label: string; value: string }) {
    return (
        <div className="igr:min-w-14">
            <dt className="igr:text-caption igr:text-muted-foreground">{label}</dt>
            <dd className="igr:text-body igr:font-semibold igr:tabular-nums">{value}</dd>
        </div>
    );
}

/** «Dónde aparecen en tu tienda» (0.34.0, W12): los códigos del banner de la cuenta y el de arriba, con «Copiar». */
function BannerWhere() {
    const { t } = useTranslation();
    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('onsiteCommerce.banners.where.title')}</CardTitle>
                <CardDescription>{t('onsiteCommerce.banners.where.description')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:grid igr:gap-3 igr:md:grid-cols-2">
                {BANNER_SHORTCODES.map((s) => (
                    <CopyField key={s.key} mono label={t(`onsiteCommerce.banners.where.codes.${s.key}`)} value={s.code} />
                ))}
            </CardContent>
        </Card>
    );
}

/** El editor: el formulario a la izquierda y, a la derecha, la tienda de ejemplo con el banner como se verá. */
function BannerEditor({
    banner,
    initial,
    options,
    starterForm,
    onClose,
}: {
    banner: Banner | null;
    initial: BannerForm;
    options: BannersResponse;
    starterForm: (s: BannerStarter) => BannerForm;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveBanner(workspace.id);
    const [form, setForm] = useState<BannerForm>(initial);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [device, setDevice] = useState<SceneDevice>('desktop');
    const [session, setSession] = useState<BannerSession>('session');
    const textBox = useRef<HTMLDivElement>(null);
    const sample = useSample();
    const set = <K extends keyof BannerForm>(key: K, value: BannerForm[K]) => setForm((f) => ({ ...f, [key]: value }));
    const problems = bannerProblems(form);
    const scene = useScene(form, session, options.store_color);
    const blocked = problems.length > 0;

    const addVariable = (variable: string) => {
        const el = textBox.current?.querySelector('textarea') ?? null;
        const next = insertVariable(form.text, variable, el?.selectionStart ?? null, el?.selectionEnd ?? null);
        set('text', next.text);
        requestAnimationFrame(() => {
            el?.focus();
            el?.setSelectionRange(next.caret, next.caret);
        });
    };

    const submit = () => {
        if (blocked) return;
        save.mutate(
            { id: banner?.id ?? null, input: bannerInput(form) },
            {
                onSuccess: () => {
                    toast.success(t('onsiteCommerce.banners.saved'));
                    onClose();
                },
                onError: (e) => {
                    if (isApiError(e, 'validation')) {
                        setErrors(e.fieldErrors);
                    } else {
                        toast.error(t('errors.title'), isApiError(e) ? e.message : undefined);
                    }
                },
            },
        );
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="igr:flex igr:h-[94dvh] igr:max-w-6xl igr:flex-col igr:overflow-hidden igr:p-0 igr:sm:top-[4dvh] igr:sm:h-[92dvh] igr:sm:max-h-[92dvh]">
                <div className="igr:border-b igr:px-6 igr:py-4 igr:pr-12">
                    <DialogTitle>{banner ? t('onsiteCommerce.banners.edit') : t('onsiteCommerce.banners.new')}</DialogTitle>
                    <DialogDescription>{t('onsiteCommerce.banners.formHelp')}</DialogDescription>
                </div>
                <form
                    id="banner-form"
                    className="igr:min-h-0 igr:flex-1 igr:overflow-y-auto igr:lg:grid igr:lg:grid-cols-[minmax(0,1fr)_minmax(0,1.1fr)] igr:lg:overflow-hidden"
                    onSubmit={(e) => {
                        e.preventDefault();
                        submit();
                    }}
                >
                    <div className="igr:space-y-6 igr:px-6 igr:py-5 igr:lg:overflow-y-auto">
                        {!banner ? (
                            <div className="igr:space-y-2">
                                <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('onsiteCommerce.banners.editor.ideas')}</p>
                                <div className="igr:flex igr:flex-wrap igr:gap-1.5">
                                    {BANNER_STARTERS.map((s) => {
                                        const idea = starterForm(s);
                                        return (
                                            <Button key={s.key} type="button" variant="outline" size="sm" onClick={() => setForm(idea)}>
                                                {idea.name}
                                            </Button>
                                        );
                                    })}
                                </div>
                            </div>
                        ) : null}

                        <EditorSection title={t('onsiteCommerce.banners.editor.who')}>
                            <fieldset className="igr:grid igr:gap-2 igr:sm:grid-cols-2">
                                <legend className="igr:sr-only">{t('onsiteCommerce.banners.field.audience')}</legend>
                                {AUDIENCES.map((a) => (
                                    <ChoiceCard
                                        key={a.value}
                                        size="sm"
                                        name="banner-audience"
                                        value={a.value}
                                        checked={form.audience === a.value}
                                        onChange={() => set('audience', a.value)}
                                        icon={a.icon}
                                        tone={form.audience === a.value ? 'brand' : 'slate'}
                                        title={t(`onsiteCommerce.banners.audience.${a.value}`)}
                                        description={t(`onsiteCommerce.banners.audienceShort.${a.value}`)}
                                    />
                                ))}
                            </fieldset>
                            {form.audience === 'segment' ? (
                                <div className="igr:space-y-1.5">
                                    <Label htmlFor="bn-segment">{t('onsiteCommerce.banners.field.segment')}</Label>
                                    <Select
                                        id="bn-segment"
                                        value={form.segment_id ?? ''}
                                        onChange={(e) => set('segment_id', e.target.value || null)}
                                        aria-invalid={errors.segment_id ? true : undefined}
                                    >
                                        <option value="">{t('onsiteCommerce.banners.field.chooseSegment')}</option>
                                        {options.segments.map((s) => (
                                            <option key={s.id} value={s.id}>
                                                {s.name}
                                            </option>
                                        ))}
                                    </Select>
                                    <FieldError message={errors.segment_id} />
                                </div>
                            ) : form.audience === 'points' ? (
                                <div className="igr:flex igr:items-center igr:gap-3">
                                    <Label htmlFor="bn-points" className="igr:shrink-0">
                                        {t('onsiteCommerce.banners.field.minPoints')}
                                    </Label>
                                    <Input
                                        id="bn-points"
                                        type="number"
                                        min={1}
                                        className="igr:w-32"
                                        placeholder={t('onsiteCommerce.banners.field.minPointsAny')}
                                        value={form.min_points ?? ''}
                                        onChange={(e) => set('min_points', e.target.value === '' ? null : Number(e.target.value))}
                                    />
                                </div>
                            ) : (
                                <p className="igr:text-caption igr:text-muted-foreground">{t(`onsiteCommerce.banners.audienceHelp.${form.audience}`)}</p>
                            )}
                        </EditorSection>

                        <EditorSection title={t('onsiteCommerce.banners.editor.message')}>
                            <div className="igr:space-y-1.5">
                                <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                                    <Label htmlFor="bn-text">{t('onsiteCommerce.banners.field.text')}</Label>
                                    <span className="igr:flex igr:flex-wrap igr:gap-1" role="group" aria-label={t('onsiteCommerce.banners.editor.insert')}>
                                        {VARIABLES.map((v) => (
                                            <button
                                                key={v}
                                                type="button"
                                                onClick={() => addVariable(v)}
                                                className="igr:rounded-md igr:bg-muted igr:px-1.5 igr:py-0.5 igr:font-mono igr:text-caption igr:text-muted-foreground igr:hover:bg-accent igr:hover:text-foreground igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring"
                                            >
                                                {`{{${v}}}`}
                                            </button>
                                        ))}
                                    </span>
                                </div>
                                <div ref={textBox}>
                                <Textarea
                                    id="bn-text"
                                    rows={2}
                                    value={form.text}
                                    onChange={(e) => set('text', e.target.value)}
                                    onFocus={() => setSession('session')}
                                    aria-invalid={errors.text ? true : undefined}
                                />
                                </div>
                                <FieldError message={errors.text} />
                            </div>
                            <div className="igr:space-y-1.5">
                                <Label htmlFor="bn-public">{t('onsiteCommerce.banners.field.textPublic')}</Label>
                                <Textarea
                                    id="bn-public"
                                    rows={2}
                                    value={form.text_public}
                                    onChange={(e) => set('text_public', e.target.value)}
                                    onFocus={() => setSession('public')}
                                    aria-invalid={problems.includes('public_leak') || errors.text_public ? true : undefined}
                                />
                                <p className="igr:text-caption igr:text-muted-foreground">{t('onsiteCommerce.banners.field.textPublicHelp')}</p>
                                <FieldError message={problems.includes('public_leak') ? t('onsiteCommerce.banners.field.publicLeak', VARIABLE_NAMES) : errors.text_public} />
                            </div>
                            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-[minmax(0,0.8fr)_minmax(0,1.2fr)]">
                                <div className="igr:space-y-1.5">
                                    <Label htmlFor="bn-cta">{t('onsiteCommerce.banners.field.cta')}</Label>
                                    <Input id="bn-cta" value={form.cta} maxLength={60} onChange={(e) => set('cta', e.target.value)} />
                                </div>
                                <div className="igr:space-y-1.5">
                                    <Label htmlFor="bn-url">{t('onsiteCommerce.banners.field.url')}</Label>
                                    <Input
                                        id="bn-url"
                                        type="url"
                                        placeholder="https://"
                                        value={form.url}
                                        onChange={(e) => set('url', e.target.value)}
                                        aria-invalid={errors.url ? true : undefined}
                                    />
                                    <FieldError message={errors.url} />
                                </div>
                            </div>
                            {ctaWithoutLink(form) ? (
                                <p className="igr:text-caption igr:text-warning">{t('onsiteCommerce.banners.editor.ctaNoLink')}</p>
                            ) : form.audience === 'pending_cart' && form.url.trim() === '' ? (
                                <p className="igr:text-caption igr:text-muted-foreground">{t('onsiteCommerce.banners.editor.cartLink')}</p>
                            ) : null}
                        </EditorSection>

                        <EditorSection title={t('onsiteCommerce.banners.editor.look')}>
                            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-3">
                                <span className="igr:text-support igr:font-medium">{t('onsiteCommerce.banners.field.placement')}</span>
                                <SegmentedControl
                                    size="sm"
                                    label={t('onsiteCommerce.banners.field.placement')}
                                    value={form.placement}
                                    onChange={(v) => set('placement', v)}
                                    options={[
                                        { value: 'top', label: t('onsiteCommerce.banners.placement.top') },
                                        { value: 'account', label: t('onsiteCommerce.banners.placement.account') },
                                    ]}
                                />
                            </div>
                            <fieldset className="igr:space-y-2">
                                <legend className="igr:mb-2 igr:text-support igr:font-medium">{t('onsiteCommerce.banners.field.style')}</legend>
                                <div className="igr:grid igr:grid-cols-2 igr:gap-2 igr:sm:grid-cols-4">
                                    {STYLES.map((s) => {
                                        const c = bannerColors(s, options.store_color);
                                        const on = form.style === s;
                                        return (
                                            <label
                                                key={s}
                                                className={cn(
                                                    'igr:flex igr:cursor-pointer igr:items-center igr:gap-2 igr:rounded-lg igr:border igr:bg-card igr:px-2.5 igr:py-2 igr:text-support igr:transition-colors igr:has-[:focus-visible]:ring-2 igr:has-[:focus-visible]:ring-ring',
                                                    on ? 'igr:border-primary igr:bg-brand-soft/40 igr:font-medium' : 'igr:hover:border-primary/40',
                                                )}
                                            >
                                                <input type="radio" name="banner-style" value={s} checked={on} onChange={() => set('style', s)} className="igr:sr-only" />
                                                <span aria-hidden className="igr:size-4 igr:shrink-0 igr:rounded-full igr:ring-1 igr:ring-black/10" style={{ background: c.background }} />
                                                {t(`onsiteCommerce.banners.style.${s}`)}
                                            </label>
                                        );
                                    })}
                                </div>
                                {form.style === 'brand' && !options.store_color ? <p className="igr:text-caption igr:text-muted-foreground">{t('onsiteCommerce.banners.noStoreColor')}</p> : null}
                            </fieldset>
                        </EditorSection>

                        <EditorSection title={t('onsiteCommerce.banners.editor.more')}>
                            <div className="igr:space-y-1.5">
                                <Label htmlFor="bn-name">{t('onsiteCommerce.banners.field.name')}</Label>
                                <Input id="bn-name" value={form.name} maxLength={120} onChange={(e) => set('name', e.target.value)} aria-invalid={errors.name ? true : undefined} />
                                <FieldError message={errors.name} />
                            </div>
                            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-3">
                                <Switch checked={form.status === 'active'} onCheckedChange={(on) => set('status', on ? 'active' : 'paused')} label={t('onsiteCommerce.banners.editor.active')} />
                                <div className="igr:flex igr:items-center igr:gap-2">
                                    <Label htmlFor="bn-priority" className="igr:shrink-0">
                                        {t('onsiteCommerce.banners.field.priority')}
                                    </Label>
                                    <Input id="bn-priority" type="number" min={0} max={1000} className="igr:w-24" value={form.priority} onChange={(e) => set('priority', Number(e.target.value))} />
                                </div>
                            </div>
                        </EditorSection>
                    </div>

                    <aside className="igr:space-y-3 igr:border-t igr:bg-muted/40 igr:px-6 igr:py-5 igr:lg:overflow-y-auto igr:lg:border-t-0 igr:lg:border-l" aria-label={t('onsiteCommerce.banners.editor.preview')}>
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                            <p className="igr:text-body igr:font-semibold">{t('onsiteCommerce.banners.editor.preview')}</p>
                            <div className="igr:flex igr:flex-wrap igr:gap-2">
                                <SegmentedControl
                                    size="sm"
                                    label={t('onsiteCommerce.banners.editor.as')}
                                    value={session}
                                    onChange={setSession}
                                    options={[
                                        { value: 'session', label: t('onsiteCommerce.banners.withSession') },
                                        { value: 'public', label: t('onsiteCommerce.banners.withoutSession') },
                                    ]}
                                />
                                <SegmentedControl
                                    size="sm"
                                    iconOnly
                                    label={t('onsiteCommerce.banners.editor.device')}
                                    value={device}
                                    onChange={setDevice}
                                    options={[
                                        { value: 'desktop', label: t('onsiteCommerce.banners.editor.desktop'), icon: Monitor },
                                        { value: 'mobile', label: t('onsiteCommerce.banners.editor.mobile'), icon: Smartphone },
                                    ]}
                                />
                            </div>
                        </div>
                        <DeviceFrame device={device} label={t('onsiteCommerce.banners.editor.preview')} url={previewUrl(options, form.placement)} height={device === 'mobile' ? 520 : 440}>
                            <ScaleToFit
                                virtualWidth={SCENE_WIDTH[device]}
                                height={device === 'mobile' ? 520 : 440}
                                fallbackWidth={device === 'mobile' ? 308 : 560}
                                label={t('onsiteCommerce.banners.editor.previewOf', { name: form.name || t('onsiteCommerce.banners.new') })}
                                className="igr:bg-white"
                            >
                                <BannerScene
                                    placement={form.placement}
                                    text={scene.text}
                                    cta={scene.cta}
                                    colors={scene.colors}
                                    device={device}
                                    business={workspace.name}
                                    hiddenLabel={t('onsiteCommerce.banners.editor.hiddenPublic')}
                                />
                            </ScaleToFit>
                        </DeviceFrame>
                        <p className="igr:flex igr:items-start igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                            <MousePointerClick className="igr:mt-0.5 igr:size-3.5 igr:shrink-0" aria-hidden />
                            {session === 'session' ? t('onsiteCommerce.banners.editor.sampleSession', { name: sample.nombre, points: sample.puntos }) : t('onsiteCommerce.banners.editor.samplePublic')}
                        </p>
                        {form.status === 'paused' ? (
                            <Callout tone="info" title={t('onsiteCommerce.banners.editor.pausedTitle')}>
                                {t('onsiteCommerce.banners.editor.pausedBody')}
                            </Callout>
                        ) : null}
                    </aside>
                </form>
                <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-end igr:gap-2 igr:border-t igr:px-6 igr:py-3">
                    {blocked ? (
                        <p className="igr:mr-auto igr:text-caption igr:text-muted-foreground" role="status">
                            {t(`onsiteCommerce.banners.problem.${problems[0]}`)}
                        </p>
                    ) : null}
                    <Button type="button" variant="outline" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" form="banner-form" loading={save.isPending} disabled={blocked}>
                        {banner ? t('common.save') : t('onsiteCommerce.banners.create')}
                    </Button>
                </div>
            </DialogContent>
        </Dialog>
    );
}

/** La dirección de la barra del navegador en la vista previa: el sitio y la página donde va el banner. */
function previewUrl(options: BannersResponse, placement: Banner['placement']): string {
    const host = (options.sites[0]?.url ?? '').replace(/^https?:\/\//i, '').replace(/\/+$/, '') || 'tutienda.com';
    return placement === 'account' ? `${host}/mi-cuenta/recompensas/` : `${host}/`;
}

function EditorSection({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section className="igr:space-y-3">
            <h3 className="igr:text-support igr:font-medium igr:text-muted-foreground">{title}</h3>
            {children}
        </section>
    );
}
