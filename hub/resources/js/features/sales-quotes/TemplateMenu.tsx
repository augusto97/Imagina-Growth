import { useQueryClient } from '@tanstack/react-query';
import { FileText } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney } from '@/lib/format';
import { toast } from '@/stores/toast';
import { quoteQuery, useQuoteTemplates } from './api';
import { filled, fromData, isBlank, type QuoteForm } from './form';
import type { QuoteDetail, QuoteRow } from './types';
import type { QuoteDraft } from './useQuoteDraft';

/** Lo que trae una plantilla: renglones nuevos, con el precio con el que se guardó. En otra moneda, el precio queda por escribir. */
export function fromTemplate(template: QuoteDetail, currency: string): QuoteForm {
    const form = fromData(template.input, template.lines);
    const same = template.currency === currency;
    return {
        ...form,
        deposit_type: same || form.deposit_type === 'percent' ? form.deposit_type : 'none',
        deposit: same || form.deposit_type === 'percent' ? form.deposit : '',
        lines: form.lines.map((l) => ({ ...l, id: null, ...(same ? {} : { price: '', now: null, moved: false, discount: l.discount_type === 'percent' ? l.discount : '' }) })),
    };
}

/** «Desde una plantilla»: en una vacía trae todo; si ya hay renglones, los agrega y deja las condiciones como están. */
export function TemplateMenu({ draft, currency, known }: { draft: QuoteDraft; currency: string; known?: QuoteRow[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const qc = useQueryClient();
    const templates = useQuoteTemplates(workspace.id, known);
    const [busy, setBusy] = useState(false);
    if ((templates.data ?? []).length === 0) return null;
    const apply = async (row: QuoteRow) => {
        setBusy(true);
        try {
            const template = fromTemplate(await qc.fetchQuery({ ...quoteQuery(workspace.id, row.id), staleTime: 0 }), currency);
            const before = draft.form;
            // Lo que se propuso solo no es algo que se haya escrito: la plantilla lo reemplaza, y se puede deshacer.
            if (filled(before).length === 0 || !draft.touched) {
                draft.edit({ type: 'replace', form: { ...template, verify: template.verify || before.verify } });
                if (before.lines.some((l) => !isBlank(l))) toast.undo(t('salesQuotes.template.used', { name: row.name }), t('common.undo'), () => draft.edit({ type: 'replace', form: before }));
            } else {
                draft.edit({ type: 'add', lines: template.lines });
            }
        } catch (error) {
            toast.error(errorMessage(error, t));
        } finally {
            setBusy(false);
        }
    };
    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <Button type="button" variant="outline" size="sm" loading={busy}>
                    <FileText aria-hidden />
                    {t('salesQuotes.template.use')}
                </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" className="igr:max-h-80 igr:w-80 igr:max-w-[calc(100vw-2rem)] igr:overflow-y-auto">
                {templates.data?.map((row) => (
                    <DropdownMenuItem key={row.id} onSelect={() => void apply(row)}>
                        <span className="igr:min-w-0 igr:flex-1 igr:truncate">{row.name}</span>
                        <span className="igr:shrink-0 igr:text-caption igr:text-muted-foreground igr:tabular-nums">{formatMoney(row.total, row.currency, workspace.locale)}</span>
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}
