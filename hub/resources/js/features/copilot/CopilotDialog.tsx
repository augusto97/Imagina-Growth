import { Sparkles } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { TOUCH_TALL } from '@/components/ui/touch';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { businessKind } from '@/features/flows/business';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { sellsByChat } from '@/lib/webs';
import { useApplyDraft, useCopilotIdeas, useDiscardDraft, usePropose } from './api';
import { BY_HAND, CopilotOff, useCopilotOff } from './CopilotOff';
import { ideaPrompts, mergeExamples, type ExampleItem } from './ideas';
import { CampaignProposalView, FlowProposalView } from './ProposalViews';
import type { Draft } from './types';

/**
 * Ejemplos de pedidos para el tipo de negocio: primero las ideas con sus números (M13, `GET copilot/ideas`: el tamaño
 * de sus grupos y la próxima fecha comercial) y después los fijos de su vertical (`copilot.examples.campaign_health`),
 * de servicios en general (`_services`) o de tienda, hasta `MAX_EXAMPLES`.
 */
export function useExamples(kind: 'campaign' | 'flow'): ExampleItem[] {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const canUse = useCan('useAi');
    const ideas = useCopilotIdeas(workspace.id, canUse);
    const business = businessKind(workspace);
    const vertical = workspace.vertical ?? null;
    const context =
        vertical !== null && vertical !== 'store' && i18n.exists(`copilot.examples.${kind}_${vertical}`) ? vertical : sellsByChat(workspace) && workspace.business_type !== 'both' ? 'byChat' : business === 'services' ? 'services' : undefined;
    const list = t(`copilot.examples.${kind}`, { returnObjects: true, context });
    return mergeExamples(ideaPrompts(t, ideas.data, kind, workspace.locale), Array.isArray(list) ? (list as string[]) : []);
}

/** «Crear con IA» en Campañas y Flujos: pedido → propuesta revisable → borrador (nunca envía ni activa). */
export function CreateWithAiButton({ kind, label }: { kind: 'campaign' | 'flow'; label?: string }) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const canUse = useCan('useAi');
    if (!canUse) {
        return null;
    }
    return (
        <>
            <Button variant="outline" onClick={() => setOpen(true)}>
                <Sparkles />
                {label ?? t('copilot.createWithAi')}
            </Button>
            {open ? <CopilotDialog kind={kind} onClose={() => setOpen(false)} /> : null}
        </>
    );
}

export function copilotError(error: unknown, fallback: string): string {
    if (isApiError(error)) {
        const fields = Object.values(error.fieldErrors);
        return fields.length > 0 && error.status === 422 ? `${error.message} ${fields.slice(0, 3).join(' ')}` : error.message;
    }
    return fallback;
}

