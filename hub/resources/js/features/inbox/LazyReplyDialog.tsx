import type { ComponentProps } from 'react';
import type { ReplyDialog } from '@/features/agent/ReplyDialog';
import { lazyDialog } from './lazyDialog';

/** «En qué se basó» y «Corregir» (0.87.0): la ventana se baja la primera vez que se abre. */
export const LazyReplyDialog = lazyDialog<ComponentProps<typeof ReplyDialog>>(() => import('@/features/agent/ReplyDialog').then((m) => m.ReplyDialog));
