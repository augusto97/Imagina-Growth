import { useTranslation } from 'react-i18next';

/*
 * La nota de un monto que se pasó de una moneda a otra (revisión 2026-12): con qué tasa contra el dólar, de qué fecha y,
 * si es la automática, el enlace a la fuente, que su licencia pide citar donde se muestran las cifras. La envía el hub
 * en `fx` (`ExchangeRates::conversionMeta`): el gasto de los anuncios en «Chats y ventas», el costo de las llamadas y
 * el costo estimado de una campaña. El costo de los mensajes usa `CostNote` (analítica), con la misma forma más
 * `estimated`.
 */

export interface FxMeta {
    /** La moneda que no es el dólar: la del negocio o, si el negocio va en dólares, la de origen. */
    currency: string;
    fx: { rate: number | null; date: string | null; source: string | null; manual: boolean; stale: boolean };
    /** La fuente libre de tasas pide citarla con su enlace; null con la tasa manual de la plataforma. */
    attribution_url: string | null;
}

/** La fecha de la tasa como «19 de dic de 2026» (la fecha es un día, sin hora: se lee en UTC al mediodía). */
export function fxDate(date: string | null, locale: string): string {
    if (!date) {
        return '';
    }
    try {
        return new Intl.DateTimeFormat(locale, { timeZone: 'UTC', day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(`${date}T12:00:00Z`));
    } catch {
        return date;
    }
}

/** La tasa con dos decimales si pasa de 100 (pesos) y con cuatro si es menor (euros, soles). */
export function fxRate(rate: number | null, locale: string): string {
    return rate === null ? '' : new Intl.NumberFormat(locale, { maximumFractionDigits: rate >= 100 ? 2 : 4 }).format(rate);
}

/** La clave del texto de la nota según la tasa: sin tasa, manual o automática. */
export function fxNoteKey(meta: FxMeta): 'ui.fx.noRate' | 'ui.fx.noteManual' | 'ui.fx.note' {
    if (meta.fx.rate === null) {
        return 'ui.fx.noRate';
    }
    return meta.fx.manual ? 'ui.fx.noteManual' : 'ui.fx.note';
}

/**
 * «Convertido con la tasa de cambio del 19 de dic de 2026: 1 USD = 4.000 COP. Tasas de Exchange Rate API». Con `perDay`, aclara
 * que cada monto usa la tasa de su día (el gasto diario, las llamadas); sin `meta` no pinta nada. `as="span"` (con
 * `igr:block`) para ponerla dentro de un texto en línea.
 */
export function FxNote({
    meta,
    locale,
    perDay = false,
    as: Tag = 'p',
    className,
}: {
    meta: FxMeta | null | undefined;
    locale: string;
    perDay?: boolean;
    as?: 'p' | 'span';
    className?: string;
}) {
    const { t } = useTranslation();
    if (!meta) {
        return null;
    }
    const key = fxNoteKey(meta);
    const text = t(key, { currency: meta.currency, rate: fxRate(meta.fx.rate, locale), date: fxDate(meta.fx.date, locale) });

    return (
        <Tag className={className ?? (Tag === 'span' ? 'igr:block igr:text-caption igr:text-muted-foreground' : 'igr:text-caption igr:text-muted-foreground')}>
            {text}
            {perDay && meta.fx.rate !== null ? ` ${t('ui.fx.perDay')}` : ''}
            {meta.fx.stale && meta.fx.rate !== null ? ` ${t('ui.fx.stale')}` : ''}
            {meta.attribution_url ? (
                <>
                    {' '}
                    <a href={meta.attribution_url} target="_blank" rel="noreferrer" className="igr:underline igr:underline-offset-2">
                        {t('ui.fx.attribution')}
                    </a>
                </>
            ) : null}
        </Tag>
    );
}
