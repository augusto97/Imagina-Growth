import { Bot, Globe, MessageCircle, RefreshCw, Sparkles } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Checkbox, Input, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Skeleton } from '@/components/ui/skeleton';
import { useKnowledge } from '@/features/agent/knowledgeApi';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { useAgentLearn, useApplyAgentSetup, useStartLearning } from '../api';
import { agentApplyPayload, profileTopics, speaksServices, stepOf, type AgentDraft } from '../flow';
import { StepFrame } from '../StepFrame';
import type { AgentLearn, Onboarding } from '../types';

/*
 * «Tu agente aprende» (0.15.0, docs/diseno/enfoque-v3.md §5): cómo atiende (la plantilla recomendada para la vertical,
 * ya elegida), un botón que lee la web y los chats (`POST onboarding/agent/learn`, en la cola `ai`) y la propuesta para
 * aprobar: la ficha por temas, las preguntas frecuentes (se desmarca lo que no sirve) y lo que todavía no sabe, que
 * queda como pregunta para después si no se responde aquí. Nada se guarda hasta «Guardar y seguir»
 * (`POST onboarding/agent/apply`). Sin IA, los temas se llenan a mano; sin el agente en el plan o sin permiso, el paso
 * lo explica y deja seguir.
 */

function LearnCard({ learn, hasSite, onStart, starting }: { learn: AgentLearn | undefined; hasSite: boolean; onStart: () => void; starting: boolean }) {
    const { t } = useTranslation();
    const status = learn?.status ?? 'idle';
    if (status === 'running') {
        return (
            <div className="igr:rounded-2xl igr:border igr:bg-card igr:p-5" role="status" aria-live="polite">
                <p className="igr:flex igr:items-center igr:gap-2 igr:text-body igr:font-semibold igr:text-foreground">
                    <Sparkles className="igr:size-4 igr:animate-pulse igr:text-primary" aria-hidden />
                    {t('onboarding.wizard.agent.learn.running')}
                </p>
                <p className="igr:mt-1 igr:text-support igr:text-muted-foreground">{t('onboarding.wizard.agent.learn.runningHint')}</p>
                <div className="igr:mt-4 igr:space-y-2" aria-hidden>
                    <Skeleton className="igr:h-3 igr:w-4/5" />
                    <Skeleton className="igr:h-3 igr:w-3/5" />
                    <Skeleton className="igr:h-3 igr:w-2/3" />
                </div>
            </div>
        );
    }
    if (status === 'ready') {
        const pages = learn?.sources?.pages ?? 0;
        const chats = learn?.sources?.chats ?? 0;
        return (
            <Callout
                tone={pages + chats > 0 ? 'success' : 'info'}
                action={
                    <Button size="sm" variant="ghost" onClick={onStart} loading={starting}>
                        <RefreshCw aria-hidden />
                        {t('onboarding.wizard.agent.learn.again')}
                    </Button>
                }
            >
                {pages + chats > 0
                    ? t('onboarding.wizard.agent.learn.found', {
                          pages: t('onboarding.wizard.agent.learn.pages', { count: pages }),
                          chats: t('onboarding.wizard.agent.learn.chats', { count: chats }),
                      })
                    : t('onboarding.wizard.agent.learn.nothing')}
            </Callout>
        );
    }
    if (status === 'failed' || status === 'unavailable') {
        return (
            <Callout
                tone="warning"
                action={
                    <Button size="sm" variant="outline" onClick={onStart} loading={starting}>
                        <RefreshCw aria-hidden />
                        {t('onboarding.wizard.agent.learn.again')}
                    </Button>
                }
            >
                {t(status === 'failed' ? 'onboarding.wizard.agent.learn.failed' : 'onboarding.wizard.agent.learn.unavailable')}
            </Callout>
        );
    }
    return (
        <div className="igr:flex igr:flex-col igr:gap-4 igr:rounded-2xl igr:border igr:border-primary/25 igr:bg-brand-soft/30 igr:p-5 igr:sm:flex-row igr:sm:items-center">
            <span className="igr:flex igr:size-11 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-xl igr:bg-primary/12 igr:text-primary" aria-hidden>
                <Sparkles className="igr:size-5" />
            </span>
            <div className="igr:min-w-0 igr:flex-1">
                <p className="igr:text-body igr:font-semibold igr:text-foreground">{t('onboarding.wizard.agent.learn.title')}</p>
                <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">
                    {t(hasSite ? 'onboarding.wizard.agent.learn.body' : 'onboarding.wizard.agent.learn.bodyNoSite')}
                </p>
            </div>
            <Button variant="brand" onClick={onStart} loading={starting} className="igr:shrink-0">
                <Sparkles aria-hidden />
                {t('onboarding.wizard.agent.learn.cta')}
            </Button>
        </div>
    );
}

