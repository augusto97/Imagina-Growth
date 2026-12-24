import { useTranslation } from 'react-i18next';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Switch } from '@/components/ui/switch';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { useSaveLeadSettings } from '../api';

/** «¿Cómo te fue?» para todo el negocio (0.92.0, docs/diseno/venta-en-el-chat.md §5). Cada persona además puede dejar de verla en su navegador. */
export function OutcomeSettingsCard({ on }: { on: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveLeadSettings(workspace.id);
    return (
        <Card id="como-te-fue">
            <CardHeader>
                <CardTitle>{t('leadClose.outcome.settings.title')}</CardTitle>
                <CardDescription>{t('leadClose.outcome.settings.help')}</CardDescription>
            </CardHeader>
            <CardContent>
                <Switch
                    checked={save.isPending ? save.variables.ask_outcome !== false : on}
                    disabled={save.isPending}
                    label={t('leadClose.outcome.settings.on')}
                    onCheckedChange={(next) =>
                        save.mutate(
                            { ask_outcome: next },
                            { onSuccess: () => toast.success(t(next ? 'leadClose.outcome.settings.savedOn' : 'leadClose.outcome.settings.savedOff')), onError: (e) => toast.error(errorMessage(e, t)) },
                        )
                    }
                />
            </CardContent>
        </Card>
    );
}
