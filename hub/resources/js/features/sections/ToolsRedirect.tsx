import { Navigate } from 'react-router';
import { toolsCatalogPath } from '@/components/layout/SectionNav';
import type { NavGroup } from '@/components/layout/nav';
import { useWorkspace } from '@/hooks/useWorkspace';

/**
 * Mensajes (`/mensajes`) y En tu web (`/en-tu-web`) dejaron de ser secciones (0.15.0, docs/diseno/enfoque-v3.md §2): sus
 * páginas de entrada llevan a la pestaña «Herramientas» del catálogo de Estrategias con su grupo abierto. Los enlaces y
 * avisos de antes siguen sirviendo.
 */
export function ToolsRedirect({ group }: { group: NavGroup }) {
    const { workspace } = useWorkspace();
    return <Navigate replace to={toolsCatalogPath(`/w/${workspace.id}`, group)} />;
}
