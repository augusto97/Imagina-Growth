import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import type { CampaignPatch } from './api';
import type { CampaignDetail, CampaignOptions } from './types';

/* Piezas comunes de los pasos del asistente de campañas (0.62.0: los pasos del mensaje viven en sus propios archivos). */

export interface StepProps {
    campaign: CampaignDetail;
    options: CampaignOptions;
    saving: boolean;
    canManage: boolean;
    onSave: (patch: CampaignPatch) => void;
    onBack?: () => void;
}

/** La tarjeta de un paso: título, para qué sirve, el contenido y, abajo, «Atrás» y «Guardar y seguir». */
export function StepCard({ title, description, children, footer, className }: { title: string; description?: string; children: ReactNode; footer?: ReactNode; className?: string }) {
    return (
        <Card className={className}>
            <CardHeader>
                <CardTitle className="igr:text-section">{title}</CardTitle>
                {description ? <CardDescription>{description}</CardDescription> : null}
            </CardHeader>
            <CardContent className="igr:space-y-5">{children}</CardContent>
            {footer ? <CardFooter className="igr:justify-end igr:gap-2 igr:border-t igr:pt-4">{footer}</CardFooter> : null}
        </Card>
    );
}

/** «Atrás» y «Guardar y seguir» (un botón de envío del formulario del paso, o `onNext` si el paso no es un formulario). */
export function StepFooter({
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
