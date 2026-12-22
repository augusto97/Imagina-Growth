import { ArrowRight, Check, Eye, Loader2, PenLine, Plus, Search } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { useGallery } from '@/features/gallery/api';
import { GalleryPreviewDialog } from '@/features/gallery/GalleryPreviewDialog';
import { GalleryThumb } from '@/features/gallery/GalleryThumb';
import type { GalleryEntry } from '@/features/gallery/types';
import { type TemplateSummary, useTemplate, useTemplates, useVariableExamples } from '@/features/templates/api';
import { TemplatePreview } from '@/features/templates/editor/TemplatePreview';
import { TemplateThumb } from '@/features/templates/Thumbs';
import { SendingNumber } from '@/features/templates/wa/SendingNumber';
import { WaStatusText } from '@/features/templates/WaStatus';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatNumber, formatRelative } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type CampaignPatch, useAudienceReach, useCampaignActions, useStartMessage } from './api';
import { CHANNEL_ICON } from './labels';
import { channelChangeLoses, designChoices, LIBRARY_PAGE, libraryChoices, messageOf, replaceKind } from './message';
import { StepCard } from './WizardParts';
import type { CampaignChannel, CampaignDetail, CampaignMessage, CampaignOptions, MessageStart, VariantKey } from './types';

/*
 * «¿Qué les dices?» (0.62.0): el nombre, el canal y una galería visual para elegir con qué empieza el mensaje de la
 * versión: en blanco, una de «Tus plantillas» o un «Diseño listo». Lo elegido se copia como mensaje propio de la
 * campaña (no llena Plantillas) y se edita en el paso siguiente, «Tu mensaje».
 */

const CHANNELS: CampaignChannel[] = ['whatsapp', 'email', 'sms'];

type Tab = 'mine' | 'designs';

/** Lo que se eligió y espera confirmar «Reemplazar»: con qué empieza y la tarjeta que lo pidió (para su «cargando»). */
interface Choice {
    start: MessageStart;
    key: string;
}

