import { useEffect, useEffectEvent, useId, useLayoutEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useLocation } from 'react-router';
import { Kbd } from '@/components/ui/kbd';
import { useKeyboardUse } from '@/hooks/useKeyboardUse';
import { modalOpen } from '@/hooks/useShortcuts';
import { cn } from '@/lib/cn';
import { returnFocus } from '@/lib/focus';
import { liftToClear } from '@/lib/keepClear';
import { toast } from '@/stores/toast';
import { questionOf } from './logic';
import { OutcomeQuestions } from './OutcomeQuestions';
import { type OutcomeSide, SKIPS, useOutcome, useOutcomePrefs } from './store';
import type { OutcomeAsk } from './types';

/** La misma tecla que lleva a los avisos cortos (`components/ui/toaster.tsx`), cuando no hay ninguno. */
const REACH_KEY = 'F8';

/** La sección de la app donde se está: «hoy», «bandeja»… */
const section = (pathname: string) => pathname.split('/')[3] ?? '';

/**
 * «¿Cómo te fue?» en la esquina (0.92.0): no tapa la pantalla, no le quita el foco a nadie ni detiene a quien marca varias seguidas. Sube lo justo para no
 * quedar encima de lo que se toca abajo (la barra del celular, «Enviar» de un chat); en «Hoy», con la lista a un lado, sale sobre la lista (`start`). Se
 * cierra al irse a otra parte de la app. Con el teclado se llega con F8, y al cerrarla el foco vuelve a donde estaba.
 */
export function OutcomeWindow({ ask, side = 'end' }: { ask: OutcomeAsk; side?: OutcomeSide }) {
    const { t } = useTranslation();
    const { close, setBusy, say } = useOutcome();
    const box = useRef<HTMLElement>(null);
    const before = useRef<HTMLElement | null>(null);
    /** El foco está aquí, o se perdió aquí (un botón que se apagó mientras guardaba). */
    const within = useRef(false);
    const [inside, setInside] = useState(false);
    const titleId = useId();
    const { pathname } = useLocation();
    const [where] = useState(() => section(pathname));
    const keyboard = useKeyboardUse();

    const giveBack = () => {
        const active = document.activeElement;
        const nowhere = active === null || active === document.body;
        if (nowhere ? !within.current : !box.current?.contains(active)) return;
        within.current = false;
        if (active instanceof HTMLElement) active.blur();
        returnFocus({ node: before.current, menuButton: null, dialog: null });
    };
    const leave = () => {
        giveBack();
        close();
        // En el celular «No preguntarme más» sale después de contestar algo: a quien nunca contesta se le ofrece aquí.
        if (useOutcome.getState().skipped < SKIPS || useOutcomePrefs.getState().off) return;
        useOutcome.setState({ skipped: 0 });
        toast.undo(t('leadClose.outcome.offer'), t('leadClose.outcome.stop'), () => useOutcomePrefs.getState().setOff(true), t('leadClose.outcome.stoppedHelp'));
    };
    const moved = section(pathname) !== where;
    useEffect(() => {
        if (moved) close();
    }, [moved, close]);
    useEffect(() => {
        say(`${questionOf(ask, t)} ${t('leadClose.outcome.arrived', { key: REACH_KEY })}`);
    }, [ask, say, t]);

    const reach = useEffectEvent((e: KeyboardEvent) => {
        if (e.key !== REACH_KEY || e.altKey || e.ctrlKey || e.metaKey || e.shiftKey || e.defaultPrevented || modalOpen()) return;
        e.preventDefault();
        if (box.current?.contains(document.activeElement)) giveBack();
        else box.current?.querySelector<HTMLElement>('[role="group"] button')?.focus();
    });
    useEffect(() => {
        const listener = (e: KeyboardEvent) => reach(e);
        window.addEventListener('keydown', listener);
        return () => window.removeEventListener('keydown', listener);
    }, []);

    useLayoutEffect(() => {
        const node = box.current;
        if (node === null) return undefined;
        const place = () => {
            node.style.setProperty('--igr-start', `${(document.getElementById('igr-main')?.getBoundingClientRect().left ?? 0) + 32}px`);
            node.style.setProperty('--igr-lift', '0px');
            if (side === 'end') node.style.setProperty('--igr-lift', `${liftToClear(node)}px`);
        };
        place();
        window.addEventListener('resize', place);
        const watch = typeof ResizeObserver === 'undefined' ? null : new ResizeObserver(place);
        watch?.observe(node);
        return () => {
            window.removeEventListener('resize', place);
            watch?.disconnect();
        };
    }, [side]);

    return (
        <section
            ref={box}
            aria-labelledby={titleId}
            onFocus={(e) => {
                if (e.relatedTarget instanceof HTMLElement && !e.currentTarget.contains(e.relatedTarget)) before.current = e.relatedTarget;
                within.current = true;
                setInside(true);
            }}
            onBlur={(e) => {
                if (e.currentTarget.contains(e.relatedTarget)) return;
                if (e.relatedTarget !== null) within.current = false;
                setInside(false);
            }}
            onKeyDown={(e) => {
                if (e.key !== 'Escape' || e.defaultPrevented) return;
                e.stopPropagation();
                leave();
            }}
            className={cn(
                'igr:fixed igr:right-4 igr:bottom-[calc(1rem+env(safe-area-inset-bottom)+var(--igr-lift,0px))] igr:left-4 igr:z-40 igr:max-h-[70dvh] igr:overflow-y-auto igr:rounded-2xl igr:border igr:bg-card igr:p-4 igr:shadow-lg igr:sm:w-110',
                side === 'start' ? 'igr:sm:right-auto igr:sm:left-(--igr-start)' : 'igr:sm:left-auto',
            )}
        >
            <OutcomeQuestions ask={ask} titleId={titleId} onClose={leave} onBusy={setBusy} />
            {keyboard && !inside ? (
                <p className="igr:mt-2 igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:text-muted-foreground">
                    <Kbd>{REACH_KEY}</Kbd>
                    {t('leadClose.outcome.reach')}
                </p>
            ) : null}
        </section>
    );
}
