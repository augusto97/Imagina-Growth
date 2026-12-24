import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { useWorkspace } from '@/hooks/useWorkspace';
import type { AgentAction } from '../actions';
import { forgetSheet, recallSheet } from './pending';

/** En la lista: la acción de hojas que quedó a medias en esta pestaña (0.90.0), para seguir donde iba o dejarla. Si borraron la que se estaba cambiando, no hay nada que retomar. */
export function PendingAction({ actions, onResume }: { actions: readonly AgentAction[]; onResume: (action: AgentAction | null, card: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [dropped, setDropped] = useState(false);
    const kept = dropped ? null : recallSheet(workspace.id);
    const action = kept?.action == null ? null : actions.find((a) => a.id === kept.action);
    if (kept === null || action === undefined) return null;
    return (
        <Callout
            tone="info"
            title={t('actionGallery.pending.title', { name: kept.draft.name.trim() === '' ? t(`actionGallery.cards.${kept.draft.type}.name`) : kept.draft.name.trim() })}
            action={
                <>
                    <Button type="button" size="sm" onClick={() => onResume(action, kept.draft.type)}>
                        {t('actionGallery.pending.resume')}
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        onClick={() => {
                            forgetSheet(workspace.id);
                            setDropped(true);
                        }}
                    >
                        {t('actionGallery.pending.drop')}
                    </Button>
                </>
            }
        >
            {t('actionGallery.pending.body')}
        </Callout>
    );
}
