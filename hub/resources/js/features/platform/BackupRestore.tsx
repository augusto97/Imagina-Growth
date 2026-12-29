import { History, RefreshCw } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { textList } from '@/features/guides/model';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDateTime } from '@/lib/format';
import { type BackupCopy, type BackupsPayload, useListBackupCopies } from './backups-api';
import { CommandLine } from './BackupKeys';
import { formatBytes } from './backups-model';

/** Lo que se corre en la consola del servidor (`infra/backup/growth-restore`, docs/despliegue.md §6.2). */
export const restoreCommand = (stamp: string) => `sudo growth-restore restaurar ${stamp}`;
export const UNDO_RESTORE = 'sudo growth-restore volver';
export const CLOSE_RESTORE = 'sudo growth-restore terminar';

const FIRST = 5;

/**
 * «Volver a una copia» (0.97.0): las copias que hay por fecha y el comando para volver a la que se elija. No es un botón a propósito:
 * restaurar cambia los datos de todos los clientes a la vez, y un clic por error borraría lo que hicieron desde entonces.
 */
export function RestoreCard({ data, onSent, onError, place, explain }: { data: BackupsPayload; onSent: (p: BackupsPayload) => void; onError: (e: unknown) => void; place: string; explain: (code: string | null, message: string | null) => string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const list = useListBackupCopies();
    const [chosen, setChosen] = useState<string | null>(null);
    const [all, setAll] = useState(false);
    const when = (iso: string | null | undefined) => formatDateTime(iso, workspace.locale, workspace.timezone);
    const copies = data.copies?.items ?? null;
    const looking = list.isPending || (data.busy && (data.pending?.action ?? data.last_request?.action) === 'list_copies');
    const picked = copies?.find((c) => c.stamp === chosen) ?? null;
    const shown = all ? copies : copies?.slice(0, FIRST);

    return (
        <Card>
            <CardHeader className="igr:flex igr:flex-row igr:flex-wrap igr:items-start igr:justify-between igr:gap-3">
                <div className="igr:min-w-0 igr:flex-1 igr:basis-80 igr:space-y-1.5">
                    <CardTitle>{t('platform.backups.restore.title')}</CardTitle>
                    <CardDescription className="igr:max-w-prose">{t('platform.backups.restore.description')}</CardDescription>
                </div>
                {data.configured ? (
                    <Button size="sm" variant="outline" disabled={data.busy} loading={looking} onClick={() => list.mutate(undefined, { onSuccess: onSent, onError })}>
                        {copies === null ? <History aria-hidden /> : <RefreshCw aria-hidden />}
                        {t(copies === null ? 'platform.backups.restore.show' : 'platform.backups.restore.update')}
                    </Button>
                ) : null}
            </CardHeader>
            <CardContent className="igr:space-y-3">
                {data.restored ? (
                    <Callout tone="warning" title={t('platform.backups.restore.open.title', { date: when(stampIso(data.restored.stamp)) })}>
                        <p className="igr:max-w-prose">{t('platform.backups.restore.open.good')}</p>
                        <CommandLine command={CLOSE_RESTORE} />
                        <p className="igr:mt-2 igr:max-w-prose">{t('platform.backups.restore.open.bad')}</p>
                        <CommandLine command={UNDO_RESTORE} />
                    </Callout>
                ) : null}
                {data.copies?.error ? (
                    <Callout tone="danger" title={t('platform.backups.restore.failed', { place })}>
                        {explain(data.copies.error.code, data.copies.error.message)}
                    </Callout>
                ) : null}
                {!data.configured ? <p className="igr:max-w-prose igr:text-support igr:text-muted-foreground">{t('platform.backups.restore.lostServer')}</p> : null}
                {data.configured && copies === null && !data.copies?.error ? <p className="igr:text-support igr:text-muted-foreground">{t('platform.backups.restore.ask')}</p> : null}
                {data.configured && copies?.length === 0 ? <p className="igr:max-w-prose igr:text-support igr:text-muted-foreground">{t('platform.backups.restore.none', { place })}</p> : null}
                {copies && copies.length > 0 ? (
                    <fieldset className="igr:space-y-1">
                        <legend className="igr:mb-1.5 igr:text-support igr:font-medium igr:text-foreground">{t('platform.backups.restore.pick')}</legend>
                        {shown?.map((c) => (
                            <CopyRow key={c.stamp} copy={c} date={when(c.at)} size={formatBytes(c.size_bytes, workspace.locale)} checked={c.stamp === chosen} onPick={() => setChosen(c.stamp)} />
                        ))}
                        {copies.length > FIRST && !all ? (
                            <Button size="sm" variant="ghost" onClick={() => setAll(true)}>
                                {t('platform.backups.restore.more', { count: copies.length - FIRST })}
                            </Button>
                        ) : null}
                        <p className="igr:pt-1 igr:text-caption igr:text-muted-foreground">{t('platform.backups.restore.updated', { date: when(data.copies?.updated_at) })}</p>
                    </fieldset>
                ) : null}
                {picked ? (
                    <div className="igr:space-y-3 igr:rounded-xl igr:border igr:p-4 igr:text-support" aria-live="polite">
                        <p className="igr:font-semibold igr:text-foreground">{t('platform.backups.restore.to', { date: when(picked.at) })}</p>
                        <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                            {(['lost', 'kept'] as const).map((k) => (
                                <div key={k}>
                                    <p className="igr:font-medium igr:text-foreground">{t(`platform.backups.restore.${k}.title`)}</p>
                                    <ul className="igr:mt-1 igr:list-disc igr:space-y-1 igr:pl-5 igr:text-muted-foreground">
                                        {textList(t(`platform.backups.restore.${k}.items`, { returnObjects: true })).map((item) => (
                                            <li key={item}>{item}</li>
                                        ))}
                                    </ul>
                                </div>
                            ))}
                        </div>
                        <div>
                            <p className="igr:font-medium igr:text-foreground">{t('platform.backups.restore.how')}</p>
                            <CommandLine command={restoreCommand(picked.stamp)} />
                            <p className="igr:mt-2 igr:max-w-prose igr:text-muted-foreground">{t('platform.backups.restore.utc', { date: formatDateTime(picked.at, workspace.locale, 'UTC') })}</p>
                            <p className="igr:mt-2 igr:max-w-prose igr:text-muted-foreground">{t('platform.backups.restore.what')}</p>
                        </div>
                    </div>
                ) : null}
            </CardContent>
        </Card>
    );
}

function CopyRow({ copy, date, size, checked, onPick }: { copy: BackupCopy; date: string; size: string; checked: boolean; onPick: () => void }) {
    const { t } = useTranslation();
    const notes = [copy.keys ? null : t('platform.backups.restore.noKeys'), copy.events ? null : t('platform.backups.restore.noEvents')].filter((n) => n !== null);
    return (
        <label
            className={cn(
                'igr:flex igr:min-h-11 igr:cursor-pointer igr:items-center igr:gap-3 igr:rounded-lg igr:border igr:px-3 igr:py-2 igr:text-support igr:transition-colors igr:hover:bg-accent',
                checked ? 'igr:border-primary igr:bg-brand-soft' : 'igr:border-border',
            )}
        >
            <input type="radio" name="igr-backup-copy" className="igr:size-4 igr:shrink-0 igr:accent-primary" checked={checked} onChange={onPick} />
            <span className="igr:min-w-0 igr:flex-1">
                <span className="igr:font-medium igr:text-foreground">{date}</span>
                {notes.length > 0 ? <span className="igr:block igr:text-caption igr:text-muted-foreground">{notes.join(' ')}</span> : null}
            </span>
            <span className="igr:shrink-0 igr:text-muted-foreground igr:tabular-nums">{size}</span>
        </label>
    );
}

/** `20261228T031500Z`, el nombre de una copia, como fecha. */
export function stampIso(stamp: string): string {
    return stamp.replace(/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})Z$/, '$1-$2-$3T$4:$5:$6Z');
}
