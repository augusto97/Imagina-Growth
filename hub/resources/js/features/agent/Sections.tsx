import { ArrowDown, ArrowUp, CircleAlert, Plus, ScanSearch, Sparkles, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Input, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Progress } from '@/components/ui/progress';
import { Switch } from '@/components/ui/switch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { ConditionsFields } from './Procedures';
import {
    conditionText,
    INSTRUCTIONS_MAX,
    type InstructionIssue,
    type InstructionSection,
    isAlways,
    meterTone,
    moveSection,
    newSection,
    SECTION_MAX,
    SECTION_TITLE_MAX,
    sectionsLength,
    SECTIONS_MAX,
    SUGGESTED_SECTIONS,
} from './procedures';
import { useReviewInstructions } from './proceduresApi';
import { StudioCard } from './Studio';
import type { AgentSettings } from './types';

/** Ideas de una línea para empezar (un clic las agrega a la última sección). */
const INSTRUCTION_EXAMPLES = ['valuation', 'deliveryTimes', 'wholesale', 'competition', 'city', 'transfers'] as const;

const TONE_CLASS = { ok: 'igr:text-muted-foreground', near: 'igr:text-warning', over: 'igr:text-destructive' } as const;

/**
 * «Instrucciones» por secciones (0.17.0): cada sección con su título, su texto, su medidor y cuándo aplica; el total
 * hasta 8.000 caracteres. Van al system en caché después de las reglas que no se rompen; lo condicionado se dice en
 * palabras y el contexto del turno dice qué aplica ahora. «Revisar» (#33) busca lo que choca o está roto.
 */
