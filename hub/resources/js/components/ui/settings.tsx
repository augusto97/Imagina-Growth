import type { LucideIcon } from 'lucide-react';
import { type ReactNode, useEffect, useState } from 'react';
import { useLocation } from 'react-router';
import { cn } from '@/lib/cn';

/**
 * Piezas de las pantallas de ajustes al estilo de Linear y Vercel (0.61.0): el índice de secciones a la izquierda que
 * sigue el scroll (`SettingsNav`), la fila de ajuste con el título y una ayuda corta a la izquierda y el control a la
 * derecha (`SettingsRow`) y el salto a la sección del enlace (`#horario`) cuando la página termina de cargar.
 */

export type SettingsNavItem = { id: string; label: string; icon?: LucideIcon; danger?: boolean };

/** La sección que se está leyendo: la primera cuyo encabezado pasó por el tercio de arriba de la pantalla. */
export function useActiveSection(ids: string[]): string | null {
    const [active, setActive] = useState<string | null>(ids[0] ?? null);
    const key = ids.join('|');
    useEffect(() => {
        if (typeof IntersectionObserver === 'undefined' || key === '') {
            return;
        }
        const elements = key
            .split('|')
            .map((id) => document.getElementById(id))
            .filter((el): el is HTMLElement => el !== null);
        const visible = new Map<string, boolean>();
        const observer = new IntersectionObserver(
            (entries) => {
                for (const entry of entries) {
                    visible.set(entry.target.id, entry.isIntersecting);
                }
                const first = elements.find((el) => visible.get(el.id) === true);
                if (first !== undefined) {
                    setActive(first.id);
                }
            },
            { rootMargin: '-8% 0px -60% 0px' },
        );
        for (const el of elements) {
            observer.observe(el);
        }
        return () => observer.disconnect();
    }, [key]);
    return active;
}

/**
 * Lleva a la sección del enlace (`/ajustes#horario`) cuando aparece: el contenido llega después de la página y el
 * navegador no vuelve a buscar el ancla. Lo intenta unos segundos y se detiene.
 */
export function useScrollToHash(): void {
    const { hash } = useLocation();
    useEffect(() => {
        const id = decodeURIComponent(hash.replace(/^#/, ''));
        if (id === '') {
            return;
        }
        let tries = 0;
        let timer: ReturnType<typeof setTimeout> | undefined;
        const attempt = () => {
            const el = document.getElementById(id);
            if (el !== null) {
                // jsdom no trae `scrollIntoView`: en las pruebas no hace nada.
                (el as Partial<HTMLElement>).scrollIntoView?.({ block: 'start' });
                return;
            }
            tries += 1;
            if (tries < 20) {
                timer = setTimeout(attempt, 150);
            }
        };
        attempt();
        return () => clearTimeout(timer);
    }, [hash]);
}

/** El índice de la pantalla: va pegado arriba, marca dónde estás y lleva a cada sección sin cambiar de página. */
export function SettingsNav({ label, items, className }: { label: string; items: SettingsNavItem[]; className?: string }) {
    const active = useActiveSection(items.map((item) => item.id));
    return (
        <nav aria-label={label} className={cn('igr:sticky igr:top-6 igr:self-start', className)}>
            <ul className="igr:space-y-0.5">
                {items.map((item) => {
                    const current = active === item.id;
                    return (
                        <li key={item.id}>
                            <a
                                href={`#${item.id}`}
                                aria-current={current ? 'location' : undefined}
                                onClick={(event) => {
                                    const el = document.getElementById(item.id);
                                    if (el === null) {
                                        return;
                                    }
                                    event.preventDefault();
                                    (el as Partial<HTMLElement>).scrollIntoView?.({ behavior: 'smooth', block: 'start' });
                                    window.history.replaceState(window.history.state, '', `#${item.id}`);
                                }}
                                className={cn(
                                    'igr:flex igr:items-center igr:gap-2 igr:rounded-md igr:px-2.5 igr:py-1.5 igr:text-support igr:transition-colors igr:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                                    current ? 'igr:bg-accent igr:font-medium igr:text-foreground' : 'igr:text-muted-foreground igr:hover:bg-accent/60 igr:hover:text-foreground',
                                    item.danger && !current && 'igr:text-destructive/80 igr:hover:text-destructive',
                                )}
                            >
                                {item.icon ? <item.icon className="igr:size-4 igr:shrink-0" aria-hidden /> : null}
                                <span className="igr:truncate">{item.label}</span>
                            </a>
                        </li>
                    );
                })}
            </ul>
        </nav>
    );
}

/** Una fila de ajuste: qué es y para qué sirve a la izquierda, el control a la derecha (en el celular, uno debajo del otro). */
export function SettingsRow({ label, help, htmlFor, children, className }: { label: ReactNode; help?: ReactNode; htmlFor?: string; children: ReactNode; className?: string }) {
    return (
        <div className={cn('igr:grid igr:gap-x-8 igr:gap-y-2 igr:py-4 igr:first:pt-0 igr:last:pb-0 igr:md:grid-cols-[minmax(0,2fr)_minmax(0,3fr)] igr:md:items-start', className)}>
            <div className="igr:min-w-0 igr:md:pt-2">
                {htmlFor !== undefined ? (
                    <label htmlFor={htmlFor} className="igr:text-support igr:font-medium">
                        {label}
                    </label>
                ) : (
                    <p className="igr:text-support igr:font-medium">{label}</p>
                )}
                {help ? <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">{help}</p> : null}
            </div>
            <div className="igr:min-w-0">{children}</div>
        </div>
    );
}
