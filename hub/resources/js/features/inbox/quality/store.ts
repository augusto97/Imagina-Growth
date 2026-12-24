import { create } from 'zustand';

/** La nota que está abierta sobre el chat (0.88.0): la abren el encabezado y los avisos (`?nota=acs_…`). */
export const useOpenScore = create<{ score: string | null }>()(() => ({ score: null }));

export const openScore = (score: string | null) => useOpenScore.setState({ score });

/** La tarjeta con el comentario que le dejaron a quien abre el chat. */
export const NOTE_ID = 'igr-quality-note';
