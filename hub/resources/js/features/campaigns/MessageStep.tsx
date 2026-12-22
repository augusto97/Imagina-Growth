import { BookmarkPlus, ChevronDown, Copy, LayoutTemplate, Plus, Trash2 } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useBlocker } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Select } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { isEditConflict } from '@/components/ui/edit-conflict';
import { EmptyState } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { errorMessage } from '@/features/contacts/errors';
import { TemplatePreview } from '@/features/templates/editor/TemplatePreview';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { useCampaignActions, useStartMessage } from './api';
import { CouponFields } from './CampaignCoupon';
import { couponBody, couponDraft, couponProblem } from './coupon';
import { extrasPatch, messageCouponHints, messageOf, nextVariantKey, variantsOf } from './message';
import { MessageEditor, type MessageEditorHandle } from './MessageEditor';
import { SaveAsTemplateDialog } from './SaveAsTemplateDialog';
import { messagesComplete, type WizardStep } from './wizard';
import { StepCard, StepFooter } from './WizardParts';
import type { AbConfig, CampaignDetail, CampaignOptions, VariantKey } from './types';

/*
 * «Tu mensaje» (0.62.0): el editor del mensaje de la versión como un paso más del asistente. Arriba, «Cambiar diseño»
 * (vuelve a la galería) y «Guardar como plantilla»; con prueba A/B, las versiones en pestañas; debajo, el cupón y las
 * opciones avanzadas. Lo que no se ha guardado se guarda al seguir, al cambiar de versión y antes de copiarlo a
 * Plantillas; si se sale de otra forma, se pregunta.
 */

const DEFAULT_AB: AbConfig = { sample_pct: 20, metric: 'clicks', wait_hours: 4 };

