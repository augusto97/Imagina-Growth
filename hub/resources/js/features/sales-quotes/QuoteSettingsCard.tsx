import { type SyntheticEvent, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Field } from '@/components/ui/field';
import { Input, Textarea } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { SettingsRow } from '@/components/ui/settings';
import { Skeleton } from '@/components/ui/skeleton';
import { Switch } from '@/components/ui/switch';
import { errorMessage } from '@/features/contacts/errors';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { useQuoteSettings, useSaveQuoteSettings } from './api';
import { MAX_TERMS } from './form';
import { isNumber } from './numbers';
import { TaxFields } from './TermsFields';
import { TemplateNote } from './TemplateNote';
import type { QuoteSettings, QuoteSettingsState } from './types';

const MAX_BY_HAND = 1000;

/**
 * Embudo → Ajustes → Cotizaciones (0.92.0, docs/diseno/venta-en-el-chat.md §2.1): lo que se elige una sola vez, los impuestos y las condiciones, y
 * lo que casi nunca se toca. `?ver=cotizaciones` llega aquí desde la lista.
 */
export function QuoteSettingsCard() {
    const { workspace } = useWorkspace();
    const state = useQuoteSettings(workspace.id);
    const [params] = useSearchParams();
    const card = useRef<HTMLDivElement>(null);
    const here = params.get('ver') === 'cotizaciones';
    const ready = state.data !== undefined;
    useEffect(() => {
        if (here && ready) (card.current as Partial<HTMLElement> | null)?.scrollIntoView?.({ block: 'start' });
    }, [here, ready]);
    if (blockedByError(state)) return <ErrorState error={state.error} onRetry={() => void state.refetch()} />;
    if (state.data === undefined) return <Skeleton className="igr:h-80" />;
    return (
        <div ref={card} className="igr:scroll-mt-20">
            <StaleLine query={state} />
            <SettingsForm key={JSON.stringify([state.data.settings, state.data.last_number])} state={state.data} />
        </div>
    );
}

interface Form extends Omit<QuoteSettings, 'tax_rate' | 'first_number' | 'pay_by_hand' | 'terms'> {
    tax_rate: string;
    next: string;
    pay_by_hand: string;
    terms: string;
}

