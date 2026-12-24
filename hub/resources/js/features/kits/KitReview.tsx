import { Bot, ChevronRight, CircleCheck, Lock, Minus, ShieldCheck } from 'lucide-react';
import type { TFunction } from 'i18next';
import { Fragment, useId } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Badge, type BadgeProps } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { Fold, InlineFold } from '@/components/ui/fold';
import { Checkbox } from '@/components/ui/input';
import { cn } from '@/lib/cn';
import { Filled, type KitWords } from './Filled';
import { countPart, partMode, partOn, type PickedParts } from './logic';
import { firstNames } from './names';
import type { KitGroup, KitItem, KitItemState, KitPart, KitPartKey } from './types';

/*
 * «Esto queda listo para que lo revises» (0.89.0): primero, cómo responderá el agente una pregunta de verdad; después, una tarjeta por
 * tema con lo que trae el oficio. La casilla quita una parte; al tocarla se abre lo que trae, con los datos del negocio ya puestos. Lo
 * que ya se tiene se dice y no se repite.
 */

const GROUPS: KitGroup[] = ['agent', 'customers', 'messages', 'bookings'];

/** Lo que se lee de corrido se ve completo; lo largo se abre uno por uno. */
const LONG: readonly KitPartKey[] = ['agent', 'procedures', 'tests'];
const isLong = (item: KitItem) => item.detail.length > 2 || item.detail.some((d) => d.text.includes('\n'));

const STATE_TONE: Partial<Record<KitItemState, BadgeProps['variant']>> = { have: 'success', update: 'default', waiting: 'warning', ask: 'warning', asked: 'warning' };

/** Lo que trae, con palabras de ese oficio: de qué se trata el agente, las etapas en orden o los primeros nombres. */
function contents(t: TFunction, part: KitPart, summary: string): string {
    if (part.key === 'agent') return summary;
    if (part.key === 'pipeline') return part.items[0]?.detail[0]?.text ?? '';
    const names = firstNames(
        t,
        part.items.map((i) => i.title),
    );
    return /[.!?]$/.test(names) ? names : `${names}.`;
}

/** Una parte en un renglón: lo que trae si es nueva, o cuánto ya se tiene y cuánto se agrega. */
function partLine(t: TFunction, part: KitPart, summary: string): string {
    if (part.blocked !== null) return part.blocked;
    const mode = partMode(part);
    if (mode === 'done') return t('kits.line.done');
    if (mode === 'none') return t('kits.line.none');
    const c = countPart(part);
    if (c.has + c.asked + c.out + c.updates === 0) return contents(t, part, summary);
    const has = c.has + c.asked;
    const adds = c.adds + c.asks + c.waiting;
    // Si a todo lo que falta le falta un dato, no se promete que se agrega: se dice qué espera.
    const onlyWaiting = c.waiting > 0 && adds === c.waiting;
    return [
        adds > 0 && has > 0 ? t(onlyWaiting ? 'kits.line.haveWaiting' : 'kits.line.have', { have: has, total: c.total, count: adds }) : null,
        c.updates > 0 ? t('kits.line.updates', { count: c.updates }) : null,
        c.waiting > 0 && !(onlyWaiting && has > 0) ? t('kits.line.waiting', { count: c.waiting }) : null,
        c.out > 0 ? t('kits.line.out', { count: c.out }) : null,
    ]
        .filter(Boolean)
        .join(' ');
}

/** Las etapas en fila, como se ven en el embudo. */
function Stages({ text }: { text: string }) {
    const stages = text.split(' → ');
    return (
        <span className="igr:mt-1 igr:flex igr:flex-wrap igr:items-center igr:gap-1">
            {stages.map((stage, i) => (
                <Fragment key={stage}>
                    {i > 0 ? <ChevronRight className="igr:size-3.5 igr:text-muted-foreground/70" aria-hidden /> : null}
                    <span className="igr:rounded-md igr:bg-muted igr:px-2 igr:py-0.5 igr:text-caption igr:text-foreground">{stage}</span>
                </Fragment>
            ))}
        </span>
    );
}

