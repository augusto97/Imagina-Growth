import { useTranslation } from 'react-i18next';
import { Progress } from '@/components/ui/progress';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber, formatRelative } from '@/lib/format';
import type { SheetExport } from './exports';

/** Cómo va una hoja, en una línea: cuántas filas y cuándo se escribió, o cuánto lleva de «lo anterior». */
export function SheetState({ sheet }: { sheet: SheetExport }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const number = (value: number) => formatNumber(value, workspace.locale);
    const { progress } = sheet;
    const words = progress
        ? progress.total === null
            ? [t('sheets.state.looking')]
            : [t('sheets.state.filling', { done: number(progress.done), total: number(progress.total) })]
        : [
              sheet.status === 'off' ? t('sheets.state.paused') : sheet.closed ? t('sheets.state.closed') : null,
              sheet.written_at === null && sheet.status === 'on' ? t('sheets.state.waitingFirst') : t('sheets.state.rows', { count: sheet.rows }),
              sheet.written_at !== null && sheet.status === 'on' && !sheet.closed ? t('sheets.state.written', { when: formatRelative(sheet.written_at, workspace.locale) }) : null,
          ];
    return (
        <>
            <p className="igr:text-support igr:text-muted-foreground igr:tabular-nums">{words.filter(Boolean).join(' · ')}</p>
            {progress && progress.total !== null ? <Progress value={progress.total === 0 ? 1 : progress.done / progress.total} label={words[0] ?? undefined} className="igr:mt-1.5" /> : null}
        </>
    );
}
