import type { Category } from '../catalog';

/**
 * Color del ícono según el tipo de paso: esperas, lógica, acciones y control se distinguen de un vistazo. Vive aparte
 * del nodo del lienzo (`FlowNode`, que importa React Flow) para que la vista del celular y la vista previa de la
 * biblioteca, que van en la página de Automatizaciones, no se lleven React Flow (0.42.0, docs/rendimiento.md).
 */
export const CATEGORY_TONE: Record<Category, string> = {
    trigger: 'igr:bg-primary igr:text-primary-foreground',
    wait: 'igr:bg-warning-soft igr:text-warning',
    logic: 'igr:bg-primary/10 igr:text-primary',
    action: 'igr:bg-accent igr:text-accent-foreground',
    chat: 'igr:bg-accent igr:text-accent-foreground',
    control: 'igr:bg-muted igr:text-muted-foreground',
};
