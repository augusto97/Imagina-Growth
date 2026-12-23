import { CircleCheck, Clock, PencilLine, Plus, ShieldCheck, Timer, Trash2, X } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Input, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { SegmentedControl } from '@/components/ui/segmented';
import { Switch } from '@/components/ui/switch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatNumber, formatPercent } from '@/lib/format';
import { useAgentPerformance } from './api';
import { normalizeReview, REVIEW_LIMITS, REVIEW_TIMEOUTS, reviewFigures, reviewProblems } from './reviewer';
import { StudioCard } from './Studio';
import { REVIEW_TOPICS, type ReviewSettings } from './types';

/*
 * «Avisos y traspasos» → «Revisión de una persona» (0.22.0, docs/diseno/acciones-revisor.md §2): en los temas delicados
 * la respuesta de la IA espera a que alguien del equipo la apruebe. Se guarda con el resto de los ajustes (borrador).
 */

export function ReviewerSection({ value, onChange, errors = {} }: { value: ReviewSettings | undefined; onChange: (r: ReviewSettings) => void; errors?: Record<string, string> }) {
    const { t } = useTranslation();
    // Lo que llegue del hub (o nada, uno de antes) se completa con lo de fábrica.
    const r = normalizeReview(value, t('agent.reviewer.holdDefault'));
    const set = (patch: Partial<ReviewSettings>) => onChange({ ...r, ...patch });
    const problems = reviewProblems(r);
    /** El problema de un campo: el del hub (`review.<ruta>`) o el que vemos aquí. */
    const problemAt = (path: string): string | undefined => {
        const server = errors[`review.${path}`];
        if (server) return server;
        const p = problems[path];
        return p ? t(`agent.reviewer.problems.${p.key}`, p.values ?? {}) : undefined;
    };
    const setCustom = (i: number, patch: Partial<ReviewSettings['custom'][number]>) => set({ custom: r.custom.map((c, j) => (j === i ? { ...c, ...patch } : c)) });

    return (
        <StudioCard
            title={
                <span className="igr:inline-flex igr:items-center igr:gap-2">
                    <ShieldCheck className="igr:size-4 igr:text-primary" aria-hidden />
                    {t('agent.reviewer.title')}
                </span>
            }
            description={t('agent.reviewer.help')}
        >
            <Switch checked={r.enabled} onCheckedChange={(enabled) => set({ enabled })} label={t('agent.reviewer.enabled')} description={t(r.enabled ? 'agent.reviewer.enabledOn' : 'agent.reviewer.enabledOff')} />
            <div className={cn('igr:space-y-5', !r.enabled && 'igr:opacity-60')} aria-disabled={!r.enabled || undefined}>
                <fieldset className="igr:space-y-3">
                    <legend className="igr:text-support igr:font-medium">{t('agent.reviewer.topicsTitle')}</legend>
                    <ul className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                        {REVIEW_TOPICS.map((topic) => (
                            <li key={topic} className="igr:rounded-lg igr:border igr:p-3">
                                <Switch
                                    size="sm"
                                    checked={r.topics[topic]}
                                    disabled={!r.enabled}
                                    onCheckedChange={(v) => set({ topics: { ...r.topics, [topic]: v } })}
                                    label={t(`agent.reviewer.topics.${topic}.title`)}
                                    description={t(`agent.reviewer.topics.${topic}.help`)}
                                />
                            </li>
                        ))}
                    </ul>
                </fieldset>

                <fieldset className="igr:space-y-3">
                    <legend className="igr:text-support igr:font-medium">{t('agent.reviewer.customTitle')}</legend>
                    <p className="igr:text-caption igr:text-muted-foreground">{t('agent.reviewer.customHelp', { max: REVIEW_LIMITS.custom })}</p>
                    {r.custom.map((c, i) => {
                        const id = `review-custom-${String(i)}`;
                        const titleProblem = problemAt(`custom.${String(i)}.title`);
                        const descriptionProblem = problemAt(`custom.${String(i)}.description`);
                        return (
                            <div key={i} className="igr:grid igr:gap-2 igr:rounded-lg igr:border igr:p-3 igr:sm:grid-cols-[minmax(0,14rem)_minmax(0,1fr)_auto]">
                                <div className="igr:min-w-0">
                                    <Label htmlFor={`${id}-title`} className="igr:text-caption">
                                        {t('agent.reviewer.customName')}
                                    </Label>
                                    <Input
                                        id={`${id}-title`}
                                        className="igr:mt-1"
                                        value={c.title}
                                        maxLength={REVIEW_LIMITS.title}
                                        disabled={!r.enabled}
                                        placeholder={t('agent.reviewer.customNamePlaceholder')}
                                        aria-invalid={titleProblem ? true : undefined}
                                        aria-describedby={titleProblem ? `${id}-title-problem` : undefined}
                                        onChange={(e) => setCustom(i, { title: e.target.value })}
                                    />
                                    {titleProblem ? (
                                        <p id={`${id}-title-problem`} className="igr:mt-1 igr:text-caption igr:text-destructive">
                                            {titleProblem}
                                        </p>
                                    ) : null}
                                </div>
                                <div className="igr:min-w-0">
                                    <Label htmlFor={`${id}-description`} className="igr:text-caption">
                                        {t('agent.reviewer.customDescription')}
                                    </Label>
                                    <Input
                                        id={`${id}-description`}
                                        className="igr:mt-1"
                                        value={c.description}
                                        maxLength={REVIEW_LIMITS.description}
                                        disabled={!r.enabled}
                                        placeholder={t('agent.reviewer.customDescriptionPlaceholder')}
                                        aria-invalid={descriptionProblem ? true : undefined}
                                        aria-describedby={descriptionProblem ? `${id}-description-problem` : undefined}
                                        onChange={(e) => setCustom(i, { description: e.target.value })}
                                    />
                                    {descriptionProblem ? (
                                        <p id={`${id}-description-problem`} className="igr:mt-1 igr:text-caption igr:text-destructive">
                                            {descriptionProblem}
                                        </p>
                                    ) : null}
                                </div>
                                <Button
                                    type="button"
                                    size="icon"
                                    variant="ghost"
                                    className="igr:self-end"
                                    disabled={!r.enabled}
                                    onClick={() => set({ custom: r.custom.filter((_, j) => j !== i) })}
                                    aria-label={t('agent.reviewer.customRemove', { name: c.title || String(i + 1) })}
                                >
                                    <Trash2 aria-hidden />
                                </Button>
                            </div>
                        );
                    })}
                    {problemAt('custom') ? <p className="igr:text-caption igr:text-destructive">{problemAt('custom')}</p> : null}
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        disabled={!r.enabled || r.custom.length >= REVIEW_LIMITS.custom}
                        onClick={() => set({ custom: [...r.custom, { key: '', title: '', description: '' }] })}
                    >
                        <Plus aria-hidden />
                        {t('agent.reviewer.customAdd')}
                    </Button>
                </fieldset>

                <div className="igr:grid igr:gap-4 igr:sm:grid-cols-2">
                    <div className="igr:min-w-0">
                        <Label htmlFor="review-timeout">{t('agent.reviewer.timeout')}</Label>
                        <Select id="review-timeout" className="igr:mt-1.5" value={String(r.timeout_minutes)} disabled={!r.enabled} onChange={(e) => set({ timeout_minutes: Number(e.target.value) })}>
                            {REVIEW_TIMEOUTS.map((m) => (
                                <option key={m} value={m}>
                                    {t('agent.reviewer.minutes', { count: m })}
                                </option>
                            ))}
                        </Select>
                        <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{t('agent.reviewer.timeoutHelp')}</p>
                    </div>
                    <div className="igr:min-w-0">
                        <p className="igr:text-support igr:font-medium" aria-hidden>
                            {t('agent.reviewer.onTimeout')}
                        </p>
                        <SegmentedControl
                            className="igr:mt-1.5"
                            label={t('agent.reviewer.onTimeout')}
                            value={r.on_timeout}
                            onChange={(on_timeout) => (r.enabled ? set({ on_timeout }) : undefined)}
                            options={[
                                { value: 'handoff', label: t('agent.reviewer.onTimeoutHandoff') },
                                { value: 'send', label: t('agent.reviewer.onTimeoutSend') },
                            ]}
                        />
                        <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{t(`agent.reviewer.onTimeoutHelp_${r.on_timeout}`)}</p>
                    </div>
                </div>

                <div className="igr:space-y-2">
                    <Switch checked={r.hold_message} disabled={!r.enabled} onCheckedChange={(hold_message) => set({ hold_message })} label={t('agent.reviewer.hold')} description={t('agent.reviewer.holdHelp')} />
                    {r.hold_message ? (
                        <div>
                            <div className="igr:flex igr:items-baseline igr:justify-between igr:gap-2">
                                <Label htmlFor="review-hold-text">{t('agent.reviewer.holdText')}</Label>
                                <span className={cn('igr:text-caption igr:tabular-nums', r.hold_text.length > REVIEW_LIMITS.holdText ? 'igr:text-destructive' : 'igr:text-muted-foreground')}>
                                    {t('agent.actions.count', { count: r.hold_text.length, max: REVIEW_LIMITS.holdText })}
                                </span>
                            </div>
                            <Textarea
                                id="review-hold-text"
                                className="igr:mt-1.5"
                                rows={2}
                                value={r.hold_text}
                                disabled={!r.enabled}
                                aria-invalid={problemAt('hold_text') ? true : undefined}
                                aria-describedby={problemAt('hold_text') ? 'review-hold-text-problem' : undefined}
                                onChange={(e) => set({ hold_text: e.target.value })}
                            />
                            {problemAt('hold_text') ? (
                                <p id="review-hold-text-problem" className="igr:mt-1 igr:text-caption igr:text-destructive">
                                    {problemAt('hold_text')}
                                </p>
                            ) : null}
                        </div>
                    ) : null}
                </div>
                <p className="igr:rounded-lg igr:bg-muted/50 igr:px-3 igr:py-2 igr:text-caption igr:text-muted-foreground">{t('agent.reviewer.how')}</p>
            </div>
        </StudioCard>
    );
}

