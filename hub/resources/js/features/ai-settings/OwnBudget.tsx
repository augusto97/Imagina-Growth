import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { MoneyInput } from '@/components/ui/money-input';
import { Progress } from '@/components/ui/progress';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { useSaveOwnBudget } from './api';
import { type AiSettingsData, budgetPct } from './logic';

/** El tope mensual opcional de la clave propia (0.78.0): nace sin tope y solo se pone si alguien lo escribe. */
export function OwnBudget({ data }: { data: AiSettingsData }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveOwnBudget(workspace.id);
    const id = useId();
    const limit = data.own_budget_usd ?? null;
    const [editing, setEditing] = useState(false);
    const [value, setValue] = useState(limit === null ? '' : String(limit));
    const [error, setError] = useState<string | null>(null);
    const usd = (v: number) => new Intl.NumberFormat(workspace.locale, { style: 'currency', currency: 'USD', maximumFractionDigits: 2 }).format(v);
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
        <div className="igr:grid igr:gap-2 igr:rounded-lg igr:border igr:p-3">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                <p className="igr:font-medium">{t('aiSettings.ownBudget.label')}</p>
                {limit !== null ? <p className="igr:tabular-nums">{t('aiSettings.ownBudget.spent', { spent: usd(data.own_spent_usd), budget: usd(limit) })}</p> : null}
            </div>
            {pct !== null ? <Progress value={pct / 100} tone={pct >= 80 ? 'warning' : 'brand'} label={t('aiSettings.ownBudget.label')} /> : null}
            {limit === null && !editing ? <p className="igr:text-muted-foreground">{t('aiSettings.ownBudget.none')}</p> : null}
            {editing ? (
                <form
                    className="igr:grid igr:gap-1.5"
                    onSubmit={(e) => {
                        e.preventDefault();
                        const amount = Number(value);
                        const ok = value !== '' && amount >= 1 && amount <= 100_000;
                        setError(ok ? null : t('aiSettings.ownBudget.invalid'));
                        if (ok) send(amount);
                    }}
                >
                    <Label htmlFor={id}>{t('aiSettings.ownBudget.field')}</Label>
                    <MoneyInput id={id} wrapperClassName="igr:max-w-48" currency="USD" locale={workspace.locale} value={value} onValueChange={setValue} aria-invalid={error !== null ? true : undefined} autoFocus />
                    <div className="igr:flex igr:flex-wrap igr:gap-2">
                        <Button type="submit" size="sm" loading={save.isPending}>
                            {t('common.save')}
                        </Button>
                        <Button type="button" size="sm" variant="ghost" onClick={() => setEditing(false)}>
                            {t('common.cancel')}
                        </Button>
                    </div>
                    {error !== null ? <FieldError message={error} /> : null}
                    <p className="igr:text-xs igr:text-muted-foreground">{t('aiSettings.ownBudget.help')}</p>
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
