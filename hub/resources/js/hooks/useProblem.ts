import { type RefObject, useLayoutEffect } from 'react';
import { keepProblem, showProblem } from '@/lib/fieldErrors';

/** Une el error que se ve en `box` con su campo mientras haya un `message` (ver `lib/fieldErrors.ts`). */
export function useProblem(box: RefObject<HTMLElement | null>, message: string | undefined, ids: readonly string[]): void {
    const about = ids.join(' ');
    useLayoutEffect(() => {
        if (message === undefined || message === '' || box.current === null) return undefined;
        return showProblem(box.current, about === '' ? [] : about.split(' '));
    }, [box, message, about]);
    useLayoutEffect(() => {
        if (box.current !== null) keepProblem(box.current);
    });
}
