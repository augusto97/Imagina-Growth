import { CalendarX2, ChevronRight, CircleCheck, Clock, Equal, type LucideIcon, MessageCircleQuestion, Plug, RotateCcw } from 'lucide-react';
import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROW_LINK, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { IconTile } from '@/components/ui/icon-tile';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { type Friction, type FrictionKind, type FrictionResult, frictionTitle, type FrictionsResponse, frictionWhy, resultText, taughtText, useFrictionLink } from './frictions';

/** Renglones de la tarjeta: con frenos que atender, de lo que ya se contestó basta lo último. */
const ROWS = 3;

/**
 * «Lo que más te frena», arriba de «Cómo va» (0.89.0, docs/diseno/se-mantiene-solo.md §6): hasta tres renglones con qué pasa, en cuántos chats y un
 * botón; debajo, si sirvió lo que ya se contestó. Sin nada que decir no hay tarjeta. Quien no administra la bandeja la ve sin el botón.
 */
export function FrictionsCard({ frictions }: { frictions: FrictionsResponse }) {
    const { t } = useTranslation();
    const { days, data: rows } = frictions;
    const results = frictions.results.slice(0, Math.max(1, ROWS - rows.length));
    if (rows.length + results.length === 0) return null;
    const title = t('agentFrictions.title');
    return (
        <Card role="region" aria-label={title} className="igr:@container igr:mb-4 igr:overflow-hidden">
            <CardHeading as="h3" title={title} description={rows.length > 0 ? t('agentFrictions.help', { days }) : t('agentFrictions.clear')} />
            <ul className={CARD_ROWS}>
                {rows.map((row, i) => (
                    <FrictionRow key={row.id} row={row} lead={i === 0} />
                ))}
                {results.map((result) => (
                    <ResultRow key={result.id} result={result} />
                ))}
            </ul>
        </Card>
    );
}

const ICONS: Record<FrictionKind, LucideIcon> = { unknown: MessageCircleQuestion, again: RotateCcw, slots: CalendarX2, action: Plug };

/** Como un punto de «Para hoy»: con espacio, los botones van a la derecha; lo primero lleva el botón lleno. */
function FrictionRow({ row, lead }: { row: Friction; lead: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const link = useFrictionLink();
    const title = useId();
    const why = frictionWhy(row, t, workspace.locale);
    const fix = row.to === null ? null : row.question !== null ? link(row.id) : { to: `/w/${workspace.id}/${row.to}` };
    return (
        <li className={cn(CARD_ROW, 'igr:items-start igr:py-3.5 igr:@2xl:items-center')}>
            <IconTile icon={ICONS[row.kind]} tone={row.kind === 'action' ? 'amber' : 'slate'} size="sm" className="igr:mt-0.5 igr:@2xl:mt-0" />
            <div className="igr:flex igr:min-w-0 igr:flex-1 igr:flex-col igr:gap-2.5 igr:@2xl:flex-row igr:@2xl:items-center igr:@2xl:gap-6">
                <div className="igr:min-w-0 igr:@2xl:flex-1">
                    <p id={title} className="igr:text-body igr:font-medium igr:text-pretty igr:break-words igr:text-foreground">
                        {frictionTitle(row, t)}
                    </p>
                    {why === null ? null : <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{why}</p>}
                </div>
                <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:empty:hidden igr:@2xl:shrink-0 igr:@2xl:flex-row-reverse">
                    {fix === null ? null : (
                        <Button asChild size="sm" variant={lead ? 'default' : 'outline'}>
                            <Link {...fix} aria-describedby={title}>
                                {t(`agentFrictions.do.${row.kind}`)}
                            </Link>
                        </Button>
                    )}
                    {row.kind === 'action' ? null : (
                        <Button asChild size="sm" variant={fix === null ? 'outline' : 'ghost'}>
                            <Link {...link(row.id, true)} aria-describedby={title}>
                                {t('agentFrictions.seeChats')}
                            </Link>
                        </Button>
                    )}
                </div>
            </div>
        </li>
    );
}

/** El verde solo cuando de verdad bajó. */
const STATES: Record<FrictionResult['state'], { icon: LucideIcon; tone: string }> = {
    better: { icon: CircleCheck, tone: 'igr:text-success-icon' },
    quiet: { icon: CircleCheck, tone: 'igr:text-muted-foreground' },
    early: { icon: Clock, tone: 'igr:text-muted-foreground' },
    flat: { icon: Equal, tone: 'igr:text-muted-foreground' },
};

function ResultRow({ result }: { result: FrictionResult }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const link = useFrictionLink();
    const { icon: Icon, tone } = STATES[result.state];
    return (
        <li>
            <Link {...link(result.id)} className={cn(CARD_ROW, CARD_ROW_LINK, 'igr:text-support')}>
                <span aria-hidden className="igr:flex igr:w-7 igr:shrink-0 igr:justify-center igr:self-start">
                    <Icon className={cn('igr:mt-0.5 igr:size-4', tone)} />
                </span>
                <span className="igr:min-w-0 igr:flex-1">
                    <span className="igr:block igr:font-medium igr:break-words igr:text-foreground">{t('agentFrictions.result.title', { about: taughtText(result, t) })}</span>
                    <span className="igr:mt-0.5 igr:block igr:text-pretty igr:text-muted-foreground">{resultText(result, t, workspace.locale)}</span>
                </span>
                <ChevronRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
            </Link>
        </li>
    );
}
