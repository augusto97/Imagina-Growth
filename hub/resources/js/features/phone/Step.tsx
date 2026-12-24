import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { StepMarker, type StepStatus } from '@/components/ui/checklist';

/** El botón de un paso: ancho completo en el celular. */
export const STEP_BUTTON = 'igr:max-sm:w-full';

export function Step({ index, status, title, children }: { index: number; status: StepStatus; title: string; children: ReactNode }) {
    const { t } = useTranslation();
    return (
        <li className="igr:flex igr:gap-3 igr:p-4 igr:sm:p-5" aria-current={status === 'current' ? 'step' : undefined}>
            <StepMarker status={status} index={index} />
            <div className="igr:min-w-0 igr:flex-1 igr:space-y-3 igr:text-support igr:text-muted-foreground">
                <h3 className="igr:pt-0.5 igr:text-body igr:font-semibold igr:text-foreground">
                    {title}
                    <span className="igr:sr-only"> · {t(`ui.checklist.status.${status}`)}</span>
                </h3>
                {children}
            </div>
        </li>
    );
}
