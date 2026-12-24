import { CalendarClock, ClipboardCheck, Copy, Mail, MessageCircle, MessageSquareText, Smartphone, UserMinus, Users } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { ErrorState, FieldError, PageHeader } from '@/components/ui/misc';
import { AutoBreadcrumbs } from '@/components/ui/page-header';
import { Skeleton } from '@/components/ui/skeleton';
import { useCommercialCalendar } from '@/features/calendar/api';
import { MomentTile } from '@/features/calendar/MomentTile';
import { errorMessage } from '@/features/contacts/errors';
import { CreateWithAiButton } from '@/features/copilot/CopilotDialog';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatDate } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { useBasicCampaigns, useCampaignActions, useCampaignOptions, useCreateCampaign } from './api';
import { defaultChannel } from './CampaignsPage';
import type { CampaignChannel, CampaignOptions, CampaignSummary } from './types';

const CHANNELS: { value: CampaignChannel; icon: typeof Mail }[] = [
    { value: 'whatsapp', icon: MessageCircle },
    { value: 'email', icon: Mail },
    { value: 'sms', icon: Smartphone },
];

const NEXT = [
    { key: 'audience', icon: Users },
    { key: 'content', icon: MessageSquareText },
    { key: 'schedule', icon: CalendarClock },
    { key: 'review', icon: ClipboardCheck },
] as const;

/** El canal pedido en la dirección (`?canal=`), si es uno válido. */
export function channelParam(value: string | null): CampaignChannel | null {
    return value === 'whatsapp' || value === 'email' || value === 'sms' ? value : null;
}

/**
 * Nueva campaña (0.61.0, modulos.md M10): `campanas/nueva[?canal=&nombre=&sin=]`; `sin` (0.94.0) es un grupo que queda por fuera. El nombre y el canal, con qué canales
 * están conectados, lo que sigue en el asistente y por dónde empezar si no quiere hacerlo en blanco (la próxima fecha
 * para vender, repetir una que ya envió o la IA). Al crearla sigue en el asistente con «¿A quién?». Antes era un
 * diálogo que solo pedía el nombre, y la dirección `campanas/nueva` caía en el reporte de una campaña inexistente.
 */
export function NewCampaignPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canManage = useCan('manageMarketing');
    const options = useCampaignOptions(workspace.id);

    if (blockedByError(options)) {
        return (
            <>
                <AutoBreadcrumbs />
                <ErrorState error={options.error} onRetry={() => void options.refetch()} />
            </>
        );
    }
    return (
        <>
            <StaleLine query={options} />
            <AutoBreadcrumbs />
            <PageHeader title={t('campaigns.new')} description={t('campaigns.start.description')} breadcrumb={false} />
            {!canManage ? (
                <Card className="igr:p-6 igr:text-support igr:text-muted-foreground">{t('campaigns.start.noPermission')}</Card>
            ) : options.isPending ? (
                <div className="igr:grid igr:gap-6 igr:lg:grid-cols-[minmax(0,1fr)_380px]">
                    <Skeleton className="igr:h-[420px] igr:rounded-xl" />
                    <Skeleton className="igr:h-[420px] igr:rounded-xl" />
                </div>
            ) : (
                <div className="igr:grid igr:gap-6 igr:lg:grid-cols-[minmax(0,1fr)_380px] igr:lg:items-start">
                    <NewCampaignForm active={options.data.active_channels} segments={options.data.segments} />
                    <StartingPoints />
                </div>
            )}
        </>
    );
}

function NewCampaignForm({ active, segments }: { active: CampaignChannel[]; segments: CampaignOptions['segments'] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const [params] = useSearchParams();
    const create = useCreateCampaign(workspace.id);
    const [name, setName] = useState(() => params.get('nombre') ?? '');
    const [channel, setChannel] = useState<CampaignChannel>(() => channelParam(params.get('canal')) ?? defaultChannel(active));
    const without = segments.find((s) => s.id === params.get('sin'));

    return (
        <Card className="igr:overflow-hidden">
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    create.mutate({ name: name.trim(), channel, ...(without ? { segments_exclude: [without.id] } : {}) }, { onSuccess: (c) => void navigate(`/w/${workspace.id}/campanas/${c.id}/editar`) });
                }}
            >
                <div className="igr:space-y-6 igr:p-5 igr:sm:p-6">
                    <div>
                        <Label htmlFor="cmp-name" className="igr:text-support igr:font-semibold">
                            {t('campaigns.start.nameLabel')}
                        </Label>
                        <Input
                            id="cmp-name"
                            className="igr:mt-1.5 igr:h-11 igr:text-base"
                            value={name}
                            maxLength={160}
                            required
                            autoFocus
                            onChange={(e) => setName(e.target.value)}
                            placeholder={t('campaigns.fields.namePlaceholder')}
                        />
                        <p className="igr:mt-1.5 igr:text-caption igr:text-muted-foreground">{t('campaigns.start.nameHelp')}</p>
                    </div>
                    <fieldset className="igr:@container">
                        <legend className="igr:text-support igr:font-semibold">{t('campaigns.start.channelLabel')}</legend>
                        <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">{t('campaigns.start.channelHelp')}</p>
                        <div className="igr:mt-3 igr:grid igr:gap-3 igr:@2xl:grid-cols-3">
                            {CHANNELS.map((c) => {
                                const connected = active.includes(c.value);
                                return (
                                    <ChoiceCard
                                        key={c.value}
                                        name="channel"
                                        value={c.value}
                                        checked={channel === c.value}
                                        onChange={() => setChannel(c.value)}
                                        icon={c.icon}
                                        tone={c.value === 'whatsapp' ? 'emerald' : c.value === 'email' ? 'sky' : 'violet'}
                                        title={t(`campaigns.channel.${c.value}`)}
                                        description={t(`campaigns.start.channel.${c.value}`)}
                                        badge={connected ? undefined : <Badge variant="outline">{t('campaigns.start.notConnected')}</Badge>}
                                    />
                                );
                            })}
                        </div>
                        {!active.includes(channel) ? (
                            <p className="igr:mt-2 igr:text-caption igr:text-muted-foreground">
                                {t('campaigns.start.notConnectedHelp')}{' '}
                                <Link to={`/w/${workspace.id}/conexiones`} className="igr:font-medium igr:text-primary igr:hover:underline">
                                    {t('campaigns.start.connect')}
                                </Link>
                            </p>
                        ) : null}
                    </fieldset>
                    {without ? (
                        <p className="igr:flex igr:items-start igr:gap-2 igr:rounded-lg igr:bg-muted/60 igr:px-3 igr:py-2.5 igr:text-support">
                            <UserMinus className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                            <span className="igr:min-w-0">
                                {t('savings.without.label')} <strong className="igr:font-medium igr:break-words">{without.name}</strong>. <span className="igr:text-muted-foreground">{t('savings.without.help')}</span>
                            </span>
                        </p>
                    ) : null}
                    <FieldError message={create.isError ? errorMessage(create.error, t) : undefined} />
                </div>
                <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-end igr:gap-2 igr:border-t igr:bg-muted/20 igr:px-5 igr:py-3 igr:sm:px-6">
                    <Button asChild variant="ghost">
                        <Link to={`/w/${workspace.id}/campanas`}>{t('common.cancel')}</Link>
                    </Button>
                    <Button type="submit" loading={create.isPending} disabled={name.trim() === ''}>
                        {t('campaigns.start.submit')}
                    </Button>
                </div>
            </form>
        </Card>
    );
}

