import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { ErrorState } from '@/components/ui/misc';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { useStepFocus } from '@/hooks/useStepFocus';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { ActionEditor } from '../ActionEditor';
import type { AgentAction, EditorStep } from '../actions';
import { useActionGallery } from './api';
import { AppWizard } from './AppWizard';
import { SheetGlance } from './Glance';
import { fixStep } from './model';
import { NewAction } from './NewAction';
import { forgetSheet, recallSame } from './pending';
import { SheetWizard } from './SheetWizard';
import { appDetail, type SheetUse, type WizardStep } from './types';

/** `fix`: donde se arregla lo que le pasa. */
export type OpenAt = EditorStep | 'fix' | undefined;

const isSheet = (type: string | null): type is SheetUse => type === 'sheet_lookup' || type === 'sheet_append';

/**
 * Crear o cambiar una acción (0.90.0, docs/diseno/conexiones-abiertas.md §2.3, §2.4 y §3), en un solo cajón: la lista para elegir y el asistente de
 * cada una. «Tu propio sistema», y las que se cambiaron enteras, siguen con el editor de siempre (`ActionEditor`).
 */
export function ActionStudio({
    action,
    card,
    at,
    variables,
    canManage,
    onClose,
    onConnectApp,
}: {
    /** La que se cambia; `null`, una nueva. */
    action: AgentAction | null;
    /** Cuál de la lista abrir de una vez; `null`, la lista. */
    card: string | null;
    at: OpenAt;
    variables: readonly string[];
    canManage: boolean;
    onClose: () => void;
    /** «Otra app»: conectarla con un enlace. */
    onConnectApp: () => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [picked, setPicked] = useState(card);
    const [whole, setWhole] = useState(false);
    const [dirty, setDirty] = useState(false);
    // Lo que iba a hacer cuando se le preguntó si perdía lo que lleva.
    const [leaving, setLeaving] = useState<{ go: () => void } | null>(null);

    const template = action === null ? picked : action.type === 'http' && appDetail(action).setup ? appDetail(action).template : null;
    const listed = action === null || template !== null;
    const gallery = useActionGallery(workspace.id, listed && canManage);
    const app = gallery.data?.find((a) => a.key === template);
    const sheet = action === null ? (isSheet(picked) ? picked : null) : isSheet(action.type) ? action.type : null;
    const waiting = template !== null && sheet === null && template !== 'own' && app === undefined && gallery.data === undefined;
    const view = sheet !== null ? (canManage ? 'sheet' : 'glance') : whole || template === 'own' || (action !== null && (template === null || !canManage)) ? 'own' : app !== undefined ? 'app' : waiting ? 'wait' : action === null ? 'list' : 'own';
    const box = useStepFocus(`${view}:${picked ?? ''}`);

    if (view === 'own') {
        return <ActionEditor action={action} initialStep={at === 'fix' ? 'test' : at} variables={[...variables]} canManage={canManage} onClose={onClose} />;
    }

    const problem = action === null || !canManage ? null : ((action.detail as { problem?: { fix: Parameters<typeof fixStep>[0] } | null }).problem ?? null);
    const startAt: WizardStep = at === 'fix' ? (fixStep(problem?.fix ?? null) ?? (problem ? 0 : 2)) : at === 'test' ? 2 : 0;
    // Cerrar a propósito, volver a la lista o terminar: ya no hay nada a medias. Irse a conectar la cuenta no pasa por aquí.
    const drop = () => {
        if (sheet !== null && recallSame(workspace.id, sheet, action?.id ?? null) !== null) forgetSheet(workspace.id);
    };
    const close = () => {
        drop();
        onClose();
    };
    const leave = (go: () => void) => (dirty ? setLeaving({ go }) : go());
    const toList = () => {
        drop();
        setDirty(false);
        setPicked(null);
    };
    const other = () => {
        drop();
        onConnectApp();
    };
    const back = action === null ? () => leave(toList) : null;
    return (
        <Sheet open onOpenChange={(open) => (open ? undefined : close())}>
            <SheetContent side="right" dirty={dirty} className="igr:w-full igr:sm:max-w-2xl">
                <div ref={box} className="igr:contents">
                    {view === 'list' ? (
                        <NewAction onPick={(key) => (key === 'mcp' ? other() : setPicked(key))} />
                    ) : view === 'glance' && action !== null ? (
                        <SheetGlance action={action} />
                    ) : sheet !== null ? (
                        <SheetWizard key={action?.id ?? sheet} type={sheet} action={action} startAt={startAt} variables={variables} onBack={back} onDone={close} onDirty={setDirty} />
                    ) : app !== undefined ? (
                        <AppWizard
                            key={action?.id ?? app.key}
                            app={app}
                            action={action}
                            startAt={startAt}
                            variables={variables}
                            onBack={back}
                            onDone={close}
                            onDirty={setDirty}
                            onOther={() => leave(other)}
                            onWhole={action === null ? null : () => leave(() => setWhole(true))}
                        />
                    ) : (
                        <>
                            <SheetHeader>
                                <SheetTitle>{action?.name ?? t('agent.actions.newTitle')}</SheetTitle>
                                <SheetDescription className="igr:sr-only">{t('actionGallery.list.help')}</SheetDescription>
                            </SheetHeader>
                            <SheetBody>{blockedByError(gallery) ? <ErrorState error={gallery.error} onRetry={() => void gallery.refetch()} /> : <Skeleton className="igr:h-64 igr:rounded-xl" />}</SheetBody>
                        </>
                    )}
                </div>
                <ConfirmDialog
                    open={leaving !== null}
                    onOpenChange={(open) => (open ? undefined : setLeaving(null))}
                    title={t('actionGallery.leave.title')}
                    description={t('actionGallery.leave.body')}
                    confirmLabel={t('actionGallery.leave.go')}
                    cancelLabel={t('actionGallery.leave.stay')}
                    onConfirm={() => {
                        const go = leaving?.go;
                        setLeaving(null);
                        go?.();
                    }}
                />
            </SheetContent>
        </Sheet>
    );
}
