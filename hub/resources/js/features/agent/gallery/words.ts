import { useTranslation } from 'react-i18next';
import { useWorkspace } from '@/hooks/useWorkspace';
import { dateTimeFormat } from '@/lib/intlCache';
import type { DataWord } from './DataText';

/** Los datos del chat que se pueden poner en un mensaje, con sus palabras. Los de ejemplo son los mismos con los que prueba el hub. */
export function useChatWords(): DataWord[] {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const today = dateTimeFormat('en-CA', { year: 'numeric', month: '2-digit', day: '2-digit', timeZone: workspace.timezone }).format(new Date());
    return [
        { key: 'contacto.nombre', label: t('actionGallery.words.name'), sample: t('actionGallery.words.samples.name') },
        { key: 'contacto.telefono', label: t('actionGallery.words.phone'), sample: t('actionGallery.words.samples.phone') },
        { key: 'contacto.correo', label: t('actionGallery.words.email'), sample: t('actionGallery.words.samples.email') },
        { key: 'conversacion.enlace', label: t('actionGallery.words.chat'), sample: `${window.location.origin}/w/${workspace.id}/bandeja` },
        { key: 'fecha.hoy', label: t('actionGallery.words.date'), sample: today },
    ];
}
