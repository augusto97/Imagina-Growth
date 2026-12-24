import { CalendarPlus } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { useWorkspace } from '@/hooks/useWorkspace';
import { ServiceEditor } from './ServiceEditor';
import { StaffTab } from './StaffTab';
import type { BookingOverview, Service } from './types';

/**
 * «Horarios» y, si se llega por un servicio que se quedó sin espacio (`?servicio=`, 0.89.0: «Lo que más te frena» del agente), qué hacer: agregar
 * horas en la semana de quien lo atiende, que ya queda abierta, o sumar a alguien al servicio.
 */
export function StaffHours({ data, service }: { data: BookingOverview; service: string | null }) {
    const asked = data.services.find((s) => s.id === service);
    const attends = asked === undefined ? [] : data.staff.filter((s) => s.active && asked.staff_ids.includes(s.id));
    return (
        <>
            {asked === undefined ? null : <SpaceNote key={asked.id} data={data} service={asked} names={attends.map((s) => s.name)} />}
            <StaffTab data={data} first={attends[0]?.id} />
        </>
    );
}

function SpaceNote({ data, service, names }: { data: BookingOverview; service: Service; names: string[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [open, setOpen] = useState(true);
    const [editing, setEditing] = useState(false);
    const list = new Intl.ListFormat(workspace.locale, { type: 'conjunction' }).format(names);
    return (
        <>
            {open ? (
                <Callout
                    tone="brand"
                    icon={CalendarPlus}
                    title={t('agenda.staff.space.title', { name: service.name })}
                    onDismiss={() => setOpen(false)}
                    action={
                        data.can_manage ? (
                            <Button size="sm" variant="outline" onClick={() => setEditing(true)}>
                                {t('agenda.staff.space.edit')}
                            </Button>
                        ) : undefined
                    }
                    className="igr:mb-4"
                >
                    {/* Sin personas elegidas en el servicio, lo atiende cualquiera. */}
                    {service.staff_ids.length === 0 ? t('agenda.staff.space.anyone') : names.length === 0 ? t('agenda.staff.space.nobody') : t('agenda.staff.space.who', { count: names.length, names: list })}
                </Callout>
            ) : null}
            {editing ? <ServiceEditor data={data} service={service} onClose={() => setEditing(false)} /> : null}
        </>
    );
}
