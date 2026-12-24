import { Info, ShieldCheck } from 'lucide-react';
import { type ReactNode, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Callout } from '@/components/ui/callout';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { TemplatePreview } from '@/features/templates/editor/TemplatePreview';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { useAudienceReach, useCampaignActions, useSendWindow } from './api';
import { CHANNEL_ICON } from './labels';
import { messageSummaryName } from './message';
import { usePace, usePacePreview } from './pace/api';
import { hoursProblem, type Pace, samePace } from './pace/pace';
import { PaceField } from './pace/PaceField';
import { DeadlineField, deadlineProblem } from './SendLimits';
import { describeWindow, type WindowSentence } from './sendWindow';
import { useStepGuard } from './stepGuard';
import { isoToWall, wallToIso } from './time';
import { messageTemplateId } from './wizard';
import { RadioRow, StepActions, StepButtons, type StepProps } from './WizardParts';
import type { CampaignDetail, CampaignOptions, SendMode } from './types';

/*
 * «¿Cuándo?»: al aprobar, en una fecha, al ritmo del equipo (0.93.0), a la hora de cada persona o a su mejor hora, con la ventana legal en
 * palabras. El ritmo no es otra hora de salida: empieza al aprobar o en una fecha y, de ahí, sale por tandas.
 */

type Choice = SendMode | 'pace';
const CHOICES: Choice[] = ['now', 'scheduled', 'pace', 'contact_timezone', 'best_time'];

/** La explicación de la ventana legal en palabras, a partir de `describeWindow`. */
export function WindowExplanation({ sentence }: { sentence: WindowSentence }) {
    const { t } = useTranslation();
    return (
        <Callout tone={sentence.moved ? 'warning' : 'success'} icon={ShieldCheck} title={t(sentence.titleKey, sentence.titleVars)}>
            {sentence.because.length > 0 ? <p>{t('campaigns.window.because', { reasons: sentence.because.join(' ') })}</p> : null}
            {sentence.perContact ? <p className="igr:mt-1">{t('campaigns.window.perContact')}</p> : null}
        </Callout>
    );
}