/** «Desempeño»: cuántas respuestas pidieron revisión, cuántas se aprobaron tal cual y cuánto tardó el equipo (mediana). */
export function ApprovalFigures({ days }: { days: number }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const perf = useAgentPerformance(workspace.id, days);
    const f = reviewFigures(perf.data?.reviews);
    if (f === null || f.requested === 0) return null;
    const items = [
        { icon: ShieldCheck, label: t('agent.reviewer.figures.requested'), value: formatNumber(f.requested, workspace.locale) },
        { icon: CircleCheck, label: t('agent.reviewer.figures.approved'), value: formatNumber(f.approved, workspace.locale), hint: f.approvedRate !== null ? t('agent.reviewer.figures.approvedRate', { rate: formatPercent(f.approvedRate, workspace.locale) }) : undefined },
        { icon: PencilLine, label: t('agent.reviewer.figures.edited'), value: formatNumber(f.edited, workspace.locale) },
        { icon: X, label: t('agent.reviewer.figures.discarded'), value: formatNumber(f.discarded, workspace.locale) },
        { icon: Timer, label: t('agent.reviewer.figures.expired'), value: formatNumber(f.expired, workspace.locale) },
        { icon: Clock, label: t('agent.reviewer.figures.median'), value: f.median !== null ? t('agent.reviewer.minutes', { count: Math.round(f.median) }) : '—' },
    ];
    return (
        <StudioCard title={t('agent.reviewer.figures.title')} description={t('agent.reviewer.figures.help', { count: days })}>
            <dl className="igr:grid igr:grid-cols-2 igr:gap-3 igr:sm:grid-cols-3 igr:xl:grid-cols-6">
                {items.map((item) => (
                    <div key={item.label} className="igr:min-w-0 igr:rounded-lg igr:bg-muted/40 igr:p-3">
                        <dt className="igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                            <item.icon className="igr:size-3.5 igr:shrink-0" aria-hidden />
                            <span className="igr:truncate">{item.label}</span>
                        </dt>
                        <dd className="igr:mt-1 igr:text-lg igr:font-semibold igr:tabular-nums">{item.value}</dd>
                        {item.hint ? <dd className="igr:text-caption igr:text-muted-foreground">{item.hint}</dd> : null}
                    </div>
                ))}
            </dl>
        </StudioCard>
    );
}
