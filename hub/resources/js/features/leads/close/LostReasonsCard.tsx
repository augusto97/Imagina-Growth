import { ArrowDown, ArrowUp, Plus, Trash2 } from 'lucide-react';
import { useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { InlineFold } from '@/components/ui/fold';
import { Input } from '@/components/ui/input';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { ApiError } from '@/lib/api';
import { formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useLostReasons, useSaveLostReasons } from './api';
import { LostGroupsDialog } from './LostGroupsDialog';
import type { LostReasonList } from './types';

const OTHER = 'other';
const LABEL_MAX = 60;

/**
 * La lista de motivos del negocio (0.92.0, docs/diseno/venta-en-el-chat.md §4): apagada de fábrica. Cambiarle el nombre a uno cambia también los informes;
 * quitarlo deja de ofrecerlo y los que ya lo tienen lo conservan. Lo que se escribió a mano se agrupa cuando alguien dice que sí.
 */
export function LostReasonsCard() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const list = useLostReasons(workspace.id);
    return (
        <Card id="motivos">
            <CardHeader>
                <CardTitle>{t('leadClose.lost.settings.title')}</CardTitle>
                <CardDescription>{t('leadClose.lost.settings.help')}</CardDescription>
            </CardHeader>
            <CardContent>
                {blockedByError(list) ? (
                    <ErrorState error={list.error} onRetry={() => void list.refetch()} />
                ) : list.data === undefined ? (
                    <Skeleton className="igr:h-32" />
                ) : (
                    <Reasons key={JSON.stringify(list.data.reasons)} list={list.data} />
                )}
            </CardContent>
        </Card>
    );
}

interface Row {
    id: string;
    key?: string;
    label: string;
}