export function CopilotDialog({ kind, onClose, initial, initialPrompt = '' }: { kind: 'campaign' | 'flow'; onClose: () => void; initial?: Draft; initialPrompt?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const navigate = useNavigate();
    const off = useCopilotOff();
    const propose = usePropose(workspace.id, kind);
    const apply = useApplyDraft(workspace.id);
    const discard = useDiscardDraft(workspace.id);
    const canApply = useCan('manageMarketing');
    const [prompt, setPrompt] = useState(initialPrompt);
    const [draft, setDraft] = useState<Draft | null>(initial ?? null);
    const examples = useExamples(kind);

    const onApply = () => {
        if (draft === null) {
            return;
        }
        apply.mutate(draft.id, {
            onSuccess: (d) => {
                const first = d.proposal.applied?.[0];
                onClose();
                if (first) {
                    void navigate(d.kind === 'flow' ? `/w/${workspace.id}/flujos/${first.id}` : `/w/${workspace.id}/campanas/${first.id}/editar`);
                }
            },
        });
    };

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="igr:max-w-3xl igr:top-[6vh] igr:max-h-[88vh] igr:overflow-y-auto">
                <DialogHeader>
                    <DialogTitle className="igr:flex igr:items-center igr:gap-2">
                        <Sparkles className="igr:size-4 igr:text-ai-icon" aria-hidden="true" />
                        {t(`copilot.dialog.title.${kind}`)}
                    </DialogTitle>
                    <DialogDescription>{t(`copilot.dialog.description.${kind}`)}</DialogDescription>
                </DialogHeader>

                {draft === null && off ? (
                    // Sin IA no hay formulario que llenar: qué falta, su arreglo y cómo hacerla a mano.
                    <>
                        <CopilotOff notice={off} />
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={onClose}>
                                {t('common.close')}
                            </Button>
                            <Button asChild>
                                <Link to={`/w/${workspace.id}/${BY_HAND[kind]}`} onClick={onClose}>
                                    {t(`copilot.off.byHand.${kind}`)}
                                </Link>
                            </Button>
                        </DialogFooter>
                    </>
                ) : draft === null ? (
                    <form
                        className="igr:space-y-3"
                        onSubmit={(e) => {
                            e.preventDefault();
                            propose.mutate(prompt.trim(), { onSuccess: (d) => setDraft(d) });
                        }}
                    >
                        <div>
                            <Label htmlFor="copilot-prompt">{t('copilot.dialog.prompt')}</Label>
                            <Textarea
                                id="copilot-prompt"
                                className="igr:mt-1"
                                rows={4}
                                value={prompt}
                                maxLength={1000}
                                required
                                autoFocus
                                disabled={propose.isPending}
                                placeholder={examples[0]?.text}
                                onChange={(e) => setPrompt(e.target.value)}
                            />
                        </div>
                        <ul className="igr:space-y-0.5">
                            {examples.map((ex) => (
                                <li key={ex.text}>
                                    <button type="button" className={cn('igr:w-full igr:rounded-md igr:px-2 igr:py-1.5 igr:text-left igr:text-support igr:text-muted-foreground igr:transition-colors igr:hover:bg-accent igr:hover:text-foreground', TOUCH_TALL)} onClick={() => setPrompt(ex.text)}>
                                        {ex.text}
                                    </button>
                                </li>
                            ))}
                        </ul>
                        {propose.isPending ? (
                            <div className="igr:space-y-2" aria-live="polite">
                                <p className="igr:text-support igr:text-muted-foreground">{t(`copilot.dialog.thinking.${kind}`)}</p>
                                <Skeleton className="igr:h-16" />
                                <Skeleton className="igr:h-24" />
                            </div>
                        ) : null}
                        <FieldError message={propose.isError ? copilotError(propose.error, t('copilot.errors.generic')) : undefined} />
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={onClose}>
                                {t('common.cancel')}
                            </Button>
                            <Button type="submit" loading={propose.isPending} disabled={prompt.trim().length < 8}>
                                <Sparkles />
                                {t('copilot.dialog.propose')}
                            </Button>
                        </DialogFooter>
                    </form>
                ) : (
                    <div className="igr:space-y-4">
                        {draft.kind === 'campaign' ? <CampaignProposalView draft={draft} onChange={setDraft} editable={draft.status === 'draft'} /> : <FlowProposalView draft={draft} />}
                        <FieldError message={apply.isError ? copilotError(apply.error, t('copilot.errors.generic')) : undefined} />
                        <DialogFooter>
                            {draft.status === 'draft' ? (
                                <>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        loading={discard.isPending}
                                        onClick={() => discard.mutate(draft.id, { onSuccess: onClose })}
                                    >
                                        {t('copilot.dialog.discard')}
                                    </Button>
                                    <Button type="button" variant="outline" onClick={() => setDraft(null)}>
                                        {t('copilot.dialog.again')}
                                    </Button>
                                    {canApply ? (
                                        <Button type="button" loading={apply.isPending} onClick={onApply}>
                                            {t(`copilot.dialog.apply.${draft.kind}`)}
                                        </Button>
                                    ) : null}
                                </>
                            ) : (
                                <Button type="button" variant="outline" onClick={onClose}>
                                    {t('common.close')}
                                </Button>
                            )}
                        </DialogFooter>
                        {draft.status === 'draft' ? <p className="igr:text-caption igr:text-muted-foreground">{t(`copilot.dialog.applyHelp.${draft.kind}`)}</p> : null}
                    </div>
                )}
            </DialogContent>
        </Dialog>
    );
}
