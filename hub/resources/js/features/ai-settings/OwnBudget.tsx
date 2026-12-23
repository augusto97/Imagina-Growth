import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { MoneyInput } from '@/components/ui/money-input';
import { Progress } from '@/components/ui/progress';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { useSaveOwnBudget } from './api';
import { type AiSettingsData, budgetPct } from './logic';
import { useUsd } from './names';

/** El tope mensual opcional de la clave propia (0.78.0): nace sin tope y solo se pone si alguien lo escribe. */
export function OwnBudget({ data }: { data: AiSettingsData }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveOwnBudget(workspace.id);
    const usd = useUsd();
    const limit = data.own_budget_usd ?? null;
    const [editing, setEditing] = useState(false);
    const [value, setValue] = useState(limit === null ? '' : String(limit));
    const [error, setError] = useState<string | null>(null);
    const pct = limit === null ? null : budgetPct(data.own_spent_usd, limit);

    const send = (next: number | null) =>
        save.mutate(next, {
            onSuccess: () => {
                toast.success(t(next === null ? 'aiSettings.ownBudget.removed' : 'aiSettings.ownBudget.saved'));
                setEditing(false);
            },
            onError: (e) => (next === null ? toast.error(errorMessage(e, t)) : setError(errorMessage(e, t))),
        });

    return (
        <div className="igr:flex igr:flex-wrap igr:items-start igr:gap-x-6 igr:gap-y-3 igr:px-4 igr:py-4 igr:text-support igr:sm:px-5">
            <div className="igr:min-w-0 igr:flex-1 igr:basis-60 igr:space-y-2">
                <div className="igr:flex igr:flex-wrap igr:justify-between igr:gap-x-3">
                    <p className="igr:font-medium">{t('aiSettings.ownBudget.label')}</p>
                    {limit !== null ? <p className="igr:tabular-nums">{t('aiSettings.ownBudget.spent', { spent: usd(data.own_spent_usd), budget: usd(limit) })}</p> : null}
                </div>
                {pct !== null ? <Progress value={pct / 100} tone={pct >= 80 ? 'warning' : 'brand'} label={t('aiSettings.ownBudget.label')} /> : null}
                {limit === null && !editing ? <p className="igr:text-muted-foreground">{t('aiSettings.ownBudget.none')}</p> : null}
            </div>
            {editing ? (
                <form
                    className="igr:w-full igr:space-y-3"
                    onSubmit={(e) => {
                        e.preventDefault();
                        const amount = Number(value);
                        const ok = value !== '' && amount >= 1 && amount <= 100_000;
                        setError(ok ? null : t('aiSettings.ownBudget.invalid'));
                        if (ok) send(amount);
                    }}
                >
                    <Field label={t('aiSettings.ownBudget.field')} hint={t('aiSettings.ownBudget.help')} error={error ?? undefined}>
                        {(field) => <MoneyInput {...field} wrapperClassName="igr:max-w-48" currency="USD" locale={workspace.locale} value={value} onValueChange={setValue} autoFocus />}
                    </Field>
                    <div className="igr:flex igr:flex-wrap igr:gap-2">
                        <Button type="submit" size="sm" loading={save.isPending}>
                            {t('aiSettings.ownBudget.save')}
                        </Button>
                        <Button type="button" size="sm" variant="ghost" onClick={() => setEditing(false)}>
                            {t('common.cancel')}
                        </Button>
                    </div>
                </form>
            ) : data.can_manage ? (
                <div className="igr:flex igr:flex-wrap igr:gap-2">
                    <Button type="button" size="sm" variant="outline" onClick={() => setEditing(true)}>
                        {t(limit === null ? 'aiSettings.ownBudget.add' : 'aiSettings.ownBudget.change')}
                    </Button>
                    {limit !== null ? (
                        <Button type="button" size="sm" variant="ghost" loading={save.isPending} onClick={() => send(null)}>
                            {t('aiSettings.ownBudget.remove')}
                        </Button>
                    ) : null}
                </div>
            ) : null}
        </div>
    );
}
