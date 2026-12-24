import { type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { MoneyInput } from '@/components/ui/money-input';
import { useWorkspace } from '@/hooks/useWorkspace';
import { parseAmount } from '@/lib/money';

/** Los dos en los que una cotización sale sin que el equipo la vea. */
export type LimitedMode = 'alone' | 'customer';

/** Hasta cuánto puede cotizar por su cuenta, y si quien la prende ya leyó qué significa que algo se haga solo. */
export interface QuoteLimit {
    value: string | null;
    currency: string;
    understood: boolean;
}

/**
 * Para que una cotización salga sin que el equipo la vea hay que decir hasta cuánto (0.92.0, docs/diseno/venta-en-el-chat.md §2.5). La
 * primera vez que algo se hace solo se explica aquí mismo: una ventana y no dos.
 */
export function QuoteLimitDialog({ mode, limit, loading, onClose, onSave }: { mode: LimitedMode | null; limit: QuoteLimit; loading: boolean; onClose: () => void; onSave: (mode: LimitedMode, limit: string) => void }) {
    const { t } = useTranslation();
    return (
        <Dialog open={mode !== null} onOpenChange={(o) => (!o ? onClose() : undefined)}>
            {mode !== null ? (
                <DialogContent className="igr:max-w-md">
                    <DialogHeader>
                        <DialogTitle>{t('actionPermission.own.quote.limit.title')}</DialogTitle>
                        <DialogDescription>{t(`actionPermission.own.quote.limit.${mode}`)}</DialogDescription>
                    </DialogHeader>
                    <LimitForm mode={mode} limit={limit} loading={loading} onClose={onClose} onSave={onSave} />
                </DialogContent>
            ) : null}
        </Dialog>
    );
}

function LimitForm({ mode, limit, loading, onClose, onSave }: { mode: LimitedMode; limit: QuoteLimit; loading: boolean; onClose: () => void; onSave: (mode: LimitedMode, limit: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [text, setText] = useState(limit.value ?? '');
    const [wrong, setWrong] = useState(false);
    const explain = mode === 'alone' && !limit.understood;
    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        const amount = parseAmount(text);
        setWrong(amount === null);
        if (amount !== null) onSave(mode, String(amount));
    };
    return (
        <form className="igr:space-y-4" onSubmit={submit} noValidate>
            <Field label={t('actionPermission.own.quote.limit.label')} error={wrong ? t('actionPermission.own.quote.limit.missing') : undefined}>
                {(field) => <MoneyInput {...field} autoFocus currency={limit.currency} locale={workspace.locale} value={text} readOnly={loading} onValueChange={setText} />}
            </Field>
            {explain ? (
                <ul className="igr:list-disc igr:space-y-1.5 igr:pl-5 igr:text-support igr:text-muted-foreground">
                    <li>{t('actionPermission.own.quote.limit.nobody')}</li>
                    <li>{t('actionPermission.own.quote.limit.prices')}</li>
                    <li>{t('actionPermission.alone.change')}</li>
                </ul>
            ) : null}
            <DialogFooter>
                <Button type="button" variant="outline" disabled={loading} onClick={onClose}>
                    {t('common.cancel')}
                </Button>
                <Button type="submit" loading={loading}>
                    {t(explain ? 'actionPermission.own.quote.limit.confirm' : 'common.save')}
                </Button>
            </DialogFooter>
        </form>
    );
}
