import { Files, Pencil, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { EmptyState, ErrorState } from '@/components/ui/misc';
import { MoreMenu } from '@/components/ui/more-menu';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { useQuoteTemplates } from './api';
import { CopyDialog } from './CopyDialog';
import { useQuoteSheet } from './open';
import { DeleteDialog } from './QuoteActions';
import type { QuoteRow } from './types';

/** Las plantillas del negocio (0.92.0): usar una para alguien, corregirla o borrarla. */
export function TemplatesDialog({ onClose }: { onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const sheet = useQuoteSheet();
    const templates = useQuoteTemplates(workspace.id);
    const [using, setUsing] = useState<QuoteRow | null>(null);
    const [deleting, setDeleting] = useState<QuoteRow | null>(null);
    const open = (id: string) => {
        onClose();
        sheet.open(id);
    };
    if (using !== null) return <CopyDialog quote={using} onClose={() => setUsing(null)} onMade={(made) => open(made.id)} />;
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:max-w-xl">
                <DialogHeader>
                    <DialogTitle>{t('quoteList.templates.title')}</DialogTitle>
                    <DialogDescription>{t('quoteList.templates.help')}</DialogDescription>
                </DialogHeader>
                {blockedByError(templates) ? (
                    <ErrorState error={templates.error} onRetry={() => void templates.refetch()} />
                ) : templates.data === undefined ? (
                    <Skeleton className="igr:h-28" />
                ) : templates.data.length === 0 ? (
                    <EmptyState size="compact" bordered={false} icon={Files} title={t('quoteList.templates.none')} description={t('quoteList.templates.noneHelp')} />
                ) : (
                    <ul className="igr:-mx-2 igr:max-h-[60vh] igr:divide-y igr:overflow-y-auto igr:px-2">
                        {templates.data.map((row) => (
                            <li key={row.id} className="igr:flex igr:items-center igr:gap-2 igr:py-2.5">
                                <div className="igr:min-w-0 igr:flex-1">
                                    <p className="igr:text-body igr:font-medium igr:break-words">{row.name}</p>
                                    <p className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                                        {[t('quoteList.templates.lines', { count: row.count ?? 0 }), formatMoney(row.total, row.currency, workspace.locale)].join(' · ')}
                                    </p>
                                </div>
                                <Button size="sm" variant="outline" className="igr:pointer-coarse:h-10" onClick={() => setUsing(row)}>
                                    {t('quoteList.templates.use')}
                                </Button>
                                {row.can.edit || row.can.delete ? (
                                    <MoreMenu label={t('quoteList.templates.more', { name: row.name })} size="sm" align="end">
                                        {row.can.edit ? (
                                            <DropdownMenuItem onSelect={() => open(row.id)}>
                                                <Pencil aria-hidden />
                                                {t('quoteList.templates.edit')}
                                            </DropdownMenuItem>
                                        ) : null}
                                        {row.can.delete ? (
                                            <DropdownMenuItem onSelect={() => setDeleting(row)}>
                                                <Trash2 aria-hidden />
                                                {t('quoteList.templates.delete')}
                                            </DropdownMenuItem>
                                        ) : null}
                                    </MoreMenu>
                                ) : null}
                            </li>
                        ))}
                    </ul>
                )}
                {deleting !== null ? <DeleteDialog quote={deleting} onClose={() => setDeleting(null)} onDeleted={() => setDeleting(null)} /> : null}
            </DialogContent>
        </Dialog>
    );
}
