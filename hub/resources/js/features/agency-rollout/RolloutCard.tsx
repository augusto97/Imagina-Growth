import { RotateCcw, Undo2 } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Fold } from '@/components/ui/fold';
import { ErrorState } from '@/components/ui/misc';
import { Progress } from '@/components/ui/progress';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { dateTimeFormat } from '@/lib/intlCache';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { type RolloutVerb, useRollout, useRolloutAct } from './api';
import { countsText, elsewhere, progress, ROW_TONE, undoable, urgent } from './model';
import { OpenThere } from './OpenThere';
import { low } from './words';
import type { Rollout, RolloutRow } from './types';

/** Con más clientes que estos, los que ya están bien van plegados. */
const FEW = 6;

type Asking = { verb: 'publish' | 'undo'; client: Rollout['clients'][number] | null; force?: boolean };

/** Cómo va un envío (0.94.0): el avance mientras corre y, después, qué pasó en cada cliente, qué falta y cómo se deshace. */
export function RolloutCard({ id }: { id: string }) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const query = useRollout(workspace.id, id);
    const act = useRolloutAct(workspace.id);
    const [asking, setAsking] = useState<Asking | null>(null);
    if (blockedByError(query)) {
        return <ErrorState error={query.error} onRetry={() => void query.refetch()} />;
    }
    if (!query.data) {
        return <Skeleton className="igr:h-40 igr:w-full igr:rounded-xl" />;
    }
    const r = query.data.rollout;
    const day = (iso: string) => dateTimeFormat(i18n.language, { day: 'numeric', month: 'long' }).format(new Date(iso));
    const run = (verb: RolloutVerb, client?: string, force?: boolean) =>
        act.mutate(
            { rollout: r.id, verb, ...(client ? { clients: [client] } : {}), ...(force ? { force } : {}) },
            {
                onError: (e) => toast.error(t('errors.title'), isApiError(e) ? e.message : undefined),
                onSettled: () => setAsking(null),
            },
        );
    const acting = act.isPending ? act.variables : null;
    const doing = (verb: RolloutVerb, client?: string) => acting?.verb === verb && acting.clients?.[0] === client;
    const what = r.clients.flatMap((c) => c.pieces).find((p) => p.doing !== null)?.doing ?? 'apply';
    const urgentOnes = r.clients.filter(urgent);
    const fine = r.clients.filter((c) => !urgent(c));
    const row = (c: Rollout['clients'][number]) => (
        <ClientRow
            key={c.id}
            client={c}
            busy={r.busy}
            acting={acting?.clients?.[0] === c.id ? acting.verb : null}
            onPublish={() => setAsking({ verb: 'publish', client: c })}
            onRetry={() => run('retry', c.id)}
            onUndo={(force) => (force ? run('undo', c.id, true) : setAsking({ verb: 'undo', client: c }))}
        />
    );
    return (
        <Card className="igr:overflow-hidden" id="envio">
            <CardHeading
                title={r.busy ? t(`agencyRollout.running.${what}`) : t('agencyRollout.sent.title', { version: r.version, count: r.counts.total })}
                description={t(r.by ? 'agencyRollout.sent.by' : 'agencyRollout.sent.on', { date: day(r.created_at), person: r.by })}
            />
            <div className="igr:space-y-4 igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5" aria-live="polite">
                {r.busy ? (
                    <div className="igr:space-y-1.5">
                        <Progress value={progress(r)} label={t('agencyRollout.sent.progressLabel')} />
                        <p className="igr:text-support igr:text-muted-foreground igr:tabular-nums">{t('agencyRollout.sent.progress', { done: r.counts.total - r.counts.doing, count: r.counts.total })}</p>
                    </div>
                ) : (
                    <p className="igr:text-support">{countsText(t, r)}</p>
                )}
                {r.busy ? (
                    <p className="igr:text-caption igr:text-muted-foreground">{t('agencyRollout.sent.leave')}</p>
                ) : (
                    <Actions rollout={r} day={day} doing={doing} onRetry={() => run('retry')} onAsk={(verb) => setAsking({ verb, client: null })} />
                )}
            </div>
            {urgentOnes.length > 0 ? <ul className={CARD_ROWS}>{urgentOnes.map(row)}</ul> : null}
            {fine.length > 0 ? (
                fine.length <= FEW && !r.busy ? (
                    <ul className={CARD_ROWS}>{fine.map(row)}</ul>
                ) : (
                    <Fold className="igr:border-t" label={t(urgentOnes.length > 0 ? 'agencyRollout.sent.rest' : 'agencyRollout.sent.all', { count: fine.length })}>
                        <ul className={CARD_ROWS}>{fine.map(row)}</ul>
                    </Fold>
                )
            ) : null}
            <ConfirmDialog
                open={asking !== null}
                onOpenChange={(open) => (open ? undefined : setAsking(null))}
                {...confirmText(t, r, asking)}
                loading={act.isPending}
                onConfirm={() => asking && run(asking.verb, asking.client?.id)}
            />
        </Card>
    );
}

function confirmText(t: ReturnType<typeof useTranslation>['t'], r: Rollout, asking: Asking | null) {
    if (asking?.verb === 'undo') {
        return {
            tone: 'danger' as const,
            title: asking.client ? t('agencyRollout.undo.titleOne', { client: asking.client.name }) : t('agencyRollout.undo.title', { count: undoable(r) }),
            description: t('agencyRollout.undo.help'),
            confirmLabel: t('agencyRollout.act.undo'),
        };
    }
    return {
        title: asking?.client ? t('agencyRollout.publish.titleOne', { client: asking.client.name }) : t('agencyRollout.publish.title', { count: r.publishable }),
        description: t(r.kind === 'template' ? 'agencyRollout.publish.helpMessage' : r.kind === 'flow' || r.kind === 'kit' ? 'agencyRollout.publish.helpFlow' : 'agencyRollout.publish.help'),
        confirmLabel: t('agencyRollout.act.publish'),
    };
}

