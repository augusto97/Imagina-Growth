import { type ReactNode, type SyntheticEvent, useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { MoneyInput } from '@/components/ui/money-input';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { parseAmount } from '@/lib/money';
import { PAID_METHODS, type PaidMethod, type RecordedPayment } from './api';

interface FormProps {
    currency: string;
    /** Lo que falta, ya escrito. Si cambia (es de otra cosa), cambia lo que haya, salvo que ya lo hubieran corregido. */
    initial?: string;
    /** Por qué no se guardó. */
    problem?: string | null;
    loading: boolean;
    /** Cambió el valor: lo que se dijo del intento anterior ya no aplica. */
    onChange?: () => void;
    onSubmit: (payment: RecordedPayment) => void;
    onClose: () => void;
    notice?: ReactNode;
    children?: ReactNode;
}

/**
 * Anotar un pago que se recibió por fuera de la plataforma (0.85.0): cuánto, con qué y una nota para el equipo. Lo usan los leads y las
 * citas. `notice` va arriba, si hay algo que saber antes; `children`, entre el valor y el medio, para lo que solo pregunta una pantalla.
 * Aquí no se guarda nada: lo hace quien lo abre.
 */
export function RecordPaymentDialog({ open, title, help, pending = false, onClose, ...form }: FormProps & { open: boolean; title?: string; help: ReactNode; pending?: boolean }) {
    const { t } = useTranslation();
    return (
        <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:max-w-md">
                <DialogHeader>
                    <DialogTitle>{title ?? t('payments.record.title')}</DialogTitle>
                    <DialogDescription>{help}</DialogDescription>
                </DialogHeader>
                {/* Vive mientras está abierto: cada vez empieza en blanco. `pending`: falta saber con qué empieza. */}
                {pending ? (
                    <div className="igr:space-y-4" aria-busy>
                        <Skeleton className="igr:h-14" />
                        <Skeleton className="igr:h-14" />
                        <Skeleton className="igr:h-9" />
                    </div>
                ) : (
                    <PaymentForm onClose={onClose} {...form} />
                )}
            </DialogContent>
        </Dialog>
    );
}

function PaymentForm({ currency, initial = '', problem = null, loading, onChange, onSubmit, onClose, notice, children }: FormProps) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const id = useId();
    const [amount, setAmount] = useState(initial);
    const [given, setGiven] = useState(initial);
    if (given !== initial) {
        setGiven(initial);
        if (amount === given) setAmount(initial);
    }
    const [method, setMethod] = useState<PaidMethod>('cash');
    const [note, setNote] = useState('');
    const [empty, setEmpty] = useState(false);
    const error = empty ? t('payments.record.amountNeeded') : problem;
    const submit = (e: SyntheticEvent<HTMLFormElement>) => {
        e.preventDefault();
        const value = parseAmount(amount);
        setEmpty(value === null);
        if (value !== null) onSubmit({ amount: String(value), method, note: note.trim() || null });
    };
    return (
        <form className="igr:space-y-4" onSubmit={submit}>
            {notice}
            <div className="igr:space-y-1.5">
                <Label htmlFor={`${id}-amount`}>{t('payments.record.amount', { currency })}</Label>
                <MoneyInput
                    id={`${id}-amount`}
                    currency={currency}
                    locale={workspace.locale}
                    value={amount}
                    autoFocus
                    aria-invalid={error !== null}
                    aria-describedby={error !== null ? `${id}-problem` : undefined}
                    onValueChange={(v) => {
                        setAmount(v);
                        setEmpty(false);
                        onChange?.();
                    }}
                />
                <FieldError id={`${id}-problem`} message={error ?? undefined} />
            </div>
            {children}
            <div>
                <p className="igr:mb-1.5 igr:text-support igr:font-medium">{t('payments.record.method')}</p>
                <SegmentedControl
                    label={t('payments.record.method')}
                    value={method}
                    onChange={setMethod}
                    options={PAID_METHODS.map((m) => ({ value: m, label: t(`payments.record.methods.${m}`) }))}
                    // En el celular van de a dos: en una sola fila la última quedaba cortada.
                    className="igr:max-sm:grid igr:max-sm:w-full igr:max-sm:grid-cols-2"
                />
            </div>
            <div className="igr:space-y-1.5">
                <Label htmlFor={`${id}-note`}>{t('payments.record.note')}</Label>
                <Input id={`${id}-note`} value={note} maxLength={255} placeholder={t('payments.record.notePlaceholder')} onChange={(e) => setNote(e.target.value)} />
            </div>
            <DialogFooter>
                <Button type="button" variant="ghost" onClick={onClose}>
                    {t('common.cancel')}
                </Button>
                <Button type="submit" loading={loading}>
                    {t('payments.record.submit')}
                </Button>
            </DialogFooter>
        </form>
    );
}
