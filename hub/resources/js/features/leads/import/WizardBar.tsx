import { ArrowLeft } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { focusOn } from '@/lib/focus';

/** «Volver» y lo que sigue, siempre a la vista: un archivo de verdad trae cincuenta columnas y nadie baja hasta el final para continuar. */
export function WizardBar({ onBack, children }: { onBack: () => void; children?: ReactNode }) {
    const { t } = useTranslation();
    return (
        <div className="igr:sticky igr:bottom-0 igr:z-10 igr:mt-4 igr:flex igr:items-center igr:justify-between igr:gap-2 igr:border-t igr:bg-background/95 igr:py-3 igr:backdrop-blur">
            <Button variant="ghost" onClick={onBack}>
                <ArrowLeft aria-hidden />
                {t('common.back')}
            </Button>
            {children}
        </div>
    );
}

/** «Continuar» no siguió: lleva a lo primero que falta (`data-gap`, o el campo en rojo), que puede estar lejos del botón. */
export function goToGap(box: HTMLElement | null): void {
    window.requestAnimationFrame(() => {
        const first = box?.querySelector<HTMLElement>('[data-gap], [aria-invalid="true"]');
        if (first) focusOn(first);
    });
}