/** Sin el agente en el plan o sin permiso: lo explica y deja seguir. */
export function AgentUnavailable({ kind, base, scope }: { kind: 'plan' | 'ask'; base: string; scope: 'agent' | 'try' }) {
    const { t } = useTranslation();
    if (kind === 'ask') {
        return <Callout tone="neutral">{t(`onboarding.wizard.${scope}.ask`)}</Callout>;
    }
    return (
        <Callout
            tone="brand"
            icon={Bot}
            title={t(`onboarding.wizard.${scope}.notInPlanTitle`)}
            action={
                <Button asChild size="sm" variant="outline">
                    <Link to={`${base}/facturacion`}>{t(`onboarding.wizard.${scope}.plans`)}</Link>
                </Button>
            }
        >
            {t(`onboarding.wizard.${scope}.notInPlanBody`)}
        </Callout>
    );
}

export function AgentStep({ state, base, onBack, onNext, busy }: { state: Onboarding; base: string; onBack: () => void; onNext: () => void; busy: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const step = stepOf(state, 'agent');
    const services = speaksServices(state.business_type ?? workspace.business_type);
    const variant = services ? 'services' : 'store';
    const available = step?.available === true;
    const canManage = workspace.abilities.includes('manageInbox');
    const active = available && canManage;
    const ai = step?.ai === true;
    const learn = useAgentLearn(workspace.id, active && ai);
    // Lo que ya sabe (si vuelve a este paso, sus temas aparecen llenos).
    const knowledge = useKnowledge(workspace.id, active);
    const saved = useMemo<Record<string, string>>(() => ({ ...(knowledge.data?.profile.sections ?? {}) }), [knowledge.data]);
    const startLearning = useStartLearning(workspace.id);
    const apply = useApplyAgentSetup(workspace.id);
    const templates = useMemo(() => step?.templates ?? [], [step?.templates]);
    const [template, setTemplate] = useState<string | null>(null);
    // Solo lo que la persona escribió; lo demás sale de lo guardado y de la propuesta (lo guardado no se pisa).
    const [edits, setEdits] = useState<Record<string, string>>({});
    const [faqOff, setFaqOff] = useState<Record<string, boolean>>({});
    const [answers, setAnswers] = useState<Record<string, string>>({});
    const proposal = learn.data?.status === 'ready' ? learn.data : null;
    const value = (key: string) => edits[key] ?? ((saved[key] ?? '').trim() !== '' ? (saved[key] ?? '') : (proposal?.profile?.[key] ?? ''));

    const chosenTemplate = template ?? templates.find((x) => x.recommended)?.key ?? templates[0]?.key ?? null;
    const topics = profileTopics(services, [...Object.keys(proposal?.profile ?? {}), ...Object.keys(saved).filter((k) => (saved[k] ?? '').trim() !== '')]);
    const faqs = proposal?.faqs ?? [];
    const questions = (proposal?.questions ?? []).filter((q) => q.key === null);

    const save = async () => {
        const profile = Object.fromEntries(topics.map((key) => [key, value(key)]));
        const draft: AgentDraft = { template: chosenTemplate, profile, saved, faqs, faqOff, questions, answers, topicQuestions: proposal?.questions ?? [] };
        try {
            const res = await apply.mutateAsync(agentApplyPayload(draft));
            const { result } = res;
            if (result.profile > 0 || result.faqs > 0) {
                toast.success(
                    t('onboarding.wizard.agent.saved', {
                        topics: t('onboarding.wizard.agent.savedTopics', { count: result.profile }),
                        faqs: t('onboarding.wizard.agent.savedFaqs', { count: result.faqs }),
                    }),
                    result.skipped_faqs > 0 ? t('onboarding.wizard.agent.skippedFaqs', { count: result.skipped_faqs }) : undefined,
                );
            }
            onNext();
        } catch (e) {
            toast.error(isApiError(e) && e.message !== '' ? e.message : t('errors.generic'));
        }
    };

    return (
        <StepFrame
            state={state}
            step="agent"
            title={t('onboarding.wizard.agent.title')}
            description={t('onboarding.wizard.agent.description')}
            onBack={onBack}
            onNext={active ? () => void save() : onNext}
            nextLabel={active ? t('onboarding.wizard.agent.saveAndNext') : t('onboarding.wizard.next')}
            busy={busy || apply.isPending}
        >
            {!available ? (
                <AgentUnavailable kind="plan" base={base} scope="agent" />
            ) : !canManage ? (
                <AgentUnavailable kind="ask" base={base} scope="agent" />
            ) : (
                <div className="igr:space-y-7">
                    {templates.length > 1 ? (
                        <fieldset>
                            <legend className="igr:mb-3 igr:text-support igr:font-semibold igr:text-foreground">{t('onboarding.wizard.agent.template.legend')}</legend>
                            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                                {templates.map((x) => (
                                    <ChoiceCard
                                        key={x.key}
                                        name="agent-template"
                                        value={x.key}
                                        checked={chosenTemplate === x.key}
                                        onChange={setTemplate}
                                        title={x.name}
                                        description={x.description}
                                        size="sm"
                                        badge={x.recommended ? <Badge variant="brand">{t('onboarding.wizard.agent.template.recommended')}</Badge> : undefined}
                                    />
                                ))}
                            </div>
                        </fieldset>
                    ) : null}

                    {ai ? (
                        <LearnCard learn={learn.data} hasSite={step.has_site === true} onStart={() => startLearning.mutate()} starting={startLearning.isPending} />
                    ) : (
                        <Callout tone="info">{t('onboarding.wizard.agent.noAi')}</Callout>
                    )}

                    <section aria-labelledby="agent-profile-title">
                        <h2 id="agent-profile-title" className="igr:text-body igr:font-semibold igr:text-foreground">
                            {t('onboarding.wizard.agent.profile.title')}
                        </h2>
                        <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t('onboarding.wizard.agent.profile.hint')}</p>
                        <div className="igr:mt-4 igr:grid igr:gap-4 igr:md:grid-cols-2">
                            {topics.map((key) => (
                                <div key={key} className={key === 'about' || key === 'offer' ? 'igr:md:col-span-2' : undefined}>
                                    <Label htmlFor={`agent-topic-${key}`} className="igr:flex igr:items-center igr:gap-2">
                                        {t(`onboarding.wizard.agent.topics.${variant}.${key}`)}
                                        {proposal?.profile?.[key] && value(key) === proposal.profile[key] ? (
                                            <Badge variant="info" className="igr:font-normal">
                                                <Sparkles className="igr:size-3" aria-hidden />
                                                {t('onboarding.wizard.agent.profile.proposed')}
                                            </Badge>
                                        ) : null}
                                    </Label>
                                    <Textarea
                                        id={`agent-topic-${key}`}
                                        className="igr:mt-1.5"
                                        rows={key === 'about' || key === 'offer' ? 3 : 2}
                                        maxLength={1200}
                                        value={value(key)}
                                        placeholder={t(`onboarding.wizard.agent.placeholders.${key}`)}
                                        onChange={(e) => setEdits((p) => ({ ...p, [key]: e.target.value }))}
                                    />
                                </div>
                            ))}
                        </div>
                    </section>

                    {faqs.length > 0 ? (
                        <section aria-labelledby="agent-faqs-title">
                            <h2 id="agent-faqs-title" className="igr:text-body igr:font-semibold igr:text-foreground">
                                {t('onboarding.wizard.agent.faqs.title')}
                            </h2>
                            <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t('onboarding.wizard.agent.faqs.hint')}</p>
                            <ul className="igr:mt-3 igr:divide-y igr:rounded-xl igr:border igr:bg-card">
                                {faqs.map((faq) => (
                                    <li key={faq.question}>
                                        <label className="igr:flex igr:cursor-pointer igr:items-start igr:gap-3 igr:px-4 igr:py-3">
                                            <Checkbox className="igr:mt-0.5" checked={faqOff[faq.question] !== true}
                                                onChange={(e) => setFaqOff((o) => ({ ...o, [faq.question]: !e.target.checked }))} />
                                            <span className="igr:min-w-0 igr:flex-1">
                                                <span className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                                                    <span className="igr:text-support igr:font-medium igr:text-foreground">{faq.question}</span>
                                                    <Badge variant="secondary" className="igr:font-normal">
                                                        {faq.source === 'chats' ? (
                                                            <MessageCircle className="igr:size-3" aria-hidden />
                                                        ) : (
                                                            <Globe className="igr:size-3" aria-hidden />
                                                        )}
                                                        {t(faq.source === 'chats' ? 'onboarding.wizard.agent.faqs.chats' : 'onboarding.wizard.agent.faqs.web')}
                                                    </Badge>
                                                </span>
                                                <span className="igr:mt-0.5 igr:block igr:text-support igr:text-muted-foreground">{faq.answer}</span>
                                            </span>
                                        </label>
                                    </li>
                                ))}
                            </ul>
                        </section>
                    ) : null}

                    {questions.length > 0 ? (
                        <section aria-labelledby="agent-questions-title">
                            <h2 id="agent-questions-title" className="igr:text-body igr:font-semibold igr:text-foreground">
                                {t('onboarding.wizard.agent.questions.title')}
                            </h2>
                            <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t('onboarding.wizard.agent.questions.hint')}</p>
                            <ul className="igr:mt-3 igr:space-y-3">
                                {questions.map((q, i) => (
                                    <li key={q.text} className="igr:rounded-xl igr:border igr:bg-card igr:p-4">
                                        <Label htmlFor={`agent-q-${i}`} className="igr:text-support igr:font-medium igr:text-foreground">
                                            {q.text}
                                        </Label>
                                        <Input
                                            id={`agent-q-${i}`}
                                            className="igr:mt-2"
                                            maxLength={2000}
                                            value={answers[q.text] ?? ''}
                                            placeholder={t('onboarding.wizard.agent.questions.answer')}
                                            onChange={(e) => setAnswers((a) => ({ ...a, [q.text]: e.target.value }))}
                                        />
                                    </li>
                                ))}
                            </ul>
                        </section>
                    ) : null}
                </div>
            )}
        </StepFrame>
    );
}