function SettingsForm({ state }: { state: QuoteSettingsState }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveQuoteSettings(workspace.id);
    const { settings: was, last_number: last } = state;
    const [start] = useState<Form>(() => ({
        ...was,
        // «19.00» se escribe «19».
        tax_rate: was.tax_rate === null ? '' : String(Number(was.tax_rate)),
        next: String(state.next_number),
        pay_by_hand: was.pay_by_hand ?? '',
        terms: was.terms ?? '',
    }));
    const [form, setForm] = useState(start);
    const [tried, setTried] = useState(false);
    const set = (patch: Partial<Form>) => setForm((f) => ({ ...f, ...patch }));
    const off = !state.can_edit;
    const dirty = JSON.stringify(form) !== JSON.stringify(start);

    const next = /^\d{1,8}$/.test(form.next.trim()) ? Number(form.next) : null;
    const wrong = {
        rate: form.tax_rate !== '' && !isNumber(form.tax_rate) ? 'rate' : form.taxes === 'added' && form.tax_rate === '' ? 'rateNeeded' : null,
        next: form.next === start.next ? null : next === null || next < 1 ? 'number' : last !== null && next <= last ? 'numberUsed' : null,
    };
    const hub = isApiError(save.error, 'validation') ? save.error.fieldErrors : {};
    const submit = (e?: SyntheticEvent) => {
        e?.preventDefault();
        setTried(true);
        if (wrong.rate !== null || wrong.next !== null) return false;
        save.mutate(
            {
                taxes: form.taxes,
                tax_rate: form.tax_rate === '' ? null : form.tax_rate,
                terms: form.terms.trim() === '' ? null : form.terms.trim(),
                pay_by_hand: form.pay_by_hand.trim() === '' ? null : form.pay_by_hand.trim(),
                verify: form.verify,
                win_on_accept: form.win_on_accept,
                ...(form.next !== start.next && next !== null ? { first_number: next } : {}),
            },
            { onSuccess: () => toast.success(t('quoteList.settings.saved')), onError: (error) => (isApiError(error, 'validation') ? undefined : toast.error(errorMessage(error, t))) },
        );
        return undefined;
    };
    useUnsaved(dirty && !off, submit, { within: ['tab'] });

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('quoteList.settings.title')}</CardTitle>
                <CardDescription>{t(off ? 'quoteList.settings.readOnly' : 'quoteList.settings.help')}</CardDescription>
            </CardHeader>
            <CardContent>
                <form onSubmit={submit} noValidate>
                    <div className="igr:divide-y">
                        <SettingsRow label={t('salesQuotes.taxes.title')}>
                            <TaxFields form={form} set={set} disabled={off} problem={wrong.rate !== null && (tried || wrong.rate === 'rate') ? t(`salesQuotes.errors.${wrong.rate}`) : hub.tax_rate} />
                        </SettingsRow>
                        <SettingsRow label={t('quoteList.settings.terms')} help={t('quoteList.settings.termsHelp')} htmlFor="quote-terms">
                            <Textarea id="quote-terms" rows={4} disabled={off} maxLength={MAX_TERMS} value={form.terms} placeholder={t('salesQuotes.terms.termsPlaceholder')} onChange={(e) => set({ terms: e.target.value })} />
                        </SettingsRow>
                        <SettingsRow label={t('quoteList.settings.byHand')} help={state.gateway === null ? t('quoteList.settings.byHandHelp') : t('quoteList.settings.byHandOnline', { provider: state.gateway.provider })} htmlFor="quote-by-hand">
                            <Textarea id="quote-by-hand" rows={2} disabled={off} maxLength={MAX_BY_HAND} value={form.pay_by_hand} placeholder={t('quoteList.settings.byHandPlaceholder')} onChange={(e) => set({ pay_by_hand: e.target.value })} />
                        </SettingsRow>
                        <SettingsRow label={t('quoteList.settings.number')} help={t('quoteList.settings.numberHelp')}>
                            <Field
                                label={<span className="igr:sr-only">{t('quoteList.settings.number')}</span>}
                                error={
                                    wrong.next === 'numberUsed'
                                        ? t('quoteList.settings.numberUsed', { number: String(last ?? 0) })
                                        : wrong.next !== null
                                          ? t('quoteList.settings.numberWrong')
                                          : hub.first_number
                                }
                            >
                                {(field) => <Input {...field} inputMode="numeric" autoComplete="off" disabled={off} className="igr:w-32 igr:tabular-nums" value={form.next} onChange={(e) => set({ next: e.target.value.replace(/\D/g, '').slice(0, 8) })} />}
                            </Field>
                        </SettingsRow>
                        <SettingsRow label={t('quoteList.settings.verify')} help={t('quoteList.settings.verifyHelp')} htmlFor="quote-verify">
                            <Switch id="quote-verify" checked={form.verify} disabled={off} onCheckedChange={(verify) => set({ verify })} aria-label={t('quoteList.settings.verify')} />
                        </SettingsRow>
                        <SettingsRow label={t('quoteList.settings.win')} help={t('quoteList.settings.winHelp')} htmlFor="quote-win">
                            <Switch id="quote-win" checked={form.win_on_accept} disabled={off} onCheckedChange={(win_on_accept) => set({ win_on_accept })} aria-label={t('quoteList.settings.win')} />
                        </SettingsRow>
                        <SettingsRow label={t('quoteList.settings.whatsapp')}>
                            <TemplateNote template={state.template} />
                        </SettingsRow>
                    </div>
                    {off ? null : (
                        <div className="igr:mt-5 igr:flex igr:justify-end">
                            <Button type="submit" loading={save.isPending} disabled={!dirty}>
                                {t('quoteList.settings.save')}
                            </Button>
                        </div>
                    )}
                </form>
            </CardContent>
        </Card>
    );
}