export function ScheduleStep({ campaign, options, canManage, guard, moving, onLeave }: StepProps) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const update = useCampaignActions(workspace.id, campaign.id).update;
    const [mode, setMode] = useState<SendMode>(campaign.send_mode);
    const [paced, setPaced] = useState(Boolean(campaign.pace));
    const [picked, setPicked] = useState<Pace | null>(campaign.pace ?? null);
    const paceView = usePace(workspace.id, campaign.id, { enabled: paced });
    // Lo que la persona eligió o, mientras no toque nada, lo que se propone con las cifras del negocio.
    const pace = picked ?? paceView.data?.proposal.pace ?? null;
    const choice: Choice = paced ? 'pace' : mode;
    const choose = (next: Choice) => {
        setPaced(next === 'pace');
        if (next !== 'pace') setMode(next);
        else if (mode !== 'now' && mode !== 'scheduled') setMode('scheduled');
    };
    const [wall, setWall] = useState(isoToWall(campaign.send_at, workspace.timezone));
    const [limited, setLimited] = useState(Boolean(campaign.send_until));
    const [untilWall, setUntilWall] = useState(isoToWall(campaign.send_until, workspace.timezone));
    const [asked, setAsked] = useState(false);
    const at = useRef<HTMLInputElement>(null);
    const sendAt = mode === 'now' ? null : wallToIso(wall, workspace.timezone);
    const sendUntil = limited ? wallToIso(untilWall, workspace.timezone) : null;
    const untilProblem = limited ? deadlineProblem(sendUntil, sendAt, untilWall !== '') : null;
    const invalidAt = mode !== 'now' && sendAt === null;
    const invalid = invalidAt || untilProblem !== null || (paced && (pace === null || hoursProblem(pace.hours)));
    const paceChanged = paced ? !samePace(pace, campaign.pace) : Boolean(campaign.pace);
    const changed =
        paceChanged ||
        mode !== campaign.send_mode ||
        (mode !== 'now' && wall !== isoToWall(campaign.send_at, workspace.timezone)) ||
        limited !== Boolean(campaign.send_until) ||
        (limited && untilWall !== isoToWall(campaign.send_until, workspace.timezone));

    useStepGuard(guard, {
        dirty: canManage && changed,
        save: async () => {
            setAsked(true);
            if (invalid) {
                // El campo puede quedar fuera de la vista en el celular: se lleva hasta él.
                (invalidAt ? at.current : document.getElementById('send-until'))?.focus();
                return false;
            }
            await update.mutateAsync({ send_mode: mode, send_at: sendAt, send_until: sendUntil, ...(paceChanged ? { pace: paced ? pace : null } : {}) });
            return true;
        },
    });

    const [debounced, setDebounced] = useState<string | null>(sendAt);
    useEffect(() => {
        const id = window.setTimeout(() => setDebounced(sendAt), 300);
        return () => window.clearTimeout(id);
    }, [sendAt]);
    const window_ = useSendWindow(workspace.id, mode, mode === 'now' ? null : debounced, !invalidAt);
    const sentence = window_.data ? describeWindow(t, window_.data, workspace.locale, mode) : null;
    const preview = usePacePreview(
        workspace.id,
        campaign.id,
        paced && pace !== null && !hoursProblem(pace.hours) && !invalidAt ? { pace, send_mode: mode, send_at: sendAt, send_until: untilProblem === null ? sendUntil : null } : null,
    );
    const chats = campaign.channel === 'whatsapp';
    const when = (
        <div className="igr:max-w-xs">
            <Label htmlFor="send-at">{choice === 'best_time' ? t('campaigns.schedule.day') : t('campaigns.schedule.at')}</Label>
            <Input
                id="send-at"
                ref={at}
                type="datetime-local"
                className="igr:mt-1"
                value={wall}
                onChange={(e) => setWall(e.target.value)}
                disabled={!canManage}
                aria-invalid={asked && invalidAt}
                aria-describedby="send-at-help"
            />
            <FieldError message={asked && invalidAt ? t('campaigns.schedule.atMissing') : undefined} />
            <p id="send-at-help" className="igr:mt-1 igr:text-caption igr:text-muted-foreground">
                {t('campaigns.schedule.timezone', { tz: workspace.timezone })}
            </p>
        </div>
    );

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                onLeave('review');
            }}
        >
            <div className="igr:grid igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_340px] igr:lg:items-start">
                <Card className="igr:overflow-hidden">
                    <CardHeading className="igr:grid-cols-1" title={t('campaigns.schedule.title')} description={t('campaigns.schedule.help')} />
                    <div role="radiogroup" aria-label={t('campaigns.schedule.title')} className={CARD_ROWS}>
                        {CHOICES.map((m) =>
                            m === 'pace' ? (
                                <RadioRow
                                    key={m}
                                    name="mode"
                                    checked={paced}
                                    onChange={() => choose(m)}
                                    disabled={!canManage}
                                    title={t(chats ? 'campaignPace.mode' : 'campaignPace.modeFixed')}
                                    help={t(chats ? 'campaignPace.modeHelp' : 'campaignPace.modeFixedHelp')}
                                >
                                    <div className="igr:space-y-5">
                                        <div className="igr:space-y-3">
                                            <p className="igr:text-support igr:font-medium">{t('campaignPace.start.label')}</p>
                                            <SegmentedControl
                                                value={mode === 'now' ? 'now' : 'scheduled'}
                                                onChange={(v) => (canManage ? setMode(v) : undefined)}
                                                label={t('campaignPace.start.label')}
                                                options={(['now', 'scheduled'] as const).map((v) => ({ value: v, label: t(`campaignPace.start.${v}`) }))}
                                            />
                                            {mode !== 'now' ? when : null}
                                        </div>
                                        {blockedByError(paceView) ? (
                                            <FieldError message={errorMessage(paceView.error, t)} />
                                        ) : pace === null || !paceView.data ? (
                                            <Skeleton className="igr:h-64 igr:rounded-xl" />
                                        ) : (
                                            <PaceField
                                                value={pace}
                                                onChange={setPicked}
                                                forecast={invalidAt ? null : preview.forecast}
                                                counting={preview.counting && !invalidAt}
                                                proposal={paceView.data.proposal}
                                                chats={paceView.data.chats}
                                                teamHours={paceView.data.team_hours}
                                                channel={campaign.channel}
                                                locale={workspace.locale}
                                                timezone={workspace.timezone}
                                                disabled={!canManage}
                                            />
                                        )}
                                    </div>
                                </RadioRow>
                            ) : (
                                <RadioRow key={m} name="mode" checked={choice === m} onChange={() => choose(m)} disabled={!canManage} title={t(`campaigns.schedule.mode.${m}`)} help={t(`campaigns.schedule.modeHelp.${m}`)}>
                                    {m !== 'now' ? when : null}
                                </RadioRow>
                            ),
                        )}
                    </div>
                    <div className="igr:space-y-5 igr:border-t igr:p-4 igr:sm:p-5">
                        {paced ? null : sentence ? (
                            <div aria-live="polite">
                                <WindowExplanation sentence={sentence} />
                            </div>
                        ) : !invalidAt ? (
                            <Skeleton className="igr:h-16 igr:rounded-xl" />
                        ) : null}
                        <DeadlineField enabled={limited} onToggle={setLimited} wall={untilWall} onChange={setUntilWall} problem={untilProblem === 'empty' && !asked ? null : untilProblem} disabled={!canManage} />
                        <p className="igr:flex igr:items-start igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                            <Info className="igr:mt-0.5 igr:size-3.5 igr:shrink-0" aria-hidden />
                            {t('campaigns.schedule.legal')}
                        </p>
                    </div>
                </Card>
                <ScheduleAside campaign={campaign} options={options} onLeave={onLeave} />
            </div>
            <StepActions>
                <StepButtons saving={moving === 'review'} canManage={canManage} disabled={moving !== null} onBack={() => onLeave('message')} />
            </StepActions>
        </form>
    );
}

