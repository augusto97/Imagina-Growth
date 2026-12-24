import { BellRing, BookOpen, Coins, ListChecks, type LucideIcon, MessageCircleQuestion, Scale, Search, ShieldAlert, ShieldCheck, ShieldQuestion, Timer, UsersRound } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { SandboxActionNotes, useActionTools } from './Actions';
import { isActionTool } from './actions';
import { cachedShare, sandboxVerdict, secondsLabel, statusBadge } from './logic';
import { SandboxOrganizeNotes } from './Organize';
import type { AiFailure, SandboxResult } from './types';

/** Lo que revisa antes de cada respuesta: se ve mientras la conversación está vacía (0.61.0). */
const CHECKS: readonly { key: string; icon: LucideIcon }[] = [
    { key: 'knowledge', icon: BookOpen },
    { key: 'rules', icon: ListChecks },
    { key: 'numbers', icon: Scale },
    { key: 'team', icon: UsersRound },
];

/**
 * El panel de «Pruébalo en vivo» (0.61.0, como el de Intercom Fin al lado del chat): antes de escribir, qué revisa el
 * agente en cada respuesta; después, qué hizo en la última (estado, si sus cifras tienen respaldo, qué procedimientos
 * siguió y qué consultó, cuánto tardó y costó, y si pasaría el chat o le avisaría a tu equipo). Nada de esto se envía.
 */