function Actions({ rollout: r, day, doing, onRetry, onAsk }: { rollout: Rollout; day: (iso: string) => string; doing: (verb: RolloutVerb) => boolean; onRetry: () => void; onAsk: (verb: 'publish' | 'undo') => void }) {
    const { t } = useTranslation();
    const undo = undoable(r) > 0;
    const until = undo || r.clients.some((c) => c.pieces.some((p) => p.can_undo));
    if (r.publishable === 0 && r.counts.failed === 0 && !until) {
        return null;
    }
    return (
        <>
            <div className="igr:flex igr:flex-wrap igr:gap-2">
                {r.publishable > 0 ? (
                    <Button loading={doing('publish')} onClick={() => onAsk('publish')}>
                        {t('agencyRollout.sent.publish', { count: r.publishable })}
                    </Button>
                ) : null}
                {r.counts.failed > 0 ? (
                    <Button variant={r.publishable > 0 ? 'outline' : 'soft'} loading={doing('retry')} onClick={onRetry}>
                        <RotateCcw aria-hidden />
                        {t('agencyRollout.sent.retry', { count: r.counts.failed })}
                    </Button>
                ) : null}
                {undo ? (
                    <Button variant={r.publishable > 0 || r.counts.failed > 0 ? 'ghost' : 'outline'} loading={doing('undo')} onClick={() => onAsk('undo')}>
                        <Undo2 aria-hidden />
                        {t('agencyRollout.sent.undo')}
                    </Button>
                ) : null}
            </div>
            {until ? <p className="igr:text-caption igr:text-muted-foreground">{t('agencyRollout.sent.until', { date: day(r.undo_until) })}</p> : null}
        </>
    );
}

/** Un cliente del envío: en qué quedó, lo que hay que saber y lo que se puede hacer solo en él. */
function ClientRow({ client, busy, acting, onPublish, onRetry, onUndo }: { client: Rollout['clients'][number]; busy: boolean; acting: RolloutVerb | null; onPublish: () => void; onRetry: () => void; onUndo: (force: boolean) => void }) {
    const { t } = useTranslation();
    const many = client.pieces.length > 1;
    const some = (test: (p: RolloutRow) => boolean) => client.pieces.some(test);
    const ask = client.pieces.find((p) => p.ask !== null);
    const button = (label: string, on: () => void, loading: boolean, variant: 'soft' | 'ghost' | 'outline' = 'ghost'): ReactNode => (
        <Button key={label} size="sm" variant={variant} loading={loading} disabled={busy && !loading ? true : undefined} onClick={on} aria-label={`${label}: ${client.name}`}>
            {label}
        </Button>
    );
    return (
        <li className="igr:flex igr:flex-wrap igr:items-start igr:justify-between igr:gap-x-4 igr:gap-y-2 igr:px-4 igr:py-3 igr:sm:px-5">
            <div className="igr:min-w-0 igr:flex-1 igr:basis-44 igr:space-y-1">
                <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
                    <span className="igr:text-support igr:font-medium igr:break-words">{client.name}</span>
                    {many ? null : client.pieces.map((p) => <Status key={p.unit} piece={p} />)}
                </p>
                {client.pieces.map((p) => (
                    <div key={p.unit} className="igr:space-y-0.5 igr:text-support">
                        {many ? (
                            <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:gap-y-1">
                                <span className="igr:break-words">{p.name}</span>
                                <Status piece={p} />
                            </p>
                        ) : null}
                        <Details client={client} piece={p} />
                    </div>
                ))}
            </div>
            <div className="igr:flex igr:flex-wrap igr:justify-end igr:gap-1.5">
                {some((p) => p.status === 'failed' && p.doing === null) ? button(t('agencyRollout.act.retry'), onRetry, acting === 'retry', 'soft') : null}
                {some((p) => p.can_publish) ? button(t('agencyRollout.act.publish'), onPublish, acting === 'publish', 'soft') : null}
                {ask ? button(t('agencyRollout.act.undoAnyway'), () => onUndo(true), acting === 'undo', 'outline') : some((p) => p.can_undo) ? button(t('agencyRollout.act.undo'), () => onUndo(false), acting === 'undo') : null}
            </div>
        </li>
    );
}

function Status({ piece: p }: { piece: RolloutRow }) {
    const { t } = useTranslation();
    return p.doing !== null ? <Badge variant="secondary">{t(`agencyRollout.doing.${p.doing}`)}</Badge> : <Badge variant={ROW_TONE[p.status]}>{t(`agencyRollout.status.${p.status}`)}</Badge>;
}

function Details({ client, piece: p }: { client: { id: string; name: string }; piece: RolloutRow }) {
    const { t } = useTranslation();
    if (p.doing !== null) {
        return null;
    }
    return (
        <>
            {p.error ? <p className="igr:text-destructive">{p.error}</p> : null}
            {p.ask_text ? <p className="igr:text-warning">{p.ask_text}</p> : null}
            {p.kept.length > 0 && p.status !== 'undone' ? <p className="igr:text-muted-foreground">{t('agencyRollout.sent.kept', { what: p.kept.map(low).join(' · ') })}</p> : null}
            {p.notes.map((note) => (
                <p key={note} className="igr:text-muted-foreground">
                    {note}
                </p>
            ))}
            {p.piece !== null && elsewhere(p) ? <OpenThere client={client} kind={p.kind} piece={p.piece} variant="link" className="igr:h-7 igr:px-0" /> : null}
        </>
    );
}
