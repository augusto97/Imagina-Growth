import { useTranslation } from 'react-i18next';
import { useNow } from '@/hooks/useNow';
import { useWorkspace } from '@/hooks/useWorkspace';
import type { ClockContext } from './teamStatus';

/**
 * La hora de ahora y cómo se escriben las del negocio, para decir en qué anda cada persona (`teamStatus.ts`); se repinta cada minuto.
 * Aparte de `myStatus.ts`: Equipo dice los estados sin cargar la Bandeja.
 *
 * @param offset cuánto adelanta el reloj del hub al de este aparato (`MyStatus.offset`)
 */
export function useStatusClock(offset = 0): ClockContext {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const now = useNow();
    return { t, locale: workspace.locale, timeZone: workspace.timezone, now: offset === 0 ? now : new Date(now.getTime() + offset) };
}
