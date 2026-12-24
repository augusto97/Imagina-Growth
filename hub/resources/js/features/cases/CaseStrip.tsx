import { ChevronRight, LifeBuoy, RotateCcw } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { TOUCH_TALL } from '@/components/ui/touch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { useLiveCases } from './api';
import { type CaseClock, caseDay, dayOf, deadline, statusKey } from './cases';
import { CaseHost, useCaseDoor } from './door';
import type { CaseBrief } from './types';
import { TONE_TEXT, useCaseClock } from './words';

/** «hasta el 19 de enero»; el que se vence hoy o ya se venció lo dice. */
function until(c: CaseBrief, clock: CaseClock): string {
    return c.tone === 'late' || c.tone === 'today' ? deadline(c, clock).text : clock.t('cases.strip.until', { day: caseDay(c.due_on, clock) });
}

/**
 * Los casos de la persona sobre su chat (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.3): «Caso 1042 · En revisión · hasta el 19 de enero». Un toque lo
 * abre a un lado, sin salir del chat. Si solo tiene uno que ya se respondió y volvió a escribir, lo dice: puede ser por lo mismo y se puede volver a
 * abrir. El que lleva otra persona y no se puede ver sale con quien lo tiene.
 */
export function CaseStrip({ chat, cases }: { chat: string; cases: CaseBrief[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [open] = useCaseDoor();
    useLiveCases(workspace.id, open);
    return (
        <>
            {cases.length > 0 ? (
                <ul aria-label={t('cases.strip.label')} className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-1 igr:border-b igr:bg-muted/40 igr:px-1.5 igr:py-0.5 igr:md:px-2.5" data-testid="case-strip">
                    {cases.map((c, i) => (
                        <li key={c.number} className="igr:min-w-0">
                            <One c={c} short={i > 0} />
                        </li>
                    ))}
                </ul>
            ) : null}
            <CaseHost rows={cases} chat={chat} />
        </>
    );
}

/** `short`: del segundo en adelante, solo su número y cuánto falta. */
function One({ c, short }: { c: CaseBrief; short: boolean }) {
    const { t } = useTranslation();
    const [, look] = useCaseDoor();
    const clock = useCaseClock();
    const solved = c.status === 'resolved';
    const id = c.id;
    const Icon = solved ? RotateCcw : LifeBuoy;
    const line = (
        <>
            {short ? null : <Icon className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />}
            <span className="igr:min-w-0 igr:text-left igr:text-pretty">
                {solved ? (
                    t(id !== null && c.reopen_until !== null ? 'cases.strip.solvedAsk' : 'cases.strip.solved', { number: c.number, day: c.resolved_at !== null ? caseDay(dayOf(c.resolved_at, clock.timeZone), clock) : '' })
                ) : (
                    <>
                        <span className="igr:font-medium igr:text-foreground">{t('cases.number', { number: c.number })}</span>
                        {short ? null : <> · {t(`cases.status.${statusKey(c)}`)}</>} · <span className={c.tone !== null && c.tone !== 'ok' ? TONE_TEXT[c.tone] : undefined}>{until(c, clock)}</span>
                    </>
                )}
                {id === null && c.owner?.name ? <> · {t('cases.ownerIs', { name: c.owner.name })}</> : null}
            </span>
            {c.news !== null ? <Badge variant="info">{t(`cases.news.${c.news}`)}</Badge> : null}
            {id !== null ? <ChevronRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden /> : null}
        </>
    );
    const shape = 'igr:flex igr:min-h-8 igr:max-w-full igr:items-center igr:gap-1.5 igr:rounded-md igr:px-1.5 igr:text-support igr:text-muted-foreground';
    if (id === null) return <p className={shape}>{line}</p>;
    return (
        <button type="button" onClick={() => look(id)} className={cn(shape, TOUCH_TALL, 'igr:outline-none igr:transition-colors igr:hover:bg-accent igr:focus-visible:ring-2 igr:focus-visible:ring-ring')}>
            {line}
        </button>
    );
}