function Detail({ item, stages, words }: { item: KitItem; stages: boolean; words: KitWords }) {
    return (
        <div className="igr:mt-1 igr:space-y-1.5 igr:text-support igr:text-muted-foreground">
            {item.reason ? <p className="igr:text-caption">{item.reason}</p> : null}
            {item.detail.map((d, i) => (
                <div key={i} className="igr:whitespace-pre-line igr:text-pretty">
                    {d.label ? <span className={cn('igr:font-medium igr:text-foreground', d.text.includes('\n') && 'igr:block')}>{d.label}: </span> : null}
                    {stages && i === 0 ? <Stages text={d.text} /> : <Filled text={d.text} words={words} />}
                </div>
            ))}
        </div>
    );
}

function Item({ item, part, words }: { item: KitItem; part: KitPartKey; words: KitWords }) {
    const { t } = useTranslation();
    const name = (
        <span className="igr:flex igr:min-w-0 igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-0.5 igr:text-left">
            <span className={cn('igr:min-w-0 igr:font-medium', item.state === 'have' || item.state === 'gone' || item.state === 'skip' || item.state === 'full' ? 'igr:text-muted-foreground' : 'igr:text-foreground')}>{item.title}</span>
            {item.state !== 'new' ? <Badge variant={STATE_TONE[item.state] ?? 'secondary'}>{t(`kits.state.${item.state}`)}</Badge> : null}
        </span>
    );
    const detail = <Detail item={item} stages={part === 'pipeline'} words={words} />;
    return <li className="igr:py-2.5 igr:text-support">{LONG.includes(part) && isLong(item) ? <InlineFold label={name}>{detail}</InlineFold> : <>{name}{detail}</>}</li>;
}

/** Lo que responderá el agente a una pregunta de verdad de ese oficio: la primera que no espera ningún dato. */
function Sample({ parts }: { parts: KitPart[] }) {
    const { t } = useTranslation();
    const id = useId();
    const faq = parts.find((p) => p.key === 'faqs' && p.blocked === null)?.items.find((i) => i.state === 'new' && i.needs.length === 0 && i.detail.length > 0);
    if (faq === undefined) return null;
    return (
        <section aria-labelledby={id} className="igr-chat-bg-dots igr:space-y-2 igr:rounded-xl igr:border igr:p-4 igr:text-support igr:sm:p-5">
            <h2 id={id} className="igr:sr-only">
                {t('kits.review.sample')}
            </h2>
            <p className="igr:w-fit igr:max-w-[85%] igr:rounded-2xl igr:rounded-bl-md igr:border igr:bg-card igr:px-3.5 igr:py-2 igr:shadow-xs">{faq.title}</p>
            <div className="igr:ml-auto igr:w-fit igr:max-w-[85%] igr:rounded-2xl igr:rounded-br-md igr:border igr:border-ai-line igr:bg-ai-soft igr:px-3.5 igr:py-2 igr:shadow-xs">
                <p className="igr:mb-0.5 igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:font-medium igr:text-ai">
                    <Bot className="igr:size-3.5 igr:shrink-0" aria-hidden />
                    {t('kits.review.sampleBy')}
                </p>
                <p className="igr:text-pretty">{faq.detail[0]?.text}</p>
            </div>
        </section>
    );
}

