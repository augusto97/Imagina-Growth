import { useId, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Checkbox, Input, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { MoneyInput } from '@/components/ui/money-input';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Switch } from '@/components/ui/switch';
import type { Service } from '@/features/agenda/types';
import { errorMessage } from '@/features/contacts/errors';
import { useDebounced } from '@/hooks/useDebounced';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney } from '@/lib/format';
import { moneyText, parseAmount } from '@/lib/money';
import { blockedByError } from '@/lib/staleQuery';
import { plusTax } from '@/lib/plusTax';
import { PlusTaxCheck } from '@/components/PlusTaxCheck';
import { toast } from '@/stores/toast';
import { usePackageMutations, usePackagePreview } from './api';
import { MAX_RETURN_HOURS, SESSIONS, VALID_DAYS, type SessionPackage } from './types';

interface Form {
    name: string;
    service_ids: string[];
    sessions: string;
    price: string;
    plus_tax: boolean;
    valid_days: number | null;
    returns: boolean;
    return_hours: string;
    book_after_expiry: boolean;
    on_page: boolean;
    on_chat: boolean;
    offer_when: string;
}

/** Uno nuevo: 10 sesiones que vencen a los 90 días, con 24 horas para cancelar (paquetes-sesiones.md §2). */
function initial(p: SessionPackage | null, services: Service[]): Form {
    const only = services.filter((s) => s.active);
    return {
        name: p?.name ?? '',
        service_ids: p?.services.map((s) => s.id) ?? (only.length === 1 ? only.map((s) => s.id) : []),
        sessions: String(p?.sessions ?? 10),
        price: moneyText(p?.price),
        plus_tax: p?.plus_tax ?? false,
        valid_days: p === null ? 90 : p.valid_days,
        returns: p === null || p.return_hours !== null,
        return_hours: String(p?.return_hours ?? 24),
        book_after_expiry: p?.book_after_expiry ?? false,
        on_page: p?.on_page ?? true,
        on_chat: p?.on_chat ?? true,
        offer_when: p?.offer_when ?? '',
    };
}

const whole = (raw: string): number => (/^\d+$/.test(raw.trim()) ? Number(raw) : NaN);

/**
 * El editor de un paquete (0.83.0), en un cajón y por partes como el de un servicio: qué incluye —con lo que sale cada sesión a la vista
 * mientras se escribe, calculado por el servidor—, hasta cuándo sirve y dónde se ofrece. Cambiarlo no toca lo ya vendido.
 */
