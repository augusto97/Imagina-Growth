import { Undo2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import type { AppointmentDetail, AppointmentPackage } from '@/features/agenda/types';
import { useWorkspace } from '@/hooks/useWorkspace';
import { GiveBackDialog } from './PurchaseDialogs';

/**
 * La sesión de un paquete en la ficha de su cita (0.83.0): «Es la 4 de 10 de su paquete · le quedan 6», con el enlace a la compra y, si no
 * asistió o canceló tarde, «Devolver la sesión» para quien administra la agenda.
 */
export function AppointmentPackageFact({ appointment, item: p, canManage }: { appointment: AppointmentDetail; item: AppointmentPackage; canManage: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [giving, setGiving] = useState(false);
    const text = p.session !== null ? [t('packages.appointment.position', { n: p.session, total: p.total }), ...(p.status === 'active' || p.status === 'used' ? [t('packages.appointment.left', { count: p.available })] : [])].join(' · ') : t('packages.appointment.none');
    return (
        <>
            <span className="igr:block igr:tabular-nums">{text}</span>
            <Link to={`/w/${workspace.id}/agenda?paquete=${p.purchase_id}`} className="igr:inline-block igr:py-1 igr:font-medium igr:break-words igr:text-primary igr:hover:underline">
                {t('packages.appointment.open', { name: p.name })}
            </Link>
            {p.returned ? (
                <span className="igr:block igr:text-muted-foreground">{t('packages.appointment.returned')}</span>
            ) : p.can_return ? (
                <>
                    <span className="igr:block igr:text-muted-foreground">{t(appointment.status === 'no_show' ? 'packages.appointment.spentNoShow' : 'packages.appointment.spentLate')}</span>
                    {canManage ? (
                        <Button size="sm" variant="outline" className="igr:mt-2" onClick={() => setGiving(true)}>
                            <Undo2 aria-hidden />
                            {t('packages.detail.giveBack')}
                        </Button>
                    ) : null}
                </>
            ) : null}
            {giving ? <GiveBackDialog appointment={appointment.id} onClose={() => setGiving(false)} /> : null}
        </>
    );
}
