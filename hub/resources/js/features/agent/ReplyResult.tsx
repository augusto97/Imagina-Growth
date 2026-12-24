import { Undo2 } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { InlineFold } from '@/components/ui/fold';
import { Progress } from '@/components/ui/progress';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { formatDate, formatDateTime } from '@/lib/format';
import { ChangeList } from './ChangeRow';
import { reviewLink } from './origin';
import { expectedText } from './quality';
import { Said } from './ReplyBasisView';
import { checkBlocked, checkOutcome, type CheckProblem, type Correction, type CorrectionCheck, type CorrectionProblems, costText, type FailedTest, notRun } from './reply';

/*
 * Cómo quedó una corrección (0.87.0, inteligencia.md §6.25): si está aplicada, en revisión o deshecha, y qué dijo la comprobación en una
 * frase, con «Deshacer». El resultado se queda en la ventana, no en un aviso que se va a los 10 segundos.
 */
export function ReplyResult({
    correction: c,
    problems,
    error,
    onUndo,
    undoing,
    onCheck,
    checking,
    onAgain,
    onClose,
}: {
    correction: Correction;
    /** Lo que no se pudo hacer además de aplicarla. */
    problems: CorrectionProblems;
    error: ReactNode;
    onUndo: () => void;
    undoing: boolean;
    onCheck: () => void;
    checking: boolean;
    onAgain: () => void;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const undone = c.status === 'undone';
    const outcome = c.check !== null && !undone ? checkOutcome(c.check) : null;
    const trouble = Object.values(problems).filter((p) => p !== '');
    const canCheck = c.status === 'applied' && c.tests !== null && checkBlocked(c.tests, false) === null && (outcome === null || outcome === 'error');
    // Si no respondió como se quería, lo que sigue es corregirla otra vez.
    const again = undone || outcome === 'own';
    return (
        <>
            <DialogHeader>
                <DialogTitle>{t(undone ? 'agentReply.result.titleUndone' : c.status === 'sent' ? 'agentReply.result.titleSent' : 'agentReply.result.titleApplied')}</DialogTitle>
                {undone ? null : (
                    <DialogDescription>
                        {t(c.mine ? 'agentReply.result.byMe' : c.by !== null ? 'agentReply.result.by' : 'agentReply.result.bySomeone', { name: c.by, when: formatDateTime(c.at, workspace.locale, workspace.timezone) })}
                    </DialogDescription>
                )}
            </DialogHeader>
            <div className="igr:space-y-4">
                {undone ? (
                    <Callout tone="success" title={t('agentReply.result.undone')}>
                        {t('agentReply.result.undoneBody')}
                    </Callout>
                ) : c.status === 'sent' ? (
                    <SentNotice />
                ) : c.check !== null ? (
                    <CheckResult check={c.check} />
                ) : (
                    <Callout tone="success" title={t('agentReply.result.applied')}>
                        {t('agentReply.result.appliedBody')}
                    </Callout>
                )}
                {trouble.length > 0 ? (
                    <Callout tone="warning" title={t('agentReply.result.problems')}>
                        {trouble.map((p) => (
                            <p key={p}>{p}</p>
                        ))}
                    </Callout>
                ) : null}
                {c.changes.length > 0 && !undone ? (
                    <InlineFold label={<span className="igr:font-medium">{t('agentReply.result.changes')}</span>} defaultOpen={c.check === null}>
                        <div className="igr:mt-2">
                            <ChangeList changes={c.changes} editable={false} />
                        </div>
                    </InlineFold>
                ) : null}
                {c.test !== null && !undone && outcome !== 'running' ? <p className="igr:text-support igr:text-muted-foreground">{t('agentReply.result.test', { name: c.test.name })}</p> : null}
                {canCheck && c.tests !== null ? <p className="igr:text-support igr:text-muted-foreground">{costText(c.tests, false, t)}</p> : null}
                {error}
            </div>
            <DialogFooter>
                {c.can_undo && !undone ? (
                    <Button type="button" variant="outline" className="igr:mr-auto" onClick={onUndo} loading={undoing}>
                        <Undo2 aria-hidden />
                        {t('agentReply.result.undo')}
                    </Button>
                ) : null}
                {canCheck ? (
                    <Button type="button" variant="outline" onClick={onCheck} loading={checking}>
                        {t(outcome === null ? 'agentReply.result.check' : 'agentReply.result.checkAgain')}
                    </Button>
                ) : null}
                {again ? (
                    <Button type="button" variant={undone ? 'outline' : 'default'} onClick={onAgain}>
                        {t('agentReply.result.fixAgain')}
                    </Button>
                ) : null}
                {outcome === 'own' ? null : (
                    <Button type="button" className={outcome === 'error' && canCheck ? 'igr:max-sm:w-full' : undefined} onClick={onClose}>
                        {t(outcome === 'running' ? 'common.close' : 'agentReply.result.done')}
                    </Button>
                )}
            </DialogFooter>
        </>
    );
}

/** Espera a quien administra el agente; si es quien mira, puede ir a revisarla. */
function SentNotice() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const manages = useCan('manageInbox');
    return (
        <Callout
            tone="info"
            title={t('agentReply.result.sent')}
            action={
                manages ? (
                    <Button asChild size="sm" variant="outline">
                        <Link to={reviewLink(workspace.id)}>{t('agentReply.result.sentGo')}</Link>
                    </Button>
                ) : undefined
            }
        >
            {t(manages ? 'agentReply.result.sentBodyManager' : 'agentReply.result.sentBody')}
        </Callout>
    );
}

