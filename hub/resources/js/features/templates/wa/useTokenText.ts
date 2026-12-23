import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useWorkspace } from '@/hooks/useWorkspace';
import { useVariableCatalog } from '../api';
import { buildDictionary, extendDictionary, findToken, insertToken, sampleText, toLiquid, toTokens, type WaToken } from './tokens';

/** El diccionario de fichas del espacio de trabajo (nombres legibles de cada dato); `null` mientras llega. */
export function useWaDictionary(): { dict: WaToken[] | null } {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const catalog = useVariableCatalog(workspace.id);
    const dict = useMemo(() => (catalog.data ? buildDictionary(catalog.data, { 'contacto.nombre': t('templates.wa.compose.friendly.name') }) : null), [catalog.data, t]);
    return { dict };
}

export interface TokenText {
    /** Lo que se lee y se escribe: «Hola [Nombre del cliente]». */
    text: string;
    dict: WaToken[];
    /** Con el ejemplo de cada dato. */
    sample: string;
    write: (text: string) => void;
    /** Pone un dato del selector donde está el cursor del campo y lo deja enfocado. */
    insert: (expr: string, fieldId: string) => void;
}

/**
 * Un campo con los datos de cada persona como fichas legibles (0.84.0: el mismo en el texto de un WhatsApp, el enlace de un botón,
 * el SMS, el asunto y el mapeo de una aprobada). Se guarda en Liquid (`value`), pero nadie tiene que leer `{{ tienda.nombre }}`.
 */
export function useTokenText(value: string, onChange: (liquid: string) => void): TokenText {
    const { dict: base } = useWaDictionary();
    const dict = useMemo(() => (base ? extendDictionary(base, value) : []), [base, value]);
    const [state, setState] = useState(() => ({ value, base, text: toTokens(value, dict) }));
    let { text } = state;
    // Un cambio de afuera (la IA, otra plantilla, el catálogo que llegó) vuelve a armar las fichas (sin efecto: al pintar).
    if (state.value !== value || state.base !== base) {
        text = state.base === base && toLiquid(state.text, dict) === value ? state.text : toTokens(value, dict);
        setState({ value, base, text });
    }
    const write = (next: string) => {
        const liquid = toLiquid(next, dict);
        setState({ value: liquid, base, text: next });
        onChange(liquid);
    };
    const insert = (expr: string, fieldId: string) => {
        const el = document.getElementById(fieldId) as HTMLInputElement | HTMLTextAreaElement | null;
        const token = findToken(dict, expr);
        const start = el?.selectionStart ?? text.length;
        const end = el?.selectionEnd ?? text.length;
        const r = token ? insertToken(text, start, end, token.label) : { value: text.slice(0, start) + expr + text.slice(end), caret: start + expr.length };
        write(r.value);
        requestAnimationFrame(() => {
            el?.focus();
            el?.setSelectionRange(r.caret, r.caret);
        });
    };
    return { text, dict, sample: sampleText(text, dict), write, insert };
}