function PartRow({ part, on, onToggle, words, base, summary }: { part: KitPart; on: boolean; onToggle: (on: boolean) => void; words: KitWords; base: string; summary: string }) {
    const { t } = useTranslation();
    const id = useId();
    const mode = partMode(part);
    // La que cambia algo en uso lo dice en el renglón, sin tener que abrirla.
    const warned = part.optional && part.notice !== null;
    const label = t(`kits.parts.${part.key}`);
    // El agente es uno solo: contar sus instrucciones no dice nada. Del embudo se cuentan las etapas.
    const count = part.key === 'agent' ? null : part.key === 'pipeline' ? (part.items[0]?.detail[0]?.text.split(' → ').length ?? 0) : part.items.length;
    return (
        <li className="igr:relative">
            {/* Encima del renglón y no adentro: la casilla quita la parte; el renglón la abre. */}
            <span className="igr:absolute igr:top-3.5 igr:left-4 igr:z-10 igr:flex igr:sm:left-5">
                {mode === 'choose' ? (
                    <Checkbox checked={on} onChange={(e) => onToggle(e.target.checked)} aria-label={t('kits.review.pick', { part: label })} />
                ) : mode === 'blocked' ? (
                    <Lock className="igr:mt-px igr:size-4 igr:text-muted-foreground" aria-hidden />
                ) : mode === 'done' ? (
                    <CircleCheck className="igr:mt-px igr:size-4 igr:text-success-icon" aria-hidden />
                ) : (
                    <Minus className="igr:mt-px igr:size-4 igr:text-muted-foreground" aria-hidden />
                )}
            </span>
            <Fold
                label={
                    <span id={id} className={cn('igr:block igr:pl-7', mode === 'choose' && !on && 'igr:text-muted-foreground')}>
                        {label}
                        {count !== null ? <span className="igr:font-normal igr:text-muted-foreground igr:tabular-nums"> · {count}</span> : null}
                    </span>
                }
                hint={<span className="igr:ml-7 igr:block igr:text-pretty">{warned ? part.notice : partLine(t, part, summary)}</span>}
            >
                {/* En el celular, lo que trae empieza debajo de la casilla: el renglón queda más ancho. */}
                <div className="igr:px-4 igr:pb-3 igr:sm:pr-5 igr:sm:pl-12">
                    {part.notice && !warned ? <p className="igr:mb-1 igr:rounded-lg igr:bg-muted/60 igr:px-3 igr:py-2 igr:text-support igr:text-muted-foreground">{part.notice}</p> : null}
                    {mode === 'blocked' ? (
                        <Button asChild size="sm" variant="outline" className="igr:mb-1">
                            <Link to={`${base}/facturacion`}>{t('kits.review.plans')}</Link>
                        </Button>
                    ) : null}
                    <ul className="igr:divide-y" aria-labelledby={id}>
                        {part.items.map((item) => (
                            <Item key={item.key} item={item} part={part.key} words={words} />
                        ))}
                    </ul>
                </div>
            </Fold>
        </li>
    );
}

export function KitReview({ parts, picked, onToggle, words, base, summary }: { parts: KitPart[]; picked: PickedParts; onToggle: (part: KitPartKey, on: boolean) => void; words: KitWords; base: string; summary: string }) {
    const { t } = useTranslation();
    const keeps = parts.some((p) => countPart(p).has > 0);
    return (
        <div className="igr:space-y-4">
            <Sample parts={parts} />
            {GROUPS.map((group) => {
                const own = parts.filter((p) => p.group === group);
                if (own.length === 0) return null;
                return (
                    <Card key={group} className="igr:overflow-hidden">
                        <CardHeading title={t(`kits.groups.${group}`)} className="igr:py-3 igr:sm:py-3.5" />
                        <ul className={CARD_ROWS}>
                            {own.map((part) => (
                                <PartRow key={part.key} part={part} on={partOn(part, picked)} onToggle={(on) => onToggle(part.key, on)} words={words} base={base} summary={summary} />
                            ))}
                        </ul>
                    </Card>
                );
            })}
            {keeps ? (
                <p className="igr:flex igr:items-start igr:gap-2 igr:px-1 igr:text-support igr:text-muted-foreground">
                    <ShieldCheck className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-success-icon" aria-hidden />
                    {t('kits.review.safe')}
                </p>
            ) : null}
        </div>
    );
}
