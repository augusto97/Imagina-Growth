import { Clock3, Coins, FileWarning, Plus, Trash2 } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Select } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney, formatNumber } from '@/lib/format';
import { addStep, FOLLOW_MAX_STEPS, FOLLOW_WAITS, followUpGap, removeStep, setStep, stepRole, useFollowUpOverview, waitLabel } from './followUp';
import { StudioCard } from './Studio';
import type { AgentFollowUp, AgentSettings, FollowUpResults } from './types';

/*
 * «Seguimiento» (0.10.0; completo desde la 0.73.0, modulos.md M11): cuando el cliente deja de responder, el agente retoma
 * la conversación con varios mensajes en varios días. Se elige cuántos y cuánto esperar antes de cada uno, si también
 * sigue lo que dejó el equipo, si pide permiso para seguir después de un día y si usa otros canales o la plantilla que
 * cobra Meta. A la derecha, lo que logró en los últimos 30 días.
 */

const OPTIONS = ['team', 'best_hour', 'ask_permission', 'other_channels', 'paid_templates'] as const;
const RULES = ['stops', 'decides', 'daytime', 'window'] as const;

export function FollowUpSection({ s, set }: { s: AgentSettings; set: (patch: Partial<AgentSettings>) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const overview = useFollowUpOverview(workspace.id);
    const f = s.follow_up;
    const change = (next: AgentFollowUp) => set({ follow_up: next });
    const gap = followUpGap(f, overview.data?.channels);
    const results = overview.data?.results;

    return (
        <div className="igr:grid igr:items-start igr:gap-4 igr:xl:grid-cols-[minmax(0,1fr)_340px]">
            <div className="igr:space-y-4">
                <StudioCard>
                    <Switch checked={f.enabled} onCheckedChange={(enabled) => change({ ...f, enabled })} label={t('agent.studio.followUp.enable')} description={t('agent.studio.followUp.enableHelp')} />
                </StudioCard>
                {f.enabled ? (
                    <>
                        <StudioCard title={t('agent.studio.followUp.stepsTitle')} description={t('agent.studio.followUp.stepsHelp')}>
                            <StepsEditor f={f} onChange={change} />
                        </StudioCard>
                        <StudioCard title={t('agent.studio.followUp.optionsTitle')}>
                            <div className="igr:space-y-4">
                                {OPTIONS.map((key) => (
                                    <Switch
                                        key={key}
                                        size="sm"
                                        checked={f[key]}
                                        onCheckedChange={(on) => change({ ...f, [key]: on })}
                                        label={t(`agent.studio.followUp.options.${key}.label`)}
                                        description={t(`agent.studio.followUp.options.${key}.help`)}
                                    />
                                ))}
                            </div>
                            {gap === 'template' ? (
                                <Callout
                                    tone="warning"
                                    icon={FileWarning}
                                    className="igr:mt-4"
                                    action={
                                        <Button asChild size="sm" variant="outline">
                                            <Link to={`/w/${workspace.id}/plantillas?canal=whatsapp`}>{t('agent.studio.followUp.gap.action')}</Link>
                                        </Button>
                                    }
                                >
                                    {t('agent.studio.followUp.gap.template')}
                                </Callout>
                            ) : null}
                        </StudioCard>
                    </>
                ) : null}
            </div>
            <div className="igr:space-y-4">
                {results && results.sent > 0 ? <ResultsCard r={results} days={overview.data?.days ?? 30} /> : null}
                <StudioCard title={t('agent.studio.followUp.howTitle')}>
                    <ul className="igr:space-y-2 igr:text-support">
                        {RULES.map((k) => (
                            <li key={k} className="igr:flex igr:gap-2">
                                <span className="igr:mt-2 igr:size-1.5 igr:shrink-0 igr:rounded-full igr:bg-primary" aria-hidden />
                                {t(`agent.studio.followUp.rules.${k}`)}
                            </li>
                        ))}
                    </ul>
                    <p className="igr:mt-3 igr:flex igr:items-start igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                        <Coins className="igr:mt-0.5 igr:size-3.5 igr:shrink-0" aria-hidden />
                        {t('agent.studio.followUp.costNote')}
                    </p>
                </StudioCard>
            </div>
        </div>
    );
}

function StepsEditor({ f, onChange }: { f: AgentFollowUp; onChange: (f: AgentFollowUp) => void }) {
    const { t } = useTranslation();
    const total = f.steps.length;
    return (
        <>
            <ol className="igr:space-y-2">
                {f.steps.map((hours, i) => (
                    <li key={i} className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2 igr:rounded-lg igr:border igr:p-3">
                        <span className="igr:flex igr:size-7 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-brand-soft igr:text-support igr:font-semibold igr:text-brand-soft-foreground" aria-hidden>
                            {i + 1}
                        </span>
                        <span className="igr:min-w-0 igr:flex-1 igr:basis-32">
                            <span className="igr:block igr:text-support igr:font-medium">{t('agent.studio.followUp.step', { n: i + 1 })}</span>
                            <span className="igr:block igr:text-caption igr:text-muted-foreground">{t(`agent.studio.followUp.role.${stepRole(i, total)}`)}</span>
                        </span>
                        <span className="igr:flex igr:items-center igr:gap-1.5 igr:max-sm:w-full">
                            <Clock3 className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                            <Select
                                aria-label={t('agent.studio.followUp.waitLabel', { n: i + 1 })}
                                className="igr:w-full igr:sm:w-48"
                                value={String(hours)}
                                onChange={(e) => onChange(setStep(f, i, Number(e.target.value)))}
                            >
                                {FOLLOW_WAITS.map((h) => {
                                    const label = waitLabel(h);
                                    return (
                                        <option key={h} value={h}>
                                            {t(label.key, { count: label.count })}
                                        </option>
                                    );
                                })}
                            </Select>
                            <Button
                                type="button"
                                size="icon"
                                variant="ghost"
                                disabled={total <= 1}
                                aria-label={t('agent.studio.followUp.remove', { n: i + 1 })}
                                title={t('agent.studio.followUp.remove', { n: i + 1 })}
                                onClick={() => onChange(removeStep(f, i))}
                            >
                                <Trash2 aria-hidden />
                            </Button>
                        </span>
                    </li>
                ))}
            </ol>
            {total < FOLLOW_MAX_STEPS ? (
                <Button type="button" size="sm" variant="outline" className="igr:mt-3" onClick={() => onChange(addStep(f))}>
                    <Plus aria-hidden />
                    {t('agent.studio.followUp.add')}
                </Button>
            ) : (
                <p className="igr:mt-3 igr:text-caption igr:text-muted-foreground">{t('agent.studio.followUp.maxNote', { count: FOLLOW_MAX_STEPS })}</p>
            )}
        </>
    );
}

function ResultsCard({ r, days }: { r: FollowUpResults; days: number }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const rows = [
        { key: 'sent', value: formatNumber(r.sent, workspace.locale) },
        { key: 'chats', value: formatNumber(r.chats, workspace.locale) },
        { key: 'replied', value: `${formatNumber(r.replied, workspace.locale)}${r.reply_rate !== null ? ` · ${Math.round(r.reply_rate * 100)} %` : ''}` },
        { key: 'orders', value: r.orders > 0 ? `${formatNumber(r.orders, workspace.locale)} · ${formatMoney(r.revenue, r.currency || workspace.currency, workspace.locale)}` : '0' },
    ];
    return (
        <StudioCard title={t('agent.studio.followUp.resultsTitle')} description={t('agent.studio.followUp.resultsHelp', { days })}>
            <dl className="igr:divide-y igr:text-support">
                {rows.map((row) => (
                    <div key={row.key} className="igr:flex igr:items-baseline igr:justify-between igr:gap-3 igr:py-2">
                        <dt className="igr:text-muted-foreground">{t(`agent.studio.followUp.results.${row.key}`)}</dt>
                        <dd className="igr:text-right igr:font-semibold igr:tabular-nums">{row.value}</dd>
                    </div>
                ))}
            </dl>
        </StudioCard>
    );
}
