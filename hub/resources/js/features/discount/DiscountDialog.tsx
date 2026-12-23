import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DiscountField } from './DiscountField';
import { chosenDiscount, RECOMMENDED } from './discount';
import type { Discount } from './types';

/**
 * Antes de prender con un clic algo que da un cupón (Recomendaciones y Predicciones): dice cuánto es y deja cambiarlo o quitarlo. Lo que
 * no da un cupón, o ya lo tiene puesto, se prende sin preguntar.
 */
export function DiscountDialog({
    name,
    discount,
    open,
    pending,
    onClose,
    onConfirm,
}: {
    /** Lo que se prende, por su nombre. */
    name: string;
    discount: Discount;
    open: boolean;
    pending: boolean;
    onClose: () => void;
    /** El porcentaje elegido; 0, sin descuento; null, el recomendado. */
    onConfirm: (discount: number | null) => void;
}) {
    return (
        <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
            {/* Un clic aquí no es un clic en la fila que lo abrió. */}
            <DialogContent onClick={(e) => e.stopPropagation()}>{open ? <Body name={name} discount={discount} pending={pending} onClose={onClose} onConfirm={onConfirm} /> : null}</DialogContent>
        </Dialog>
    );
}

function Body({ name, discount, pending, onClose, onConfirm }: { name: string; discount: Discount; pending: boolean; onClose: () => void; onConfirm: (discount: number | null) => void }) {
    const { t } = useTranslation();
    const [choice, setChoice] = useState(RECOMMENDED);
    const { value, wrong } = chosenDiscount(choice);
    return (
        <form
            className="igr:contents"
            noValidate
            onSubmit={(e) => {
                e.preventDefault();
                if (!wrong) onConfirm(value);
            }}
        >
            <DialogHeader>
                <DialogTitle>{t('discount.confirmTitle', { name })}</DialogTitle>
                <DialogDescription>{t('discount.confirmBody')}</DialogDescription>
            </DialogHeader>
            <DiscountField discount={discount} choice={choice} onChoice={setChoice} />
            <DialogFooter>
                <Button type="button" variant="outline" onClick={onClose}>
                    {t('common.cancel')}
                </Button>
                <Button type="submit" loading={pending} disabled={wrong}>
                    {t('discount.activate')}
                </Button>
            </DialogFooter>
        </form>
    );
}
