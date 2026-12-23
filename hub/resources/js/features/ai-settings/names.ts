import { useTranslation } from 'react-i18next';
import { useWorkspace } from '@/hooks/useWorkspace';
import { type Price, usdDigits } from './usage';

/* Los nombres y las cifras de Ajustes → IA, dichos igual en todas sus tarjetas. */

/** El nombre a la vista de un modelo (el de Claude, con su texto) o el ID tal cual. */
export function useModelName() {
    const { t, i18n } = useTranslation();
    return (id: string) => (i18n.exists(`platformSettings.ai.models.${id}.name`) ? t(`platformSettings.ai.models.${id}.name`) : id);
}

export function useEffortName() {
    const { t, i18n } = useTranslation();
    return (effort: string | null) => (effort && i18n.exists(`platformSettings.ai.efforts.${effort}.name`) ? t(`platformSettings.ai.efforts.${effort}.name`) : effort);
}

/** Dólares, con más decimales si la cifra es chica. */
export function useUsd() {
    const { workspace } = useWorkspace();
    return (v: number) => new Intl.NumberFormat(workspace.locale, { style: 'currency', currency: 'USD', minimumFractionDigits: usdDigits(v), maximumFractionDigits: usdDigits(v) }).format(v);
}

/** Un precio por millón de tokens: «$1,25 / $10» (entrada / salida). */
export function usePerMillion() {
    const { workspace } = useWorkspace();
    const f = (v: number) => new Intl.NumberFormat(workspace.locale, { style: 'currency', currency: 'USD', minimumFractionDigits: 0, maximumFractionDigits: 4 }).format(v);
    return (p: Price) => `${f(p.input)} / ${f(p.output)}`;
}
