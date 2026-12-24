import { ChevronRight, CircleCheck } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CARD_ROW, CARD_ROW_LINK, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { AgentUnavailable, NoAi } from '@/features/onboarding/steps/AgentStep';
import { Practice } from '@/features/onboarding/steps/Practice';
import { cn } from '@/lib/cn';
import type { KitApplied, KitPartKey } from './types';
import { useLockAt } from './usePlaces';

/** Las que son una sola cosa: contarlas no dice nada. */
const WHOLE: readonly KitPartKey[] = ['agent', 'pipeline'];

/** Dónde se revisa cada cosa (relativo a /w/:ws). */
const WHERE: Record<KitPartKey, string> = {
    agent: 'bandeja/agente?seccion=conocimiento&parte=instrucciones',
    procedures: 'bandeja/agente?seccion=conocimiento&parte=procedimientos',
    faqs: 'bandeja/agente?seccion=conocimiento',
    tests: 'bandeja/agente?seccion=probar&parte=casos',
    pipeline: 'leads',
    labels: 'bandeja/agente?seccion=atiende&parte=ordenar',
    fields: 'bandeja/agente?seccion=atiende&parte=ordenar',
    flows: 'flujos',
    templates: 'plantillas',
    quick_replies: 'bandeja',
    services: 'agenda?pestana=servicios',
};

/**
 * Lo último (0.89.0): el agente para probarlo con preguntas de verdad de ese oficio, y lo que quedó, con el enlace para revisarlo. En
 * la configuración inicial va sin enlaces: cada uno sacaría del recorrido. Lo que todavía no se abre (la bandeja sin un canal
 * conectado) va sin enlace y dice qué falta. Lo que no se pudo guardar se dice con su nombre y se
 * reintenta solo eso.
 */
export function KitDone({ result, base, links, onRetry, retrying }: { result: KitApplied; base: string; links: boolean; onRetry: () => void; retrying: boolean }) {
    const { t } = useTranslation();
    const { preview, done, failed } = result;
    const lockAt = useLockAt(base);
    // Con el agente ya atendiendo, las respuestas no están en «Lo que sabe»: esperan a que alguien las apruebe.
    const review = (key: KitPartKey) => key === 'faqs' && preview.try.live;
    const where = (key: KitPartKey) => (review(key) ? 'bandeja/agente?seccion=revisar' : WHERE[key]);
    const changed = preview.parts.flatMap((part) => {
        const n = done[part.key];
        return n !== undefined && n.added + n.updated + n.asked > 0 ? [{ key: part.key, ...n }] : [];
    });
    const name = (key: KitPartKey | 'profile') => (key === 'profile' ? t('kits.done.profile') : t(`kits.parts.${key}`));
    return (
        <div className="igr:space-y-5">
            {failed.length > 0 ? (
                <Callout
                    tone="danger"
                    title={t('kits.done.failedTitle')}
                    action={
                        <Button size="sm" variant="outline" onClick={onRetry} loading={retrying}>
                            {t('kits.done.retry')}
                        </Button>
                    }
                >
                    {t('kits.done.failedBody', { parts: failed.map((f) => name(f.part)).join(', ') })}
                </Callout>
            ) : null}

            {preview.try.available ? <Practice practice={preview.kit.practice} config="draft" /> : preview.try.included ? <NoAi reason={preview.try.reason} base={base} scope="try" /> : <AgentUnavailable kind="plan" base={base} scope="try" />}

            {changed.length > 0 ? (
                <Card className="igr:overflow-hidden">
                    <CardHeading title={t('kits.done.listTitle')} description={links ? t('kits.done.listHint') : undefined} />
                    <ul className={CARD_ROWS}>
                        {changed.map((c) => {
                            const row = (
                                <>
                                    <CircleCheck className="igr:size-4 igr:shrink-0 igr:text-success-icon" aria-hidden />
                                    <span className="igr:min-w-0 igr:flex-1 igr:text-muted-foreground">
                                        <span className="igr:font-medium igr:text-foreground">{name(c.key)}</span>
                                        {c.added > 0 && !WHOLE.includes(c.key) && !review(c.key) ? <span className="igr:tabular-nums"> · {c.added}</span> : null}
                                        {c.updated > 0 ? ` · ${t('kits.done.updated', { count: c.updated })}` : null}
                                    </span>
                                    {review(c.key) && c.added + c.asked > 0 ? (
                                        <Badge variant="warning">{t('kits.done.toReview', { count: c.added + c.asked })}</Badge>
                                    ) : c.asked > 0 ? (
                                        <Badge variant="warning">{t('kits.done.asked', { count: c.asked })}</Badge>
                                    ) : null}
                                </>
                            );
                            return (
                                <li key={c.key}>
                                    {links && lockAt(where(c.key)) === null ? (
                                        <Link to={`${base}/${where(c.key)}`} className={cn(CARD_ROW, CARD_ROW_LINK, 'igr:min-h-11 igr:py-2.5 igr:text-support')}>
                                            {row}
                                            <ChevronRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                        </Link>
                                    ) : (
                                        <div className={cn(CARD_ROW, 'igr:py-2.5 igr:text-support')}>{row}</div>
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                </Card>
            ) : null}
            {links && changed.some((c) => lockAt(where(c.key))?.kind === 'channel') ? <p className="igr:px-1 igr:text-support igr:text-muted-foreground">{t('kits.done.needsChannel')}</p> : null}
            {preview.blanks.some((b) => b.value === '') ? <p className="igr:px-1 igr:text-support igr:text-muted-foreground">{t('kits.done.questions')}</p> : null}
        </div>
    );
}
