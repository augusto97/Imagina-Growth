import { CheckCheck } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { useApproveHeld } from './api';

/** «Aprobar todas» las recompensas o comisiones de pedidos anteriores (0.78.0). Pregunta antes: es dinero de la tienda. */
export function ApproveHeldButton({ kind, count }: { kind: 'referrals' | 'affiliate-conversions'; count: number }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [open, setOpen] = useState(false);
    const approve = useApproveHeld(workspace.id, kind);
    const what = kind === 'referrals' ? 'referrals' : 'conversions';

    return (
        <>
            <Button size="sm" onClick={() => setOpen(true)}>
                <CheckCheck />
                {t('referrals.held.approveAll')}
            </Button>
            <ConfirmDialog
                open={open}
                onOpenChange={setOpen}
                title={t(`referrals.held.confirm.${what}`, { count })}
                description={t(`referrals.held.confirm.${what}Help`)}
                confirmLabel={t('referrals.held.approveAll')}
                loading={approve.isPending}
                onConfirm={() =>
                    approve.mutate(undefined, {
                        onSuccess: () => {
                            setOpen(false);
                            toast.success(t(`referrals.held.approved.${what}`));
                        },
                        onError: (error) => toast.error(t('referrals.review.failed'), isApiError(error) ? error.message : undefined),
                    })
                }
            />
        </>
    );
}
