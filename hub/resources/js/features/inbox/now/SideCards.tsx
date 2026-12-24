import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS, CardContent, CardHeading } from '@/components/ui/card';
import { Select } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import type { ClockContext } from '../teamStatus';
import { ShareButton } from './ActionsCard';
import { useSaveWatch } from './api';
import { FigureButton } from './FigureButton';
import { type Figure, type InboxNow, type NowTeam, type QueueWatch, waitedFor, waitLimit } from './now';

/** Qué hace la IA en este momento, con el enlace a su configuración. Por qué no puede responder lo dice arriba, con el arreglo. */
export function AiCard({ ai, onShow }: { ai: InboxNow['ai']; onShow: (figure: Figure) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const alone = ai.state === 'auto' && ai.alone > 0;
    const text = ai.state === 'off' ? 'off' : ai.state === 'no_ai' ? 'noAi' : ai.state === 'assist' ? 'assist' : ai.team_hours ? 'teamHours' : 'idle';
    return (
        <Card>
            <CardHeading
                title={t('inboxNow.ai.title')}
                description={alone && !ai.team_hours ? undefined : t(`inboxNow.ai.${text}`)}
                action={
                    <Button asChild size="sm" variant="ghost" className="igr:-my-1 igr:-mr-2 igr:pointer-coarse:-my-2">
                        <Link to={`/w/${workspace.id}/bandeja/agente`}>{t(ai.state === 'off' ? 'inboxNow.ai.setUp' : 'inboxNow.ai.open')}</Link>
                    </Button>
                }
            />
            {alone ? (
                <CardContent className="igr:-mt-2 igr:pt-0 igr:sm:pt-0">
                    <FigureButton label={t('inboxNow.ai.alone', { count: ai.alone })} onClick={() => onShow({ of: 'ai' })}>
                        {t('inboxNow.ai.alone', { count: ai.alone })}
                    </FigureButton>
                </CardContent>
            ) : null}
        </Card>
    );
}

/** La cola de cada equipo: los que esperan sin que nadie del equipo los haya tomado. */
export function TeamsCard({ teams, clock, onShow }: { teams: NowTeam[]; clock: ClockContext; onShow: (figure: Figure) => void }) {
    const { t } = useTranslation();
    if (teams.length === 0) return null;
    return (
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('inboxNow.teams.title')} />
            <ul className={CARD_ROWS}>
                {teams.map((team) => {
                    const time = waitedFor(team.since, clock.now);
                    const queue = time === '' ? t('inboxNow.teams.queue', { count: team.waiting }) : t('inboxNow.teams.queued', { count: team.waiting, time });
                    return (
                        <li key={team.id} className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1.5 igr:px-4 igr:py-3 igr:sm:px-5">
                            <div className="igr:min-w-0 igr:flex-1 igr:basis-32">
                                <p className="igr:truncate igr:text-support igr:font-medium igr:text-foreground">{team.name}</p>
                                <p className="igr:text-caption igr:text-muted-foreground">{team.online === 0 ? t('inboxNow.teams.nobody') : t('inboxNow.teams.online', { count: team.online })}</p>
                            </div>
                            <div className={cn('igr:flex igr:flex-wrap igr:items-center igr:gap-2', team.waiting > 0 && 'igr:max-sm:w-full')}>
                                <FigureButton empty={team.waiting === 0} late={team.late > 0} label={t('inboxNow.teams.queueLabel', { name: team.name, figure: queue })} onClick={() => onShow({ of: 'team', team })}>
                                    {team.waiting === 0 ? t('inboxNow.teams.empty') : queue}
                                </FigureButton>
                                {team.waiting > 0 && team.online > 0 ? (
                                    <ShareButton team={team.id} label={t('inboxNow.teams.shareLabel', { name: team.name })}>
                                        {t('inboxNow.teams.share')}
                                    </ShareButton>
                                ) : null}
                            </div>
                        </li>
                    );
                })}
            </ul>
        </Card>
    );
}

const CHATS = [1, 3, 5, 10, 20, 50];
const MINUTES = [5, 10, 15, 30, 60, 120];

/** Lo guardado siempre está entre las opciones, aunque sea un número que no se ofrece. */
const withValue = (options: number[], value: number) => (options.includes(value) ? options : [...options, value].sort((a, b) => a - b));

/** «Avísame»: para quien no tiene la pestaña abierta. De cada quien, y apagado hasta que lo prende. */
export function WatchCard({ watch }: { watch: QueueWatch }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveWatch(workspace.id);
    return (
        <Card>
            <CardContent className="igr:space-y-3 igr:pt-4 igr:sm:pt-5">
                <Switch checked={watch.on} onCheckedChange={(on) => save.mutate({ ...watch, on })} label={t('inboxNow.watch.label')} description={t('inboxNow.watch.help')} />
                {watch.on ? (
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:text-support igr:text-foreground">
                        <span>{t('inboxNow.watch.when')}</span>
                        <Select aria-label={t('inboxNow.watch.chats')} className="igr:h-8 igr:w-auto" value={watch.chats} onChange={(e) => save.mutate({ ...watch, chats: Number(e.target.value) })}>
                            {withValue(CHATS, watch.chats).map((count) => (
                                <option key={count} value={count}>
                                    {t('inboxNow.waiting.count', { count })}
                                </option>
                            ))}
                        </Select>
                        <span>{t('inboxNow.watch.over')}</span>
                        <Select aria-label={t('inboxNow.watch.minutes')} className="igr:h-8 igr:w-auto" value={watch.minutes} onChange={(e) => save.mutate({ ...watch, minutes: Number(e.target.value) })}>
                            {withValue(MINUTES, watch.minutes).map((minutes) => (
                                <option key={minutes} value={minutes}>
                                    {waitLimit(minutes, t)}
                                </option>
                            ))}
                        </Select>
                    </div>
                ) : null}
            </CardContent>
        </Card>
    );
}