export function SectionsEditor({
    s,
    set,
    errors,
    dirty,
    shareable = false,
    reviewable = true,
    title,
}: {
    s: AgentSettings;
    set: (patch: Partial<AgentSettings>) => void;
    errors: Record<string, string>;
    dirty: boolean;
    /** Con varios agentes (0.23.0), las del principal llevan «También para los demás agentes» (`shared`). */
    shareable?: boolean;
    /** «Revisar» lee el borrador del principal: en las de otro agente no se ofrece. */
    reviewable?: boolean;
    title?: string;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const review = useReviewInstructions(workspace.id);
    const sections = s.instruction_sections ?? [];
    const [issues, setIssues] = useState<Record<string, InstructionIssue[]> | null>(null);
    const used = sectionsLength(sections);
    const tone = meterTone(used, INSTRUCTIONS_MAX);
    const setSections = (next: InstructionSection[]) => set({ instruction_sections: next });
    const patch = (i: number, p: Partial<InstructionSection>) => setSections(sections.map((x, j) => (j === i ? { ...x, ...p } : x)));
    const add = (suggested?: (typeof SUGGESTED_SECTIONS)[number]) =>
        setSections([
            ...sections,
            newSection(sections, suggested, suggested ? t(`agent.sections.suggested.${suggested}.title`) : t('agent.sections.defaultTitle', { n: sections.length + 1 })),
        ]);
    const addLine = (line: string) => {
        const last = sections.length - 1;
        if (last < 0) {
            setSections([{ ...newSection([], 'general', t('agent.sections.generalTitle')), body: line }]);
            return;
        }
        const body = sections[last]?.body ?? '';
        patch(last, { body: body.trim() === '' ? line : `${body.trimEnd()}\n${line}` });
    };
    const missing = SUGGESTED_SECTIONS.filter((k) => !sections.some((x) => x.key === k));
    const allText = sections.map((x) => x.body).join('\n');
    const examples = INSTRUCTION_EXAMPLES.map((k) => t(`agent.studio.instructions.examples.${k}`)).filter((e) => !allText.includes(e));
    const runReview = () =>
        review.mutate(undefined, {
            onSuccess: (r) => {
                const map: Record<string, InstructionIssue[]> = {};
                for (const sec of r.sections) map[sec.key] = sec.issues;
                setIssues(map);
                const total = r.sections.reduce((n, sec) => n + sec.issues.length, 0);
                if (total === 0) toast.success(t('agent.sections.reviewClear'));
            },
            onError: (e) => toast.error(errorMessage(e, t)),
        });
    const totalIssues = issues ? Object.values(issues).reduce((n, list) => n + list.length, 0) : 0;

    return (
        <StudioCard title={title ?? t('agent.studio.instructions.title')} description={t('agent.sections.help')}>
            <div className="igr:space-y-2 igr:rounded-lg igr:border igr:bg-muted/30 igr:p-3">
                <div className="igr:flex igr:flex-wrap igr:items-baseline igr:justify-between igr:gap-2">
                    <p className="igr:text-support igr:font-medium">{t('agent.sections.total')}</p>
                    <p className={cn('igr:text-xs igr:tabular-nums', TONE_CLASS[tone])}>{t('agent.sections.count', { count: used, max: INSTRUCTIONS_MAX })}</p>
                </div>
                <Progress value={Math.min(100, (used / INSTRUCTIONS_MAX) * 100)} tone={tone === 'ok' ? 'brand' : 'warning'} label={t('agent.sections.total')} />
                <p className="igr:text-xs igr:text-muted-foreground">{t('agent.studio.instructions.rulesWin')}</p>
            </div>
            {errors.instruction_sections ? (
                <Callout tone="danger" icon={CircleAlert}>
                    {errors.instruction_sections}
                </Callout>
            ) : null}
            {totalIssues > 0 ? (
                <Callout tone="warning" title={t('agent.sections.reviewFound', { count: totalIssues })} onDismiss={() => setIssues(null)}>
                    {t('agent.sections.reviewFoundHelp')}
                </Callout>
            ) : null}

            {sections.length === 0 ? (
                <p className="igr:rounded-lg igr:border igr:border-dashed igr:p-5 igr:text-center igr:text-support igr:text-muted-foreground">{t('agent.sections.empty')}</p>
            ) : null}
            <ol className="igr:space-y-3">
                {sections.map((sec, i) => {
                    const len = sec.body.trim().length;
                    const secTone = meterTone(len, SECTION_MAX);
                    const when = conditionText(t, sec.conditions);
                    const list = issues?.[sec.key] ?? [];
                    const bodyError = errors[`instruction_sections.${i}.body`];
                    const titleError = errors[`instruction_sections.${i}.title`];
                    const placeholder = (SUGGESTED_SECTIONS as readonly string[]).includes(sec.key) ? t(`agent.sections.suggested.${sec.key}.placeholder`) : t('agent.studio.instructions.placeholder');
                    return (
                        <li key={sec.key} className="igr:rounded-xl igr:border igr:bg-card igr:p-3 igr:sm:p-4">
                            <div className="igr:flex igr:items-start igr:gap-2">
                                <div className="igr:min-w-0 igr:flex-1">
                                    <Label htmlFor={`sec-${sec.key}-title`} className="igr:sr-only">
                                        {t('agent.sections.titleLabel')}
                                    </Label>
                                    <Input
                                        id={`sec-${sec.key}-title`}
                                        value={sec.title}
                                        maxLength={SECTION_TITLE_MAX}
                                        placeholder={t('agent.sections.titlePlaceholder')}
                                        className="igr:font-medium"
                                        onChange={(e) => patch(i, { title: e.target.value })}
                                        aria-invalid={titleError !== undefined}
                                    />
                                    {titleError ? <p className="igr:mt-1 igr:text-xs igr:text-destructive">{titleError}</p> : null}
                                </div>
                                <div className="igr:flex igr:shrink-0 igr:items-center">
                                    <Button type="button" size="icon" variant="ghost" aria-label={t('agent.sections.up')} disabled={i === 0} onClick={() => setSections(moveSection(sections, i, -1))}>
                                        <ArrowUp aria-hidden />
                                    </Button>
                                    <Button
                                        type="button"
                                        size="icon"
                                        variant="ghost"
                                        aria-label={t('agent.sections.down')}
                                        disabled={i === sections.length - 1}
                                        onClick={() => setSections(moveSection(sections, i, 1))}
                                    >
                                        <ArrowDown aria-hidden />
                                    </Button>
                                    <Button
                                        type="button"
                                        size="icon"
                                        variant="ghost"
                                        aria-label={t('agent.sections.remove', { title: sec.title })}
                                        onClick={() => setSections(sections.filter((_, j) => j !== i))}
                                    >
                                        <Trash2 aria-hidden />
                                    </Button>
                                </div>
                            </div>
                            <Label htmlFor={`sec-${sec.key}-body`} className="igr:sr-only">
                                {t('agent.sections.bodyLabel', { title: sec.title })}
                            </Label>
                            <Textarea
                                id={`sec-${sec.key}-body`}
                                className="igr:mt-2"
                                rows={Math.min(12, Math.max(4, sec.body.split('\n').length + 1))}
                                value={sec.body}
                                placeholder={placeholder}
                                onChange={(e) => patch(i, { body: e.target.value })}
                                aria-invalid={bodyError !== undefined || secTone === 'over'}
                            />
                            <div className="igr:mt-1.5 igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                                    <Badge variant={isAlways(sec.conditions) ? 'outline' : 'info'}>{when !== '' ? when : t('agent.sections.always')}</Badge>
                                    {shareable && sec.shared ? <Badge variant="brand">{t('agent.agents.sharedBadge')}</Badge> : null}
                                </div>
                                <span className={cn('igr:text-xs igr:tabular-nums', TONE_CLASS[secTone])}>{t('agent.sections.count', { count: len, max: SECTION_MAX })}</span>
                            </div>
                            {bodyError ? <p className="igr:mt-1 igr:text-xs igr:text-destructive">{bodyError}</p> : null}
                            {shareable ? (
                                <div className="igr:mt-2 igr:rounded-lg igr:bg-muted/40 igr:px-3 igr:py-2">
                                    <Switch
                                        checked={sec.shared === true}
                                        onCheckedChange={(v) => patch(i, { shared: v })}
                                        label={t('agent.agents.shareSection')}
                                        description={t('agent.agents.shareSectionHelp')}
                                    />
                                </div>
                            ) : null}
                            <details className="igr:mt-2 igr:rounded-lg igr:border igr:px-3 igr:py-2">
                                <summary className="igr:cursor-pointer igr:text-xs igr:font-medium igr:text-muted-foreground">{t('agent.sections.whenLabel')}</summary>
                                <div className="igr:mt-3">
                                    <ConditionsFields idPrefix={`sec-${sec.key}`} value={sec.conditions} onChange={(c) => patch(i, { conditions: c })} />
                                </div>
                            </details>
                            {list.length > 0 ? (
                                <ul className="igr:mt-2 igr:space-y-1.5" aria-label={t('agent.sections.issuesLabel')}>
                                    {list.map((issue, k) => (
                                        <li key={k} className="igr:flex igr:items-start igr:gap-2 igr:rounded-md igr:bg-warning/10 igr:px-2.5 igr:py-1.5 igr:text-xs">
                                            <CircleAlert className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-warning" aria-hidden />
                                            <span>
                                                <span className="igr:font-medium">{t(`agent.sections.issue.${issue.kind}`)}</span> {issue.fix}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            ) : null}
                        </li>
                    );
                })}
            </ol>

            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <Button type="button" variant="outline" size="sm" onClick={() => add()} disabled={sections.length >= SECTIONS_MAX}>
                    <Plus aria-hidden />
                    {t('agent.sections.add')}
                </Button>
                {sections.length < SECTIONS_MAX
                    ? missing.map((k) => (
                          <Button key={k} type="button" variant="ghost" size="sm" onClick={() => add(k)}>
                              <Plus aria-hidden />
                              {t(`agent.sections.suggested.${k}.title`)}
                          </Button>
                      ))
                    : null}
                {reviewable ? (
                    <Button type="button" variant="outline" size="sm" className="igr:ml-auto" onClick={runReview} loading={review.isPending} disabled={dirty || sections.length === 0}>
                        <ScanSearch aria-hidden />
                        {t('agent.sections.review')}
                    </Button>
                ) : null}
            </div>
            {reviewable && dirty && sections.length > 0 ? <p className="igr:-mt-2 igr:text-right igr:text-xs igr:text-muted-foreground">{t('agent.sections.reviewSaveFirst')}</p> : null}

            {examples.length > 0 ? (
                <div>
                    <p className="igr:mb-1.5 igr:text-xs igr:font-medium igr:text-muted-foreground">{t('agent.studio.instructions.examplesTitle')}</p>
                    <div className="igr:flex igr:flex-wrap igr:gap-1.5">
                        {examples.map((e) => (
                            <Button
                                key={e}
                                type="button"
                                size="sm"
                                variant="outline"
                                className="igr:h-auto igr:min-h-7 igr:rounded-full igr:py-1 igr:text-left igr:whitespace-normal"
                                onClick={() => addLine(e)}
                            >
                                <Sparkles aria-hidden />
                                {e}
                            </Button>
                        ))}
                    </div>
                </div>
            ) : null}
        </StudioCard>
    );
}
