import { Undo2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button, type ButtonProps } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { useUndoKit } from './api';
import { firstNames } from './names';
import type { AppliedKit, KitUndone } from './types';

/** «Deshacer» (0.89.0): dice qué se quita y qué se queda antes de hacerlo, y después nombra lo que se quedó. */
export function UndoKit({ applied, onUndone, label, ...button }: { applied: AppliedKit; onUndone?: (result: KitUndone) => void; label?: string } & Pick<ButtonProps, 'variant' | 'size' | 'className'>) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const undo = useUndoKit(workspace.id, applied.kit);
    const [asking, setAsking] = useState(false);
    if (!applied.can_undo) return null;
    const confirm = () =>
        undo.mutate(undefined, {
            onSuccess: (result) => {
                setAsking(false);
                if (result.failed.length > 0) toast.error(t('kits.undo.failed'));
                else toast.success(t('kits.undo.done', { name: applied.name }), result.kept.length > 0 ? t('kits.undo.kept', { list: firstNames(t, result.kept, 4) }) : undefined);
                onUndone?.(result);
            },
            onError: (e) => {
                setAsking(false);
                toast.error(isApiError(e) && e.message !== '' ? e.message : t('errors.generic'));
            },
        });
    return (
        <>
            <Button variant="ghost" size="sm" {...button} onClick={() => setAsking(true)}>
                <Undo2 aria-hidden />
                {label ?? t('kits.undo.cta')}
            </Button>
            <ConfirmDialog open={asking} onOpenChange={setAsking} title={t('kits.undo.title', { name: applied.name })} description={t('kits.undo.body')} confirmLabel={t('kits.undo.cta')} loading={undo.isPending} onConfirm={confirm} />
        </>
    );
}
