import { Hourglass } from 'lucide-react';
import { type ComponentProps, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROW, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { errorMessage } from '@/features/contacts/errors';
import { lazyDialog } from '@/features/inbox/lazyDialog';
import { useNow } from '@/hooks/useNow';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { leftText, liveMoments, type Moment, type MomentsResponse, useMoments, useRemoveMoment, useSaveMoment } from './api';
import type { MomentDialog } from './MomentDialog';

const LazyMomentDialog = lazyDialog<ComponentProps<typeof MomentDialog>>(() => import('./MomentDialog').then((m) => m.MomentDialog));

/**
 * Los avisos del momento al abrir el agente (0.93.0, docs/diseno/reglas-y-ritmo.md §4), en todas las secciones: si hay uno puesto se ve antes de
 * cambiar nada, con lo que le queda, quién lo puso y cómo quitarlo. Sin ninguno, en «Resumen» (`invite`), una línea para poner uno; en las demás
 * secciones no aparece.
 */
export function Moments({ invite = false }: { invite?: boolean }) {
    const { workspace } = useWorkspace();
    const now = useNow();
    const data = useMoments(workspace.id, useCan('useInbox')).data;
    // `undefined`: cerrado; null: uno nuevo.
    const [editing, setEditing] = useState<string | null | undefined>(undefined);
    if (data === undefined) return null;
    const live = liveMoments(data.data, now);
    const add = () => setEditing(null);
    return (
        <>
            {live.length > 0 ? <List data={data} live={live} onAdd={add} onChange={setEditing} /> : invite && data.can_add ? <Invite onAdd={add} /> : null}
            <LazyMomentDialog open={editing !== undefined} moment={editing ?? null} onClose={() => setEditing(undefined)} />
        </>
    );
}

function Invite({ onAdd }: { onAdd: () => void }) {
    const { t } = useTranslation();
    return (
        <Card role="region" aria-label={t('agentMoments.title')} className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2.5 igr:px-4 igr:py-3">
            <Hourglass className="igr:size-4 igr:shrink-0 igr:text-muted-foreground igr:max-sm:self-start igr:max-sm:mt-0.5" aria-hidden />
            <p className="igr:min-w-0 igr:flex-1 igr:basis-56 igr:text-support igr:text-pretty igr:text-muted-foreground">{t('agentMoments.invite')}</p>
            <Button size="sm" variant="outline" className="igr:max-sm:ml-7" onClick={onAdd}>
                {t('agentMoments.add')}
            </Button>
        </Card>
    );
}

function List({ data, live, onAdd, onChange }: { data: MomentsResponse; live: Moment[]; onAdd: () => void; onChange: (id: string) => void }) {
    const { t } = useTranslation();
    const full = live.length >= data.max;
    return (
        <Card role="region" aria-label={t('agentMoments.title')} className="igr:overflow-hidden">
            <CardHeading
                title={t('agentMoments.title')}
                description={!data.agent_on ? t('agentMoments.offTitle') : full ? t('agentMoments.full', { max: data.max }) : t('agentMoments.help')}
                action={
                    data.can_add && !full ? (
                        <Button size="sm" variant="outline" onClick={onAdd}>
                            {t('agentMoments.another')}
                        </Button>
                    ) : undefined
                }
            />
            <ul className={CARD_ROWS}>
                {live.map((moment) => (
                    <Row key={moment.id} moment={moment} onChange={() => onChange(moment.id)} />
                ))}
            </ul>
        </Card>
    );
}

function Row({ moment: m, onChange }: { moment: Moment; onChange: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const now = useNow();
    const remove = useRemoveMoment(workspace.id);
    const again = useSaveMoment(workspace.id);
    const fail = (e: unknown) => void toast.error(errorMessage(e, t));
    const detail = [
        `${t('agentMoments.until', { until: m.until })}, ${leftText(m.ends_at, now, t)}`,
        m.by ? t('agentMoments.by', { name: m.by }) : '',
        m.incident ? t('agentMoments.because', { name: m.incident.name }) : '',
    ].filter(Boolean);
    const quit = () =>
        remove.mutate(m.id, {
            onSuccess: () =>
                toast.undo(
                    t('agentMoments.removed'),
                    t('common.undo'),
                    // Vuelve a ponerse con la misma hora; si ya pasó, el hub lo dice.
                    () => again.mutate({ id: null, text: m.text, when: { at: m.local }, incident: m.incident?.id }, { onError: fail }),
                    t('agentMoments.removedHelp'),
                ),
            onError: fail,
        });
    return (
        <li className={cn(CARD_ROW, 'igr:flex-wrap igr:gap-y-2')}>
            <Hourglass className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:self-start igr:text-primary" aria-hidden />
            <div className="igr:min-w-0 igr:flex-1 igr:basis-56">
                <p className="igr:text-body igr:font-medium igr:break-words igr:text-foreground">{m.text}</p>
                <p className="igr:text-support igr:text-pretty igr:text-muted-foreground">{detail.join(' · ')}</p>
            </div>
            {m.can_change ? (
                <div className="igr:flex igr:gap-1 igr:max-sm:ml-7">
                    <Button size="sm" variant="ghost" aria-label={t('agentMoments.changeLabel', { text: m.text })} onClick={onChange}>
                        {t('agentMoments.change')}
                    </Button>
                    <Button size="sm" variant="ghost" aria-label={t('agentMoments.removeLabel', { text: m.text })} loading={remove.isPending} onClick={quit}>
                        {t('agentMoments.remove')}
                    </Button>
                </div>
            ) : null}
        </li>
    );
}
