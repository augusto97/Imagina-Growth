import { ArrowRight, Bot, Check, CheckCheck, MessageCircle, PencilLine, Send, Smartphone } from 'lucide-react';
import type { TFunction } from 'i18next';
import { useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge, StatusDot } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Input, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useReviewTurn, useSandbox, useTeachTurn } from '@/features/agent/api';
import type { SandboxResult } from '@/features/agent/types';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { useStartAgent } from '../api';
import { initialWhen, stepOf, waMeLink } from '../flow';
import { StepFrame } from '../StepFrame';
import type { AgentWhen, Onboarding } from '../types';
import { AgentUnavailable } from './AgentStep';

/*
 * «Pruébalo y elige cómo atiende» (0.15.0, docs/diseno/enfoque-v3.md §5; investigación de competencia #4, #5 y #6): tres
 * preguntas típicas del negocio para tocar y un campo para la propia, con la respuesta real del agente (`POST
 * agent/sandbox`, no se envía a nadie). Cada respuesta se aprueba («Así está bien») o se corrige («Yo lo diría así»,
 * queda como respuesta para esa pregunta). Después, cuándo responde (siempre, si el equipo no responde o fuera del
 * horario) y «Dejarlo atendiendo» (`POST onboarding/agent/start`). Con WhatsApp conectado, el enlace para escribirle
 * desde el celular. Sin IA, sin el agente en el plan o sin permiso, el paso lo explica y deja seguir.
 */

const WHEN: AgentWhen[] = ['always', 'no_reply', 'out_of_hours'];

interface Line {
    role: 'user' | 'assistant';
    content: string;
    /** El turno de prueba, para aprobarlo o corregirlo. */
    turn?: string;
    failed?: boolean;
}

function replyText(result: SandboxResult, t: TFunction): { text: string; failed: boolean } {
    if (result.reply && result.reply.trim() !== '') {
        return { text: result.reply, failed: false };
    }
    if (result.status === 'failed') {
        return { text: t('onboarding.wizard.try.practice.failed', { message: result.error?.message || t('onboarding.wizard.try.practice.failedGeneric') }), failed: true };
    }
    return { text: t('onboarding.wizard.try.practice.handoff'), failed: false };
}

