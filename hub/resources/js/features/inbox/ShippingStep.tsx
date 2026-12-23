import { ArrowLeft } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { ChoiceCard } from '@/components/ui/choice-card';
import { DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useWorkspace } from '@/hooks/useWorkspace';
import { errorMessage } from '@/features/contacts/errors';
import { formatMoney } from '@/lib/format';
import { useShippingQuote } from './api';
import type { SendBody, ShippingAddress } from './types';

/** Lo que cambia la tarifa: con otra de estas hay que volver a preguntarle a la tienda. */
const ZONE = ['country', 'state', 'city', 'postcode'] as const;

const zoneKey = (a: ShippingAddress) => ZONE.map((f) => (a[f] ?? '').trim()).join('|');

/**
 * El envío del enlace de pago (0.80.0): la dirección que dio el cliente, las formas de envío de la tienda con su costo y el
 * total. Nada se calcula aquí: cada cifra es de WooCommerce, y al enviar la tienda la vuelve a revisar.
 */
export function ShippingStep({
    conversationId,
    items,
    busy,
    onBack,
    onSend,
}: {
    conversationId: string;
    items: NonNullable<SendBody['items']>;
    busy: boolean;
    onBack: () => void;
    onSend: (body: Omit<SendBody, 'client_id'>) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const quote = useShippingQuote(workspace.id, conversationId);
    const [address, setAddress] = useState<ShippingAddress>({});
    const [quoted, setQuoted] = useState<string | null>(null);
    const [rate, setRate] = useState<string | null>(null);
    const ask = (next?: ShippingAddress) =>
        quote.mutate(next ? { items, address: next } : { items }, {
            onSuccess: (data) => {
                const merged = { ...next, ...data.address };
                setAddress((a) => ({ ...a, ...merged }));
                setQuoted(zoneKey(merged));
                setRate(data.rates[0]?.id ?? null);
            },
        });
    // La primera vez, con la ciudad que ya se sabe de la persona: trae los departamentos de la tienda.
    useEffect(() => {
        ask();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const data = quote.data;
    const set = (field: keyof ShippingAddress, value: string) => setAddress((a) => ({ ...a, [field]: value, ...(field === 'country' ? { state: '' } : {}) }));
    const label = (field: 'state' | 'city' | 'postcode') => data?.fields?.[field]?.label || t(`inbox.product.shipping.${field}`);
    const same = quoted !== null && quoted === zoneKey(address);
    const rates = same && !quote.isPending ? (data?.rates ?? []) : [];
    const picked = rates.find((r) => r.id === rate);
    const street = (address.address_1 ?? '').trim();
    const money = (v: string) => formatMoney(v, data?.currency ?? workspace.currency, workspace.locale);
    // Los departamentos son los del país con el que respondió la tienda.
    const states = address.country === data?.country ? (data?.states ?? []) : [];
    const countries = data?.countries ?? [];

    const text = (field: 'state' | 'city' | 'postcode' | 'address_1' | 'address_2', name: string, max: number) => (
        <div className="igr:space-y-1">
            <Label htmlFor={`ship-${field}`}>{name}</Label>
            <Input id={`ship-${field}`} value={address[field] ?? ''} maxLength={max} onChange={(e) => set(field, e.target.value)} />
        </div>
    );
    return (
        <>
            <DialogHeader className="igr:mb-0">
                <DialogTitle>{t('inbox.product.shipping.title')}</DialogTitle>
                <DialogDescription>{t('inbox.product.shipping.description')}</DialogDescription>
            </DialogHeader>
            <form
                id="ship-form"
                onSubmit={(e) => {
                    e.preventDefault();
                    ask(address);
                }}
                className="igr:-mx-1 igr:min-h-24 igr:flex-1 igr:space-y-3 igr:overflow-y-auto igr:px-1"
            >
                {countries.length > 1 ? (
                    <div className="igr:space-y-1">
                        <Label htmlFor="ship-country">{t('inbox.product.shipping.country')}</Label>
                        <Select id="ship-country" value={address.country ?? ''} onChange={(e) => set('country', e.target.value)}>
                            {countries.map((c) => (
                                <option key={c.code} value={c.code}>
                                    {c.name}
                                </option>
                            ))}
                        </Select>
                    </div>
                ) : null}
                <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                    {states.length > 0 ? (
                        <div className="igr:space-y-1">
                            <Label htmlFor="ship-state">{label('state')}</Label>
                            <Select id="ship-state" value={address.state ?? ''} onChange={(e) => set('state', e.target.value)}>
                                <option value="">{t('inbox.product.shipping.choose')}</option>
                                {states.map((s) => (
                                    <option key={s.code} value={s.code}>
                                        {s.name}
                                    </option>
                                ))}
                            </Select>
                        </div>
                    ) : !data || data.fields?.state ? (
                        text('state', label('state'), 100)
                    ) : null}
                    {text('city', label('city'), 100)}
                </div>
                {text('address_1', t('inbox.product.shipping.address_1'), 200)}
                <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                    {text('address_2', t('inbox.product.shipping.address_2'), 200)}
                    {data?.fields?.postcode ? text('postcode', label('postcode'), 20) : null}
                </div>
                {quote.isError ? (
                    <p role="alert" className="igr:text-support igr:text-destructive">
                        {errorMessage(quote.error, t)}
                    </p>
                ) : null}
                {rates.length > 0 ? (
                    <fieldset className="igr:space-y-2">
                        <legend className="igr:mb-1 igr:text-support igr:font-medium">{t('inbox.product.shipping.rates')}</legend>
                        {rates.map((r) => (
                            <ChoiceCard
                                key={r.id}
                                size="sm"
                                name="ship-rate"
                                value={r.id}
                                checked={rate === r.id}
                                onChange={setRate}
                                title={`${r.label} · ${Number(r.cost) > 0 ? money(r.cost) : t('inbox.product.shipping.free')}`}
                                description={t('inbox.product.shipping.total', { amount: money(r.total) })}
                            />
                        ))}
                    </fieldset>
                ) : (
                    <p className="igr:text-support igr:text-muted-foreground" aria-live="polite">
                        {quote.isPending
                            ? t('inbox.product.shipping.loading')
                            : quoted !== null && !same
                              ? t('inbox.product.shipping.changed')
                              : data && data.missing.length > 0
                                ? t('inbox.product.shipping.missing', { fields: data.missing.map((f) => label(f as 'state' | 'city' | 'postcode').toLowerCase()).join(', ') })
                                : data
                                  ? t('inbox.product.shipping.none')
                                  : null}
                    </p>
                )}
                {picked && street === '' ? <p className="igr:text-support igr:text-muted-foreground">{t('inbox.product.shipping.needAddress')}</p> : null}
            </form>
            <DialogFooter className="igr:mt-0 igr:shrink-0">
                <Button variant="ghost" className="igr:sm:mr-auto" onClick={onBack}>
                    <ArrowLeft aria-hidden />
                    {t('inbox.product.shipping.back')}
                </Button>
                {picked ? (
                    <Button
                        disabled={street === ''}
                        loading={busy}
                        onClick={() => onSend({ type: 'payment_link', items, shipping: { address, rate_id: picked.id, total: picked.total } })}
                    >
                        {t('inbox.product.shipping.send')}
                    </Button>
                ) : (
                    <Button type="submit" form="ship-form" loading={quote.isPending} disabled={(address.city ?? '').trim() === ''}>
                        {t(quoted !== null && !same ? 'inbox.product.shipping.seeAgain' : 'inbox.product.shipping.see')}
                    </Button>
                )}
            </DialogFooter>
        </>
    );
}
