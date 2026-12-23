import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatNumber } from '@/lib/format';
import type { PageMeta } from './types';

/** Debajo de una lista por páginas: cuáles se ven de cuántas y los botones para moverse; con una sola página, cuántas hay. */
export function ListPager({ meta, onPage }: { meta: PageMeta; onPage: (page: number) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const n = (value: number) => formatNumber(value, workspace.locale);
    const pages = Math.max(1, Math.ceil(meta.total / meta.per_page));
    if (pages === 1) {
        return <p className="igr:text-support igr:text-muted-foreground igr:tabular-nums">{t('campaigns.pager.count', { count: meta.total, n: n(meta.total) })}</p>;
    }
    const from = (meta.page - 1) * meta.per_page + 1;
    return (
        <nav aria-label={t('campaigns.pager.label')} className="igr:flex igr:items-center igr:justify-between igr:gap-3">
            <p className="igr:text-support igr:text-muted-foreground igr:tabular-nums" aria-live="polite">
                {t('campaigns.pager.range', { from: n(from), to: n(Math.min(meta.total, from + meta.per_page - 1)), total: n(meta.total) })}
            </p>
            <div className="igr:flex igr:gap-2">
                <Button variant="outline" size="icon" aria-label={t('campaigns.pager.prev')} disabled={meta.page <= 1} onClick={() => onPage(meta.page - 1)}>
                    <ChevronLeft />
                </Button>
                <Button variant="outline" size="icon" aria-label={t('campaigns.pager.next')} disabled={meta.page >= pages} onClick={() => onPage(meta.page + 1)}>
                    <ChevronRight />
                </Button>
            </div>
        </nav>
    );
}
