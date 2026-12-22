import { LifeBuoy } from 'lucide-react';
import { useContext } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { GuideHelpContext } from './help';

/**
 * «Ver cómo se arregla» al lado de un error (0.81.0): abre la guía de esa tarjeta o sección en el problema. `problem` puede
 * traer varios `id`: gana el primero que la guía explica. Si no explica ninguno no sale, salvo con `always`, que abre la
 * lista completa. Fuera de una guía no pinta nada.
 */
export function GuideHelpButton({ problem = [], always = false }: { problem?: string | readonly string[]; always?: boolean }) {
    const { t } = useTranslation();
    const help = useContext(GuideHelpContext);
    if (help === null) return null;
    const known = (typeof problem === 'string' ? [problem] : problem).find((id) => help.problems.includes(id)) ?? null;
    if (known === null && !always) return null;
    return (
        <Button type="button" size="sm" variant="outline" onClick={() => help.show(known)}>
            <LifeBuoy aria-hidden />
            {t('guides.ui.howToFix')}
        </Button>
    );
}
