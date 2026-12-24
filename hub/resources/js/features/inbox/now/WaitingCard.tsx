import { MessageCircleQuestion } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Avatar } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROW_LINK, CARD_ROWS, CardFooter, CardHeading } from '@/components/ui/card';
import { HelpTip } from '@/components/ui/help-tip';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { ChannelBadge } from '../ChannelIcon';
import type { ClockContext } from '../teamStatus';
import { ShareButton } from './ActionsCard';
import { type Figure, type InboxNow, nowActions, waitedFor, waitedText } from './now';

/** En el celular bastan los primeros: los demás, en la lista. */
const PHONE_ROWS = 5;

/** «Quién espera»: los que más llevan, con quién los tiene; tocar uno abre su chat. Es la regla de la lista (`WaitingChats`). */
export function WaitingCard({ now, clock, onShow }: { now: InboxNow; clock: ClockContext; onShow: (figure: Figure) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const phone = useMedia(PHONE_QUERY);
    const { total, rows } = now.waiting;
    const first = waitedFor(now.waiting.since, clock.now);
    // Si ya se ofrece arriba, no se repite.
    const share = now.ownerless.waiting > 0 && now.online > 0 && !nowActions(now).some((a) => a.kind === 'ownerless');
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading
                title={t('inboxNow.waiting.title')}
                help={<HelpTip content={t('inboxNow.waiting.help')} label={t('inboxNow.waiting.title')} />}
                description={total === 0 ? t('inboxNow.waiting.none') : [t('inboxNow.waiting.count', { count: total }), total > 1 && first !== '' ? t('inboxNow.waiting.first', { time: first }) : ''].filter(Boolean).join(', ')}
                action={
                    total > 1 ? (
                        <Button size="sm" variant="ghost" className="igr:-my-1 igr:-mr-2 igr:pointer-coarse:-my-2" onClick={() => onShow({ of: 'waiting' })}>
                            {t('inboxNow.waiting.all', { total })}
                        </Button>
                    ) : undefined
                }
            />
            {rows.length > 0 ? (
                <ul className={CARD_ROWS}>
                    {rows.slice(0, phone ? PHONE_ROWS : undefined).map((row) => (
                        <li key={row.id}>
                            <Link to={`/w/${workspace.id}/bandeja/${row.id}${row.asks ? '?accion=contestar' : ''}`} className={cn(CARD_ROW, CARD_ROW_LINK, 'igr:py-2.5')}>
                                <span className="igr:relative igr:shrink-0">
                                    <Avatar name={row.name} seed={row.id} />
                                    {row.channel !== null ? <ChannelBadge channel={row.channel} /> : null}
                                </span>
                                <span className="igr:min-w-0 igr:flex-1">
                                    <span className="igr:block igr:truncate igr:text-support igr:font-medium igr:text-foreground">{row.name}</span>
                                    <span className="igr:block igr:truncate igr:text-caption igr:text-muted-foreground">{[row.assignee?.name ?? t('inboxNow.waiting.unassigned'), row.team].filter(Boolean).join(' · ')}</span>
                                    {row.asks ? (
                                        <span className="igr:flex igr:items-center igr:gap-1 igr:text-caption igr:text-muted-foreground">
                                            <MessageCircleQuestion className="igr:size-3 igr:shrink-0 igr:text-warning-icon" aria-hidden />
                                            {t('home.conv.asks')}
                                        </span>
                                    ) : null}
                                </span>
                                <span className={cn('igr:shrink-0 igr:text-caption igr:tabular-nums', row.late ? 'igr:font-medium igr:text-warning' : 'igr:text-muted-foreground')}>{waitedText(row.since, clock.now, t)}</span>
                            </Link>
                        </li>
                    ))}
                </ul>
            ) : null}
            {share ? (
                <CardFooter className="igr:justify-between">
                    <button
                        type="button"
                        onClick={() => onShow({ of: 'ownerless' })}
                        className="igr:rounded-sm igr:py-1 igr:text-left igr:text-support igr:text-foreground igr:underline-offset-4 igr:outline-none igr:hover:underline igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:pointer-coarse:py-3"
                    >
                        {t('inboxNow.waiting.ownerless', { count: now.ownerless.waiting })}
                    </button>
                    <ShareButton />
                </CardFooter>
            ) : null}
        </Card>
    );
}