function Review({ line, question }: { line: Line & { turn: string }; question: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const review = useReviewTurn(workspace.id);
    const teach = useTeachTurn(workspace.id);
    const [done, setDone] = useState<'ok' | 'fixed' | null>(null);
    const [editing, setEditing] = useState(false);
    const [text, setText] = useState('');

    if (done !== null) {
        return (
            <p className="igr:mt-1.5 igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:text-success" role="status">
                <Check className="igr:size-3.5" aria-hidden />
                {t(done === 'ok' ? 'onboarding.wizard.try.review.okDone' : 'onboarding.wizard.try.review.fixDone')}
            </p>
        );
    }
    if (editing) {
        return (
            <form
                className="igr:mt-2 igr:space-y-2"
                onSubmit={(e) => {
                    e.preventDefault();
                    if (text.trim() === '') return;
                    teach.mutate(
                        { id: line.turn, question, answer: text.trim() },
                        {
                            onSuccess: () => setDone('fixed'),
                            onError: (err) => toast.error(isApiError(err) && err.message !== '' ? err.message : t('errors.generic')),
                        },
                    );
                }}
            >
                <Label htmlFor={`fix-${line.turn}`} className="igr:sr-only">
                    {t('onboarding.wizard.try.review.fixLabel')}
                </Label>
                <Textarea
                    id={`fix-${line.turn}`}
                    rows={3}
                    maxLength={2000}
                    autoFocus
                    value={text}
                    placeholder={t('onboarding.wizard.try.review.fixLabel')}
                    onChange={(e) => setText(e.target.value)}
                />
                <div className="igr:flex igr:gap-2">
                    <Button type="submit" size="sm" loading={teach.isPending} disabled={text.trim() === ''}>
                        {t('onboarding.wizard.try.review.save')}
                    </Button>
                    <Button type="button" size="sm" variant="ghost" onClick={() => setEditing(false)}>
                        {t('onboarding.wizard.try.review.cancel')}
                    </Button>
                </div>
            </form>
        );
    }
    return (
        <div className="igr:mt-1.5 igr:flex igr:flex-wrap igr:gap-1.5">
            <Button
                size="sm"
                variant="outline"
                loading={review.isPending}
                onClick={() => review.mutate({ id: line.turn, status: 'ok' }, { onSuccess: () => setDone('ok'), onError: () => toast.error(t('errors.generic')) })}
            >
                <CheckCheck aria-hidden />
                {t('onboarding.wizard.try.review.ok')}
            </Button>
            <Button
                size="sm"
                variant="ghost"
                onClick={() => {
                    setText(line.content);
                    setEditing(true);
                }}
            >
                <PencilLine aria-hidden />
                {t('onboarding.wizard.try.review.fix')}
            </Button>
        </div>
    );
}

function Practice({ practice }: { practice: string[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const sandbox = useSandbox(workspace.id);
    const [lines, setLines] = useState<Line[]>([]);
    const [draft, setDraft] = useState('');
    const end = useRef<HTMLDivElement>(null);

    const ask = (text: string) => {
        const question = text.trim();
        if (question === '' || sandbox.isPending) return;
        const history: Line[] = [...lines.filter((l) => !l.failed), { role: 'user', content: question }];
        setLines((l) => [...l, { role: 'user', content: question }]);
        setDraft('');
        sandbox.mutate(
            // Lo publicado (0.17.0): lo que aprobó en «Tu agente aprende» ya está publicado y es lo que atenderá.
            { messages: history.map(({ role, content }) => ({ role, content })), config: 'published' },
            {
                onSuccess: (result) => {
                    const reply = replyText(result, t);
                    setLines((l) => [...l, { role: 'assistant', content: reply.text, turn: result.id, failed: reply.failed }]);
                },
                onError: (err) => {
                    const message = isApiError(err) && err.message !== '' ? err.message : t('onboarding.wizard.try.practice.failedGeneric');
                    setLines((l) => [...l, { role: 'assistant', content: t('onboarding.wizard.try.practice.failed', { message }), failed: true }]);
                },
                onSettled: () => window.setTimeout(() => end.current?.scrollIntoView({ block: 'nearest', behavior: 'smooth' }), 50),
            },
        );
    };
    const asked = new Set(lines.filter((l) => l.role === 'user').map((l) => l.content));

    return (
        <section aria-labelledby="try-practice-title" className="igr:overflow-hidden igr:rounded-2xl igr:border igr:bg-card">
            <div className="igr:flex igr:items-center igr:gap-2 igr:border-b igr:bg-muted/30 igr:px-4 igr:py-3">
                <Bot className="igr:size-4 igr:text-primary" aria-hidden />
                <h2 id="try-practice-title" className="igr:text-support igr:font-semibold igr:text-foreground">
                    {t('onboarding.wizard.try.practice.title')}
                </h2>
            </div>
            <div className="igr:max-h-[420px] igr:space-y-3 igr:overflow-y-auto igr:px-4 igr:py-4" aria-live="polite">
                {lines.map((line, i) => {
                    const question =
                        line.role === 'assistant'
                            ? (lines
                                  .slice(0, i)
                                  .reverse()
                                  .find((l) => l.role === 'user')?.content ?? '')
                            : '';
                    return (
                        <div key={i} className={cn('igr:flex igr:flex-col', line.role === 'user' ? 'igr:items-end' : 'igr:items-start')}>
                            <span className="igr:sr-only">{t(line.role === 'user' ? 'onboarding.wizard.try.practice.customer' : 'onboarding.wizard.try.practice.agent')}: </span>
                            <p
                                className={cn(
                                    'igr:max-w-[85%] igr:rounded-2xl igr:px-3.5 igr:py-2 igr:text-support igr:whitespace-pre-line',
                                    line.role === 'user' ? 'igr:rounded-br-md igr:bg-primary igr:text-primary-foreground' : 'igr:rounded-bl-md igr:bg-muted igr:text-foreground',
                                    line.failed && 'igr:bg-warning/12 igr:text-foreground',
                                )}
                            >
                                {line.content}
                            </p>
                            {line.role === 'assistant' && line.turn && !line.failed ? <Review line={{ ...line, turn: line.turn }} question={question} /> : null}
                        </div>
                    );
                })}
                {sandbox.isPending ? (
                    <p className="igr:flex igr:items-center igr:gap-2 igr:text-caption igr:text-muted-foreground" role="status">
                        <span className="igr:flex igr:gap-1" aria-hidden>
                            <span className="igr:size-1.5 igr:animate-bounce igr:rounded-full igr:bg-muted-foreground" />
                            <span className="igr:size-1.5 igr:animate-bounce igr:rounded-full igr:bg-muted-foreground [animation-delay:120ms]" />
                            <span className="igr:size-1.5 igr:animate-bounce igr:rounded-full igr:bg-muted-foreground [animation-delay:240ms]" />
                        </span>
                        {t('onboarding.wizard.try.practice.typing')}
                    </p>
                ) : null}
                <div ref={end} />
                {practice.filter((q) => !asked.has(q)).length > 0 ? (
                    <div className="igr:flex igr:flex-wrap igr:gap-2">
                        {practice
                            .filter((q) => !asked.has(q))
                            .map((q) => (
                                <button
                                    key={q}
                                    type="button"
                                    disabled={sandbox.isPending}
                                    onClick={() => ask(q)}
                                    className="igr:rounded-full igr:border igr:bg-card igr:px-3 igr:py-1.5 igr:text-left igr:text-support igr:text-foreground igr:transition-colors igr:hover:border-primary/40 igr:hover:bg-brand-soft/40 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:disabled:opacity-60"
                                >
                                    {q}
                                </button>
                            ))}
                    </div>
                ) : null}
            </div>
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    ask(draft);
                }}
                className="igr:flex igr:gap-2 igr:border-t igr:p-3">
                <Label htmlFor="try-question" className="igr:sr-only">
                    {t('onboarding.wizard.try.practice.label')}
                </Label>
                <Input id="try-question" value={draft} maxLength={1000} placeholder={t('onboarding.wizard.try.practice.placeholder')} onChange={(e) => setDraft(e.target.value)} />
                <Button type="submit" disabled={draft.trim() === '' || sandbox.isPending} aria-label={t('onboarding.wizard.try.practice.send')}>
                    <Send aria-hidden />
                    <span className="igr:max-sm:sr-only">{t('onboarding.wizard.try.practice.send')}</span>
                </Button>
            </form>
        </section>
    );
}

export function TryStep({
    state,
    base,
    onBack,
    onNext,
    onGoTo,
    busy,
}: {
    state: Onboarding;
    base: string;
    onBack: () => void;
    onNext: () => void;
    onGoTo: (step: 'channels') => void;
    busy: boolean;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const step = stepOf(state, 'try');
    const available = step?.available === true;
    const canManage = workspace.abilities.includes('manageInbox');
    const ai = step?.ai === true;
    const start = useStartAgent(workspace.id);
    const [when, setWhen] = useState<AgentWhen | null>(null);
    const current = step?.agent;
    const on = current !== undefined && current.enabled && current.mode !== 'off';
    const chosen = when ?? initialWhen(current);
    const changed = !on || chosen !== current.when || current.mode !== 'auto';
    const phone = waMeLink(step?.whatsapp_number, t('onboarding.wizard.try.phone.text'));
    const active = available && canManage && ai;

    const turnOn = () =>
        start.mutate(chosen, {
            onError: (e) => toast.error(isApiError(e) && e.message !== '' ? e.message : t('errors.generic')),
        });

    return (
        <StepFrame
            state={state}
            step="try"
            title={t('onboarding.wizard.try.title')}
            description={t('onboarding.wizard.try.description')}
            onBack={onBack}
            onNext={onNext}
            nextLabel={!active || on ? t('onboarding.wizard.next') : t('onboarding.wizard.skipStep')}
            busy={busy}
        >
            {!available ? (
                <AgentUnavailable kind="plan" base={base} scope="try" />
            ) : !canManage ? (
                <AgentUnavailable kind="ask" base={base} scope="try" />
            ) : !ai ? (
                <Callout tone="info">{t('onboarding.wizard.try.noAi')}</Callout>
            ) : (
                <div className="igr:space-y-7">
                    <Practice practice={step.practice ?? []} />

                    <fieldset>
                        <legend className="igr:mb-3 igr:text-body igr:font-semibold igr:text-foreground">{t('onboarding.wizard.try.when.legend')}</legend>
                        <div className="igr:grid igr:gap-3 igr:md:grid-cols-3">
                            {WHEN.map((w) => (
                                <ChoiceCard
                                    key={w}
                                    name="agent-when"
                                    value={w}
                                    checked={chosen === w}
                                    onChange={(v) => setWhen(v as AgentWhen)}
                                    title={t(`onboarding.wizard.try.when.${w}.title`)}
                                    description={t(`onboarding.wizard.try.when.${w}.body`)}
                                    size="sm"
                                    badge={w === 'always' ? <Badge variant="brand">{t('onboarding.wizard.try.when.recommended')}</Badge> : undefined}
                                />
                            ))}
                        </div>
                        <div className="igr:mt-4 igr:flex igr:flex-wrap igr:items-center igr:gap-3">
                            {on ? (
                                <p className="igr:flex igr:items-center igr:gap-2 igr:text-support igr:font-medium igr:text-foreground" role="status">
                                    <StatusDot tone="success" />
                                    {t('onboarding.wizard.try.on')}
                                    <span className="igr:font-normal igr:text-muted-foreground">· {t('onboarding.wizard.try.onWhen', { context: current.when })}</span>
                                </p>
                            ) : null}
                            {changed ? (
                                <Button variant={on ? 'outline' : 'brand'} onClick={turnOn} loading={start.isPending} className={on ? undefined : 'igr:w-full igr:sm:w-auto'}>
                                    {on ? t('onboarding.wizard.try.change') : t('onboarding.wizard.try.start')}
                                    {on ? null : <ArrowRight aria-hidden />}
                                </Button>
                            ) : null}
                        </div>
                    </fieldset>

                    {on && step.channel_connected !== true ? (
                        <Callout
                            tone="warning"
                            icon={MessageCircle}
                            action={
                                <Button size="sm" variant="outline" onClick={() => onGoTo('channels')}>
                                    {t('onboarding.wizard.try.connect')}
                                </Button>
                            }
                        >
                            {t('onboarding.wizard.try.noChannel')}
                        </Callout>
                    ) : null}

                    {phone ? (
                        <div className="igr:flex igr:flex-col igr:gap-3 igr:rounded-2xl igr:border igr:bg-card igr:p-5 igr:sm:flex-row igr:sm:items-center">
                            <span className="igr:flex igr:size-11 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-xl igr:bg-success/12 igr:text-success" aria-hidden>
                                <Smartphone className="igr:size-5" />
                            </span>
                            <div className="igr:min-w-0 igr:flex-1">
                                <p className="igr:text-body igr:font-semibold igr:text-foreground">{t('onboarding.wizard.try.phone.title')}</p>
                                <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t('onboarding.wizard.try.phone.body')}</p>
                            </div>
                            <Button asChild variant="outline" className="igr:shrink-0">
                                <a href={phone} target="_blank" rel="noreferrer">
                                    <MessageCircle aria-hidden />
                                    {t('onboarding.wizard.try.phone.cta')}
                                </a>
                            </Button>
                        </div>
                    ) : null}
                </div>
            )}
        </StepFrame>
    );
}
