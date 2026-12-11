import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { useSaveBusinessHours } from './api';
import { hoursFromRows, hoursFromSettings, hoursProblems, type HoursDraft, rowsFromHours } from './hours';

/**
 * El formulario del único horario (A11, 0.34.0): lo usan «Tu negocio» y el asistente de la primera vez. Lo guardado manda
 * hasta que la persona cambia algo (un borrador); al guardar, vuelve a lo guardado.
 */
export function useHoursForm() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const update = useSaveBusinessHours(workspace.id);
    const saved = hoursFromSettings(workspace.settings);
    const [draft, setDraft] = useState<HoursDraft | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const value = draft ?? rowsFromHours(saved.hours);
    const next = hoursFromRows(value);
    const problems = hoursProblems(value);
    const dirty = !saved.defined || JSON.stringify(next) !== JSON.stringify(saved.hours);
    const blocked = problems.noDays || problems.days.length > 0;

    const save = () => {
        setErrors({});
        update.mutate(next, {
            onSuccess: () => {
                setDraft(null);
                toast.success(t('business.hours.saved'));
            },
            onError: (err) => {
                if (isApiError(err, 'validation')) setErrors(err.fieldErrors);
                toast.error(t('business.hours.error'), isApiError(err) ? err.message : undefined);
            },
        });
    };

    return { saved, value, setDraft, errors, dirty, blocked, save, saving: update.isPending, timezone: workspace.timezone.replace(/_/g, ' ') };
}