function Reasons({ list }: { list: LostReasonList }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveLostReasons(workspace.id);
    const start: Row[] = list.reasons.filter((r) => !r.off).map((r) => ({ id: r.key, key: r.key, label: r.label }));
    const [rows, setRows] = useState<Row[]>(start);
    const [grouping, setGrouping] = useState(false);
    const added = useRef(0);
    const n = (count: number) => ({ count, formatted: formatNumber(count, workspace.locale) });
    const used = (key?: string) => list.reasons.find((r) => r.key === key)?.used ?? 0;
    const off = list.reasons.filter((r) => r.off && !rows.some((row) => row.key === r.key));
    const same = JSON.stringify(rows.map((r) => [r.key, r.label])) === JSON.stringify(start.map((r) => [r.key, r.label]));
    const full = rows.length >= list.max;
    const add = (row: Omit<Row, 'id'>) => {
        added.current += 1;
        const next = [...rows];
        // «Otro» se queda de último.
        const at = next.findIndex((r) => r.key === OTHER);
        next.splice(at === -1 ? next.length : at, 0, { id: row.key ?? `new-${added.current}`, ...row });
        setRows(next);
    };
    const swap = (i: number, j: number) => {
        const next = [...rows];
        const [a, b] = [next[i], next[j]];
        if (!a || !b) return;
        next[i] = b;
        next[j] = a;
        setRows(next);
    };
    // Uno nuevo que quedó en blanco no se guarda; a uno que ya existía se le pide el nombre.
    const send = () => save.mutate({ on: list.on, reasons: rows.filter((r) => r.key !== undefined || r.label.trim() !== '').map(({ key, label }) => ({ ...(key ? { key } : {}), label: label.trim() })) }, { onSuccess: () => toast.success(t('leadClose.lost.settings.saved')) });
    const problem = save.error instanceof ApiError ? (save.error.fieldErrors.reasons ?? Object.values(save.error.fieldErrors)[0] ?? save.error.message) : save.isError ? errorMessage(save.error, t) : undefined;
    return (
        <div className="igr:space-y-4">
            <Switch
                checked={list.on}
                disabled={!list.can_manage || save.isPending}
                onCheckedChange={(on) => save.mutate({ on }, { onSuccess: () => toast.success(t(on ? 'leadClose.lost.report.onDone' : 'leadClose.lost.settings.offDone')), onError: (e) => toast.error(errorMessage(e, t)) })}
                label={t('leadClose.lost.settings.on')}
                description={t('leadClose.lost.settings.onHelp')}
            />
            {list.on ? (
                <form
                    className="igr:max-w-2xl igr:space-y-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        send();
                    }}
                >
                    <ol className="igr:space-y-2" aria-label={t('leadClose.lost.settings.list')}>
                        {rows.map((r, i) => {
                            const name = r.label.trim() || t('leadClose.lost.settings.new');
                            return (
                                <li key={r.id} className="igr:flex igr:items-center igr:gap-1">
                                    <Input
                                        className="igr:text-ellipsis"
                                        aria-label={t('leadClose.lost.settings.name', { n: i + 1 })}
                                        maxLength={LABEL_MAX}
                                        value={r.label}
                                        disabled={!list.can_manage}
                                        autoFocus={r.key === undefined}
                                        placeholder={t('leadClose.lost.settings.placeholder')}
                                        onChange={(e) => setRows(rows.map((x) => (x.id === r.id ? { ...x, label: e.target.value } : x)))}
                                    />
                                    {used(r.key) > 0 ? <span className="igr:hidden igr:w-28 igr:shrink-0 igr:px-2 igr:text-caption igr:text-muted-foreground igr:tabular-nums igr:sm:block">{t('leadClose.lost.report.total', n(used(r.key)))}</span> : null}
                                    {list.can_manage ? (
                                        <>
                                            <Button type="button" variant="ghost" size="icon" aria-label={t('leadClose.lost.settings.up', { reason: name })} disabled={i === 0} onClick={() => swap(i, i - 1)}>
                                                <ArrowUp />
                                            </Button>
                                            <Button type="button" variant="ghost" size="icon" aria-label={t('leadClose.lost.settings.down', { reason: name })} disabled={i === rows.length - 1} onClick={() => swap(i, i + 1)}>
                                                <ArrowDown />
                                            </Button>
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                aria-label={t('leadClose.lost.settings.remove', { reason: name })}
                                                title={r.key === OTHER ? t('leadClose.lost.settings.other') : undefined}
                                                disabled={r.key === OTHER}
                                                onClick={() => setRows(rows.filter((x) => x.id !== r.id))}
                                            >
                                                <Trash2 />
                                            </Button>
                                        </>
                                    ) : null}
                                </li>
                            );
                        })}
                    </ol>
                    <FieldError message={problem} />
                    {list.can_manage ? (
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                            <Button type="button" variant="outline" size="sm" disabled={full} onClick={() => add({ label: '' })}>
                                <Plus aria-hidden />
                                {t('leadClose.lost.settings.add')}
                            </Button>
                            {full ? <span className="igr:text-caption igr:text-muted-foreground">{t('leadClose.lost.settings.full', { max: list.max })}</span> : null}
                            <Button type="submit" size="sm" className="igr:ml-auto" disabled={same} loading={save.isPending}>
                                {t('leadClose.lost.settings.save')}
                            </Button>
                        </div>
                    ) : null}
                    {list.can_manage && !same ? <p className="igr:text-caption igr:text-muted-foreground">{t('leadClose.lost.settings.keep')}</p> : null}
                    {list.can_manage && off.length > 0 ? (
                        <InlineFold label={t('leadClose.lost.settings.off', n(off.length))} className="igr:text-muted-foreground">
                            <ul className="igr:mt-1 igr:space-y-1">
                                {off.map((r) => (
                                    <li key={r.key} className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                                        <span className="igr:min-w-0 igr:truncate">{r.label}</span>
                                        <Button type="button" variant="ghost" size="sm" disabled={full} aria-label={t('leadClose.lost.settings.backFor', { reason: r.label })} onClick={() => add({ key: r.key, label: r.label })}>
                                            {t('leadClose.lost.settings.back')}
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        </InlineFold>
                    ) : null}
                </form>
            ) : null}
            {list.on && list.can_manage && list.to_group > 0 ? (
                <Callout
                    tone="brand"
                    title={t('leadClose.lost.groups.found', n(list.to_group))}
                    action={
                        <Button size="sm" variant="outline" onClick={() => setGrouping(true)} aria-haspopup="dialog">
                            {t('leadClose.lost.groups.open')}
                        </Button>
                    }
                >
                    {t('leadClose.lost.groups.foundHelp')}
                </Callout>
            ) : list.on && list.can_manage ? (
                <Button type="button" variant="link" size="sm" className="igr:h-auto igr:px-0" onClick={() => setGrouping(true)} aria-haspopup="dialog">
                    {t('leadClose.lost.groups.see')}
                </Button>
            ) : null}
            {grouping ? <LostGroupsDialog onClose={() => setGrouping(false)} /> : null}
        </div>
    );
}
