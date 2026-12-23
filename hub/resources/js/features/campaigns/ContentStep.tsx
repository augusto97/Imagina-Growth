import { ArrowRight, Check } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CARD_ROW, CARD_ROWS } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { type TemplateSummary, useTemplate, useVariableExamples } from '@/features/templates/api';
import { TemplateThumb } from '@/features/templates/Thumbs';
import { SendingNumber } from '@/features/templates/wa/SendingNumber';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatNumber, formatRelative } from '@/lib/format';
import { toast } from '@/stores/toast';
import { type CampaignPatch, useAudienceReach, useCampaignActions, useStartMessage } from './api';
import { CHANNEL_ICON } from './labels';
import { channelChangeLoses, messageOf, replaceKind } from './message';
import { MessageGallery } from './MessageGallery';
import { useStepGuard } from './stepGuard';
import type { WizardStep } from './wizard';
import { StepActions, type StepProps } from './WizardParts';
import type { CampaignChannel, CampaignDetail, CampaignMessage, CampaignOptions, MessageStart, VariantKey } from './types';

/*
 * «¿Qué les dices?» (0.62.0): una galería visual para elegir con qué empieza el mensaje de la versión: en blanco, una de
 * «Tus plantillas» o un «Diseño listo». Lo elegido se copia como mensaje propio de la campaña (no llena Plantillas) y se
 * edita en el paso siguiente, «Tu mensaje». El nombre y el canal ya se eligieron al crearla: quedan en una línea con
 * «Cambiar» (0.84.0, U28).
 */

const CHANNELS: CampaignChannel[] = ['whatsapp', 'email', 'sms'];

/** Lo que se eligió y espera confirmar «Reemplazar»: con qué empieza y la tarjeta que lo pidió (para su «cargando»). */
interface Choice {
    start: MessageStart;
    key: string;
}

