import { useTranslation } from 'react-i18next';
import { Select } from '@/components/ui/input';
import { useWorkspace } from '@/hooks/useWorkspace';
import { useInboxSettings } from '../api';
import { NO_RESULT, outcomeChoices } from './closedFilter';
import type { Outcome } from './types';

/** «Cómo terminó» entre los filtros de la lista (0.88.0): solo los resultados que ya tiene algún chat; los archivados, aparte. */
export function OutcomeFilter({ value, available, onChange }: { value: string | undefined; available: readonly string[] | undefined; onChange: (outcome: string | undefined) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const close = useInboxSettings(workspace.id).data?.close;
    const { active, archived, none } = outcomeChoices(close, available, value);
    if (active.length + archived.length === 0 && !none) return null;
    const option = (o: Outcome) => (
        <option key={o.key} value={o.key}>
            {o.name}
        </option>
    );
    return (
        <Select value={value ?? ''} onChange={(e) => onChange(e.target.value || undefined)} aria-label={t('closeChat.filter.label')} className="igr:h-8 igr:pointer-coarse:h-10">
            <option value="">{t('closeChat.filter.any')}</option>
            {active.map(option)}
            {none ? <option value={NO_RESULT}>{t('closeChat.noResult')}</option> : null}
            {archived.length > 0 ? <optgroup label={t('closeChat.filter.archived')}>{archived.map(option)}</optgroup> : null}
        </Select>
    );
}
