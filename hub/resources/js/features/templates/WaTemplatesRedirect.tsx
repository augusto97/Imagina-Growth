import { Navigate, useSearchParams } from 'react-router';
import { useWorkspace } from '@/hooks/useWorkspace';

/** `canales/plantillas-whatsapp` (de antes) → Plantillas con WhatsApp (0.28.0, M2): una sola pantalla para WhatsApp. */
export function WaTemplatesRedirect() {
    const { workspace } = useWorkspace();
    const [params] = useSearchParams();
    const numero = params.get('numero');
    return <Navigate replace to={`/w/${workspace.id}/plantillas?canal=whatsapp${numero ? `&numero=${encodeURIComponent(numero)}` : ''}`} />;
}
