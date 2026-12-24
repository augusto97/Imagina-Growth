import { HandHelping, type LucideIcon, ThumbsUp } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { TOUCH_TALL } from '@/components/ui/touch';
import { formatScore } from '@/features/agent/quality';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { placeId } from './comeBack';
import type { PersonQuality, TopicScore } from './quality';

/**
 * Cómo atiende una persona: su promedio (desde `min` chats), qué le sale bien y en qué ayudarle. El promedio va sin color y sin destacarse a
 * propósito: no es un semáforo ni un puesto. Tocar un tema muestra sus chats. `wide`: arriba de los chats de esa persona, a todo el ancho y
 * sin repetir su nombre, que ya es el título.
 */
export function PersonCard({ p, min, topic = null, onTopic, onSee, wide = false }: { p: PersonQuality; min: number; topic?: string | null; onTopic: (id: string) => void; onSee?: () => void; wide?: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const average = p.average === null ? null : formatScore(p.average, workspace.locale);
    const lists: { title: string; Icon: LucideIcon; tone: string; rows: TopicScore[]; figure: (r: TopicScore) => string }[] = [
        { title: t(p.me ? 'inboxQuality.card.goodMine' : 'inboxQuality.card.good'), Icon: ThumbsUp, tone: 'igr:text-success-icon', rows: p.good, figure: (r) => t('inboxQuality.card.topicChats', { count: r.chats }) },
        {
            title: t(p.me ? 'inboxQuality.card.helpMine' : 'inboxQuality.card.help'),
            Icon: HandHelping,
            tone: 'igr:text-primary',
            rows: p.help,
            figure: (r) => (r.low > 0 ? t('inboxQuality.card.lowNotes', { count: r.low }) : t('inboxQuality.card.topicChats', { count: r.chats })),
        },
    ];
    const shown = lists.filter((l) => l.rows.length > 0);
    const figure =
        average === null ? null : (
            <p className="igr:shrink-0 igr:text-section igr:font-semibold igr:text-foreground igr:tabular-nums">
                <span className="igr:sr-only">{t('inboxQuality.card.average', { average })}</span>
                <span aria-hidden>
                    {average}
                    <span className="igr:ml-0.5 igr:text-support igr:font-normal igr:text-muted-foreground">/5</span>
                </span>
            </p>
        );
    const count = (
        <p className="igr:text-support igr:text-muted-foreground">
            {t('inboxQuality.card.chats', { count: p.chats })}
            {p.excluded > 0 ? <span className="igr:block igr:text-caption">{t('inboxQuality.card.excluded', { count: p.excluded })}</span> : null}
        </p>
    );
    return (
        <Card id={wide ? undefined : placeId(p.id)} className={cn('igr:flex igr:flex-col', wide && 'igr:@container')}>
            <div className={cn('igr:flex igr:flex-1 igr:flex-col igr:gap-4 igr:p-4 igr:sm:p-5', wide && 'igr:@2xl:flex-row igr:@2xl:gap-8')}>
                {wide ? (
                    <div className="igr:@2xl:w-48 igr:@2xl:shrink-0">
                        {figure}
                        {count}
                    </div>
                ) : (
                    <div className="igr:flex igr:items-start igr:gap-3">
                        <Avatar name={p.name} seed={p.id} />
                        <div className="igr:min-w-0 igr:flex-1">
                            <h3 className="igr:truncate igr:text-heading igr:font-semibold igr:text-foreground">
                                {p.name}
                                {p.me ? <span className="igr:font-normal igr:text-muted-foreground"> {t('inboxQuality.card.you')}</span> : null}
                            </h3>
                            {count}
                        </div>
                        {figure}
                    </div>
                )}
                {p.average === null ? (
                    <Note wide={wide}>{t('inboxQuality.card.few', { min })}</Note>
                ) : shown.length === 0 ? (
                    <Note wide={wide}>{t('inboxQuality.card.even')}</Note>
                ) : (
                    <div className={cn('igr:grid igr:flex-1 igr:content-start igr:gap-4', wide && 'igr:max-w-3xl igr:@lg:grid-cols-2 igr:@lg:gap-8')}>
                        {shown.map((l) => (
                            <Topics key={l.title} {...l} as={wide ? 'h3' : 'h4'} topic={wide ? topic : undefined} onTopic={onTopic} />
                        ))}
                    </div>
                )}
            </div>
            {onSee ? (
                <div className="igr:border-t igr:p-1.5">
                    <Button size="sm" variant="ghost" className="igr:w-full" onClick={onSee}>
                        {t(p.me ? 'inboxQuality.card.seeMine' : 'inboxQuality.card.see')}
                        <span className="igr:sr-only">: {p.name}</span>
                    </Button>
                </div>
            ) : null}
        </Card>
    );
}

function Note({ wide, children }: { wide: boolean; children: ReactNode }) {
    return <p className={cn('igr:text-support igr:text-pretty igr:text-muted-foreground', wide && 'igr:@2xl:flex-1')}>{children}</p>;
}

/** `topic`: el que se está viendo; undefined, si tocar uno lleva a sus chats en lugar de filtrarlos aquí. */
function Topics({
    title,
    Icon,
    tone,
    rows,
    figure,
    as: Heading,
    topic,
    onTopic,
}: {
    title: string;
    Icon: LucideIcon;
    tone: string;
    rows: TopicScore[];
    figure: (r: TopicScore) => string;
    as: 'h3' | 'h4';
    topic: string | null | undefined;
    onTopic: (id: string) => void;
}) {
    return (
        <div>
            <Heading className="igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:font-medium igr:text-muted-foreground">
                <Icon className={cn('igr:size-3.5 igr:shrink-0', tone)} aria-hidden />
                {title}
            </Heading>
            <ul className="igr:mt-1 igr:-mx-2">
                {rows.map((r) => (
                    <li key={r.id}>
                        <button
                            type="button"
                            aria-pressed={topic === undefined ? undefined : topic === r.id}
                            onClick={() => onTopic(r.id)}
                            className={cn(
                                'igr:flex igr:min-h-8 igr:w-full igr:items-center igr:gap-3 igr:rounded-md igr:px-2 igr:py-1 igr:text-left igr:text-support igr:transition-colors igr:outline-none igr:hover:bg-accent igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                                TOUCH_TALL,
                                topic === r.id && 'igr:bg-brand-soft igr:text-brand-soft-foreground',
                            )}
                        >
                            <span className="igr:min-w-0 igr:flex-1 igr:break-words">{r.name}</span>{' '}
                            <span className={cn('igr:shrink-0 igr:text-caption igr:tabular-nums', topic === r.id ? 'igr:text-brand-soft-foreground' : 'igr:text-muted-foreground')}>{figure(r)}</span>
                        </button>
                    </li>
                ))}
            </ul>
        </div>
    );
}
