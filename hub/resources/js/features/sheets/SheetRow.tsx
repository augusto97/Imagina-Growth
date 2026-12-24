import { ExternalLink, Pause, Play, SquarePen, Trash2 } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { MoreMenu } from '@/components/ui/more-menu';
import { reveal } from '@/features/guides/help';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { sheetMessage, type SheetsOverview, useConnectSheets } from './api';
import { ColumnsDialog } from './ColumnsDialog';
import { type SheetExport, type SheetFix, useExportActions } from './exports';
import { OtherFileDialog } from './OtherFileDialog';
import { SheetState } from './SheetState';

/**
 * Una hoja que se llena sola (0.90.0): qué se guarda, dónde, cuántas filas y cuándo se escribió. Si se detuvo, qué pasó en una línea y los
 * botones que lo arreglan (`ExportProblems` del hub dice cuáles).
 */
export function SheetRow({
    sheet,
    overview,
    highlighted = false,
    onStopped,
}: {
    sheet: SheetExport;
    overview: SheetsOverview;
    highlighted?: boolean;
    /** Se dejó de guardar; `left` son las filas que hay que borrar a mano. */
    onStopped: (sheet: SheetExport, left: string[]) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { change, fix, stop } = useExportActions(workspace.id);
    const connect = useConnectSheets(workspace.id);
    const [open, setOpen] = useState<'columns' | 'stop' | 'file' | null>(null);
    const row = useRef<HTMLLIElement>(null);
    useEffect(() => {
        if (highlighted) reveal(row.current);
    }, [highlighted]);

    // Sin la cuenta no se arregla nada aquí: el botón ya está arriba, una sola vez.
    const waitsAccount = sheet.problem?.reason === 'auth' && overview.status !== 'active';
    const failed = (error: unknown) => toast.error(t('sheets.panel.failed'), sheetMessage(error));
    const turn = (status: 'on' | 'off') => change.mutate({ id: sheet.id, status }, { onSuccess: () => toast.success(t(status === 'on' ? 'sheets.panel.resumed' : 'sheets.panel.pausedNow')), onError: failed });
    const repair = (how: Exclude<SheetFix, 'connect'>, fileId?: string) =>
        fix.mutate({ id: sheet.id, fix: how, ...(fileId ? { file_id: fileId } : {}) }, { onSuccess: ({ done }) => toast.success(t(`sheets.panel.fixed.${done}`)), onError: failed });
    const others = overview.files.filter((f) => f.id !== sheet.file.id);
    // Sin otra hoja que elegir, ese botón no sirve de nada.
    const fixes = (sheet.problem?.fixes ?? []).filter((how) => how !== 'file' || others.length > 0 || overview.picker);
    const press = (how: SheetFix) => (how === 'connect' ? connect.mutate(undefined, { onError: failed }) : how === 'file' ? setOpen('file') : repair(how));
    const busy = (how: SheetFix) => (how === 'connect' ? connect.isPending : fix.isPending && fix.variables.fix === how);

    return (
        <li ref={row} className={cn('igr:space-y-2.5 igr:py-4 igr:first:pt-1 igr:last:pb-0', highlighted && 'igr:-mx-2 igr:rounded-lg igr:bg-brand-soft/50 igr:px-2 igr:first:pt-3 igr:last:pb-3')}>
            <div className="igr:flex igr:items-start igr:gap-2">
                <div className="igr:min-w-0 igr:flex-1">
                    <h4 className="igr:text-body igr:font-semibold igr:break-words">{sheet.what}</h4>
                    <p className="igr:text-support igr:break-words igr:text-muted-foreground">
                        {sheet.file.name === sheet.tab ? sheet.file.name : t('sheets.panel.place', { file: sheet.file.name, tab: sheet.tab })}
                    </p>
                </div>
                <MoreMenu label={t('sheets.panel.more', { what: sheet.what })} size="sm">
                    {sheet.status !== 'broken' && !sheet.closed ? (
                        <>
                            <DropdownMenuItem onSelect={() => setOpen('columns')}>
                                <SquarePen aria-hidden />
                                {t('sheets.panel.columns.open')}
                            </DropdownMenuItem>
                            {sheet.status === 'on' ? (
                                <DropdownMenuItem onSelect={() => turn('off')}>
                                    <Pause aria-hidden />
                                    {t('sheets.panel.pause')}
                                </DropdownMenuItem>
                            ) : null}
                        </>
                    ) : null}
                    <DropdownMenuItem onSelect={() => setOpen('stop')}>
                        <Trash2 aria-hidden />
                        {t('sheets.panel.stop.open')}
                    </DropdownMenuItem>
                </MoreMenu>
            </div>
            {waitsAccount ? (
                <p className="igr:text-support igr:text-muted-foreground">{t('sheets.state.waitingAccount')}</p>
            ) : sheet.problem ? (
                <Callout tone="warning">
                    <p className="igr:text-foreground">{sheet.problem.text}</p>
                    {fixes.length > 0 ? (
                        <span className="igr:mt-2.5 igr:flex igr:flex-wrap igr:gap-2">
                            {fixes.map((how, i) => (
                                <Button key={how} type="button" size="sm" variant={i === 0 ? 'default' : 'outline'} loading={busy(how)} onClick={() => press(how)}>
                                    {t(`sheets.panel.fix.${how}`)}
                                </Button>
                            ))}
                        </span>
                    ) : null}
                </Callout>
            ) : (
                <>
                    <SheetState sheet={sheet} />
                    {sheet.waiting ? <p className="igr:text-support igr:text-muted-foreground">{sheet.waiting}</p> : null}
                </>
            )}
            <div className="igr:flex igr:flex-wrap igr:gap-2">
                <Button asChild size="sm" variant="outline">
                    <a href={sheet.url} target="_blank" rel="noopener noreferrer">
                        <ExternalLink aria-hidden />
                        {t('sheets.open')}
                    </a>
                </Button>
                {sheet.status === 'off' ? (
                    <Button type="button" size="sm" variant="outline" loading={change.isPending} onClick={() => turn('on')}>
                        {change.isPending ? null : <Play aria-hidden />}
                        {t('sheets.panel.resume')}
                    </Button>
                ) : null}
            </div>
            <ColumnsDialog sheet={sheet} open={open === 'columns'} onClose={() => setOpen(null)} />
            <OtherFileDialog
                open={open === 'file'}
                files={others}
                picker={overview.picker}
                saving={fix.isPending}
                onClose={() => setOpen(null)}
                onChoose={(id) => {
                    setOpen(null);
                    repair('file', id);
                }}
            />
            <ConfirmDialog
                open={open === 'stop'}
                onOpenChange={(next) => (next ? undefined : setOpen(null))}
                title={t('sheets.panel.stop.title', { what: sheet.what })}
                description={t('sheets.panel.stop.description')}
                confirmLabel={t('sheets.panel.stop.open')}
                tone="danger"
                loading={stop.isPending}
                onConfirm={() =>
                    stop.mutate(sheet.id, {
                        onSuccess: ({ left }) => {
                            setOpen(null);
                            onStopped(sheet, left);
                        },
                        onError: failed,
                    })
                }
            />
        </li>
    );
}
