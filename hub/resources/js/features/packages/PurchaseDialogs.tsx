import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Callout } from '@/components/ui/callout';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { MoneyInput } from '@/components/ui/money-input';
import { SegmentedControl } from '@/components/ui/segmented';
import { Switch } from '@/components/ui/switch';
import { localDate } from '@/features/agenda/model';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatMoney } from '@/lib/format';
import { moneyText, parseMoney } from '@/lib/money';
import { toast } from '@/stores/toast';
import { useGiveBack, usePurchaseActions } from './api';
import type { PurchaseDetail } from './types';

/** Lo que se está haciendo con la compra; `giveBack` lleva la cita (`ap_…`). */
export type PurchaseStep = 'adjust' | 'expiry' | 'refund' | { giveBack: string } | null;

/** Los diálogos de quien administra la agenda (0.83.0): ajustar, cambiar el vencimiento, devolver el paquete o una sesión. */
export function PurchaseDialogs({ purchase, step, onClose }: { purchase: PurchaseDetail; step: PurchaseStep; onClose: () => void }) {
    if (step === 'adjust') return <AdjustDialog purchase={purchase} onClose={onClose} />;
    if (step === 'expiry') return <ExpiryDialog purchase={purchase} onClose={onClose} />;
    if (step === 'refund' && purchase.refund !== null) return <RefundDialog purchase={purchase} refund={purchase.refund} onClose={onClose} />;
    if (step !== null && typeof step === 'object') return <GiveBackDialog appointment={step.giveBack} onClose={onClose} />;
    return null;
}

function Reason({ id, label, placeholder, value, onChange }: { id: string; label: string; placeholder?: string; value: string; onChange: (next: string) => void }) {
    return (
        <div className="igr:space-y-1.5">
            <Label htmlFor={id}>{label}</Label>
            <Input id={id} value={value} maxLength={255} placeholder={placeholder} onChange={(e) => onChange(e.target.value)} />
        </div>
    );
}

function Failed({ error }: { error: unknown }) {
    const { t } = useTranslation();
    return error !== null ? <Callout tone="danger">{errorMessage(error, t)}</Callout> : null;
}

