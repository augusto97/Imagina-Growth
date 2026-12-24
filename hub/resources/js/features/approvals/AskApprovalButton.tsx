import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { Button } from '@/components/ui/button';
import type { CampaignDetail } from '@/features/campaigns/types';
import { AskApprovalDialog } from './AskApprovalDialog';
import { reviewBar } from './status';

/**
 * «Pedir aprobación» en la barra de la revisión (0.94.0). Es el botón principal si sin eso la campaña no sale. Con `?pedir=1` (el enlace de un
 * aviso o de «Para hoy») la ventana se abre sola.
 */
export function AskApprovalButton({ campaign, disabled }: { campaign: CampaignDetail; disabled: boolean }) {
    const { t } = useTranslation();
    const [params, setParams] = useSearchParams();
    const [open, setOpen] = useState(false);
    const { ask, again } = reviewBar(campaign);
    // Ya pedida no hay botón, pero la ventana sigue abierta con qué mandarle.
    const shown = open || (ask !== null && !disabled && params.get('pedir') === '1');
    const close = () => {
        setOpen(false);
        if (!params.has('pedir')) return;
        const rest = new URLSearchParams(params);
        rest.delete('pedir');
        setParams(rest, { replace: true });
    };
    return (
        <>
            {ask === null ? null : (
                <Button type="button" variant={ask === 'main' ? 'default' : 'outline'} disabled={disabled} onClick={() => setOpen(true)}>
                    {t(`approvals.bar.${again ? 'askAgain' : 'ask'}`)}
                </Button>
            )}
            {shown ? <AskApprovalDialog campaigns={[campaign.id]} onAsked={() => setOpen(true)} onClose={close} /> : null}
        </>
    );
}