export function SandboxInspector({ last, handoffReason, className }: { last: SandboxResult | null; handoffReason: string; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    // Las acciones propias (0.22.0) se nombran como las llamó el dueño.
    const tools = useActionTools([]);
    const verdict = last ? sandboxVerdict(last) : null;
    const seconds = last ? secondsLabel(last.latency_ms, workspace.locale) : null;
    // Lo que no sabe y en un chat real le preguntaría al equipo (0.87.0), y lo que le pediría permiso para hacer (0.90.0).
    const team = last?.validation?.ask_team ?? [];
    const asks = team.filter((a) => a.kind !== 'approval');
    const wants = team.filter((a) => a.kind === 'approval');
    // Lo que hizo cada acción lo dice su propia línea (0.90.0): una que cambia algo no es una consulta.
    const looked = (last?.tool_calls ?? []).filter((c) => !isActionTool(c.name));

    return (
        <aside aria-labelledby="sandbox-inspector-title" data-testid="sandbox-inspector" className={cn('igr:flex igr:min-w-0 igr:flex-col igr:gap-4', className)}>
            <div>
                <h4 id="sandbox-inspector-title" className="igr:text-support igr:font-semibold">
                    {t('agent.sandbox.inspector.title')}
                </h4>
                <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">{t(last ? 'agent.sandbox.inspector.lastHelp' : 'agent.sandbox.lastEmpty')}</p>
            </div>

            {last === null ? (
                <div>
                    <p className="igr:mb-2 igr:text-caption igr:font-medium igr:text-muted-foreground">{t('agent.sandbox.inspector.checksTitle')}</p>
                    <ul className="igr:space-y-3">
                        {CHECKS.map((c) => (
                            <li key={c.key} className="igr:flex igr:items-start igr:gap-2.5">
                                <c.icon className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                <span className="igr:min-w-0 igr:text-caption igr:leading-5">
                                    <span className="igr:block igr:font-medium igr:text-foreground">{t(`agent.sandbox.inspector.checks.${c.key}.title`)}</span>
                                    <span className="igr:text-muted-foreground">{t(`agent.sandbox.inspector.checks.${c.key}.body`)}</span>
                                </span>
                            </li>
                        ))}
                    </ul>
                </div>
            ) : (
                <>
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                        <Badge variant={statusBadge(last.status)}>{t(`agent.status.${last.status}`)}</Badge>
                        {/* Sin respuesta no hay cifras que verificar. */}
                        {verdict !== null ? (
                            <span className={cn('igr:inline-flex igr:items-center igr:gap-1 igr:text-caption igr:font-medium', verdict === 'unverified' ? 'igr:text-destructive' : 'igr:text-success')}>
                                {verdict === 'unverified' ? <ShieldAlert className="igr:size-3.5" aria-hidden /> : <ShieldCheck className="igr:size-3.5" aria-hidden />}
                                {t(verdict === 'unverified' ? 'agent.page.test.unverified' : 'agent.page.test.verified')}
                            </span>
                        ) : null}
                    </div>
                    <ul className="igr:space-y-2 igr:text-caption" aria-label={t('agent.sandbox.inspector.facts')}>
                        {(last.procedures ?? []).length > 0 ? (
                            <Fact icon={ListChecks}>{t('agent.procedures.used', { list: (last.procedures ?? []).map((p) => p.name).join(', ') })}</Fact>
                        ) : null}
                        {looked.length > 0 ? (
                            <Fact icon={Search}>{t('agent.page.test.used', { list: looked.map((c) => tools.label(c.name)).join(', ') })}</Fact>
                        ) : last.tool_calls.length === 0 && (last.status === 'replied' || last.status === 'suggested') ? (
                            <Fact icon={Search} muted>
                                {t('agent.sandbox.inspector.noTools')}
                            </Fact>
                        ) : null}
                        {seconds ? <Fact icon={Timer}>{t('agent.page.test.tookSeconds', { seconds })}</Fact> : null}
                        {last.usage && last.usage.cost_usd !== null ? (
                            <Fact icon={Coins}>
                                {t('agent.page.test.cost', {
                                    cost: last.usage.cost_usd.toLocaleString(workspace.locale, { minimumFractionDigits: 4, maximumFractionDigits: 4 }),
                                    cached: cachedShare(last.usage),
                                })}
                            </Fact>
                        ) : null}
                    </ul>
                    <SandboxActionNotes last={last} />
                    <SandboxOrganizeNotes ops={last.organize} />
                    {last.status === 'failed' && last.error ? <SandboxFailure failure={last.error} /> : null}
                    {last.status === 'handoff' ? (
                        <Callout tone="warning" title={t('agent.sandbox.handoffTitle', { reason: handoffReason })}>
                            {last.handoff_summary ? (
                                <>
                                    <span className="igr:font-medium">{t('agent.sandbox.handoffSummary')}</span> {last.handoff_summary}
                                </>
                            ) : (
                                t('agent.sandbox.handoffNoSummary')
                            )}
                        </Callout>
                    ) : null}
                    {asks.length > 0 ? (
                        <Callout tone="brand" icon={MessageCircleQuestion} title={t('inbox.question.wouldAsk', { questions: asks.map((a) => a.question).join(' ') })}>
                            {t('agent.sandbox.wouldAskBody')}
                        </Callout>
                    ) : null}
                    {wants.length > 0 ? (
                        <Callout tone="brand" icon={ShieldQuestion} title={t('inbox.approval.wouldAsk', { what: wants.map((a) => a.question).join(' ') })}>
                            {t('agent.sandbox.wouldWantBody')}
                        </Callout>
                    ) : null}
                    {last.team_notified ? (
                        <Callout tone="brand" icon={BellRing} title={t('agent.sandbox.notifiedTitle', { what: t(`agent.sandbox.notified.${last.team_notified}`, { defaultValue: t('agent.sandbox.notified.other') }) })}>
                            {t('agent.sandbox.notifiedBody')}
                        </Callout>
                    ) : null}
                </>
            )}
        </aside>
    );
}

function Fact({ icon: Icon, muted = false, children }: { icon: LucideIcon; muted?: boolean; children: ReactNode }) {
    return (
        <li className={cn('igr:flex igr:items-start igr:gap-2', muted && 'igr:text-muted-foreground')}>
            <Icon className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
            <span className="igr:min-w-0 igr:break-words">{children}</span>
        </li>
    );
}

/** Por qué el agente no respondió en la prueba (0.5.1): en palabras, con el detalle para el administrador y dónde arreglarlo. */
export function SandboxFailure({ failure }: { failure: AiFailure }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const fixTo = failure.fix === 'platform_ai' ? `/w/${workspace.id}/plataforma?pestana=ajustes&seccion=ai` : failure.fix === 'plan' ? `/w/${workspace.id}/facturacion` : failure.fix === 'own_ai' ? `/w/${workspace.id}/ia` : null;

    return (
        <Callout tone="danger" title={t('agent.sandbox.failedTitle')}>
            <p>{failure.message}</p>
            {failure.detail ? <p className="igr:mt-1 igr:font-mono igr:text-caption igr:break-words igr:text-muted-foreground">{t('agent.sandbox.failedDetail', { detail: failure.detail })}</p> : null}
            {fixTo ? (
                <Button asChild size="sm" variant="outline" className="igr:mt-2">
                    <Link to={fixTo}>{t(failure.fix === 'plan' ? 'agent.sandbox.fixPlan' : failure.fix === 'own_ai' ? 'agent.aiUnavailable.goAiSettings' : 'agent.sandbox.fixAi')}</Link>
                </Button>
            ) : null}
        </Callout>
    );
}
