import { HandCoins, Plus, Trash2 } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { MoneyInput } from '@/components/ui/money-input';
import { Switch } from '@/components/ui/switch';
import { usePayments } from '@/features/payments/api';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blankCharge, CHARGE_LIMITS, chargeProblems, normalizeCharges } from './charges';
import { OwnPermissionLine } from './permissions/OwnPermissionLine';
import { StudioCard } from './Studio';
import type { AgentSettings, ChargeItem, ChargeSettings } from './types';

/*
 * «Cómo atiende» → «Cobros» (0.80.0, inteligencia.md §6.21): la lista de lo que el agente puede cobrar con Mercado Pago o
 * Wompi. Los valores los escribe el negocio; la IA solo elige de la lista. Apagado de fábrica y para todos los agentes.
 */
export function ChargesPart({
    s,
    set,
    errors = {},
    packages = [],
}: {
    s: AgentSettings;
    set: (patch: Partial<AgentSettings>) => void;
    errors?: Record<string, string>;
    /** Los paquetes de sesiones que se venden por el chat (0.83.0): también los puede cobrar, con su precio. */
    packages?: readonly string[];
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const payments = usePayments(workspace.id);
    const accounts = (payments.data?.accounts ?? []).filter((a) => a.status === 'active');
    const account = accounts.find((a) => a.is_default) ?? accounts[0];
    const c = normalizeCharges(s.charges);
    const currency = account?.currency ?? c.currency ?? workspace.currency;
    const update = (patch: Partial<ChargeSettings>) => set({ charges: { ...c, ...patch } });
    // Los valores quedan en la moneda de la cuenta con la que se cobra: así no se confunden pesos con dólares.
    const setItems = (items: ChargeItem[]) => update({ items, currency });
    const setItem = (n: number, patch: Partial<ChargeItem>) => setItems(c.items.map((i, j) => (j === n ? { ...i, ...patch } : i)));
    const problems = chargeProblems(c, packages);
    const problemAt = (path: string): string | undefined => {
        const server = errors[path === 'items' ? 'charges.items' : `charges.items.${path}`];
        const own = problems[path];
        return server ?? (own ? t(`agent.charges.problems.${own}`) : undefined);
    };
    const otherCurrency = account !== undefined && c.currency !== null && c.currency !== account.currency && c.items.length > 0;

    return (
        <div className="igr:space-y-5">
            <StudioCard
                title={
                    <span className="igr:flex igr:items-center igr:gap-2">
                        <HandCoins className="igr:size-4 igr:text-muted-foreground" aria-hidden />
                        {t('agent.charges.title')}
                    </span>
                }
                description={t('agent.charges.help')}
            >
                {payments.data && !account ? (
                    <Callout tone={c.enabled ? 'warning' : 'neutral'}>
                        {t('agent.charges.noAccount')}{' '}
                        <Link className="igr:font-medium igr:underline" to={`/w/${workspace.id}/conexiones?tarjeta=payments`}>
                            {t('agent.charges.connect')}
                        </Link>
                    </Callout>
                ) : null}
                {s.default_mode === 'assist' ? <Callout tone={c.enabled ? 'warning' : 'neutral'}>{t('agent.charges.assistOnly')}</Callout> : null}
                <Switch
                    checked={c.enabled}
                    onCheckedChange={(enabled) => update({ enabled, ...(enabled ? { currency: c.currency ?? currency, items: c.items.length === 0 && packages.length === 0 ? [blankCharge()] : c.items } : {}) })}
                    label={t('agent.charges.enabled')}
                />
                {c.enabled ? <OwnPermissionLine what="charge" /> : null}
                <p className="igr:text-caption igr:text-muted-foreground">{t('agent.charges.safe')}</p>
            </StudioCard>

            {c.enabled ? (
                <StudioCard title={t('agent.charges.list')} description={t('agent.charges.listHelp')}>
                    {otherCurrency ? (
                        <Callout tone="warning">
                            {t('agent.charges.otherCurrency', { from: c.currency, to: account.currency })}{' '}
                            <button type="button" className="igr:font-medium igr:underline" onClick={() => update({ currency: account.currency })}>
                                {t('agent.charges.reviewed', { to: account.currency })}
                            </button>
                        </Callout>
                    ) : null}
                    {c.items.map((item, n) => {
                        const id = `charge-${String(n)}`;
                        return (
                            <div key={n} className="igr:grid igr:gap-3 igr:rounded-lg igr:border igr:p-3 igr:sm:grid-cols-[minmax(0,1fr)_11rem_9rem_auto]">
                                <div className="igr:min-w-0">
                                    <Label htmlFor={`${id}-concept`} className="igr:text-caption">
                                        {t('agent.charges.concept')}
                                    </Label>
                                    <Input id={`${id}-concept`} className="igr:mt-1" value={item.concept} maxLength={CHARGE_LIMITS.concept} placeholder={t('agent.charges.conceptPlaceholder')} onChange={(e) => setItem(n, { concept: e.target.value })} />
                                    <FieldError message={problemAt(`${String(n)}.concept`)} />
                                </div>
                                <div className="igr:min-w-0">
                                    <Label htmlFor={`${id}-amount`} className="igr:text-caption">
                                        {t('agent.charges.amount', { currency })}
                                    </Label>
                                    <MoneyInput id={`${id}-amount`} wrapperClassName="igr:mt-1" currency={currency} locale={workspace.locale} value={item.amount} onValueChange={(amount) => setItem(n, { amount })} />
                                    <FieldError message={problemAt(`${String(n)}.amount`)} />
                                </div>
                                <div className="igr:min-w-0">
                                    <Label htmlFor={`${id}-kind`} className="igr:text-caption">
                                        {t('agent.charges.kind')}
                                    </Label>
                                    <Select id={`${id}-kind`} className="igr:mt-1" value={item.kind} onChange={(e) => setItem(n, { kind: e.target.value === 'deposit' ? 'deposit' : 'payment' })}>
                                        <option value="payment">{t('agent.charges.kinds.payment')}</option>
                                        <option value="deposit">{t('agent.charges.kinds.deposit')}</option>
                                    </Select>
                                </div>
                                <div className="igr:flex igr:items-end">
                                    <Button type="button" size="icon" variant="ghost" aria-label={t('agent.charges.remove', { name: item.concept.trim() || String(n + 1) })} onClick={() => setItems(c.items.filter((_, j) => j !== n))}>
                                        <Trash2 aria-hidden />
                                    </Button>
                                </div>
                                <div className="igr:min-w-0 igr:sm:col-span-4">
                                    <Label htmlFor={`${id}-when`} className="igr:text-caption">
                                        {t('agent.charges.when')}
                                    </Label>
                                    <Input id={`${id}-when`} className="igr:mt-1" value={item.when ?? ''} maxLength={CHARGE_LIMITS.when} placeholder={t('agent.charges.whenPlaceholder')} onChange={(e) => setItem(n, { when: e.target.value })} />
                                </div>
                            </div>
                        );
                    })}
                    <FieldError message={problemAt('items')} />
                    {packages.length > 0 ? <p className="igr:text-body igr:text-muted-foreground">{t('agent.charges.packages', { names: packages.join(', ') })}</p> : null}
                    <Button type="button" size="sm" variant="outline" disabled={c.items.length >= CHARGE_LIMITS.items} onClick={() => setItems([...c.items, blankCharge()])}>
                        <Plus aria-hidden />
                        {t('agent.charges.add')}
                    </Button>
                    <div className="igr:grid igr:gap-3 igr:border-t igr:pt-4 igr:sm:grid-cols-2">
                        {(['per_person', 'per_day'] as const).map((k) => (
                            <div key={k}>
                                <Label htmlFor={`charge-${k}`}>{t(k === 'per_person' ? 'agent.charges.perPerson' : 'agent.charges.perDay')}</Label>
                                <Input
                                    id={`charge-${k}`}
                                    type="number"
                                    className="igr:mt-1.5 igr:w-24"
                                    min={1}
                                    max={k === 'per_person' ? CHARGE_LIMITS.perPerson : CHARGE_LIMITS.perDay}
                                    value={c[k]}
                                    onChange={(e) => update({ [k]: Number(e.target.value) })}
                                />
                                <FieldError message={errors[`charges.${k}`]} />
                            </div>
                        ))}
                    </div>
                    <p className="igr:text-caption igr:text-muted-foreground">{t('agent.charges.limitHelp')}</p>
                </StudioCard>
            ) : null}
        </div>
    );
}
