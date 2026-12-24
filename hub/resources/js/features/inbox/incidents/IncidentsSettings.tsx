import { useTranslation } from 'react-i18next';
import { Card, CardContent, CardHeading } from '@/components/ui/card';
import { Switch } from '@/components/ui/switch';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { useInboxSettings } from '../api';
import { useSaveIncidents } from './api';

/** Ajustes → «Cuando muchos escriben por lo mismo» (0.93.0): viene prendido porque solo le avisa al equipo; se apaga para todo el negocio. */
export function IncidentsSettings() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const on = useInboxSettings(workspace.id).data?.incidents;
    const save = useSaveIncidents(workspace.id);
    if (on === undefined) return null;
    return (
        <Card>
            <CardHeading title={t('inboxIncidents.settings.title')} />
            <CardContent className="igr:pt-0 igr:sm:pt-0">
                <Switch
                    checked={save.isPending ? save.variables : on}
                    disabled={save.isPending}
                    onCheckedChange={(next) =>
                        save.mutate(next, {
                            onSuccess: () => toast.success(t(next ? 'inboxIncidents.settings.on' : 'inboxIncidents.settings.off')),
                            onError: (e) => toast.error(errorMessage(e, t)),
                        })
                    }
                    label={t('inboxIncidents.settings.label')}
                    description={t('inboxIncidents.settings.help')}
                />
            </CardContent>
        </Card>
    );
}
