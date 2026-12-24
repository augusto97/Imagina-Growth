import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { useNow } from '@/hooks/useNow';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatRelative } from '@/lib/format';
import { dayName } from './dates';
import { STATE_TONE, stateLine } from './state';
import type { QuoteRow } from './types';

function useStateText(quote: QuoteRow, group: 'now' | 'beside'): string {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    // «hace 10 minutos» se pone al día aunque nada más cambie.
    useNow();
    const { key, ago, day, count } = stateLine(quote);
    return t(`quoteStrip.${group}.${key}`, { ago: ago !== undefined ? formatRelative(ago, workspace.locale) : '', day: day !== undefined ? dayName(day, workspace.locale) : '', count });
}

/** «La abrió hace 10 minutos»: lo último que importa de una cotización, en una frase completa. */
export function StateText({ quote }: { quote: QuoteRow }) {
    return <>{useStateText(quote, 'now')}</>;
}

/** Lo mismo con su etiqueta de color: «Abierta · hace 10 minutos», sin decir el estado dos veces. */
export function StateBadge({ quote }: { quote: QuoteRow }) {
    const { t } = useTranslation();
    const beside = useStateText(quote, 'beside');
    return (
        <>
            <Badge variant={STATE_TONE[quote.state]}>{t(`quoteStrip.state.${quote.state}`)}</Badge>
            {beside !== '' ? <span>{beside}</span> : null}
        </>
    );
}
