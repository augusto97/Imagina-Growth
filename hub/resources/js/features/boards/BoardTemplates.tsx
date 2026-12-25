import { CalendarCheck, FileText, Headset, ShoppingBag, SquareKanban, type LucideIcon } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { IconTile, type IconTone } from '@/components/ui/icon-tile';
import { useBusiness } from '@/features/contacts/business';
import { cn } from '@/lib/cn';
import { BOARD_TEMPLATES, COLOR_DOT, templateDraft, templateOrder, type BoardTemplateKey } from './logic';
import type { BoardDraft } from './types';

const LOOK: Record<BoardTemplateKey, { icon: LucideIcon; tone: IconTone }> = {
    sales: { icon: ShoppingBag, tone: 'emerald' },
    quotes: { icon: FileText, tone: 'violet' },
    appointments: { icon: CalendarCheck, tone: 'sky' },
    support: { icon: Headset, tone: 'amber' },
};

/** Cuántas tarjetas de muestra lleva cada columna de la vista previa: el tablero se va vaciando hacia la derecha. */
const SAMPLE_CARDS = [3, 2, 2, 1];

/**
 * El primer tablero (0.61.0): en vez de una hoja en blanco, cuatro plantillas con sus columnas a la vista. Elegir una
 * abre el editor con todo armado para revisarlo antes de crearlo; «Crear mi primer tablero» sigue armándolo desde cero.
 */
export function BoardTemplates({ onPick, onBlank }: { onPick: (draft: BoardDraft) => void; onBlank: () => void }) {
    const { t } = useTranslation();
    const business = useBusiness();
    const order = templateOrder(business.products !== false, business.services);
    const labels = (key: BoardTemplateKey) => [1, 2, 3, 4].map((n) => t(`boards.templates.${key}.c${n}`));

    return (
        <div className="igr:space-y-4">
            <Card className="igr:p-5 igr:sm:p-6">
                <div className="igr:flex igr:flex-col igr:gap-4 igr:sm:flex-row igr:sm:items-start">
                    <IconTile icon={SquareKanban} tone="brand" size="lg" />
                    <div className="igr:min-w-0 igr:flex-1">
                        <h2 className="igr:text-section igr:font-semibold">{t('boards.empty.title')}</h2>
                        <p className="igr:mt-1 igr:max-w-2xl igr:text-support igr:text-muted-foreground">{t('boards.empty.description')}</p>
                    </div>
                    <Button variant="outline" onClick={onBlank} aria-haspopup="dialog" className="igr:sm:shrink-0">
                        <SquareKanban aria-hidden />
                        {t('boards.empty.action')}
                    </Button>
                </div>

                <h3 id="board-templates" className="igr:mt-6 igr:text-body igr:font-semibold">
                    {t('boards.templates.title')}
                </h3>
                <p className="igr:text-support igr:text-muted-foreground">{t('boards.templates.help')}</p>
                <ul aria-labelledby="board-templates" className="igr:mt-3 igr:grid igr:gap-3 igr:sm:grid-cols-2 igr:xl:grid-cols-4">
                    {order.map((key) => {
                        const columns = labels(key);
                        const name = t(`boards.templates.${key}.name`);
                        return (
                            <li key={key} className="igr:flex igr:flex-col igr:rounded-xl igr:border igr:bg-card igr:p-4 igr:transition-colors igr:hover:border-primary/40">
                                <div className="igr:flex igr:items-center igr:gap-2.5">
                                    <IconTile icon={LOOK[key].icon} tone={LOOK[key].tone} size="sm" />
                                    <h4 className="igr:text-body igr:font-semibold">{name}</h4>
                                </div>
                                <p className="igr:mt-1.5 igr:text-support igr:text-muted-foreground">{t(`boards.templates.${key}.help`)}</p>
                                <ol className="igr:mt-3 igr:flex igr:flex-wrap igr:gap-1.5" aria-label={t('boards.templates.columns', { columns: columns.join(', ') })}>
                                    {columns.map((label, i) => (
                                        <li key={label} className="igr:inline-flex igr:items-center igr:gap-1.5 igr:rounded-md igr:border igr:bg-muted/40 igr:px-1.5 igr:py-0.5 igr:text-caption igr:font-medium">
                                            <span aria-hidden className={cn('igr:size-1.5 igr:shrink-0 igr:rounded-full', COLOR_DOT[BOARD_TEMPLATES[key][i] ?? 'gray'])} />
                                            {label}
                                        </li>
                                    ))}
                                </ol>
                                <div aria-hidden className="igr:mt-2 igr:mb-4 igr:grid igr:grid-cols-4 igr:gap-1.5 igr:rounded-lg igr:bg-muted/60 igr:p-2">
                                    {columns.map((label, i) => (
                                        <div key={label} className="igr:space-y-1">
                                            <span className={cn('igr:block igr:h-1 igr:rounded-full', COLOR_DOT[BOARD_TEMPLATES[key][i] ?? 'gray'])} />
                                            {Array.from({ length: SAMPLE_CARDS[i] ?? 1 }, (_, n) => (
                                                <span key={n} className="igr:block igr:h-3 igr:rounded igr:bg-card igr:ring-1 igr:ring-border" />
                                            ))}
                                        </div>
                                    ))}
                                </div>
                                <Button
                                    variant="soft"
                                    size="sm"
                                    className="igr:mt-auto igr:w-full"
                                    aria-haspopup="dialog"
                                    aria-label={t('boards.templates.useNamed', { name })}
                                    onClick={() => onPick(templateDraft(key, name, columns))}
                                >
                                    {t('boards.templates.use')}
                                </Button>
                            </li>
                        );
                    })}
                </ul>
            </Card>

            <ol aria-label={t('ui.howItWorks')} className="igr:grid igr:gap-2 igr:sm:grid-cols-3">
                {[t('boards.empty.step1'), t('boards.empty.step2'), t('boards.empty.step3')].map((step, i) => (
                    <li key={i} className="igr:flex igr:gap-2.5 igr:rounded-lg igr:border igr:bg-card igr:p-3 igr:text-support">
                        <span className="igr:flex igr:size-5 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:bg-brand-soft igr:text-caption igr:font-semibold igr:text-brand-soft-foreground igr:tabular-nums">
                            {i + 1}
                        </span>
                        <span className="igr:min-w-0 igr:text-muted-foreground">{step}</span>
                    </li>
                ))}
            </ol>
        </div>
    );
}
