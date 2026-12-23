import { useEffect, useRef } from 'react';
import { useTranslation } from 'react-i18next';
import { create } from 'zustand';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from './dialog';

/*
 * Cuando el navegador no deja copiar (0.81.0): en lugar de decir «Copiado» sin haber copiado, el texto sale en una
 * ventana ya seleccionado, con cómo copiarlo a mano. Lo abre `copyText` y se monta una vez en main.tsx.
 */

interface CopyFallbackState {
    value: string | null;
    show: (value: string) => void;
    close: () => void;
}

export const useCopyFallback = create<CopyFallbackState>()((set) => ({
    value: null,
    show: (value) => set({ value }),
    close: () => set({ value: null }),
}));

export function CopyFallback() {
    const { t } = useTranslation();
    const { value, close } = useCopyFallback();
    const box = useRef<HTMLTextAreaElement>(null);
    useEffect(() => {
        if (value !== null) box.current?.select();
    }, [value]);
    return (
        <Dialog open={value !== null} onOpenChange={(open) => (open ? undefined : close())}>
            <DialogContent
                onOpenAutoFocus={(e) => {
                    e.preventDefault();
                    box.current?.focus();
                    box.current?.select();
                }}
            >
                <DialogHeader>
                    <DialogTitle>{t('ui.copy.manualTitle')}</DialogTitle>
                    <DialogDescription>{t('ui.copy.manualBody')}</DialogDescription>
                </DialogHeader>
                <textarea
                    ref={box}
                    readOnly
                    value={value ?? ''}
                    rows={Math.min(8, Math.max(2, (value ?? '').split('\n').length))}
                    aria-label={t('ui.copy.manualLabel')}
                    onFocus={(e) => e.currentTarget.select()}
                    className="igr:w-full igr:resize-none igr:rounded-md igr:border igr:border-input igr:bg-muted/50 igr:px-3 igr:py-2 igr:font-mono igr:text-caption igr:break-all igr:focus-visible:outline-none igr:focus-visible:ring-3 igr:focus-visible:ring-ring/25"
                />
            </DialogContent>
        </Dialog>
    );
}