/** La columna del paso «¿Cuándo?» (0.61.0): lo elegido en los pasos anteriores y cómo le llega el mensaje. */
function ScheduleAside({ campaign, options, onLeave }: { campaign: CampaignDetail; options: CampaignOptions; onLeave: StepProps['onLeave'] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const reach = useAudienceReach(workspace.id, campaign.id);
    const consented = reach.data?.by_channel?.[campaign.channel]?.consented;
    const previewId = messageTemplateId(campaign);
    const segmentNames = campaign.audience.all_contacts ? [t('campaigns.audience.all')] : campaign.audience.segments_include.map((id) => options.segments.find((s) => s.id === id)?.name ?? id);
    const Icon = CHANNEL_ICON[campaign.channel];

    return (
        <aside className="igr:space-y-4 igr:lg:sticky igr:lg:top-4" aria-label={t('campaigns.review.summary')}>
            <Card className="igr:overflow-hidden">
                <CardHeading title={t('campaigns.review.summary')} />
                <dl className={CARD_ROWS}>
                    <AsideRow label={t('campaigns.wizard.step.audience')} onEdit={() => onLeave('audience')}>
                        {segmentNames.join(', ') || '—'}
                        {consented !== undefined ? (
                            <span className="igr:block igr:text-caption igr:tabular-nums igr:text-muted-foreground">{t('campaigns.content.reach', { count: consented, n: formatNumber(consented, workspace.locale) })}</span>
                        ) : null}
                    </AsideRow>
                    <AsideRow label={t('campaigns.wizard.step.message')} onEdit={() => onLeave('message')}>
                        <span className="igr:inline-flex igr:items-start igr:gap-1.5">
                            <Icon className="igr:mt-[0.2em] igr:size-3.5 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                            <span>
                                {t(`campaigns.channel.${campaign.channel}`)} · {messageSummaryName(campaign) ?? '—'}
                                {campaign.is_ab ? ` · ${t('campaigns.list.ab')}` : ''}
                            </span>
                        </span>
                    </AsideRow>
                </dl>
            </Card>
            <section className="igr:space-y-2">
                <h2 className="igr:text-support igr:font-medium">{t('campaigns.content.previewTitle')}</h2>
                {previewId ? (
                    <TemplatePreview templateId={previewId} channel={campaign.channel} />
                ) : (
                    <p className="igr:grid igr:min-h-48 igr:place-items-center igr:rounded-xl igr:bg-muted/60 igr:p-4 igr:text-center igr:text-support igr:text-muted-foreground">{t('campaigns.content.previewEmpty')}</p>
                )}
            </section>
        </aside>
    );
}

function AsideRow({ label, onEdit, children }: { label: string; onEdit: () => void; children: ReactNode }) {
    const { t } = useTranslation();
    return (
        <div className="igr:px-4 igr:py-2.5 igr:text-support igr:sm:px-5">
            <dt className="igr:flex igr:items-center igr:justify-between igr:gap-2 igr:text-caption igr:font-medium igr:text-muted-foreground">
                {label}
                <button type="button" onClick={onEdit} className="igr:-my-1 igr:rounded-sm igr:py-1 igr:font-medium igr:text-primary igr:hover:underline igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none">
                    {t('campaigns.review.change')}
                    <span className="igr:sr-only">: {label}</span>
                </button>
            </dt>
            <dd className="igr:mt-0.5 igr:min-w-0 igr:text-foreground">{children}</dd>
        </div>
    );
}
