import { ArrowDown, ArrowUp, MessageCircleQuestion, Plus, RefreshCw, ShoppingBag, Store, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { CopyField } from '@/components/ui/copy-field';
import { Input, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { PluginDownloadButton } from '@/features/sites/PluginDownload';
import type { StorePlugin } from '@/features/loyalty/types';
import { useGoogleFeed, useReviews, useReviewSettings, useReviewSummary, useSaveReviewSettings } from './api';
import { CHANNELS, moveChannel, REVIEW_SHORTCODES, settingsPayload, settingsProblems, summaryNote, toggleChannel } from './logic';
import { previewReviews } from './overview';
import { feedNote } from './qa';
import { ReviewsWidgetAside, useExampleWidget } from './StorePreview';
import type { GoogleFeedOptions, ReviewSettings, ReviewSettingsResponse, ReviewStorefrontOptions } from './types';

/** Ajustes de reseñas: solicitud automática, moderación, Google y publicación en la tienda. */
export function SettingsTab() {
    const { workspace } = useWorkspace();
    const settings = useReviewSettings(workspace.id);
    if (settings.isError) return <ErrorState error={settings.error} onRetry={() => void settings.refetch()} />;
    if (settings.isPending) {
        return (
            <div className="igr:grid igr:items-start igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_380px]" aria-hidden>
                <div className="igr:space-y-4">
                    <Skeleton className="igr:h-[30rem] igr:rounded-xl" />
                    <Skeleton className="igr:h-48 igr:rounded-xl" />
                </div>
                <Skeleton className="igr:h-[34rem] igr:rounded-xl" />
            </div>
        );
    }
    return <Editor key={JSON.stringify(settings.data.settings)} data={settings.data} />;
}

function Editor({ data }: { data: ReviewSettingsResponse }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canEdit = useCan('manageMarketing');
    const save = useSaveReviewSettings(workspace.id);
    const [draft, setDraft] = useState<ReviewSettings>(data.settings);
    const [showErrors, setShowErrors] = useState(false);
    const { options } = data;
    const problems = settingsProblems(draft, options);
    const dirty = JSON.stringify(draft) !== JSON.stringify(data.settings);
    const serverErrors = isApiError(save.error) ? save.error.fieldErrors : {};
    const r = draft.request;
    const setReq = (patch: Partial<ReviewSettings['request']>) => setDraft({ ...draft, request: { ...r, ...patch } });
    const err = (key: string) => (showErrors && problems.includes(key) ? t(`reviews.settings.problems.${key}`) : undefined);

    const submit = () => {
        if (problems.length > 0) {
            setShowErrors(true);
            return;
        }
        save.mutate(settingsPayload(draft), {
            onSuccess: () => {
                setShowErrors(false);
                toast.success(t('reviews.settings.saved'));
            },
            onError: (e) => toast.error(errorMessage(e, t)),
        });
    };

    return (
        <div className="igr:grid igr:items-start igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_380px]">
            <fieldset disabled={!canEdit} className="igr:min-w-0 igr:space-y-4">
                <Card>
                    <CardHeader>
                        <CardTitle>{t('reviews.settings.requestTitle')}</CardTitle>
                        <CardDescription>{t('reviews.settings.requestDescription')}</CardDescription>
                    </CardHeader>
                    <CardContent className="igr:space-y-4">
                        <Switch checked={r.enabled} onCheckedChange={(enabled) => setReq({ enabled })} label={t('reviews.settings.enabled')} />
                        <div className="igr:grid igr:gap-3 igr:sm:grid-cols-3">
                            <div>
                                <Label htmlFor="rs-trigger">{t('reviews.settings.trigger')}</Label>
                                <Select id="rs-trigger" className="igr:mt-1.5" value={r.trigger} onChange={(e) => setReq({ trigger: e.target.value as 'completed' | 'paid' })}>
                                    <option value="completed">{t('reviews.settings.triggers.completed')}</option>
                                    <option value="paid">{t('reviews.settings.triggers.paid')}</option>
                                </Select>
                            </div>
                            <div>
                                <Label htmlFor="rs-days">{t('reviews.settings.days')}</Label>
                                <Input id="rs-days" className="igr:mt-1.5" type="number" min={0} max={120} value={r.days} onChange={(e) => setReq({ days: Number(e.target.value) })} />
                            </div>
                            <div>
                                <Label htmlFor="rs-link">{t('reviews.settings.linkDays')}</Label>
                                <Input id="rs-link" className="igr:mt-1.5" type="number" min={7} max={180} value={r.link_days} onChange={(e) => setReq({ link_days: Number(e.target.value) })} />
                            </div>
                        </div>
                        <FieldError message={err('days')} />

                        <div>
                            <p className="igr:text-[13px] igr:font-medium">{t('reviews.settings.categoryDays')}</p>
                            <p className="igr:text-xs igr:text-muted-foreground">{t('reviews.settings.categoryDaysHelp')}</p>
                            <div className="igr:mt-2 igr:space-y-2">
                                {r.category_days.map((row, i) => (
                                    <div key={i} className="igr:flex igr:items-center igr:gap-2">
                                        <Select
                                            aria-label={t('reviews.settings.category', { n: i + 1 })}
                                            value={row.category_id}
                                            onChange={(e) => setReq({ category_days: r.category_days.map((c, j) => (j === i ? { ...c, category_id: e.target.value } : c)) })}
                                        >
                                            <option value="">{t('reviews.settings.chooseCategory')}</option>
                                            {options.categories.map((c) => (
                                                <option key={c.id} value={c.id}>
                                                    {c.name}
                                                </option>
                                            ))}
                                        </Select>
                                        <Input
                                            aria-label={t('reviews.settings.categoryDaysFor', { n: i + 1 })}
                                            className="igr:w-24"
                                            type="number"
                                            min={0}
                                            max={120}
                                            value={row.days}
                                            onChange={(e) => setReq({ category_days: r.category_days.map((c, j) => (j === i ? { ...c, days: Number(e.target.value) } : c)) })}
                                        />
                                        <span className="igr:text-xs igr:text-muted-foreground">{t('reviews.settings.daysUnit')}</span>
                                        <Button size="icon" variant="ghost" aria-label={t('reviews.settings.removeCategory', { n: i + 1 })} onClick={() => setReq({ category_days: r.category_days.filter((_, j) => j !== i) })}>
                                            <Trash2 aria-hidden />
                                        </Button>
                                    </div>
                                ))}
                                <Button size="sm" variant="outline" disabled={options.categories.length === 0} onClick={() => setReq({ category_days: [...r.category_days, { category_id: '', days: r.days }] })}>
                                    <Plus aria-hidden />
                                    {t('reviews.settings.addCategory')}
                                </Button>
                                <FieldError message={err('categories')} />
                            </div>
                        </div>

                        <fieldset>
                            <legend className="igr:text-[13px] igr:font-medium">{t('reviews.settings.channels')}</legend>
                            <p className="igr:text-xs igr:text-muted-foreground">{t('reviews.settings.channelsHelp')}</p>
                            <ol className="igr:mt-2 igr:space-y-2">
                                {[...r.channels, ...CHANNELS.filter((c) => !r.channels.includes(c))].map((c) => {
                                    const active = r.channels.includes(c);
                                    const index = r.channels.indexOf(c);
                                    const key = `${c}_template_id` as const;
                                    return (
                                        <li key={c} className="igr:rounded-md igr:border igr:p-2.5">
                                            <div className="igr:flex igr:items-center igr:gap-2">
                                                <label className="igr:flex igr:flex-1 igr:items-center igr:gap-2 igr:text-[13px]">
                                                    <input type="checkbox" className="igr:size-4" checked={active} onChange={() => setReq({ channels: toggleChannel(r.channels, c) })} />
                                                    {active ? <span className="igr:text-xs igr:text-muted-foreground">{index + 1}.</span> : null}
                                                    {t(`reviews.channels.${c}`)}
                                                </label>
                                                {active ? (
                                                    <>
                                                        <Button size="icon" variant="ghost" disabled={index === 0} aria-label={t('reviews.settings.moveUp', { channel: t(`reviews.channels.${c}`) })} onClick={() => setReq({ channels: moveChannel(r.channels, index, -1) })}>
                                                            <ArrowUp aria-hidden />
                                                        </Button>
                                                        <Button
                                                            size="icon"
                                                            variant="ghost"
                                                            disabled={index === r.channels.length - 1}
                                                            aria-label={t('reviews.settings.moveDown', { channel: t(`reviews.channels.${c}`) })}
                                                            onClick={() => setReq({ channels: moveChannel(r.channels, index, 1) })}
                                                        >
                                                            <ArrowDown aria-hidden />
                                                        </Button>
                                                    </>
                                                ) : null}
                                            </div>
                                            {active ? (
                                                <Select
                                                    className="igr:mt-2"
                                                    aria-label={t('reviews.settings.templateFor', { channel: t(`reviews.channels.${c}`) })}
                                                    value={r[key] ?? ''}
                                                    onChange={(e) => setReq({ [key]: e.target.value === '' ? null : e.target.value })}
                                                >
                                                    <option value="">{c === 'email' ? t('reviews.settings.libraryTemplate') : t('reviews.settings.chooseTemplate')}</option>
                                                    {options.templates[c].map((tpl) => (
                                                        <option key={tpl.id} value={tpl.id}>
                                                            {tpl.name}
                                                        </option>
                                                    ))}
                                                </Select>
                                            ) : null}
                                            {active && c === 'whatsapp' ? <FieldError message={err('whatsappTemplate') ?? serverErrors['request.whatsapp_template_id']} /> : null}
                                            {active && c === 'sms' ? <FieldError message={err('smsTemplate') ?? serverErrors['request.sms_template_id']} /> : null}
                                        </li>
                                    );
                                })}
                            </ol>
                            <FieldError message={err('noChannel')} />
                        </fieldset>

                        <label className="igr:flex igr:items-start igr:gap-2 igr:text-[13px]">
                            <input type="checkbox" className="igr:mt-0.5 igr:size-4" checked={r.skip_reviewed} onChange={(e) => setReq({ skip_reviewed: e.target.checked })} />
                            <span>
                                {t('reviews.settings.skipReviewed')}
                                <span className="igr:block igr:text-xs igr:text-muted-foreground">{t('reviews.settings.skipReviewedHelp')}</span>
                            </span>
                        </label>

                        <div className="igr:rounded-md igr:border igr:p-3">
                            <Label htmlFor="rs-kind">{t('reviews.settings.kind')}</Label>
                            <Select id="rs-kind" className="igr:mt-1.5" value={r.kind} disabled={!options.can_reclassify} onChange={(e) => setReq({ kind: e.target.value as 'marketing' | 'utility' })}>
                                <option value="marketing">{t('reviews.settings.kinds.marketing')}</option>
                                <option value="utility">{t('reviews.settings.kinds.utility')}</option>
                            </Select>
                            <p className="igr:mt-1 igr:text-xs igr:text-muted-foreground">{t('reviews.settings.kindHelp')}</p>
                            {r.kind === 'utility' ? (
                                <div className="igr:mt-2">
                                    <Label htmlFor="rs-reason">{t('reviews.settings.reclassifyReason')}</Label>
                                    <Textarea id="rs-reason" className="igr:mt-1.5" rows={2} maxLength={500} value={r.reclassify_reason ?? ''} onChange={(e) => setReq({ reclassify_reason: e.target.value })} />
                                    <FieldError message={err('reclassifyReason') ?? serverErrors['request.reclassify_reason']} />
                                </div>
                            ) : null}
                            {!options.can_reclassify ? <p className="igr:mt-1 igr:text-xs igr:text-muted-foreground">{t('reviews.settings.reclassifyOnlyAdmins')}</p> : null}
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('reviews.settings.moderationTitle')}</CardTitle>
                        <CardDescription>{t('reviews.settings.moderationDescription')}</CardDescription>
                    </CardHeader>
                    <CardContent className="igr:space-y-3">
                        {(['manual', 'auto'] as const).map((mode) => (
                            <label key={mode} className="igr:flex igr:items-start igr:gap-2 igr:text-[13px]">
                                <input type="radio" name="rs-mode" className="igr:mt-0.5 igr:size-4" checked={draft.moderation.mode === mode} onChange={() => setDraft({ ...draft, moderation: { mode } })} />
                                <span>
                                    {t(`reviews.settings.modes.${mode}`)}
                                    <span className="igr:block igr:text-xs igr:text-muted-foreground">{t(`reviews.settings.modesHelp.${mode}`)}</span>
                                </span>
                            </label>
                        ))}
                        <label className="igr:flex igr:items-start igr:gap-2 igr:text-[13px]">
                            <input type="checkbox" className="igr:mt-0.5 igr:size-4" checked={draft.publish_to_store} onChange={(e) => setDraft({ ...draft, publish_to_store: e.target.checked })} />
                            <span>
                                {t('reviews.settings.publishToStore')}
                                <span className="igr:block igr:text-xs igr:text-muted-foreground">{t('reviews.settings.publishToStoreHelp')}</span>
                            </span>
                        </label>
                        <div>
                            <Label htmlFor="rs-reply">{t('reviews.settings.replyAuthor')}</Label>
                            <Input id="rs-reply" className="igr:mt-1.5" maxLength={80} value={draft.reply_author ?? ''} placeholder={workspace.name} onChange={(e) => setDraft({ ...draft, reply_author: e.target.value })} />
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle>{t('reviews.settings.googleTitle')}</CardTitle>
                        <CardDescription>{t('reviews.settings.googleDescription')}</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <Label htmlFor="rs-google">{t('reviews.settings.googleUrl')}</Label>
                        <Input id="rs-google" className="igr:mt-1.5" type="url" inputMode="url" placeholder="https://g.page/r/…/review" value={draft.google_review_url ?? ''} onChange={(e) => setDraft({ ...draft, google_review_url: e.target.value })} />
                        <FieldError message={err('googleUrl') ?? serverErrors.google_review_url} />
                        <p className="igr:mt-2 igr:text-xs igr:text-muted-foreground">{t('reviews.settings.noGating')}</p>
                    </CardContent>
                </Card>
                <StorefrontCard value={draft.storefront} options={options.storefront} onChange={(storefront) => setDraft({ ...draft, storefront })} />
                {options.qa ? <QaCard value={draft.qa ?? { enabled: true }} options={options.qa} onChange={(qa) => setDraft({ ...draft, qa })} /> : null}
                {canEdit ? (
                    <div className="igr:sticky igr:bottom-0 igr:z-10 igr:-mx-1 igr:flex igr:items-center igr:justify-end igr:gap-3 igr:rounded-lg igr:border igr:bg-card/95 igr:px-4 igr:py-2.5 igr:shadow-sm igr:backdrop-blur">
                        {dirty ? <span className="igr:mr-auto igr:text-[13px] igr:text-muted-foreground">{t('reviews.settings.unsaved')}</span> : null}
                        {dirty ? (
                            <Button variant="ghost" onClick={() => setDraft(data.settings)}>
                                {t('reviews.settings.discard')}
                            </Button>
                        ) : null}
                        <Button onClick={submit} loading={save.isPending}>
                            {t('common.save')}
                        </Button>
                    </div>
                ) : (
                    <p className="igr:text-[13px] igr:text-muted-foreground">{t('reviews.settings.readOnly')}</p>
                )}
            </fieldset>

            <div className="igr:space-y-4">
                <StorefrontPreview storefront={draft.storefront} />
                {options.google_feed ? <GoogleFeedCard feed={options.google_feed} canEdit={canEdit} /> : null}
                <Card>
                    <CardHeader>
                        <CardTitle>{t('reviews.settings.rewardsTitle')}</CardTitle>
                        <CardDescription>{options.loyalty_active ? t('reviews.settings.rewardsActive', { review: options.rewards.review, media: options.rewards.media }) : t('reviews.settings.rewardsInactive')}</CardDescription>
                    </CardHeader>
                    <CardContent>
                        <Button size="sm" variant="outline" asChild>
                            <Link to={`/w/${workspace.id}/fidelizacion?tab=reglas`}>{t('reviews.settings.rewardsLink')}</Link>
                        </Button>
                    </CardContent>
                </Card>
                <WhereCard />
                <Card>
                    <CardHeader>
                        <CardTitle>{t('reviews.settings.howTitle')}</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <ol className="igr:list-decimal igr:space-y-1.5 igr:pl-4 igr:text-[13px] igr:text-muted-foreground">
                            <li>{t('reviews.settings.how1')}</li>
                            <li>{t('reviews.settings.how2')}</li>
                            <li>{t('reviews.settings.how3')}</li>
                            <li>{options.photos_supported ? t('reviews.settings.how4') : t('reviews.settings.how4NoPhotos')}</li>
                        </ol>
                    </CardContent>
                </Card>
            </div>
        </div>
    );
}

/**
 * Cómo se ven las reseñas en la ficha del producto (0.61.0), en vivo con los interruptores de «En la ficha del producto»:
 * con las reseñas y el promedio reales de la tienda o, sin reseñas todavía, con unas de ejemplo.
 */
function StorefrontPreview({ storefront }: { storefront: ReviewSettings['storefront'] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const summary = useReviewSummary(workspace.id);
    const list = useReviews(workspace.id, { status: 'published', page: 1 });
    const example = useExampleWidget();
    const real = previewReviews(list.data?.data ?? []);
    const s = summary.data?.reviews;
    const useReal = s !== undefined && s.published > 0 && real.length > 0;
    const data = useReal ? { avg: s.avg_rating, count: s.published, distribution: s.distribution, withMedia: s.with_media, reviews: real } : example;
    return (
        <ReviewsWidgetAside
            title={t('reviews.preview.title')}
            description={useReal ? t('reviews.preview.liveHelp') : t('reviews.startPanel.previewHelp')}
            badge={useReal ? undefined : t('reviews.preview.example')}
            data={data}
            aiSummary={storefront.ai_summary}
            write={storefront.write}
        />
    );
}

/**
 * «En la ficha del producto» (0.34.0, revisión de módulos W10): el resumen con IA («Lo que dicen los clientes») y el
 * botón «Escribir reseña» del widget de reseñas. Los dos salen con el plugin 0.1.12: con uno anterior, el aviso.
 */
function StorefrontCard({ value, options, onChange }: { value: ReviewSettings['storefront']; options: ReviewStorefrontOptions; onChange: (v: ReviewSettings['storefront']) => void }) {
    const { t } = useTranslation();
    const note = summaryNote(value.ai_summary, options);
    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('reviews.settings.storefront.title')}</CardTitle>
                <CardDescription>{t('reviews.settings.storefront.description')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:space-y-4">
                <OldPlugin plugin={options.plugin} />
                <div>
                    <Switch
                        checked={value.ai_summary}
                        onCheckedChange={(ai_summary) => onChange({ ...value, ai_summary })}
                        label={t('reviews.settings.storefront.aiSummary')}
                        description={t('reviews.settings.storefront.aiSummaryHelp', { count: options.min_reviews })}
                    />
                    {note !== 'off' ? (
                        <p className="igr:mt-1.5 igr:pl-12 igr:text-xs igr:text-muted-foreground" data-note={note}>
                            {t(`reviews.settings.storefront.notes.${note}`, { count: options.summaries })}
                        </p>
                    ) : null}
                </div>
                <Switch checked={value.write} onCheckedChange={(write) => onChange({ ...value, write })} label={t('reviews.settings.storefront.write')} description={t('reviews.settings.storefront.writeHelp')} />
                <p className="igr:text-xs igr:text-muted-foreground">{t('reviews.settings.storefront.filters')}</p>
            </CardContent>
        </Card>
    );
}

/** Los sitios con un plugin anterior a la versión que trae la función. `body` es la clave del texto (con `count`). */
export function OldPlugin({ plugin, body = 'reviews.settings.storefront.plugin.body' }: { plugin: StorePlugin; body?: string }) {
    const { t } = useTranslation();
    if (plugin.old_sites.length === 0) return null;
    return (
        <Callout tone="info" title={t('reviews.settings.storefront.plugin.title', { version: plugin.version })} action={<PluginDownloadButton size="sm" />}>
            <p>{t(body, { count: plugin.old_sites.length })}</p>
            <ul className="igr:mt-1 igr:list-disc igr:pl-4">
                {plugin.old_sites.map((s) => (
                    <li key={s.id}>{s.plugin_version ? t('reviews.settings.storefront.plugin.site', { name: s.name, version: s.plugin_version }) : t('reviews.settings.storefront.plugin.siteUnknown', { name: s.name })}</li>
                ))}
            </ul>
        </Callout>
    );
}

/**
 * Preguntas frecuentes en la ficha (0.56.0): las publicadas en Reseñas → Preguntas salen en la pestaña de la ficha
 * (plugin 0.1.19) y el agente las usa. Apagado, la tienda deja de mostrarlas y el agente no las lee.
 */
function QaCard({ value, options, onChange }: { value: { enabled: boolean }; options: { plugin: StorePlugin; published: number }; onChange: (v: { enabled: boolean }) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <Card>
            <CardHeader>
                <CardTitle className="igr:flex igr:items-center igr:gap-2">
                    <MessageCircleQuestion className="igr:size-4 igr:text-primary" aria-hidden />
                    {t('reviews.settings.qa.title')}
                </CardTitle>
                <CardDescription>{t('reviews.settings.qa.description')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:space-y-4">
                <OldPlugin plugin={options.plugin} body="reviews.settings.qa.plugin" />
                <Switch checked={value.enabled} onCheckedChange={(enabled) => onChange({ enabled })} label={t('reviews.settings.qa.switch')} description={t('reviews.settings.qa.switchHelp')} />
                <CopyField mono label={t('reviews.settings.qa.shortcode')} value="[igr_preguntas]" />
                <p className="igr:text-xs igr:text-muted-foreground">
                    {t('reviews.settings.qa.published', { count: options.published })}{' '}
                    <Link className="igr:font-medium igr:text-foreground igr:underline" to={`/w/${workspace.id}/resenas?tab=preguntas`}>
                        {t('reviews.settings.qa.link')}
                    </Link>
                </p>
            </CardContent>
        </Card>
    );
}

/**
 * «Mostrar tus reseñas en Google Shopping» (0.56.0): un enlace público con las reseñas publicadas en el formato de Google
 * (Product Reviews 2.4) para cargarlo en Merchant Center. Se guarda al tocar el interruptor, aparte del formulario.
 */
function GoogleFeedCard({ feed, canEdit }: { feed: GoogleFeedOptions; canEdit: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useGoogleFeed(workspace.id);
    const [rotating, setRotating] = useState(false);
    const note = feedNote(feed);
    const fail = (e: unknown) => toast.error(errorMessage(e, t));
    const toggle = (enabled: boolean) =>
        actions.toggle.mutate(enabled, { onSuccess: () => toast.success(t(enabled ? 'reviews.settings.googleFeed.on' : 'reviews.settings.googleFeed.off')), onError: fail });

    return (
        <Card>
            <CardHeader>
                <CardTitle className="igr:flex igr:items-center igr:gap-2">
                    <ShoppingBag className="igr:size-4 igr:text-primary" aria-hidden />
                    {t('reviews.settings.googleFeed.title')}
                </CardTitle>
                <CardDescription>{t('reviews.settings.googleFeed.description')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:space-y-4">
                <Switch
                    checked={feed.enabled}
                    disabled={!canEdit || actions.toggle.isPending}
                    onCheckedChange={toggle}
                    label={t('reviews.settings.googleFeed.switch')}
                    description={t('reviews.settings.googleFeed.switchHelp')}
                />
                <div className="igr:text-[13px]" data-note={note}>
                    <p>
                        {t('reviews.settings.googleFeed.stats', { count: feed.stats.reviews })} · {t('reviews.settings.googleFeed.gtin', { count: feed.stats.products, gtin: feed.stats.with_gtin })}
                    </p>
                    {note !== 'ok' ? (
                        <p className="igr:mt-1 igr:text-xs igr:text-muted-foreground">
                            {t(`reviews.settings.googleFeed.notes.${note}`, { min: feed.min_for_stars, count: note === 'fewReviews' ? feed.min_for_stars - feed.stats.reviews : feed.stats.products - feed.stats.with_gtin })}
                        </p>
                    ) : null}
                </div>
                {feed.enabled && feed.url ? (
                    <>
                        <CopyField mono label={t('reviews.settings.googleFeed.url')} value={feed.url} />
                        <div>
                            <p className="igr:text-[13px] igr:font-medium">{t('reviews.settings.googleFeed.stepsTitle')}</p>
                            <ol className="igr:mt-1.5 igr:list-decimal igr:space-y-1 igr:pl-4 igr:text-[13px] igr:text-muted-foreground">
                                <li>{t('reviews.settings.googleFeed.step1')}</li>
                                <li>{t('reviews.settings.googleFeed.step2')}</li>
                                <li>{t('reviews.settings.googleFeed.step3')}</li>
                                <li>{t('reviews.settings.googleFeed.step4')}</li>
                            </ol>
                        </div>
                        {canEdit ? (
                            <Button size="sm" variant="outline" onClick={() => setRotating(true)}>
                                <RefreshCw aria-hidden />
                                {t('reviews.settings.googleFeed.rotate')}
                            </Button>
                        ) : null}
                        <ConfirmDialog
                            open={rotating}
                            onOpenChange={setRotating}
                            title={t('reviews.settings.googleFeed.rotateTitle')}
                            description={t('reviews.settings.googleFeed.rotateBody')}
                            confirmLabel={t('reviews.settings.googleFeed.rotate')}
                            loading={actions.rotate.isPending}
                            onConfirm={() =>
                                actions.rotate.mutate(undefined, {
                                    onSuccess: () => {
                                        setRotating(false);
                                        toast.success(t('reviews.settings.googleFeed.rotated'));
                                    },
                                    onError: fail,
                                })
                            }
                        />
                    </>
                ) : null}
            </CardContent>
        </Card>
    );
}

/** Dónde aparecen las reseñas en la tienda (W12): en la ficha solas y, a mano, con el bloque o el shortcode. */
function WhereCard() {
    const { t } = useTranslation();
    return (
        <Card>
            <CardHeader>
                <CardTitle className="igr:flex igr:items-center igr:gap-2">
                    <Store className="igr:size-4 igr:text-primary" aria-hidden />
                    {t('reviews.settings.where.title')}
                </CardTitle>
                <CardDescription>{t('reviews.settings.where.description')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:space-y-3">
                {REVIEW_SHORTCODES.map((s) => (
                    <CopyField key={s.key} mono label={t(`reviews.settings.where.codes.${s.key}`)} value={s.code} />
                ))}
                <p className="igr:text-xs igr:text-muted-foreground">{t('reviews.settings.where.block')}</p>
            </CardContent>
        </Card>
    );
}
