import { createContext, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { type GuideFocus, problemList } from './model';

/*
 * «Ver cómo se arregla» (0.81.0): un error que se ve lejos de la guía la abre en lo que suele fallar, sin repetir sus
 * textos. Quien pinta la guía pone el contexto con `useGuideHelp` y los avisos usan `GuideHelpButton`.
 */

export interface GuideHelp {
    /** Los `id` de los problemas que explica la guía. */
    problems: readonly string[];
    show: (problem: string | null) => void;
}

export const GuideHelpContext = createContext<GuideHelp | null>(null);

/** El contexto y lo que se pidió abrir de una guía (`base`: `guides.connections.<tarjeta>` o `guides.platform.<sección>`). */
export function useGuideHelp(base: string | null): { help: GuideHelp; focus: GuideFocus | null } {
    const { t } = useTranslation();
    const [asked, setAsked] = useState<(GuideFocus & { base: string | null }) | null>(null);
    const help = useMemo<GuideHelp>(
        () => ({
            problems: base === null ? [] : problemList(t(`${base}.problems`, { returnObjects: true, defaultValue: [] })).flatMap((p) => (p.id ? [p.id] : [])),
            show: (problem) => setAsked((prev) => ({ base, problem, at: (prev?.at ?? 0) + 1 })),
        }),
        [base, t],
    );
    // Lo que se pidió en otra tarjeta no abre esta.
    return { help, focus: asked !== null && asked.base === base ? asked : null };
}

/** Lleva a la vista un pedazo de la guía (jsdom no trae `scrollIntoView`). */
export function reveal(el: HTMLElement | null): void {
    if (el !== null && typeof el.scrollIntoView === 'function') el.scrollIntoView({ behavior: 'smooth', block: 'center' });
}