/** «Ajustar sesiones»: sumar o quitar, con el motivo. Va con las que se veían: si cambiaron mientras tanto, el servidor avisa. */
function AdjustDialog({ purchase: p, onClose }: { purchase: PurchaseDetail; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { adjust } = usePurchaseActions(workspace.id, p.id);
    const id = useId();
    const [way, setWay] = useState<'add' | 'remove'>('add');
    const [count, setCount] = useState('1');
    const [reason, setReason] = useState('');
    const amount = Math.round(Number(count)) || 0;
    return (
        <ConfirmDialog
            open
            onOpenChange={(o) => !o && onClose()}
            title={t('packages.adjust.title')}
            description={t('packages.adjust.help', { count: p.available })}
            confirmLabel={t('packages.adjust.submit')}
            confirmDisabled={amount < 1 || reason.trim() === ''}
            loading={adjust.isPending}
            onConfirm={() =>
                adjust.mutate(
                    { amount: way === 'add' ? amount : -amount, reason: reason.trim(), expected: p.available },
                    {
                        onSuccess: () => {
                            toast.success(t('packages.adjust.done'));
                            onClose();
                        },
                    },
                )
            }
        >
            <div className="igr:space-y-4">
                <Failed error={adjust.error} />
                <div className="igr:flex igr:flex-wrap igr:items-end igr:gap-3">
                    <SegmentedControl
                        label={t('packages.adjust.do')}
                        value={way}
                        onChange={setWay}
                        options={[
                            { value: 'add', label: t('packages.adjust.add') },
                            { value: 'remove', label: t('packages.adjust.remove') },
                        ]}
                    />
                    <div className="igr:w-24 igr:space-y-1.5">
                        <Label htmlFor={`${id}-count`}>{t('packages.adjust.howMany')}</Label>
                        <Input id={`${id}-count`} type="number" inputMode="numeric" min={1} max={200} value={count} onChange={(e) => setCount(e.target.value)} />
                    </div>
                </div>
                <Reason id={`${id}-reason`} label={t('packages.adjust.reason')} placeholder={t('packages.adjust.placeholder')} value={reason} onChange={setReason} />
            </div>
        </ConfirmDialog>
    );
}

/** «Cambiar vencimiento»: otra fecha o que no venza. A uno vencido le devuelve lo que había perdido. */
function ExpiryDialog({ purchase: p, onClose }: { purchase: PurchaseDetail; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { expiry } = usePurchaseActions(workspace.id, p.id);
    const id = useId();
    const [today] = useState(() => localDate(new Date().toISOString(), workspace.timezone));
    const current = p.expires_at !== null ? localDate(p.expires_at, workspace.timezone) : '';
    const [date, setDate] = useState(current >= today ? current : '');
    const [never, setNever] = useState(false);
    const [reason, setReason] = useState('');
    return (
        <ConfirmDialog
            open
            onOpenChange={(o) => !o && onClose()}
            title={t('packages.expiry.title')}
            description={p.status === 'expired' && p.lost > 0 ? t('packages.expiry.helpExpired', { count: p.lost }) : t('packages.expiry.help')}
            confirmLabel={t('packages.expiry.submit')}
            confirmDisabled={(!never && date === '') || reason.trim() === ''}
            loading={expiry.isPending}
            onConfirm={() =>
                expiry.mutate(
                    { until: never ? null : date, reason: reason.trim() },
                    {
                        onSuccess: () => {
                            toast.success(t('packages.expiry.done'));
                            onClose();
                        },
                    },
                )
            }
        >
            <div className="igr:space-y-4">
                <Failed error={expiry.error} />
                <div className="igr:space-y-1.5">
                    <Label htmlFor={`${id}-date`}>{t('packages.expiry.date')}</Label>
                    <Input id={`${id}-date`} type="date" min={today} value={never ? '' : date} disabled={never} onChange={(e) => setDate(e.target.value)} />
                </div>
                <Switch size="sm" checked={never} onCheckedChange={setNever} label={t('packages.expiry.never')} />
                <Reason id={`${id}-reason`} label={t('packages.expiry.reason')} placeholder={t('packages.expiry.placeholder')} value={reason} onChange={setReason} />
            </div>
        </ConfirmDialog>
    );
}

/** «Devolver el paquete»: el dinero se devuelve por fuera; aquí queda anotado con el valor sugerido y las citas que siguen. */
function RefundDialog({ purchase: p, refund: r, onClose }: { purchase: PurchaseDetail; refund: NonNullable<PurchaseDetail['refund']>; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { refund } = usePurchaseActions(workspace.id, p.id);
    const id = useId();
    const [amount, setAmount] = useState(() => moneyText(r.suggested));
    const [reason, setReason] = useState('');
    const [empty, setEmpty] = useState(false);
    const money = (v: string) => formatMoney(v, r.currency, workspace.locale);
    // Lo que no contó como venta o fue gratis no tiene dinero que devolver.
    const free = Number(r.max) <= 0;
    const submit = () => {
        const value = free ? 0 : parseMoney(amount);
        setEmpty(value === null);
        if (value === null) return;
        refund.mutate(
            { amount: String(value), reason: reason.trim() || null },
            {
                onSuccess: () => {
                    toast.success(t('packages.refund.done'));
                    onClose();
                },
            },
        );
    };
    return (
        <ConfirmDialog
            open
            onOpenChange={(o) => !o && onClose()}
            title={t('packages.refund.title')}
            description={t(free ? 'packages.refund.nothing' : 'packages.refund.help')}
            confirmLabel={t(free ? 'packages.refund.close' : 'packages.refund.confirm')}
            tone="danger"
            loading={refund.isPending}
            onConfirm={submit}
        >
            <div className="igr:space-y-4">
                <Failed error={refund.error} />
                {r.scheduled > 0 ? <Callout tone="warning">{t('packages.refund.scheduled', { count: r.scheduled })}</Callout> : null}
                {free ? null : (
                    <div className="igr:space-y-1.5">
                        <Label htmlFor={`${id}-amount`}>{t('packages.refund.amount', { currency: r.currency })}</Label>
                        <MoneyInput
                            id={`${id}-amount`}
                            currency={r.currency}
                            locale={workspace.locale}
                            value={amount}
                            aria-invalid={empty}
                            aria-describedby={`${id}-suggested`}
                            onValueChange={(v) => {
                                setAmount(v);
                                setEmpty(false);
                                refund.reset();
                            }}
                        />
                        {empty ? (
                            <p role="alert" className="igr:text-caption igr:text-destructive">
                                {t('packages.refund.amountNeeded')}
                            </p>
                        ) : null}
                        <p id={`${id}-suggested`} className="igr:text-caption igr:text-muted-foreground">
                            {t(Number(r.returned ?? 0) > 0 ? 'packages.refund.suggestedRest' : 'packages.refund.suggested', { amount: money(r.suggested), max: money(r.max), returned: money(r.returned ?? '0') })}
                        </p>
                    </div>
                )}
                <Reason id={`${id}-reason`} label={t('packages.refund.reason')} value={reason} onChange={setReason} />
            </div>
        </ConfirmDialog>
    );
}

/** «Devolver la sesión» de una cita a la que no asistió o que canceló tarde. También se abre desde la ficha de la cita. */
export function GiveBackDialog({ appointment, onClose }: { appointment: string; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const giveBack = useGiveBack(workspace.id);
    const id = useId();
    const [reason, setReason] = useState('');
    return (
        <ConfirmDialog
            open
            onOpenChange={(o) => !o && onClose()}
            title={t('packages.giveBack.title')}
            description={t('packages.giveBack.help')}
            confirmLabel={t('packages.giveBack.confirm')}
            confirmDisabled={reason.trim() === ''}
            loading={giveBack.isPending}
            onConfirm={() =>
                giveBack.mutate(
                    { appointment, reason: reason.trim() },
                    {
                        onSuccess: () => {
                            toast.success(t('packages.giveBack.done'));
                            onClose();
                        },
                    },
                )
            }
        >
            <div className="igr:space-y-4">
                <Failed error={giveBack.error} />
                <Reason id={`${id}-reason`} label={t('packages.giveBack.reason')} placeholder={t('packages.giveBack.placeholder')} value={reason} onChange={setReason} />
            </div>
        </ConfirmDialog>
    );
}