function StartingPoints() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const calendar = useCommercialCalendar(workspace.id, 120);
    const campaigns = useBasicCampaigns(workspace.id, { group: 'sent', perPage: 3 });
    const recent = campaigns.data?.data ?? [];
    const moments = calendar.data?.data.filter((m) => m.campaign_id === null).slice(0, 2) ?? [];

    return (
        <aside className="igr:space-y-4 igr:lg:sticky igr:lg:top-4" aria-label={t('campaigns.start.asideLabel')}>
            <Card className="igr:p-5">
                <h2 className="igr:text-support igr:font-semibold">{t('campaigns.start.nextTitle')}</h2>
                <ol className="igr:mt-3 igr:space-y-3">
                    {NEXT.map((s, i) => (
                        <li key={s.key} className="igr:flex igr:gap-3">
                            <span className="igr:relative igr:flex igr:flex-col igr:items-center">
                                <span className="igr:grid igr:size-7 igr:shrink-0 igr:place-items-center igr:rounded-full igr:border igr:bg-card igr:text-muted-foreground">
                                    <s.icon className="igr:size-3.5" aria-hidden />
                                </span>
                                {i < NEXT.length - 1 ? <span className="igr:mt-1 igr:h-full igr:w-px igr:bg-border" aria-hidden /> : null}
                            </span>
                            <span className="igr:min-w-0 igr:pb-1">
                                <span className="igr:block igr:text-support igr:font-medium">{t(`campaigns.wizard.step.${s.key}`)}</span>
                                <span className="igr:block igr:text-caption igr:text-muted-foreground">{t(`campaigns.start.next.${s.key}`)}</span>
                            </span>
                        </li>
                    ))}
                </ol>
            </Card>
            {moments.length > 0 || calendar.isPending ? (
                <section className="igr:space-y-2">
                    <h2 className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('campaigns.start.fromMoment')}</h2>
                    {calendar.isPending ? <Skeleton className="igr:h-[74px] igr:rounded-xl" /> : moments.map((m) => <MomentTile key={`${m.key}-${m.year}`} moment={m} />)}
                </section>
            ) : null}
            {recent.length > 0 ? (
                <section className="igr:space-y-2">
                    <h2 className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('campaigns.start.repeat')}</h2>
                    <Card className="igr:divide-y">
                        {recent.map((c) => (
                            <RepeatRow key={c.id} campaign={c} />
                        ))}
                    </Card>
                </section>
            ) : null}
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:rounded-xl igr:border igr:border-dashed igr:p-3 igr:text-support igr:text-muted-foreground">
                <span className="igr:flex-1">{t('campaigns.start.ai')}</span>
                <CreateWithAiButton kind="campaign" />
            </div>
        </aside>
    );
}

function RepeatRow({ campaign: c }: { campaign: CampaignSummary }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const actions = useCampaignActions(workspace.id, c.id);
    return (
        <div className="igr:flex igr:items-center igr:gap-3 igr:p-3">
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:truncate igr:text-support igr:font-medium">{c.name}</p>
                <p className="igr:text-caption igr:text-muted-foreground">
                    {t(`campaigns.channel.${c.channel}`)} · {formatDate(c.started_at, workspace.locale, workspace.timezone)}
                </p>
            </div>
            <Button
                size="sm"
                variant="outline"
                loading={actions.duplicate.isPending}
                aria-label={t('campaigns.actions.duplicateNamed', { name: c.name })}
                onClick={() =>
                    actions.duplicate.mutate(undefined, {
                        onSuccess: (copy) => void navigate(`/w/${workspace.id}/campanas/${copy.id}/editar`),
                        onError: (e) => toast.error(errorMessage(e, t)),
                    })
                }
            >
                <Copy />
                {t('campaigns.start.repeatAction')}
            </Button>
        </div>
    );
}
