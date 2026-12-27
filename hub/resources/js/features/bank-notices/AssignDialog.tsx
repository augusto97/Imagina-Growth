import { Search } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Checkbox, Input, Textarea } from '@/components/ui/input';
import { ErrorState } from '@/components/ui/misc';
import { useDebounced } from '@/hooks/useDebounced';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { useBankSearch } from './api';
import { asOf, gapOf, needs } from './model';
import type { BankCandidate, BankPayment } from './types';
import { useConfirm } from './useConfirm';
import { useWhen, useWhy } from './useWhy';

const keyOf = (c: BankCandidate) => `${c.kind}:${c.id}`;

/**
 * «¿De quién son estos $120.000?» (0.96.0): los que pueden ser, sin marcar ninguno, y buscar otro por la persona, el pedido o la cotización. Si
 * llegó menos se dice si es una parte, y si se quiere se le avisa al cliente. `start`: el que ya se eligió en la lista.
 */
export function AssignDialog({ payment: p, start, tell: startTell, onClose }: { payment: BankPayment; start: BankCandidate | null; tell: boolean; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const group = useId();
    const why = useWhy(p);
    const when = useWhen();
    const confirm = useConfirm(onClose);
    const [picked, setPicked] = useState<BankCandidate | null>(start);
    const [as, setAs] = useState<'part' | 'whole' | null>(null);
    const [text, setText] = useState('');
    const [tell, setTell] = useState(startTell);
    const [message, setMessage] = useState<string | null>(null);
    const q = useDebounced(text.trim(), 350);
    const search = useBankSearch(workspace.id, p.id, q);
    const money = (v: string | number | null) => formatMoney(v, p.currency ?? workspace.currency, workspace.locale);
    const only = start !== null;
    const options = only ? [start] : p.candidates;
    const found = (search.data?.data ?? []).filter((c) => !options.some((o) => keyOf(o) === keyOf(c)));
    const need = picked !== null ? needs(p.amount, picked) : null;
    const gap = picked !== null ? gapOf(p.amount, picked) : null;
    const canTell = picked?.message !== null && picked !== null && need !== 'already';
    const pick = (c: BankCandidate) => {
        setPicked(c);
        setAs(null);
        setMessage(null);
    };
    const card = (c: BankCandidate) => (
        <ChoiceCard
            key={keyOf(c)}
            size="sm"
            name={group}
            value={keyOf(c)}
            checked={picked !== null && keyOf(picked) === keyOf(c)}
            onChange={() => pick(c)}
            title={
                <span className="igr:break-words">
                    {c.kind === 'contact' ? (c.contact?.name ?? c.label) : c.label}
                    {c.kind !== 'contact' && c.contact?.name ? ` ${t('bankNotices.row.of', { name: c.contact.name })}` : ''}
                </span>
            }
            description={c.kind === 'contact' ? [c.contact?.phone_end ? t('bankNotices.assign.phoneEnd', { end: c.contact.phone_end }) : null, t('bankNotices.assign.person')].filter((x) => x !== null).join(' · ') : [c.expects !== null && !c.paid ? t('bankNotices.assign.expects', { amount: money(c.expects) }) : null, ...why(c)].filter((x) => x !== null).join(' · ')}
        />
    );
    const submit = () => {
        if (picked === null) return;
        const way = asOf(need, as);
        confirm.run(p, picked, { ...(way !== undefined ? { as: way } : {}), ...(tell && canTell ? { notify: true, message: message ?? picked.message ?? '' } : {}) });
    };
    const head = { bank: p.bank, payer: p.payer ?? '', when: when(p.paid_at) };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="igr:max-w-lg" dirty={message !== null || undefined}>
                <DialogHeader>
                    <DialogTitle>{t(only ? 'bankNotices.assign.titleOne' : 'bankNotices.assign.title', { amount: money(p.amount) })}</DialogTitle>
                    <DialogDescription>{t(p.payer !== null ? 'bankNotices.assign.helpPayer' : 'bankNotices.assign.help', head)}</DialogDescription>
                </DialogHeader>
                <form
                    className="igr:space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        submit();
                    }}
                >
                    {options.length > 0 ? (
                        <fieldset className="igr:space-y-2">
                            <legend className="igr:mb-1.5 igr:text-support igr:font-medium">{t('bankNotices.assign.options')}</legend>
                            {options.map(card)}
                        </fieldset>
                    ) : null}
                    {only ? null : (
                        <div className="igr:space-y-2">
                            <Field label={t(options.length > 0 ? 'bankNotices.assign.search' : 'bankNotices.assign.searchFirst')} hint={t('bankNotices.assign.searchHint')}>
                                {(field) => (
                                    <div className="igr:relative">
                                        <Search className="igr:pointer-events-none igr:absolute igr:top-1/2 igr:left-3 igr:size-4 igr:-translate-y-1/2 igr:text-muted-foreground" aria-hidden />
                                        <Input {...field} type="search" className="igr:pl-9" maxLength={80} autoFocus={options.length === 0} placeholder={t('bankNotices.assign.placeholder')} value={text} onChange={(e) => setText(e.target.value)} />
                                    </div>
                                )}
                            </Field>
                            <StaleLine query={search} />
                            {blockedByError(search) ? <ErrorState error={search.error} onRetry={() => void search.refetch()} /> : null}
                            <div aria-live="polite">
                                {q.length >= 2 && search.data !== undefined && !search.isFetching && found.length === 0 ? <p className="igr:text-support igr:text-muted-foreground">{t('bankNotices.assign.nothing')}</p> : null}
                            </div>
                            {found.length > 0 ? (
                                <fieldset className="igr:space-y-2">
                                    <legend className="igr:mb-1.5 igr:text-support igr:font-medium">{t('bankNotices.assign.found')}</legend>
                                    {found.map(card)}
                                </fieldset>
                            ) : null}
                        </div>
                    )}
                    {picked?.blocked ? <Callout tone="warning">{picked.blocked}</Callout> : null}
                    {need === 'already' ? <Callout tone="neutral">{t('bankNotices.assign.already')}</Callout> : null}
                    {need === 'part' && picked !== null ? (
                        <fieldset className="igr:space-y-2">
                            <legend className="igr:mb-1.5 igr:text-support igr:font-medium">{t('bankNotices.assign.short', { amount: money(p.amount), expects: money(picked.expects), gap: money(gap) })}</legend>
                            {(['part', 'whole'] as const).map((way) => (
                                <ChoiceCard key={way} size="sm" name={`${group}-as`} value={way} checked={as === way} onChange={() => setAs(way)} title={t(`bankNotices.assign.${way}`)} description={t(`bankNotices.assign.${way}Hint`, { amount: money(p.amount) })} />
                            ))}
                        </fieldset>
                    ) : null}
                    {gap !== null && Number(gap) < 0 ? <Callout tone="neutral">{t('bankNotices.assign.over', { gap: money(Math.abs(Number(gap))) })}</Callout> : null}
                    {canTell && picked.blocked === null ? (
                        <div className="igr:space-y-2">
                            <label className="igr:flex igr:items-center igr:gap-2 igr:text-support igr:pointer-coarse:min-h-10">
                                <Checkbox checked={tell} onChange={(e) => setTell(e.target.checked)} />
                                {picked.contact?.name ? t('bankNotices.assign.tell', { name: picked.contact.name }) : t('bankNotices.assign.tellNoName')}
                            </label>
                            {tell ? <Textarea aria-label={t('bankNotices.assign.message')} rows={3} maxLength={1000} value={message ?? picked.message ?? ''} onChange={(e) => setMessage(e.target.value)} /> : null}
                        </div>
                    ) : null}
                    <DialogFooter>
                        <Button type="button" variant="ghost" onClick={onClose}>
                            {t('common.cancel')}
                        </Button>
                        <Button type="submit" loading={confirm.pending} disabled={picked === null || picked.blocked !== null || (need === 'part' && as === null) || (tell && canTell && (message ?? 'x').trim() === '')}>
                            {t(need === 'already' || picked?.kind === 'contact' ? 'bankNotices.assign.note' : 'bankNotices.assign.confirm')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