export function ContentStep({
    campaign,
    options,
    canManage,
    guard,
    moving,
    variant,
    onLeave,
    onGo,
}: StepProps & {
    /** La versión cuyo mensaje se elige (`?variante=`); la «A» sin prueba A/B. */
    variant: VariantKey;
    /** Cambia de paso lo que ya se guardó: el mensaje de la versión ya existe. */
    onGo: (step: WizardStep, variant?: VariantKey | null) => void;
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
    const [editing, setEditing] = useState(nameMissing || !active);

    const basics: CampaignPatch = {
        ...(name.trim() !== campaign.name ? { name: name.trim() } : {}),
        ...(channel !== campaign.channel ? { channel } : {}),
        ...(channel === 'whatsapp' && number !== (campaign.channel_account_id ?? null) ? { channel_account_id: number } : {}),
    };
    const changed = Object.keys(basics).length > 0;

    /** El nombre, el canal y el número, si cambiaron, se guardan antes de crear el mensaje. `false`: falta el nombre. */
    const saveBasics = async (): Promise<boolean> => {
        if (nameMissing) {
            setNameTouched(true);
            document.getElementById('w-name')?.focus();
            return false;
        }
        if (changed) await actions.update.mutateAsync(basics);
        return true;
    };

    useStepGuard(guard, { dirty: canManage && changed, save: saveBasics });

    const run = async ({ start: from, key }: Choice) => {
        setAskReplace(null);
        setBusy(key);
        try {
            if (await saveBasics()) {
                await start.mutateAsync({ variant, ...from });
                onGo('message', variant);
                return;
            }
        } catch (error) {
            toast.error(errorMessage(error, t));
        }
        setBusy(null);
    };

    const pick = (from: MessageStart, key: string) => {
        if (!canManage || busy !== null) return;
        if (current) setAskReplace({ start: from, key });
        else void run({ start: from, key });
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
            <Card className="igr:overflow-hidden">
                <Basics
                    campaign={campaign}
                    options={options}
                    name={name}
                    onName={setName}
                    nameError={nameTouched && nameMissing}
                    onNameBlur={() => setNameTouched(true)}
                    channel={channel}
                    onChannel={chooseChannel}
                    editing={editing}
                    onEdit={() => setEditing(true)}
                    disabled={!canManage || busy !== null}
                    canManage={canManage}
                />
                {!active ? (
                    <div className="igr:border-t igr:p-3 igr:sm:px-5">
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
                    </div>
                ) : null}
                {channel === 'whatsapp' && ((options.whatsapp_numbers ?? []).length > 1 || number !== null) ? (
                    <SendingNumber
                        id="w-number"
                        className="igr:border-t igr:px-4 igr:py-3 igr:sm:px-5 igr:[&>select]:max-w-md"
                        numbers={options.whatsapp_numbers ?? []}
                        value={number}
                        onChange={setNumber}
                        disabled={!canManage || busy !== null}
                        templateId={current?.id ?? null}
                        canSubmit={canManage}
                    />
                ) : null}
            </Card>

            <section aria-labelledby="gallery-title" className="igr:space-y-4">
                {current ? <CurrentMessage message={current} channel={channel} /> : null}
                <div className="igr:min-w-0">
                    <h2 id="gallery-title" className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:text-section igr:font-semibold">
                        {current ? t('campaigns.gallery.titleReplace') : t('campaigns.gallery.title')}
                        {variant !== 'A' ? <Badge variant="brand">{t('campaigns.content.variant', { key: variant })}</Badge> : null}
                    </h2>
                    <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t('campaigns.gallery.help')}</p>
                </div>
                <MessageGallery key={channel} channel={channel} canManage={canManage} busy={busy} onPick={pick} />
            </section>

            <StepActions note={current ? undefined : t('campaigns.gallery.pickFirst')}>
                <Button type="button" variant="ghost" onClick={() => onLeave('audience')}>
                    {t('common.back')}
                </Button>
                {current ? (
                    <Button type="button" onClick={() => onLeave('message', variant)} loading={moving === 'message'} disabled={busy !== null || moving !== null}>
                        {t('campaigns.gallery.continue')}
                        <ArrowRight />
                    </Button>
                ) : null}
            </StepActions>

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

/** El nombre y el canal, que ya se eligieron al crear la campaña: una línea con «Cambiar», o los campos. */
function Basics({
    campaign,
    options,
    name,
    onName,
    nameError,
    onNameBlur,
    channel,
    onChannel,
    editing,
    onEdit,
    disabled,
    canManage,
}: {
    campaign: CampaignDetail;
    options: CampaignOptions;
    name: string;
    onName: (name: string) => void;
    nameError: boolean;
    onNameBlur: () => void;
    channel: CampaignChannel;
    onChannel: (c: CampaignChannel) => void;
    editing: boolean;
    onEdit: () => void;
    disabled: boolean;
    canManage: boolean;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const reach = useAudienceReach(workspace.id, campaign.id);
    const accepted = (c: CampaignChannel) => {
        const row = reach.data?.by_channel?.[c];
        return row ? t('campaigns.content.reach', { count: row.consented, n: formatNumber(row.consented, workspace.locale) }) : '…';
    };

    if (!editing) {
        const Icon = CHANNEL_ICON[channel];
        return (
            <div className={CARD_ROW}>
                <Icon className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                <div className="igr:min-w-0 igr:flex-1">
                    <p className="igr:truncate igr:text-body igr:font-medium">{name}</p>
                    <p className="igr:text-support igr:tabular-nums igr:text-muted-foreground">
                        {t(`campaigns.channel.${channel}`)} · {accepted(channel)}
                    </p>
                </div>
                {canManage ? (
                    <Button type="button" variant="ghost" size="sm" onClick={onEdit} aria-label={t('campaigns.content.changeBasics')}>
                        {t('campaigns.review.change')}
                    </Button>
                ) : null}
            </div>
        );
    }

    return (
        <>
            <div className="igr:p-4 igr:sm:p-5">
                <Label htmlFor="w-name">{t('campaigns.fields.name')}</Label>
                <Input
                    id="w-name"
                    className="igr:mt-1 igr:max-w-md"
                    value={name}
                    maxLength={160}
                    onChange={(e) => onName(e.target.value)}
                    onBlur={onNameBlur}
                    disabled={!canManage}
                    placeholder={t('campaigns.fields.namePlaceholder')}
                    aria-invalid={nameError}
                />
                <FieldError message={nameError ? t('campaigns.gallery.nameRequired') : undefined} />
            </div>
            <fieldset>
                <legend className="igr:px-4 igr:pb-2 igr:text-support igr:font-medium igr:sm:px-5">{t('campaigns.content.channelQuestion')}</legend>
                <div className={CARD_ROWS}>
                    {CHANNELS.map((c) => {
                        const Icon = CHANNEL_ICON[c];
                        const on = options.active_channels.includes(c);
                        return (
                            <label
                                key={c}
                                className={cn(
                                    'igr:flex igr:items-start igr:gap-3 igr:px-4 igr:py-3 igr:transition-colors igr:sm:px-5 igr:has-[:focus-visible]:ring-2 igr:has-[:focus-visible]:ring-ring igr:has-[:focus-visible]:ring-inset',
                                    disabled ? 'igr:cursor-default' : 'igr:cursor-pointer',
                                    channel === c ? 'igr:bg-brand-soft/50' : !disabled && 'igr:hover:bg-accent/60',
                                )}
                            >
                                <input type="radio" name="channel" className="igr:mt-[3px] igr:shrink-0" checked={channel === c} onChange={() => onChannel(c)} disabled={disabled} />
                                <span className="igr:min-w-0 igr:flex-1">
                                    <span className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1 igr:text-body igr:font-medium">
                                        <Icon className="igr:size-4 igr:text-muted-foreground" aria-hidden />
                                        {t(`campaigns.channel.${c}`)}
                                        {!on ? <Badge variant="outline">{options.marketing_blocked?.includes(c) ? t('campaigns.wizard.channelUnofficial') : t('campaigns.wizard.channelMissing')}</Badge> : null}
                                    </span>
                                    <span className="igr:block igr:text-support igr:text-muted-foreground">{t(`campaigns.channelHelp.${c}`)}</span>
                                </span>
                                <span className="igr:shrink-0 igr:text-right igr:text-support igr:tabular-nums igr:text-muted-foreground igr:max-sm:hidden">{accepted(c)}</span>
                            </label>
                        );
                    })}
                </div>
            </fieldset>
        </>
    );
}

/** El mensaje que ya tiene la versión, con su miniatura: «Seguir con este mensaje» está en la barra de abajo. */
function CurrentMessage({ message, channel }: { message: CampaignMessage; channel: CampaignChannel }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const examples = useVariableExamples(workspace.id);
    const detail = useTemplate(workspace.id, message.id);
    const summary: TemplateSummary | null = detail.data ? { ...detail.data, preview: detail.data.preview ?? (channel === 'email' ? detail.data.preheader : detail.data.body_text) } : null;
    return (
        <Card className="igr:flex igr:flex-col igr:overflow-hidden igr:sm:flex-row">
            <div className="igr:shrink-0 igr:border-b igr:sm:w-72 igr:sm:border-r igr:sm:border-b-0">
                {summary ? <TemplateThumb tpl={summary} examples={examples} height={channel === 'email' ? 176 : 150} /> : <Skeleton className="igr:h-[150px] igr:rounded-none" />}
            </div>
            <div className="igr:flex igr:min-w-0 igr:flex-1 igr:flex-col igr:justify-center igr:gap-1 igr:p-4 igr:sm:p-5">
                <p className="igr:inline-flex igr:items-center igr:gap-1.5 igr:text-support igr:font-medium igr:text-success">
                    <Check className="igr:size-4" aria-hidden />
                    {t('campaigns.gallery.current')}
                </p>
                <h2 className="igr:truncate igr:text-section igr:font-semibold igr:text-foreground">{message.name}</h2>
                <p className="igr:text-support igr:text-muted-foreground">
                    {message.owned ? t('campaigns.gallery.currentOwned') : t('campaigns.gallery.currentLibrary')}
                    {message.updated_at ? ` ${t('campaigns.gallery.updatedSentence', { when: formatRelative(message.updated_at, workspace.locale) })}` : ''}
                </p>
            </div>
        </Card>
    );
}
