import { useTranslation } from 'react-i18next';
import { Callout } from '@/components/ui/callout';
import { ChoiceCard } from '@/components/ui/choice-card';
import type { BookingDecision } from '@/features/agenda/types';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate, formatMoney } from '@/lib/format';

/** ¿La hora elegida pasa del vencimiento de su paquete? */
export function pastPackage(decision: BookingDecision, start: string): boolean {
    const until = decision.package?.bookable_until;
    return start !== '' && typeof until === 'string' && Date.parse(start) > Date.parse(until);
}

/** Al agendar a alguien que tiene un paquete para ese servicio (0.83.0): usa una sesión o se cobra aparte, y el aviso si la fecha pasa del vencimiento. */
export function PackageChoice({ decision, apart, onApart, tooLate, canManage }: { decision: BookingDecision; apart: boolean; onApart: (next: boolean) => void; tooLate: boolean; canManage: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const p = decision.package;
    if (!p) return null;
    const other = decision.without_package ?? null;
    return (
        <div className="igr:space-y-2">
            <fieldset className="igr:space-y-2">
                <legend className="igr:mb-2 igr:text-support igr:font-medium">{t('packages.book.legend')}</legend>
                <ChoiceCard name="book-package" size="sm" value="use" checked={!apart} onChange={() => onApart(false)} title={t('packages.book.use')} description={t('packages.book.useHelp', { name: p.name, count: p.available })} />
                <ChoiceCard
                    name="book-package"
                    size="sm"
                    value="apart"
                    checked={apart}
                    onChange={() => onApart(true)}
                    title={t('packages.book.apart')}
                    description={other?.payment === 'before' && other.amount !== null ? t('packages.book.apartPays', { amount: formatMoney(other.amount, other.currency ?? workspace.currency, workspace.locale) }) : t('packages.book.apartHelp')}
                />
            </fieldset>
            {tooLate && !apart ? (
                <Callout tone="warning">
                    {t('packages.book.tooLate', { date: formatDate(p.bookable_until ?? '', workspace.locale, workspace.timezone) })} {t(canManage ? 'packages.book.tooLateManage' : 'packages.book.tooLateAgent')}
                </Callout>
            ) : null}
        </div>
    );
}