export function MessageStep({
    campaign,
    options,
    canManage,
    variant,
    onGo,
}: {
    campaign: CampaignDetail;
    options: CampaignOptions;
    canManage: boolean;
    variant: VariantKey;
    onGo: (step: WizardStep, variant?: VariantKey | null) => void;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useCampaignActions(workspace.id, campaign.id);
    const start = useStartMessage(workspace.id, campaign.id);
    const variants = variantsOf(campaign);
    const isAb = variants.length > 1;
    const message = messageOf(campaign, variant);
    const nextKey = nextVariantKey(variants);

    const editor = useRef<MessageEditorHandle>(null);
    // El aviso al salir lee esto al navegar: después de guardar se pone en false antes de seguir.
    const dirtyRef = useRef(false);
    const [dirty, setDirty] = useState(false);
    const onDirtyChange = useCallback((d: boolean) => {
        dirtyRef.current = d;
        setDirty(d);
    }, []);
    const [showsCoupon, setShowsCoupon] = useState<boolean | null>(null);

    const [coupon, setCoupon] = useState(() => couponDraft(campaign.coupon));
    const [ab, setAb] = useState<AbConfig>(campaign.ab_config ?? DEFAULT_AB);
    const [holdout, setHoldout] = useState(campaign.holdout_pct);
    const [busy, setBusy] = useState<'next' | 'variant' | 'copy' | 'leave' | null>(null);
    const [removing, setRemoving] = useState(false);
    const [saveAsOpen, setSaveAsOpen] = useState(false);

    const blocker = useBlocker(({ currentLocation, nextLocation }) => dirtyRef.current && (currentLocation.pathname !== nextLocation.pathname || currentLocation.search !== nextLocation.search));
    useEffect(() => {
        if (!dirty) return;
        const onBeforeUnload = (e: BeforeUnloadEvent) => e.preventDefault();
        window.addEventListener('beforeunload', onBeforeUnload);
        return () => window.removeEventListener('beforeunload', onBeforeUnload);
    }, [dirty]);

    /** Guarda el editor si hay cambios (lanza si falla). */
    const persist = async () => {
        if (editor.current) await editor.current.persist();
        dirtyRef.current = false;
    };

    /** Corre una acción que guarda primero; si algo falla, lo avisa y se queda. */
    const run = async (kind: NonNullable<typeof busy>, fn: () => Promise<void>) => {
        setBusy(kind);
        try {
            await fn();
        } catch (error) {
            // Si otra pestaña guardó otro texto, el editor ya pregunta qué hacer.
            if (!isEditConflict(error)) toast.error(errorMessage(error, t));
        } finally {
            setBusy(null);
        }
    };

    const switchTo = (key: VariantKey) =>
        void run('variant', async () => {
            await persist();
            onGo('message', key);
        });

    /** «Probar otra variante»: la siguiente letra nace como copia de este mensaje. */
    const addVariant = () =>
        void run('variant', async () => {
            if (!nextKey || !message) return;
            await persist();
            await start.mutateAsync({ variant: nextKey, from: 'template', template_id: message.id });
            onGo('message', nextKey);
        });

    const removeVariant = () =>
        void run('variant', async () => {
            const remaining = variants.filter((v) => v.key !== variant);
            await actions.update.mutateAsync({
                variants: remaining.map((v) => ({ ...v, template_id: v.template_id ?? '' })),
                ...(remaining.length < 2 ? { ab_config: null } : {}),
            });
            dirtyRef.current = false;
            setRemoving(false);
            onGo('message', 'A');
        });

    /** Un mensaje de Plantillas (de antes de la 0.62.0) se copia a la campaña para editarlo sin tocar el original. */
    const editCopy = () =>
        void run('copy', async () => {
            if (!message) return;
            await start.mutateAsync({ variant, from: 'template', template_id: message.id });
        });

    const maxDays = options.coupons?.max_days;
    const complete = message !== null && messagesComplete(campaign) && couponProblem(coupon, maxDays) === null;
    const next = () =>
        void run('next', async () => {
            await persist();
            const patch = extrasPatch(campaign, { coupon: couponBody(coupon), ab: isAb ? ab : null, holdout });
            if (patch) await actions.update.mutateAsync(patch);
            onGo('schedule');
        });

    const leaveSaving = () =>
        void run('leave', async () => {
            try {
                await persist();
            } catch (error) {
                blocker.reset?.();
                throw error;
            }
            blocker.proceed?.();
        });

    const hints = [...messageCouponHints(campaign.messages ?? [], message?.owned && showsCoupon !== null ? { id: message.id, shows_coupon: showsCoupon } : null), ...options.templates];

    const versions = isAb ? (
        <div className="igr:flex igr:min-w-0 igr:flex-wrap igr:items-center igr:gap-2">
            <SegmentedControl<VariantKey>
                size="sm"
                label={t('campaigns.message.versionsLabel')}
                value={variant}
                onChange={switchTo}
                options={variants.map((v) => ({ value: v.key, label: t('campaigns.content.variant', { key: v.key }) }))}
            />
            {canManage && nextKey && message ? (
                <Button type="button" size="sm" variant="ghost" onClick={addVariant} loading={busy === 'variant' && !removing} title={t('campaigns.message.addVariantHelp')}>
                    <Plus />
                    {t('campaigns.message.addVariant')}
                </Button>
            ) : null}
            {canManage && variant !== 'A' ? (
                <Button
                    type="button"
                    size="icon"
                    variant="ghost"
                    onClick={() => setRemoving(true)}
                    aria-label={t('campaigns.message.removeVariant', { key: variant })}
                    title={t('campaigns.message.removeVariant', { key: variant })}
                >
                    <Trash2 />
                </Button>
            ) : null}
        </div>
    ) : null;

    return (
        <div className="igr:space-y-4">
            <div className="igr:flex igr:flex-wrap igr:items-start igr:justify-between igr:gap-3">
                <div className="igr:min-w-0">
                    <h2 className="igr:flex igr:flex-wrap igr:items-center igr:gap-2 igr:text-section igr:font-semibold">
                        {t('campaigns.message.title')}
                        {isAb ? <Badge variant="brand">{t('campaigns.content.variant', { key: variant })}</Badge> : null}
                    </h2>
                    <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">{t('campaigns.message.help')}</p>
                </div>
                {canManage && message ? (
                    <div className="igr:flex igr:flex-wrap igr:gap-2">
                        <Button type="button" variant="outline" size="sm" onClick={() => onGo('content', variant)}>
                            <LayoutTemplate />
                            {t('campaigns.message.changeDesign')}
                        </Button>
                        {message.owned ? (
                            <Button type="button" variant="outline" size="sm" onClick={() => setSaveAsOpen(true)}>
                                <BookmarkPlus />
                                {t('campaigns.message.saveAsTemplate')}
                            </Button>
                        ) : null}
                    </div>
                ) : null}
            </div>

            {message === null ? (
                <>
                    {versions}
                    <EmptyState
                        icon={LayoutTemplate}
                        title={t('campaigns.message.none')}
                        description={t('campaigns.message.noneHelp')}
                        action={
                            canManage ? (
                                <Button type="button" onClick={() => onGo('content', variant)}>
                                    {t('campaigns.message.choose')}
                                </Button>
                            ) : undefined
                        }
                    />
                </>
            ) : message.owned ? (
                <MessageEditor
                    ref={editor}
                    templateId={message.id}
                    canManage={canManage}
                    onDirtyChange={onDirtyChange}
                    onShowsCoupon={setShowsCoupon}
                    accountId={campaign.channel_account_id}
                    toolbarStart={versions}
                />
            ) : (
                <div className="igr:space-y-3">
                    {versions}
                    <Callout
                        tone="info"
                        title={t('campaigns.message.libraryTitle', { name: message.name })}
                        action={
                            canManage ? (
                                <Button type="button" size="sm" variant="outline" onClick={editCopy} loading={busy === 'copy'}>
                                    <Copy />
                                    {t('campaigns.message.editCopy')}
                                </Button>
                            ) : undefined
                        }
                    >
                        {t('campaigns.message.libraryHelp')}
                    </Callout>
                    <div className="igr:mx-auto igr:max-w-2xl">
                        <TemplatePreview templateId={message.id} channel={campaign.channel} />
                    </div>
                </div>
            )}

            <StepCard
                title={t('campaigns.message.extrasTitle')}
                description={t('campaigns.message.extrasHelp')}
                footer={<StepFooter saving={busy === 'next'} canManage={canManage} disabled={!complete || busy !== null} onBack={() => onGo('content', variant)} onNext={next} />}
            >
                <CouponFields
                    draft={coupon}
                    onChange={setCoupon}
                    options={options}
                    variants={variants}
                    hints={hints}
                    currency={options.workspace.currency}
                    workspaceId={workspace.id}
                    canManage={canManage}
                />
                <details className="igr:group igr:rounded-lg igr:border" open={isAb || undefined}>
                    <summary className="igr:flex igr:cursor-pointer igr:list-none igr:items-center igr:justify-between igr:gap-2 igr:px-3 igr:py-2.5 igr:text-support igr:font-medium">
                        {t('campaigns.content.advanced')}
                        <ChevronDown className="igr:size-4 igr:text-muted-foreground igr:transition-transform igr:group-open:rotate-180" aria-hidden />
                    </summary>
                    <div className="igr:space-y-4 igr:border-t igr:p-3">
                        {isAb ? (
                            <div className="igr:grid igr:gap-3 igr:sm:grid-cols-3">
                                <div>
                                    <Label htmlFor="ab-sample">{t('campaigns.content.samplePct')}</Label>
                                    <Input
                                        id="ab-sample"
                                        type="number"
                                        min={5}
                                        max={50}
                                        className="igr:mt-1"
                                        value={ab.sample_pct}
                                        onChange={(e) => setAb((a) => ({ ...a, sample_pct: Number(e.target.value) || 20 }))}
                                        disabled={!canManage}
                                    />
                                </div>
                                <div>
                                    <Label htmlFor="ab-metric">{t('campaigns.content.metric')}</Label>
                                    <Select
                                        id="ab-metric"
                                        className="igr:mt-1"
                                        value={ab.metric}
                                        onChange={(e) => setAb((a) => ({ ...a, metric: e.target.value === 'revenue' ? 'revenue' : 'clicks' }))}
                                        disabled={!canManage}
                                    >
                                        <option value="clicks">{t('campaigns.content.metricClicks')}</option>
                                        <option value="revenue">{t('campaigns.content.metricRevenue')}</option>
                                    </Select>
                                </div>
                                <div>
                                    <Label htmlFor="ab-wait">{t('campaigns.content.waitHours')}</Label>
                                    <Input
                                        id="ab-wait"
                                        type="number"
                                        min={1}
                                        max={72}
                                        className="igr:mt-1"
                                        value={ab.wait_hours}
                                        onChange={(e) => setAb((a) => ({ ...a, wait_hours: Number(e.target.value) || 4 }))}
                                        disabled={!canManage}
                                    />
                                </div>
                                <p className="igr:text-caption igr:text-muted-foreground igr:sm:col-span-3">{t('campaigns.content.abHelp', { pct: ab.sample_pct, hours: ab.wait_hours })}</p>
                            </div>
                        ) : (
                            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-3">
                                <p className="igr:min-w-0 igr:flex-1 igr:text-caption igr:text-muted-foreground">{t('campaigns.content.abIntro')}</p>
                                {canManage && nextKey && message ? (
                                    <Button type="button" size="sm" variant="outline" onClick={addVariant} loading={busy === 'variant'}>
                                        <Plus />
                                        {t('campaigns.message.addVariant')}
                                    </Button>
                                ) : null}
                            </div>
                        )}
                        <div className="igr:max-w-xs">
                            <Label htmlFor="holdout">{t('campaigns.content.holdout')}</Label>
                            <Input
                                id="holdout"
                                type="number"
                                min={0}
                                max={50}
                                className="igr:mt-1"
                                value={holdout}
                                onChange={(e) => setHoldout(Math.max(0, Math.min(50, Number(e.target.value) || 0)))}
                                disabled={!canManage}
                            />
                            <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{t('campaigns.content.holdoutHelp')}</p>
                        </div>
                    </div>
                </details>
            </StepCard>

            {message?.owned ? (
                <SaveAsTemplateDialog open={saveAsOpen} onOpenChange={setSaveAsOpen} templateId={message.id} defaultName={campaign.name} beforeSave={persist} />
            ) : null}

            <ConfirmDialog
                open={removing}
                onOpenChange={setRemoving}
                tone="danger"
                title={t('campaigns.message.removeTitle', { key: variant })}
                description={t('campaigns.message.removeHelp')}
                confirmLabel={t('campaigns.message.removeConfirm')}
                loading={busy === 'variant'}
                onConfirm={removeVariant}
            />

            <Dialog open={blocker.state === 'blocked'} onOpenChange={(open) => !open && blocker.reset?.()}>
                <DialogContent className="igr:max-w-md">
                    <DialogHeader>
                        <DialogTitle>{t('campaigns.message.leaveTitle')}</DialogTitle>
                        <DialogDescription>{t('campaigns.message.leaveHelp')}</DialogDescription>
                    </DialogHeader>
                    <DialogFooter className="igr:gap-2">
                        <Button type="button" variant="ghost" onClick={() => blocker.reset?.()}>
                            {t('campaigns.message.leaveStay')}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => {
                                dirtyRef.current = false;
                                blocker.proceed?.();
                            }}
                        >
                            {t('campaigns.message.leaveDiscard')}
                        </Button>
                        {canManage ? (
                            <Button type="button" onClick={leaveSaving} loading={busy === 'leave'}>
                                {t('campaigns.message.leaveSave')}
                            </Button>
                        ) : null}
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </div>
    );
}
