import { useTranslation } from 'react-i18next';
import { Callout } from './callout';

/*
 * Por qué no hay retorno de los anuncios (0.75.0): al periodo le faltan días de gasto («gasto desde el 12 de diciembre»)
 * o la tasa de cambio de alguno. Con el gasto a medias el retorno saldría varias veces más alto, así que el hub no lo
 * calcula (`AdSpendInCurrency`) y aquí se dice qué falta. Lo usan Canales, Rentabilidad, «Chats y ventas» y el gasto.
 */

export interface SpendNote {
    platform: string;
    /** Desde y hasta qué día hay gasto; null si por ese lado el periodo está completo. */
    since: string | null;
    until: string | null;
    /** Se están trayendo los días anteriores en segundo plano. */
    filling: boolean;
}

const NAMES: Record<string, string> = { meta: 'Meta', google: 'Google Ads', tiktok: 'TikTok', linkedin: 'LinkedIn' };

/** «12 de diciembre», con el año si no es el actual. */
export function spendDay(date: string, locale: string, now: Date = new Date()): string {
    const sameYear = date.startsWith(String(now.getFullYear()));
    return new Intl.DateTimeFormat(locale, { timeZone: 'UTC', day: 'numeric', month: 'long', ...(sameYear ? {} : { year: 'numeric' }) }).format(new Date(`${date}T12:00:00Z`));
}

export function SpendNotes({ notes, missingRate = false, currency, locale }: { notes: SpendNote[]; missingRate?: boolean; currency: string; locale: string }) {
    const { t } = useTranslation();
    if (notes.length === 0 && !missingRate) {
        return null;
    }
    return (
        <Callout tone={notes.every((n) => n.filling) && !missingRate ? 'info' : 'warning'}>
            <ul className="igr:space-y-1">
                {notes.map((note) => {
                    const platform = NAMES[note.platform] ?? note.platform;
                    const head =
                        note.since !== null
                            ? t('ui.spendNote.since', { platform, date: spendDay(note.since, locale) })
                            : note.until !== null
                              ? t('ui.spendNote.until', { platform, date: spendDay(note.until, locale) })
                              : t('ui.spendNote.none', { platform });
                    const why = note.filling ? 'ui.spendNote.filling' : note.since !== null && note.until === null ? 'ui.spendNote.choose' : 'ui.spendNote.late';
                    return (
                        <li key={note.platform}>
                            <span className="igr:font-medium igr:text-foreground">{head}</span> {t(why)}
                        </li>
                    );
                })}
                {missingRate ? <li>{t('ui.spendNote.missingRate', { currency })}</li> : null}
            </ul>
        </Callout>
    );
}
