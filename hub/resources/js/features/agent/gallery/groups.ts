import type { CardGroup } from './model';

/** Los grupos de «Nueva acción», en el orden en que se ven. Uno nuevo: aquí, en `actionGallery.groups` y en las reglas de los archivos (`GalleryRules` del hub). */
export const GROUPS = ['tables', 'automation', 'team', 'customers'] as const satisfies readonly CardGroup[];
