import { lazyDialog } from './lazyDialog';
import type { ChatFormDialogProps } from './ChatFormDialog';

/** «Formulario» bajo demanda (0.52.0): el diálogo se baja la primera vez que se abre, no con la bandeja. */
export const LazyChatFormDialog = lazyDialog<ChatFormDialogProps>(() => import('./ChatFormDialog').then((m) => m.ChatFormDialog));
