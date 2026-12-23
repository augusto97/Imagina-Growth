import { ChevronDown } from 'lucide-react';
import { type ReactNode, useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/cn';
import type { StepGuardRef } from './stepGuard';
import type { CampaignDetail, CampaignOptions, VariantKey } from './types';
import type { WizardStep } from './wizard';

/* Piezas comunes de los pasos del asistente de campañas (cada paso vive en su propio archivo desde la 0.84.0). */

export interface StepProps {
    campaign: CampaignDetail;
    options: CampaignOptions;
    canManage: boolean;
    /** Donde el paso registra lo que tiene sin guardar. */
    guard: StepGuardRef;
    /** El paso al que se va mientras se guarda, o null. */
    moving: WizardStep | null;
    /** Guarda lo que falte y cambia de paso. */
    onLeave: (step: WizardStep, variant?: VariantKey | null) => void;
}

/** La barra de abajo de un paso: siempre a la vista, también en el celular (antes «Guardar y seguir» quedaba al final de la página). */
export function StepActions({ note, children }: { note?: ReactNode; children: ReactNode }) {
    return (
        <div className="igr:sticky igr:bottom-0 igr:z-10 igr:-mx-4 igr:-mb-5 igr:mt-6 igr:flex igr:flex-wrap igr:items-center igr:justify-end igr:gap-2 igr:border-t igr:bg-background/95 igr:px-4 igr:py-3 igr:backdrop-blur igr:max-sm:[&_button]:h-10 igr:md:-mx-6 igr:md:-mb-7 igr:md:px-6 igr:lg:-mx-8 igr:lg:px-8">
            {note ? <div className="igr:mr-auto igr:min-w-0 igr:text-support igr:text-muted-foreground">{note}</div> : null}
            {children}
        </div>
    );
}

/** «Atrás» y «Seguir»: lo del paso se guarda en los dos casos. El botón envía el formulario del paso, o usa `onNext`. */
export function StepButtons({
    saving,
    canManage,
    disabled,
    onBack,
    onNext,
    nextLabel,
}: {
    saving: boolean;
    canManage: boolean;
    disabled?: boolean;
    onBack?: (() => void) | undefined;
    onNext?: () => void;
    nextLabel?: string;
}) {
    const { t } = useTranslation();
    return (
        <>
            {onBack ? (
                <Button type="button" variant="ghost" onClick={onBack}>
                    {t('common.back')}
                </Button>
            ) : null}
            {canManage ? (
                <Button type={onNext ? 'button' : 'submit'} loading={saving} disabled={disabled} onClick={onNext}>
                    {nextLabel ?? t('campaigns.wizard.saveAndNext')}
                </Button>
            ) : null}
        </>
    );
}

/** Una opción entre varias, como fila de la tarjeta (v5: una línea de pelo entre opciones, no una caja por cada una). `children`: lo que pide al elegirla. */
export function RadioRow({
    name,
    checked,
    onChange,
    disabled,
    title,
    help,
    children,
}: {
    name: string;
    checked: boolean;
    onChange: () => void;
    disabled?: boolean;
    title: ReactNode;
    help?: ReactNode;
    children?: ReactNode;
}) {
    return (
        <div className={cn(checked && 'igr:bg-brand-soft/50')}>
            <label
                className={cn(
                    'igr:flex igr:items-start igr:gap-3 igr:px-4 igr:py-3 igr:transition-colors igr:sm:px-5 igr:has-[:focus-visible]:ring-2 igr:has-[:focus-visible]:ring-ring igr:has-[:focus-visible]:ring-inset',
                    disabled ? 'igr:cursor-default' : 'igr:cursor-pointer',
                    !checked && !disabled && 'igr:hover:bg-accent/60',
                )}
            >
                <input type="radio" name={name} className="igr:mt-[3px] igr:shrink-0" checked={checked} onChange={onChange} disabled={disabled} />
                <span className="igr:min-w-0">
                    <span className="igr:block igr:text-body igr:font-medium">{title}</span>
                    {help ? <span className="igr:block igr:text-support igr:text-muted-foreground">{help}</span> : null}
                </span>
            </label>
            {checked && children ? <div className="igr:pr-4 igr:pb-4 igr:pl-11 igr:sm:pr-5 igr:sm:pl-12">{children}</div> : null}
        </div>
    );
}

/** Una parte opcional de la tarjeta, plegada: qué es y, en una línea, lo que tiene puesto (o para qué sirve). */
export function DisclosureRow({ title, summary, defaultOpen = false, children }: { title: ReactNode; summary: ReactNode; defaultOpen?: boolean; children: ReactNode }) {
    const id = useId();
    const [open, setOpen] = useState(defaultOpen);
    return (
        <div>
            <button
                type="button"
                aria-expanded={open}
                aria-controls={open ? id : undefined}
                onClick={() => setOpen((o) => !o)}
                className="igr:flex igr:w-full igr:items-center igr:justify-between igr:gap-3 igr:px-4 igr:py-3 igr:text-left igr:transition-colors igr:hover:bg-accent/60 igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:focus-visible:outline-none igr:focus-visible:ring-inset igr:sm:px-5"
            >
                <span className="igr:min-w-0">
                    <span className="igr:block igr:text-body igr:font-medium">{title}</span>
                    <span className="igr:block igr:text-support igr:text-muted-foreground">{summary}</span>
                </span>
                <ChevronDown className={cn('igr:size-4 igr:shrink-0 igr:text-muted-foreground igr:transition-transform', open && 'igr:rotate-180')} aria-hidden />
            </button>
            {open ? <div id={id}>{children}</div> : null}
        </div>
    );
}
