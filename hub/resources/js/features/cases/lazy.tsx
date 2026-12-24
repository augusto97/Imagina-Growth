import { lazyDialog } from '@/features/inbox/lazyDialog';
import type { CaseSheetProps } from './CaseSheet';
import type { NewCaseProps } from './NewCaseDialog';

/* La hoja de un caso y «Abrir un caso» se bajan la primera vez que se abren (0.91.0): el chat y la lista no las cargan antes de tiempo. */

export const LazyCaseSheet = lazyDialog<CaseSheetProps>(() => import('./CaseSheet').then((m) => m.CaseSheet));
export const LazyNewCaseDialog = lazyDialog<NewCaseProps>(() => import('./NewCaseDialog').then((m) => m.NewCaseDialog));
