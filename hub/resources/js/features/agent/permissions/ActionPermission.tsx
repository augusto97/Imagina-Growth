import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import type { AgentAction } from '../actions';
import { PermissionControl } from './PermissionControl';

/**
 * Cómo usa el agente una acción del negocio (0.90.0), con su título. Sirve igual para una llamada, una hoja o la herramienta de otra app:
 * va en su tarjeta de la lista y en el editor de cada tipo.
 */
export function ActionPermission({
    a,
    canManage,
    note,
    blocked = false,
    onNeedsTest,
    onChanged,
}: {
    a: Pick<AgentAction, 'id' | 'name' | 'kind' | 'mode'>;
    canManage: boolean;
    note?: string;
    /** Todavía no se puede elegir (cambios sin guardar, sin probar); `note` dice por qué. */
    blocked?: boolean;
    onNeedsTest?: () => void;
    onChanged?: (action: AgentAction) => void;
}) {
    const { t } = useTranslation();
    const id = useId();
    return (
        <div className="igr:min-w-0">
            <p aria-hidden className="igr:mb-1.5 igr:text-caption igr:font-medium igr:text-muted-foreground">
                {t('actionPermission.label')}
            </p>
            {/* En una lista con varias, quien lo oye sabe de cuál es. */}
            <span id={id} className="igr:sr-only">
                {t('actionPermission.labelOf', { name: a.name })}
            </span>
            <PermissionControl what={a.id} name={a.name} labelledBy={id} about={a.kind} mode={a.mode} note={note} disabled={!canManage || blocked} onNeedsTest={onNeedsTest} onChanged={onChanged} />
        </div>
    );
}
