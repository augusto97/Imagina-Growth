import type { ComponentProps } from 'react';
import { lazyDialog } from './lazyDialog';
import type { PrefsDialog } from './PrefsDialog';

/** «Avisos y apariencia» bajo demanda (0.42.0): el diálogo y sus textos no van con la bandeja. */
export const LazyPrefsDialog = lazyDialog<ComponentProps<typeof PrefsDialog>>(() => import('./PrefsDialog').then((m) => m.PrefsDialog));