/** Cómo salió la comprobación, en una frase; debajo, lo que responde ahora y lo que falló. */
function CheckResult({ check }: { check: CorrectionCheck }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const outcome = checkOutcome(check);
    if (outcome === 'running') {
        const going = t('agentReply.result.checking', { done: check.done, total: check.total });
        return (
            <div className="igr:space-y-2">
                <p role="status" className="igr:text-support igr:font-medium igr:tabular-nums">
                    {going}
                </p>
                <Progress value={check.total > 0 ? check.done / check.total : 0} label={going} />
                <p className="igr:text-support igr:text-muted-foreground">{t('agentReply.result.checkingBody')}</p>
            </div>
        );
    }
    const { own, broken, still, first } = check;
    const alone = broken.length === 1;
    const title = {
        good: () => t(own !== null ? 'agentReply.result.good' : 'agentReply.result.goodOthers'),
        broken: () => t(`agentReply.result.${own !== null ? 'broken' : 'brokenOthers'}${alone ? '' : 'Many'}`, { name: broken[0]?.name, count: broken.length }),
        own: () => t('agentReply.result.own'),
        error: () => t('agentReply.result.error'),
    }[outcome]();
    const names = (list: FailedTest[]) => new Intl.ListFormat(workspace.locale, { type: 'conjunction' }).format(list.map((f) => `«${f.name}»`));
    const missed = outcome === 'error' ? 0 : notRun(check);
    const worse = broken.map((f, i) => (
        <div key={f.id ?? i}>
            {alone && outcome === 'broken' ? null : <p className="igr:font-medium">{f.name}</p>}
            {f.why !== null ? <Why why={f.why} /> : null}
            {f.before_at !== null ? <p>{t('agentReply.result.before', { date: formatDate(f.before_at, workspace.locale, workspace.timezone) })}</p> : null}
        </div>
    ));
    return (
        <div className="igr:space-y-3">
            <Callout tone={outcome === 'good' ? 'success' : 'warning'} title={title}>
                {outcome === 'own' && own?.why ? <Why why={own.why} /> : null}
                {outcome === 'broken' && broken.some((f) => f.why !== null || f.before_at !== null || !alone) ? <div className="igr:space-y-2">{worse}</div> : null}
                {outcome === 'error' ? <p>{t('agentReply.result.errorBody')}</p> : null}
            </Callout>
            {own?.reply ? <Said who={t('agentReply.result.now')} text={own.reply} ai /> : null}
            {outcome === 'own' && broken.length > 0 ? (
                <div className="igr:space-y-2 igr:text-support">
                    <p>{t('agentReply.result.ownBroken', { count: broken.length })}</p>
                    {worse}
                </div>
            ) : null}
            {still.length + first.length + missed > 0 ? (
                <div className="igr:space-y-1 igr:text-support igr:text-muted-foreground">
                    {still.length > 0 ? <p>{t('agentReply.result.still', { count: still.length, names: names(still) })}</p> : null}
                    {first.length > 0 ? <p>{t('agentReply.result.first', { count: first.length, names: names(first) })}</p> : null}
                    {missed > 0 ? <p>{t('agentReply.result.notRun', { count: missed })}</p> : null}
                </div>
            ) : null}
        </div>
    );
}

/** Por qué falló una prueba: el motivo de quien la revisó o, si no lo dijo, lo que se esperaba. */
function Why({ why }: { why: CheckProblem }) {
    const { t } = useTranslation();
    if (why.reason) return <p>{t('agentReply.result.why', { reason: why.reason })}</p>;
    if (why.check) return <p>{t('agentReply.result.expected', { what: t(`agent.tests.check.${why.check}`, { expected: expectedText(why.expected, t) }) })}</p>;
    return why.text ? <p>{t(why.kind === 'must_not' ? 'agentReply.result.mustNot' : 'agentReply.result.must', { what: why.text })}</p> : null;
}

/** Se abrió desde «Corregida» y ya no lo está: alguien la deshizo mientras tanto. */
export function ReplyGone({ onAgain, onClose }: { onAgain: () => void; onClose: () => void }) {
    const { t } = useTranslation();
    return (
        <>
            <DialogHeader>
                <DialogTitle>{t('agentReply.result.titleUndone')}</DialogTitle>
                <DialogDescription>{t('agentReply.result.undoneBody')}</DialogDescription>
            </DialogHeader>
            <DialogFooter>
                <Button type="button" variant="outline" onClick={onAgain}>
                    {t('agentReply.result.fixAgain')}
                </Button>
                <Button type="button" onClick={onClose}>
                    {t('agentReply.result.done')}
                </Button>
            </DialogFooter>
        </>
    );
}
