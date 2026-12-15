import type { ComponentProps } from 'react';
import type { QuestionDialog } from '@/features/reviews/QuestionDialog';
import { lazyDialog } from './lazyDialog';

/** «Guardar como pregunta de un producto» (0.56.0): el diálogo de Reseñas → Preguntas se baja la primera vez que se abre. */
export const LazyQuestionDialog = lazyDialog<ComponentProps<typeof QuestionDialog>>(() => import('@/features/reviews/QuestionDialog').then((m) => m.QuestionDialog));
