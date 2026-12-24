import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Dialog, DialogContent } from '@/components/ui/dialog';
import { AskedView } from './AskedView';
import { AskForm } from './AskForm';
import type { ApprovalRequest } from './types';

/**
 * Pedir la aprobación de una campaña, o de varias que ya se revisaron (0.94.0): a quién, qué pasa cuando responda y con qué se le manda.
 * `changingFrom`: se le pide a otra persona y el enlace de la anterior deja de servir. `onAsked`: ya quedó pedida; la ventana sigue abierta con
 * qué mandarle.
 */
export function AskApprovalDialog({ campaigns, changingFrom, onAsked, onClose }: { campaigns: string[]; changingFrom?: string; onAsked?: () => void; onClose: () => void }) {
    const { t } = useTranslation();
    const [asked, setAsked] = useState<ApprovalRequest | null>(null);
    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            {/* Ya mandada no queda nada por guardar. */}
            <DialogContent dirty={asked === null ? undefined : false} className="igr:max-w-lg" aria-describedby={undefined}>
                {asked !== null ? (
                    <AskedView request={asked} title={t('approvals.sent.title', { count: asked.items.length, who: asked.who })} onClose={onClose} />
                ) : (
                    <AskForm
                        campaigns={campaigns}
                        changingFrom={changingFrom}
                        onAsked={(request) => {
                            setAsked(request);
                            onAsked?.();
                        }}
                        onCancel={onClose}
                    />
                )}
            </DialogContent>
        </Dialog>
    );
}