export function ContentStep({
    campaign,
    options,
    canManage,
    variant,
    onBack,
    onNext,
}: {
    campaign: CampaignDetail;
    options: CampaignOptions;
    canManage: boolean;
    /** La versión cuyo mensaje se elige (`?variante=`); la «A» sin prueba A/B. */
    variant: VariantKey;
    onBack: () => void;
    /** El mensaje de la versión ya existe: al paso «Tu mensaje». */
    onNext: (variant: VariantKey) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useCampaignActions(workspace.id, campaign.id);
    const start = useStartMessage(workspace.id, campaign.id);
    const [name, setName] = useState(campaign.name);
    const [nameTouched, setNameTouched] = useState(false);
    const [channel, setChannel] = useState<CampaignChannel>(campaign.channel);
    const [number, setNumber] = useState<string | null>(campaign.channel_account_id ?? null);
    const [askChannel, setAskChannel] = useState<CampaignChannel | null>(null);
    const [askReplace, setAskReplace] = useState<Choice | null>(null);
    const [busy, setBusy] = useState<string | null>(null);
    // El mensaje actual solo cuenta en el canal guardado: en otro canal se elige uno nuevo.
    const current = channel === campaign.channel ? messageOf(campaign, variant) : null;
    const active = options.active_channels.includes(channel);
    const nameMissing = name.trim() === '';

    /** El nombre, el canal y el número, si cambiaron, se guardan antes de crear el mensaje. */
    const saveBasics = async () => {
        const patch: CampaignPatch = {};
        if (name.trim() !== campaign.name) patch.name = name.trim();
        if (channel !== campaign.channel) patch.channel = channel;
        if (channel === 'whatsapp' && number !== (campaign.channel_account_id ?? null)) patch.channel_account_id = number;
        if (Object.keys(patch).length > 0) await actions.update.mutateAsync(patch);
    };

    const run = async ({ start: from, key }: Choice) => {
        setAskReplace(null);
        if (nameMissing) {
            setNameTouched(true);
            return;
        }
        setBusy(key);
        try {
            await saveBasics();
            await start.mutateAsync({ variant, ...from });
            onNext(variant);
        } catch (error) {
            toast.error(errorMessage(error, t));
            setBusy(null);
        }
    };

    const pick = (from: MessageStart, key: string) => {
        if (!canManage || busy !== null) return;
        if (current) setAskReplace({ start: from, key });
        else void run({ start: from, key });
    };

    const keepEditing = async () => {
        if (nameMissing) {
            setNameTouched(true);
            return;
        }
        setBusy('current');
        try {
            await saveBasics();
            onNext(variant);
        } catch (error) {
            toast.error(errorMessage(error, t));
            setBusy(null);
        }
    };

    const chooseChannel = (c: CampaignChannel) => {
        if (c === channel) return;
        if (channelChangeLoses(campaign, c)) setAskChannel(c);
        else setChannel(c);
    };

    const confirmChannel = (c: CampaignChannel) => {
        actions.update.mutate(
            { ...(nameMissing ? {} : { name: name.trim() }), channel: c },
            {
                onSuccess: () => {
                    setChannel(c);
                    setAskChannel(null);
                },
                onError: (error) => toast.error(errorMessage(error, t)),
            },
        );
    };

    const kind = replaceKind(current);

    return (
        <div className="igr:space-y-6">
            <StepCard title={t('campaigns.content.title')} description={t('campaigns.content.help')}>
                <div>
                    <Label htmlFor="w-name">{t('campaigns.fields.name')}</Label>
                    <Input
                        id="w-name"
                        className="igr:mt-1 igr:max-w-md"
                        value={name}
                        maxLength={160}
                        onChange={(e) => setName(e.target.value)}
                        onBlur={() => setNameTouched(true)}
                        disabled={!canManage}
                        placeholder={t('campaigns.fields.namePlaceholder')}
                        aria-invalid={nameTouched && nameMissing}
                    />
                    <FieldError message={nameTouched && nameMissing ? t('campaigns.gallery.nameRequired') : undefined} />
                </div>
                <ChannelPicker campaign={campaign} options={options} value={channel} onChange={chooseChannel} disabled={!canManage || busy !== null} />
                {!active ? (
                    <Callout
                        tone="warning"
                        action={
                            <Button asChild size="sm" variant="outline">
                                <Link to={`/w/${workspace.id}/conexiones`}>{t('campaigns.wizard.goChannels')}</Link>
                            </Button>
                        }
                    >
                        {channel === 'whatsapp' && options.marketing_blocked?.includes('whatsapp') ? t('campaigns.wizard.connectOfficialWhatsapp') : t('campaigns.wizard.connectChannel')}
                    </Callout>
                ) : null}
                {channel === 'whatsapp' ? (
                    <SendingNumber
                        id="w-number"
                        className="igr:max-w-md"
                        numbers={options.whatsapp_numbers ?? []}
                        value={number}
                        onChange={setNumber}
                        disabled={!canManage || busy !== null}
                        templateId={current?.id ?? null}
                        canSubmit={canManage}
                    />
                ) : null}
            </StepCard>

            <section aria-labelledby="gallery-title" className="igr:space-y-4">
                <div className="igr:flex igr:flex-wrap igr:items-end igr:justify-between igr:gap-2">
                    <div className="igr:min-w-0">
                        <h2 id="gallery-title" className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:text-section igr:font-semibold">
                            {current ? t('campaigns.gallery.titleReplace') : t('campaigns.gallery.title')}
                            {variant !== 'A' ? <Badge variant="brand">{t('campaigns.content.variant', { key: variant })}</Badge> : null}
                        </h2>
                        <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t('campaigns.gallery.help')}</p>
                    </div>
                </div>
                {current ? <CurrentMessage message={current} channel={channel} loading={busy === 'current'} disabled={busy !== null && busy !== 'current'} onContinue={() => void keepEditing()} /> : null}
                <Gallery key={channel} channel={channel} canManage={canManage} busy={busy} onPick={pick} />
            </section>

            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-end igr:gap-2 igr:border-t igr:pt-4">
                <span className="igr:mr-auto igr:text-caption igr:text-muted-foreground">{current ? null : t('campaigns.gallery.pickFirst')}</span>
                <Button type="button" variant="ghost" onClick={onBack}>
                    {t('common.back')}
                </Button>
                {current ? (
                    <Button type="button" onClick={() => void keepEditing()} loading={busy === 'current'} disabled={busy !== null}>
                        {t('campaigns.gallery.continue')}
                        <ArrowRight />
                    </Button>
                ) : null}
            </div>

            <ConfirmDialog
                open={askReplace !== null}
                onOpenChange={(open) => !open && setAskReplace(null)}
                title={t('campaigns.gallery.replaceTitle')}
                description={kind === 'library' && current ? t('campaigns.gallery.replaceLibrary', { name: current.name }) : t('campaigns.gallery.replaceOwn')}
                confirmLabel={t('campaigns.gallery.replaceConfirm')}
                tone={kind === 'own' ? 'danger' : 'default'}
                onConfirm={() => askReplace && void run(askReplace)}
            />
            <ConfirmDialog
                open={askChannel !== null}
                onOpenChange={(open) => !open && setAskChannel(null)}
                title={t('campaigns.gallery.channelTitle', { channel: askChannel ? t(`campaigns.channel.${askChannel}`) : '' })}
                description={t('campaigns.gallery.channelHelp', { current: t(`campaigns.channel.${campaign.channel}`), channel: askChannel ? t(`campaigns.channel.${askChannel}`) : '' })}
                confirmLabel={t('campaigns.gallery.channelConfirm')}
                tone="danger"
                loading={actions.update.isPending}
                onConfirm={() => askChannel && confirmChannel(askChannel)}
            />
        </div>
    );
}

