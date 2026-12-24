import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { DESKTOP_QUERY, useMedia } from '@/hooks/useMedia';
import type { LinePoint } from './form';
import { isMoved } from './lineParts';
import { LinesEditor } from './LinesEditor';
import { TaxFold, TermsFields, TermsFold, TitleField, VerifyField } from './TermsFields';
import { TotalsBlock } from './TotalsBlock';
import type { QuoteTotals } from './totals';
import type { QuoteDraft } from './useQuoteDraft';

/**
 * El editor de una cotización (0.92.0): arriba, lo que se decide una vez (nombre, hasta cuándo vale, anticipo y condiciones); en medio, los
 * renglones; abajo, de dónde sale el total y los impuestos. En el celular lo de arriba va plegado en una línea, para que lo primero sean los
 * renglones.
 */
export function QuoteEditor({
    draft,
    totals,
    currency,
    sent,
    template,
    point,
    notices,
    tools,
}: {
    draft: QuoteDraft;
    totals: QuoteTotals;
    currency: string;
    /** El cliente ya la tiene. */
    sent: boolean;
    template: boolean;
    point: LinePoint | null;
    /** Lo que hay que saber antes de escribir. */
    notices?: ReactNode;
    tools?: ReactNode;
}) {
    const wide = useMedia(DESKTOP_QUERY, true);
    const { form, edit, wrong, server } = draft;
    const terms = { form, edit, totals, wrong, server, currency, sent };
    return (
        <div className="igr:space-y-5">
            {notices}
            <div className="igr:lg:max-w-lg">
                <TitleField form={form} edit={edit} server={server} template={template} />
            </div>
            {wide ? <TermsFields {...terms} /> : <TermsFold {...terms} />}
            <LinesEditor form={form} edit={edit} totals={totals} wrong={wrong} server={server} currency={currency} template={template} point={point}>
                {tools}
            </LinesEditor>
            <OldPrices draft={draft} />
            <TotalsBlock totals={totals} taxes={form.taxes} currency={currency} className="igr:ml-auto igr:border-t igr:pt-3 igr:sm:w-80" />
            <div className="igr:space-y-3">
                <TaxFold form={form} edit={edit} wrong={wrong} server={server} />
                {template ? null : <VerifyField form={form} edit={edit} />}
            </div>
        </div>
    );
}

/** Varios productos cambiaron de precio desde que se guardó la plantilla o el borrador: se ponen los de hoy de una vez. */
function OldPrices({ draft }: { draft: QuoteDraft }) {
    const { t } = useTranslation();
    const old = draft.form.lines.filter(isMoved);
    if (old.length < 2) return null;
    return (
        <Callout
            tone="warning"
            title={t('salesQuotes.edit.oldPrices', { count: old.length })}
            action={
                <Button type="button" size="sm" variant="outline" onClick={() => old.forEach((l) => draft.edit({ type: 'line', key: l.key, patch: { price: l.now } }))}>
                    {t('salesQuotes.edit.useToday')}
                </Button>
            }
        >
            {t('salesQuotes.edit.oldPricesHelp')}
        </Callout>
    );
}