export function PackageEditor({ item, services, currency, onClose }: { item: SessionPackage | null; services: Service[]; currency: string; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { save } = usePackageMutations(workspace.id);
    const [form, setForm] = useState<Form>(() => initial(item, services));
    const id = useId();
    const set = <K extends keyof Form>(k: K, v: Form[K]) => setForm((f) => ({ ...f, [k]: v }));
    const sessions = whole(form.sessions);
    const price = parseAmount(form.price);
    const hours = whole(form.return_hours);
    const sessionsOk = sessions >= SESSIONS.min && sessions <= SESSIONS.max;
    const hoursOk = !form.returns || (hours >= 0 && hours <= MAX_RETURN_HOURS);
    // Los apagados solo salen si el paquete ya los tenía.
    const options = services.filter((s) => s.active || form.service_ids.includes(s.id));
    const complete = form.service_ids.length > 0 && sessionsOk && price !== null;
    const ready = complete && hoursOk && form.name.trim() !== '';

    const submit = () => {
        if (price === null) return;
        save.mutate(
            {
                id: item?.id ?? null,
                data: {
                    name: form.name.trim(),
                    service_ids: form.service_ids,
                    sessions,
                    price: String(price),
                    plus_tax: form.plus_tax,
                    valid_days: form.valid_days,
                    return_hours: form.returns ? hours : null,
                    book_after_expiry: form.valid_days !== null && form.book_after_expiry,
                    on_page: form.on_page,
                    on_chat: form.on_chat,
                    offer_when: form.offer_when.trim() || null,
                },
            },
            {
                onSuccess: () => {
                    toast.success(t('packages.editor.saved'));
                    onClose();
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    };

    return (
        <Sheet open onOpenChange={(o) => !o && onClose()}>
            <SheetContent side="right" dirty={JSON.stringify(form) !== JSON.stringify(initial(item, services)) || undefined} className="igr:sm:max-w-xl">
                <SheetHeader>
                    <SheetTitle>{t(item === null ? 'packages.editor.new' : 'packages.editor.edit')}</SheetTitle>
                    <SheetDescription>{t('packages.editor.description')}</SheetDescription>
                </SheetHeader>
                <SheetBody className="igr:space-y-6 igr:overflow-y-auto">
                    {item !== null && item.sold > 0 ? <Callout tone="info">{t('packages.editor.soldNotice')}</Callout> : null}
                    <Section title={t('packages.editor.basics')}>
                        <div className="igr:space-y-1.5">
                            <Label htmlFor={`${id}-name`}>{t('packages.editor.name')}</Label>
                            <Input id={`${id}-name`} value={form.name} maxLength={120} placeholder={t('packages.editor.namePlaceholder')} autoFocus={item === null} onChange={(e) => set('name', e.target.value)} />
                        </div>
                        <fieldset>
                            <legend className="igr:text-support igr:font-medium">{t('packages.editor.services')}</legend>
                            <p className="igr:mb-1.5 igr:text-caption igr:text-muted-foreground">{t('packages.editor.servicesHelp')}</p>
                            <ul className="igr:divide-y igr:rounded-lg igr:border">
                                {options.map((s) => (
                                    <li key={s.id}>
                                        <label className="igr:flex igr:min-h-11 igr:cursor-pointer igr:items-center igr:gap-2.5 igr:px-3 igr:py-2 igr:text-support">
                                            <Checkbox
                                                checked={form.service_ids.includes(s.id)}
                                                onChange={(e) => set('service_ids', e.target.checked ? [...form.service_ids, s.id] : form.service_ids.filter((x) => x !== s.id))}
                                            />
                                            <span className="igr:min-w-0 igr:flex-1 igr:truncate igr:font-medium">{s.name}</span>
                                            <span className="igr:shrink-0 igr:text-muted-foreground igr:tabular-nums">
                                                {s.active ? (s.price !== null ? plusTax(formatMoney(s.price, currency, workspace.locale), s.plus_tax, s.price) : null) : t('packages.editor.serviceOff')}
                                            </span>
                                        </label>
                                    </li>
                                ))}
                            </ul>
                        </fieldset>
                        <div className="igr:grid igr:gap-4 igr:sm:grid-cols-2">
                            <div className="igr:space-y-1.5">
                                <Label htmlFor={`${id}-sessions`}>{t('packages.editor.sessions')}</Label>
                                <Input
                                    id={`${id}-sessions`}
                                    type="number"
                                    inputMode="numeric"
                                    min={SESSIONS.min}
                                    max={SESSIONS.max}
                                    value={form.sessions}
                                    aria-invalid={!sessionsOk}
                                    aria-describedby={`${id}-sessions-range`}
                                    onChange={(e) => set('sessions', e.target.value)}
                                />
                                <p id={`${id}-sessions-range`} className={sessionsOk ? 'igr:text-caption igr:text-muted-foreground' : 'igr:text-caption igr:text-destructive'}>
                                    {t('packages.editor.sessionsRange', SESSIONS)}
                                </p>
                            </div>
                            <div className="igr:space-y-1.5">
                                <Label htmlFor={`${id}-price`}>{t('packages.editor.price', { currency })}</Label>
                                <MoneyInput id={`${id}-price`} currency={currency} locale={workspace.locale} value={form.price} onValueChange={(v) => set('price', v)} />
                                <PlusTaxCheck price={price ?? 0} currency={currency} checked={form.plus_tax} onChange={(v) => set('plus_tax', v)} />
                            </div>
                        </div>
                        <PackageMath body={complete ? { service_ids: form.service_ids, sessions, price: String(price) } : null} />
                    </Section>

                    <Section title={t('packages.editor.rules')}>
                        <div className="igr:space-y-1.5">
                            <Label htmlFor={`${id}-valid`}>{t('packages.editor.valid')}</Label>
                            <Select id={`${id}-valid`} value={form.valid_days === null ? '' : String(form.valid_days)} onChange={(e) => set('valid_days', e.target.value === '' ? null : Number(e.target.value))}>
                                {VALID_DAYS.map((d) => (
                                    <option key={d} value={d}>
                                        {t('packages.editor.validDays', { days: d })}
                                    </option>
                                ))}
                                <option value="">{t('packages.editor.validNever')}</option>
                            </Select>
                        </div>
                        {form.valid_days !== null ? (
                            <Switch checked={form.book_after_expiry} onCheckedChange={(v) => set('book_after_expiry', v)} label={t('packages.editor.after')} description={t('packages.editor.afterHelp')} />
                        ) : null}
                        <Switch checked={form.returns} onCheckedChange={(v) => set('returns', v)} label={t('packages.editor.return')} description={t(form.returns ? 'packages.editor.returnHelp' : 'packages.editor.returnOff')} />
                        {form.returns ? (
                            <div className="igr:space-y-1.5 igr:pl-14">
                                <Label htmlFor={`${id}-hours`}>{t('packages.editor.returnHours')}</Label>
                                <div className="igr:flex igr:items-center igr:gap-2">
                                    <Input
                                        id={`${id}-hours`}
                                        type="number"
                                        inputMode="numeric"
                                        min={0}
                                        max={MAX_RETURN_HOURS}
                                        className="igr:w-24"
                                        value={form.return_hours}
                                        aria-invalid={!hoursOk}
                                        onChange={(e) => set('return_hours', e.target.value)}
                                    />
                                    <span className="igr:text-support igr:text-muted-foreground">{t('packages.editor.hours')}</span>
                                </div>
                            </div>
                        ) : null}
                    </Section>

                    <Section title={t('packages.editor.where')}>
                        <Switch checked={form.on_page} onCheckedChange={(v) => set('on_page', v)} label={t('packages.editor.page')} />
                        <Switch checked={form.on_chat} onCheckedChange={(v) => set('on_chat', v)} label={t('packages.editor.chat')} description={t('packages.editor.chatHelp')} />
                        {form.on_chat ? (
                            <div className="igr:space-y-1.5">
                                <Label htmlFor={`${id}-offer`}>{t('packages.editor.offerWhen')}</Label>
                                <Textarea id={`${id}-offer`} rows={2} maxLength={300} value={form.offer_when} placeholder={t('packages.editor.offerWhenPlaceholder')} onChange={(e) => set('offer_when', e.target.value)} />
                                <p className="igr:text-caption igr:text-muted-foreground">{t('packages.editor.offerWhenHelp')}</p>
                            </div>
                        ) : null}
                    </Section>
                </SheetBody>
                <SheetFooter>
                    <Button variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button onClick={submit} loading={save.isPending} disabled={!ready || save.isPending}>
                        {t(item === null ? 'packages.editor.create' : 'packages.editor.save')}
                    </Button>
                </SheetFooter>
            </SheetContent>
        </Sheet>
    );
}

/** «Cada sesión sale a $45.000. La persona ahorra $5.000 en cada una…», con la cuenta del servidor. */
function PackageMath({ body }: { body: { service_ids: string[]; sessions: number; price: string } | null }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    // Lo que se pide espera a que se deje de escribir; mientras cambia no se muestra una cuenta vieja.
    const key = JSON.stringify(body);
    const settled = useDebounced(key, 300);
    const preview = usePackagePreview(workspace.id, settled === key ? body : null);
    const money = (v: string) => formatMoney(v, preview.data?.currency ?? workspace.currency, workspace.locale);
    return (
        <div className="igr:rounded-lg igr:bg-muted/50 igr:px-3 igr:py-2.5 igr:text-support" role="status" aria-label={t('packages.editor.math')} data-testid="package-math">
            {body === null ? (
                <p className="igr:text-muted-foreground">{t('packages.editor.mathWaiting')}</p>
            ) : blockedByError(preview) ? (
                <p className="igr:text-destructive">{errorMessage(preview.error, t)}</p>
            ) : preview.data === undefined ? (
                <p className="igr:text-muted-foreground">{t('packages.editor.mathLoading')}</p>
            ) : (
                <>
                    <p className="igr:font-medium igr:tabular-nums">{t('packages.editor.mathPer', { amount: money(preview.data.per_session) })}</p>
                    {preview.data.savings !== null ? <p className="igr:text-muted-foreground igr:tabular-nums">{t('packages.editor.mathSaves', { amount: money(preview.data.savings) })}</p> : null}
                </>
            )}
        </div>
    );
}

function Section({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section className="igr:space-y-3">
            <h3 className="igr:text-caption igr:font-medium igr:text-muted-foreground">{title}</h3>
            {children}
        </section>
    );
}