/** El canal en tarjetas: cuántos aceptaron cada uno y si falta conectarlo. */
function ChannelPicker({
    campaign,
    options,
    value,
    onChange,
    disabled,
}: {
    campaign: CampaignDetail;
    options: CampaignOptions;
    value: CampaignChannel;
    onChange: (c: CampaignChannel) => void;
    disabled: boolean;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const reach = useAudienceReach(workspace.id, campaign.id);
    return (
        <fieldset>
            <legend className="igr:text-support igr:font-medium">{t('campaigns.content.channelQuestion')}</legend>
            <div className="igr:mt-2 igr:grid igr:gap-2 igr:sm:grid-cols-3">
                {CHANNELS.map((c) => {
                    const Icon = CHANNEL_ICON[c];
                    const on = options.active_channels.includes(c);
                    const row = reach.data?.by_channel?.[c];
                    return (
                        <label
                            key={c}
                            className={cn(
                                'igr:flex igr:cursor-pointer igr:flex-col igr:gap-1 igr:rounded-lg igr:border igr:p-3 igr:transition-colors igr:has-[:focus-visible]:ring-2 igr:has-[:focus-visible]:ring-ring',
                                value === c ? 'igr:border-primary/60 igr:bg-brand-soft/50' : 'igr:hover:bg-accent/50',
                            )}
                        >
                            <input type="radio" name="channel" className="igr:sr-only" checked={value === c} onChange={() => onChange(c)} disabled={disabled} />
                            <span className="igr:flex igr:items-center igr:gap-2 igr:text-support igr:font-semibold">
                                <Icon className="igr:size-4" aria-hidden />
                                {t(`campaigns.channel.${c}`)}
                            </span>
                            <span className="igr:text-caption igr:tabular-nums igr:text-foreground">
                                {row ? t('campaigns.content.reach', { count: row.consented, n: formatNumber(row.consented, workspace.locale) }) : '…'}
                            </span>
                            <span className="igr:text-caption igr:text-muted-foreground">{t(`campaigns.channelHelp.${c}`)}</span>
                            {!on ? (
                                <Badge variant="outline" className="igr:mt-1 igr:self-start">
                                    {options.marketing_blocked?.includes(c) ? t('campaigns.wizard.channelUnofficial') : t('campaigns.wizard.channelMissing')}
                                </Badge>
                            ) : null}
                        </label>
                    );
                })}
            </div>
        </fieldset>
    );
}

/** El mensaje que ya tiene la versión, destacado, con «Seguir editando». */
function CurrentMessage({ message, channel, loading, disabled, onContinue }: { message: CampaignMessage; channel: CampaignChannel; loading: boolean; disabled: boolean; onContinue: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const examples = useVariableExamples(workspace.id);
    const detail = useTemplate(workspace.id, message.id);
    const summary: TemplateSummary | null = detail.data ? { ...detail.data, preview: detail.data.preview ?? (channel === 'email' ? detail.data.preheader : detail.data.body_text) } : null;
    return (
        <Card className="igr:flex igr:flex-col igr:overflow-hidden igr:border-primary/50 igr:ring-1 igr:ring-primary/15 igr:sm:flex-row">
            <div className="igr:shrink-0 igr:border-b igr:sm:w-72 igr:sm:border-b-0 igr:sm:border-r">
                {summary ? <TemplateThumb tpl={summary} examples={examples} height={channel === 'email' ? 176 : 150} /> : <Skeleton className="igr:h-[150px] igr:rounded-none" />}
            </div>
            <div className="igr:flex igr:min-w-0 igr:flex-1 igr:flex-col igr:gap-1.5 igr:p-4">
                <p className="igr:inline-flex igr:items-center igr:gap-1.5 igr:text-caption igr:font-semibold igr:text-primary">
                    <Check className="igr:size-3.5" aria-hidden />
                    {t('campaigns.gallery.current')}
                </p>
                <h3 className="igr:truncate igr:font-semibold igr:text-foreground">{message.name}</h3>
                <p className="igr:text-support igr:text-muted-foreground">{message.owned ? t('campaigns.gallery.currentOwned') : t('campaigns.gallery.currentLibrary')}</p>
                {message.updated_at ? <p className="igr:text-caption igr:text-muted-foreground">{t('campaigns.gallery.updated', { when: formatRelative(message.updated_at, workspace.locale) })}</p> : null}
                <div className="igr:mt-auto igr:pt-2">
                    <Button type="button" onClick={onContinue} loading={loading} disabled={disabled || loading}>
                        <PenLine />
                        {t('campaigns.gallery.keepEditing')}
                    </Button>
                </div>
            </div>
        </Card>
    );
}

/** «Tus plantillas» y «Diseños listos» con «En blanco» siempre primero. */
function Gallery({ channel, canManage, busy, onPick }: { channel: CampaignChannel; canManage: boolean; busy: string | null; onPick: (from: MessageStart, key: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const examples = useVariableExamples(workspace.id);
    const library = useTemplates(workspace.id, { channel });
    const gallery = useGallery(workspace.id, channel === 'sms' ? {} : { channel }, channel !== 'sms');
    const [tab, setTab] = useState<Tab | null>(null);
    const [q, setQ] = useState('');
    const [limit, setLimit] = useState(LIBRARY_PAGE);
    const [previewTpl, setPreviewTpl] = useState<TemplateSummary | null>(null);
    const [previewDesign, setPreviewDesign] = useState<GalleryEntry | null>(null);
    const textOnly = library.data?.meta?.whatsapp_text_only ?? false;
    const connected = library.data?.meta?.whatsapp_connected ?? false;
    const mine = libraryChoices(library.data?.data ?? [], { channel, textOnly, q });
    const designs = designChoices(gallery.data?.data ?? [], channel, q);
    const allMine = libraryChoices(library.data?.data ?? [], { channel, textOnly });
    const allDesigns = designChoices(gallery.data?.data ?? [], channel);
    const withDesigns = channel !== 'sms';
    const loading = library.isPending || (withDesigns && gallery.isPending);
    // Sin plantillas propias, se abre en «Diseños listos».
    const shown: Tab = !withDesigns ? 'mine' : (tab ?? (allMine.length > 0 || allDesigns.length === 0 ? 'mine' : 'designs'));
    const list = shown === 'mine' ? mine : designs;
    const visible = list.slice(0, limit);
    const disabled = !canManage || busy !== null;
    const blank = channel === 'whatsapp' ? { title: t('campaigns.gallery.blankWa'), help: t('campaigns.gallery.blankWaHelp') } : { title: t('campaigns.gallery.blank'), help: t('campaigns.gallery.blankHelp') };

    const changeTab = (next: Tab) => {
        setTab(next);
        setLimit(LIBRARY_PAGE);
    };

    return (
        <div className="igr:space-y-4">
            <div className="igr:flex igr:flex-col igr:gap-3 igr:sm:flex-row igr:sm:items-center igr:sm:justify-between">
                {withDesigns ? (
                    <SegmentedControl<Tab>
                        label={t('campaigns.gallery.tabsLabel')}
                        value={shown}
                        onChange={changeTab}
                        options={[
                            { value: 'mine', label: t('campaigns.gallery.tabMine', { n: formatNumber(allMine.length, workspace.locale) }) },
                            { value: 'designs', label: t('campaigns.gallery.tabDesigns', { n: formatNumber(allDesigns.length, workspace.locale) }) },
                        ]}
                    />
                ) : (
                    <h3 className="igr:text-support igr:font-semibold">{t('campaigns.gallery.mineTitle')}</h3>
                )}
                <div className="igr:relative igr:w-full igr:sm:w-72">
                    <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-2.5 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                    <Input
                        type="search"
                        value={q}
                        onChange={(e) => {
                            setQ(e.target.value);
                            setLimit(LIBRARY_PAGE);
                        }}
                        placeholder={t('campaigns.gallery.search')}
                        aria-label={t('campaigns.gallery.search')}
                        className="igr:pl-8"
                    />
                </div>
            </div>

            <ul className="igr:grid igr:gap-3 igr:sm:grid-cols-2 igr:lg:grid-cols-3 igr:2xl:grid-cols-4" aria-busy={loading || undefined}>
                <li>
                    <button
                        type="button"
                        onClick={() => onPick({ from: 'blank' }, 'blank')}
                        disabled={disabled}
                        className="igr:group igr:flex igr:h-full igr:min-h-56 igr:w-full igr:flex-col igr:items-center igr:justify-center igr:gap-2.5 igr:rounded-xl igr:border-2 igr:border-dashed igr:bg-card/60 igr:p-6 igr:text-center igr:transition-colors igr:hover:border-primary/50 igr:hover:bg-brand-soft/40 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:disabled:cursor-not-allowed igr:disabled:opacity-60"
                    >
                        <span className="igr:flex igr:size-11 igr:items-center igr:justify-center igr:rounded-full igr:bg-brand-soft igr:text-primary igr:transition-transform igr:group-hover:scale-105" aria-hidden>
                            {busy === 'blank' ? <Loader2 className="igr:size-5 igr:animate-spin" /> : <Plus className="igr:size-5" />}
                        </span>
                        <span className="igr:font-semibold igr:text-foreground">{blank.title}</span>
                        <span className="igr:max-w-[26ch] igr:text-support igr:text-muted-foreground">{blank.help}</span>
                    </button>
                </li>
                {loading
                    ? Array.from({ length: 3 }, (_, i) => (
                          <li key={i}>
                              <Skeleton className="igr:h-64 igr:rounded-xl" />
                          </li>
                      ))
                    : null}
                {!loading && shown === 'mine'
                    ? (visible as TemplateSummary[]).map((tpl) => (
                          <li key={tpl.id}>
                              <PickCard
                                  thumb={<TemplateThumb tpl={tpl} examples={examples} height={tpl.channel === 'email' ? 168 : 136} />}
                                  name={tpl.name}
                                  meta={
                                      tpl.channel === 'whatsapp' ? (
                                          <WaStatusText template={tpl} connected={connected} textOnly={textOnly} />
                                      ) : (
                                          <span className="igr:text-caption igr:text-muted-foreground">{t('campaigns.gallery.updated', { when: formatRelative(tpl.updated_at, workspace.locale) })}</span>
                                      )
                                  }
                                  loading={busy === tpl.id}
                                  disabled={disabled}
                                  onPreview={() => setPreviewTpl(tpl)}
                                  onUse={() => onPick({ from: 'template', template_id: tpl.id }, tpl.id)}
                              />
                          </li>
                      ))
                    : null}
                {!loading && shown === 'designs'
                    ? (visible as GalleryEntry[]).map((entry) => (
                          <li key={entry.key}>
                              <PickCard
                                  thumb={<GalleryThumb entry={entry} height={entry.channel === 'email' ? 168 : 136} />}
                                  name={entry.name}
                                  meta={<span className="igr:line-clamp-2 igr:text-caption igr:text-muted-foreground">{entry.description}</span>}
                                  loading={busy === entry.key}
                                  disabled={disabled}
                                  onPreview={() => setPreviewDesign(entry)}
                                  onUse={() => onPick({ from: 'design', key: entry.key }, entry.key)}
                              />
                          </li>
                      ))
                    : null}
                {!loading && list.length === 0 ? (
                    <li className="igr:flex igr:min-h-56 igr:flex-col igr:items-center igr:justify-center igr:gap-3 igr:rounded-xl igr:border igr:border-dashed igr:p-6 igr:text-center igr:sm:col-span-1 igr:lg:col-span-2">
                        <p className="igr:max-w-sm igr:text-support igr:text-muted-foreground">
                            {q.trim() !== ''
                                ? t('campaigns.gallery.noMatches', { q: q.trim() })
                                : shown === 'mine'
                                  ? t('campaigns.gallery.noMine', { channel: t(`campaigns.channel.${channel}`) })
                                  : t('campaigns.gallery.noDesigns')}
                        </p>
                        {q.trim() === '' && shown === 'mine' && withDesigns && allDesigns.length > 0 ? (
                            <Button type="button" size="sm" variant="outline" onClick={() => changeTab('designs')}>
                                {t('campaigns.gallery.seeDesigns')}
                            </Button>
                        ) : null}
                    </li>
                ) : null}
            </ul>
            {library.isError ? <FieldError message={errorMessage(library.error, t)} /> : null}

            {!loading && list.length > visible.length ? (
                <div className="igr:flex igr:justify-center">
                    <Button type="button" variant="outline" onClick={() => setLimit((n) => n + LIBRARY_PAGE)}>
                        {t('campaigns.gallery.showMore', { n: formatNumber(list.length - visible.length, workspace.locale) })}
                    </Button>
                </div>
            ) : null}

            <LibraryPreviewDialog
                template={previewTpl}
                canUse={!disabled}
                onClose={() => setPreviewTpl(null)}
                onUse={(tpl) => {
                    setPreviewTpl(null);
                    onPick({ from: 'template', template_id: tpl.id }, tpl.id);
                }}
            />
            <GalleryPreviewDialog
                entry={previewDesign}
                onClose={() => setPreviewDesign(null)}
                footer={(entry) => (
                    <>
                        <Button type="button" variant="ghost" onClick={() => setPreviewDesign(null)}>
                            {t('common.close')}
                        </Button>
                        {!disabled ? (
                            <Button
                                type="button"
                                onClick={() => {
                                    setPreviewDesign(null);
                                    onPick({ from: 'design', key: entry.key }, entry.key);
                                }}
                            >
                                {t('campaigns.gallery.useDesign')}
                            </Button>
                        ) : null}
                    </>
                )}
            />
        </div>
    );
}

/** Una tarjeta de la galería: la miniatura (se abre en grande), el nombre, una línea de estado, «Usar» y «Ver». */
function PickCard({
    thumb,
    name,
    meta,
    loading,
    disabled,
    onPreview,
    onUse,
}: {
    thumb: React.ReactNode;
    name: string;
    meta: React.ReactNode;
    loading: boolean;
    disabled: boolean;
    onPreview: () => void;
    onUse: () => void;
}) {
    const { t } = useTranslation();
    return (
        <Card className="igr:flex igr:h-full igr:flex-col igr:overflow-hidden igr:transition-colors igr:hover:border-primary/40">
            <button
                type="button"
                onClick={onPreview}
                aria-label={t('campaigns.gallery.previewNamed', { name })}
                className="igr:group igr:relative igr:block igr:w-full igr:overflow-hidden igr:border-b igr:text-left igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:ring-inset"
            >
                {thumb}
                <span className="igr:absolute igr:inset-0 igr:grid igr:place-items-center igr:bg-slate-950/0 igr:opacity-0 igr:transition igr:group-hover:bg-slate-950/25 igr:group-hover:opacity-100 igr:group-focus-visible:opacity-100" aria-hidden>
                    <span className="igr:inline-flex igr:items-center igr:gap-1.5 igr:rounded-full igr:bg-white igr:px-3 igr:py-1.5 igr:text-support igr:font-medium igr:text-slate-900 igr:shadow">
                        <Eye className="igr:size-4" />
                        {t('campaigns.gallery.preview')}
                    </span>
                </span>
            </button>
            <div className="igr:flex igr:flex-1 igr:flex-col igr:gap-1 igr:p-3">
                <h4 className="igr:truncate igr:font-medium igr:text-foreground" title={name}>
                    {name}
                </h4>
                <div className="igr:min-h-5">{meta}</div>
                <div className="igr:mt-auto igr:flex igr:items-center igr:gap-2 igr:pt-2">
                    <Button type="button" size="sm" onClick={onUse} loading={loading} disabled={disabled} aria-label={t('campaigns.gallery.useNamed', { name })}>
                        {t('campaigns.gallery.use')}
                    </Button>
                    <Button type="button" size="sm" variant="ghost" onClick={onPreview}>
                        <Eye />
                        {t('campaigns.gallery.preview')}
                    </Button>
                </div>
            </div>
        </Card>
    );
}

/** Una de «Tus plantillas» en grande, como le llega a la persona, con «Usar esta plantilla». */
function LibraryPreviewDialog({ template, canUse, onClose, onUse }: { template: TemplateSummary | null; canUse: boolean; onClose: () => void; onUse: (tpl: TemplateSummary) => void }) {
    const { t } = useTranslation();
    return (
        <Dialog open={template !== null} onOpenChange={(o) => !o && onClose()}>
            <DialogContent className={template?.channel === 'email' ? 'igr:max-w-3xl' : 'igr:max-w-lg'}>
                <DialogHeader>
                    <DialogTitle>{template?.name}</DialogTitle>
                    <DialogDescription>{t('campaigns.gallery.previewHelp')}</DialogDescription>
                </DialogHeader>
                {template ? <TemplatePreview templateId={template.id} channel={template.channel} /> : null}
                <DialogFooter>
                    <Button type="button" variant="ghost" onClick={onClose}>
                        {t('common.close')}
                    </Button>
                    {template && canUse ? (
                        <Button type="button" onClick={() => onUse(template)}>
                            {t('campaigns.gallery.useTemplate')}
                        </Button>
                    ) : null}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
