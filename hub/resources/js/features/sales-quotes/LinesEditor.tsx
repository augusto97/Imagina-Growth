import { Plus } from 'lucide-react';
import { type KeyboardEvent, type ReactNode, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { DESKTOP_QUERY, useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { blankLine, filled, type FormAction, fromPaste, isBlank, type LineDraft, type LinePoint, MAX_LINES, pending, type Problems, type QuoteForm } from './form';
import { LineCard } from './LineCard';
import type { LineActs } from './lineParts';
import { LineRow, ROW_GRID } from './LineRow';
import { LineSheet } from './LineSheet';
import { fromText, readPasted } from './paste';
import type { QuoteTotals } from './totals';
import type { ServerProblems } from './useQuoteDraft';
import { useRowDrag } from './useRowDrag';

/**
 * Los renglones de una cotización (0.92.0): en el computador, filas que se llenan con el teclado; en el celular, cada renglón se abre abajo.
 *
 * Teclas: Enter pasa al renglón de abajo y en el último agrega otro; las flechas suben y bajan por la misma columna; Alt y las flechas mueven
 * el renglón; Borrar en uno vacío lo quita. Pegar varias filas de una hoja de cálculo hace un renglón de cada una.
 */
export function LinesEditor({
    form,
    edit,
    totals,
    wrong,
    server,
    currency,
    template = false,
    point = null,
    children,
}: {
    form: QuoteForm;
    edit: (action: FormAction) => void;
    totals: QuoteTotals;
    wrong: Problems;
    server: ServerProblems;
    currency: string;
    /** Una plantilla puede quedar con precios en blanco. */
    template?: boolean;
    /** Lo que falta para mandarla: se señala y recibe el foco cada vez que cambia. */
    point?: LinePoint | null;
    /** Al lado de «Agregar renglón»: traerlos de una plantilla. */
    children?: ReactNode;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const wide = useMedia(DESKTOP_QUERY, true);
    // En el celular, el renglón abierto abajo: a qué campo se llega y si se vino a completar lo que falta para mandarla.
    const [opened, setOpened] = useState<{ key: string; col: string | null; guided: boolean } | null>(() => (point !== null && !wide ? { ...point, guided: true } : null));
    // Lo que oye quien no ve la lista: qué se agregó, se movió o se quitó.
    const [said, setSaid] = useState('');
    const left = pending(form, wrong, template);
    const latest = useRef({ form, edit, wide, left });
    useEffect(() => {
        latest.current = { form, edit, wide, left };
    });

    /** Un campo que todavía no se ha pintado recibe el foco apenas salga. */
    const waiting = useRef<{ key: string; col: string } | null>(null);
    const box = useRef<HTMLDivElement>(null);
    const reach = useCallback((key: string, col: string): boolean => {
        const row = box.current?.querySelector(`[data-line="${key}"]`);
        const cell = row?.querySelector<HTMLElement>(`[data-col="${col}"]`) ?? null;
        cell?.focus();
        return cell !== null;
    }, []);
    useEffect(() => {
        const to = waiting.current;
        if (to !== null && reach(to.key, to.col)) waiting.current = null;
    });
    const goTo = useCallback(
        (key: string, col: string) => {
            waiting.current = reach(key, col) ? null : { key, col };
            // Un menú que se cierra devuelve el foco a su botón: se vuelve a poner, salvo que ya se esté escribiendo en otro campo.
            requestAnimationFrame(() => {
                const now = document.activeElement;
                if (waiting.current === null && (now instanceof HTMLInputElement || now instanceof HTMLTextAreaElement)) return;
                if (reach(key, col)) waiting.current = null;
            });
        },
        [reach],
    );

    // Lo que falta: en el computador el campo recibe el foco; en el celular se abre su renglón.
    const [pointed, setPointed] = useState(point);
    if (point !== pointed) {
        setPointed(point);
        if (point !== null && !wide) setOpened({ ...point, guided: true });
    }
    useEffect(() => {
        if (point !== null && latest.current.wide) goTo(point.key, point.col);
    }, [goTo, point]);

    const add = useCallback(
        (after?: string) => {
            const { form: now, edit: act, wide: big } = latest.current;
            if (now.lines.length >= MAX_LINES) return toast.info(t('salesQuotes.line.max', { count: MAX_LINES }));
            const last = now.lines.at(-1);
            // El último ya está vacío: se escribe en ese.
            const line = after === undefined && last !== undefined && isBlank(last) ? last : blankLine();
            if (line !== last) act({ type: 'add', lines: [line], after });
            if (big) goTo(line.key, 'name');
            else setOpened({ key: line.key, col: 'name', guided: false });
        },
        [goTo, t],
    );

    const acts = useMemo<LineActs>(() => {
        const at = (key: string) => latest.current.form.lines.findIndex((l) => l.key === key);
        const move = (key: string, to: number) => {
            const { form: now, edit: act } = latest.current;
            const end = Math.max(0, Math.min(now.lines.length - 1, to));
            if (at(key) === end) return;
            act({ type: 'move', key, to: end });
            setSaid(t('salesQuotes.line.movedTo', { n: end + 1, total: now.lines.length }));
        };
        return {
            patch: (key, patch) => latest.current.edit({ type: 'line', key, patch }),
            move,
            copy: (key) => {
                const line = latest.current.form.lines[at(key)];
                if (line === undefined) return;
                const other = blankLine({ ...line, key: blankLine().key, id: null });
                latest.current.edit({ type: 'add', lines: [other], after: key });
                setSaid(t('salesQuotes.line.added'));
                if (latest.current.wide) goTo(other.key, 'quantity');
            },
            remove: (key) => {
                const { form: now, edit: act } = latest.current;
                const from = at(key);
                const line = now.lines[from];
                if (line === undefined) return;
                const next = now.lines[from + 1] ?? now.lines[from - 1];
                act({ type: 'remove', key });
                if (next !== undefined) goTo(next.key, latest.current.wide ? 'name' : 'open');
                if (isBlank(line)) return;
                toast.undo(t('salesQuotes.line.removed', { name: line.name || t('salesQuotes.line.empty') }), t('common.undo'), () => latest.current.edit({ type: 'restore', line, at: from }));
            },
            paste: (key, text) => {
                const { form: now, edit: act } = latest.current;
                const line = now.lines[at(key)];
                const rows = readPasted(text, workspace.locale);
                if (line === undefined || rows === null) {
                    // «2 x Camiseta - $45.000» pegado en uno vacío se reparte en sus columnas.
                    const one = line !== undefined && isBlank(line) && /\$|\d[.,]\d{3}/.test(text) ? fromText(text, workspace.locale) : null;
                    if (one === null || one.price === '') return false;
                    act({ type: 'line', key, patch: one });
                    return true;
                }
                const lines = fromPaste(rows).slice(0, MAX_LINES - filled(now).length);
                act({ type: 'add', lines, after: key });
                if (isBlank(line)) act({ type: 'remove', key });
                const last = lines.at(-1);
                if (last !== undefined && latest.current.wide) goTo(last.key, 'name');
                // Quitar cincuenta uno por uno no es una salida.
                toast.undo(
                    t('salesQuotes.line.pasted', { count: lines.length }),
                    t('common.undo'),
                    () => latest.current.edit({ type: 'drop', keys: lines.map((l) => l.key) }),
                    lines.length < rows.length ? t('salesQuotes.line.max', { count: MAX_LINES }) : undefined,
                );
                return true;
            },
            goTo,
        };
    }, [goTo, t, workspace.locale]);

    /** Tocar uno sin precio es para escribirlo; en los demás el teclado del celular no tapa nada hasta que se toque un campo. */
    const open = useCallback((key: string) => setOpened({ key, col: latest.current.left.find((p) => p.key === key)?.col ?? null, guided: false }), []);

    const drag = useRowDrag(acts.move);
    const props = (line: LineDraft, at: number) => ({
        line,
        at,
        count: form.lines.length,
        net: totals.lines[at]?.net ?? null,
        currency,
        rate: form.taxes === 'none' ? null : form.tax_rate,
        wrong: wrong.lines[line.key],
        server: server.lines[line.key],
        told: point !== null,
        acts,
    });

    const onKeyDown = (e: KeyboardEvent<HTMLElement>) => {
        if (e.isDefaultPrevented() || e.nativeEvent.isComposing || e.metaKey || e.ctrlKey) return;
        const cell = (e.target as HTMLElement).closest<HTMLElement>('[data-col]');
        const key = cell?.closest<HTMLElement>('[data-line]')?.dataset.line;
        const col = cell?.dataset.col;
        const at = form.lines.findIndex((l) => l.key === key);
        const line = form.lines[at];
        if (line === undefined || col === undefined) return;
        const text = e.target instanceof HTMLTextAreaElement;
        if (e.key === 'Enter' && !e.shiftKey && !text && e.target instanceof HTMLInputElement) {
            e.preventDefault();
            const next = form.lines[at + 1];
            if (next !== undefined) goTo(next.key, 'name');
            // En el último vacío, Enter no deja una fila de renglones en blanco.
            else if (!isBlank(line)) add(line.key);
        } else if ((e.key === 'ArrowUp' || e.key === 'ArrowDown') && !text) {
            const by = e.key === 'ArrowUp' ? -1 : 1;
            e.preventDefault();
            if (e.altKey) {
                acts.move(line.key, at + by);
                goTo(line.key, col);
                return;
            }
            const near = form.lines[at + by];
            if (near !== undefined) goTo(near.key, col === 'detail' || col === 'tax' ? 'name' : col);
        } else if (e.key === 'Backspace' && col === 'name' && isBlank(line) && form.lines.length > 1) {
            e.preventDefault();
            edit({ type: 'remove', key: line.key });
            const before = form.lines[at - 1] ?? form.lines[at + 1];
            if (before !== undefined) goTo(before.key, 'name');
        }
    };

    const openLine = opened === null ? -1 : form.lines.findIndex((l) => l.key === opened.key);
    const shown = form.lines[openLine];
    const next = opened?.guided === true ? left.find((p) => form.lines.findIndex((l) => l.key === p.key) > openLine) : undefined;
    return (
        <section ref={box} aria-label={t('salesQuotes.lines')} className="igr:space-y-2">
            {wide ? (
                <>
                    <div aria-hidden className={cn(ROW_GRID, 'igr:text-caption igr:font-medium igr:text-muted-foreground igr:[&>span]:truncate')}>
                        <span />
                        <span>{t('salesQuotes.line.name')}</span>
                        <span className="igr:text-right">{t('salesQuotes.line.quantity')}</span>
                        <span>{t('salesQuotes.line.unit')}</span>
                        <span className="igr:text-right">{t('salesQuotes.line.price')}</span>
                        <span className="igr:text-right">{t('salesQuotes.line.discount')}</span>
                        <span className="igr:text-right">{t('salesQuotes.line.amount')}</span>
                        <span />
                    </div>
                    <ol ref={drag.list} onKeyDown={onKeyDown} className="igr:-mt-1 igr:data-dragging:select-none">
                        {form.lines.map((line, at) => (
                            <LineRow key={line.key} {...props(line, at)} handle={drag.handle} />
                        ))}
                    </ol>
                </>
            ) : (
                <ol ref={drag.list} className="igr:divide-y igr:overflow-hidden igr:rounded-xl igr:border igr:data-dragging:select-none">
                    {form.lines.map((line, at) => (
                        <LineCard key={line.key} {...props(line, at)} handle={drag.handle} onOpen={open} />
                    ))}
                </ol>
            )}
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1">
                <Button type="button" variant="outline" size="sm" onClick={() => add()}>
                    <Plus aria-hidden />
                    {t('salesQuotes.line.add')}
                </Button>
                {children}
                {wide ? <p className="igr:text-caption igr:text-muted-foreground">{t('salesQuotes.line.keys')}</p> : null}
            </div>
            <p aria-live="polite" className="igr:sr-only">
                {said}
            </p>
            {!wide && shown !== undefined ? (
                <LineSheet
                    {...props(shown, openLine)}
                    focus={opened?.col ?? null}
                    onNext={next === undefined ? undefined : () => setOpened({ ...next, guided: true })}
                    onClose={() => {
                        setOpened(null);
                        // Uno que se abrió y no se escribió no queda en la lista.
                        if (isBlank(shown) && form.lines.length > 1) edit({ type: 'remove', key: shown.key });
                    }}
                    onAnother={() => add(isBlank(shown) ? undefined : shown.key)}
                />
            ) : null}
        </section>
    );
}
