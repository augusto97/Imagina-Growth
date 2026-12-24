import { BookmarkPlus, Copy, LayoutTemplate, RotateCcw, Trash2 } from 'lucide-react';
import { useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { isEditConflict } from '@/components/ui/edit-conflict';
import { EmptyState } from '@/components/ui/misc';
import { MoreMenu } from '@/components/ui/more-menu';
import { SegmentedControl } from '@/components/ui/segmented';
import { errorMessage } from '@/features/contacts/errors';
import { TemplatePreview } from '@/features/templates/editor/TemplatePreview';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { useCampaignActions, useStartMessage } from './api';
import { couponBody, couponDraft, couponProblem } from './coupon';
import { useNeedActions } from './coupon-need/api';
import { extrasPatch, messageCouponHints, messageLabel, messageOf, nextVariantKey, variantsOf } from './message';
import { MessageEditor, type MessageEditorHandle } from './MessageEditor';
import { MessageExtras } from './MessageExtras';
import { SaveAsTemplateDialog } from './SaveAsTemplateDialog';
import { useStepGuard } from './stepGuard';
import { messagesComplete, type WizardStep } from './wizard';
import { StepActions, StepButtons, type StepProps } from './WizardParts';
import type { AbConfig, MessageKey } from './types';

/*
 * «Tu mensaje» (0.62.0): el editor del mensaje de la versión como un paso más del asistente. En «Más», «Cambiar diseño»
 * (vuelve a la galería) y «Guardar como plantilla»; con prueba A/B, las versiones en pestañas; debajo, el cupón y las
 * opciones. Lo que no se ha guardado se guarda al cambiar de paso o de versión y antes de copiarlo a Plantillas.
 * Con el cupón solo para quien lo necesita (0.94.0), el mensaje que va sin cupón es una pestaña más: no entra en la prueba A/B.
 */

const DEFAULT_AB: AbConfig = { sample_pct: 20, metric: 'clicks', wait_hours: 4 };

export function MessageStep({ campaign, options, canManage, guard, moving, variant, onLeave, onGo }: StepProps & { variant: MessageKey; onGo: (step: WizardStep, variant?: MessageKey | null) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const actions = useCampaignActions(workspace.id, campaign.id);
    const start = useStartMessage(workspace.id, campaign.id);
    const need = useNeedActions(workspace.id, campaign.id);
    const variants = variantsOf(campaign);
    const isAb = variants.length > 1;
    const isPlain = variant === 'plain';
    const message = messageOf(campaign, variant);
    const nextKey = nextVariantKey(variants);

    const editor = useRef<MessageEditorHandle>(null);
    // Hay texto sin guardar en el editor.
    const [editing, setEditing] = useState(false);
    const [showsCoupon, setShowsCoupon] = useState<boolean | null>(null);

    const [coupon, setCoupon] = useState(() => couponDraft(campaign.coupon));
    const [ab, setAb] = useState<AbConfig>(campaign.ab_config ?? DEFAULT_AB);
    const [holdout, setHoldout] = useState(campaign.holdout_pct);
    const [busy, setBusy] = useState<'variant' | 'copy' | 'again' | null>(null);
    const [removing, setRemoving] = useState(false);
    const [askingAgain, setAskingAgain] = useState(false);
    const [saveAsOpen, setSaveAsOpen] = useState(false);
    const problem = couponProblem(coupon, options.coupons?.max_days);
    const extras = extrasPatch(campaign, { coupon: couponBody(coupon), ab: isAb ? ab : null, holdout });

    /** Guarda el editor si hay cambios (lanza si falla). */
    const persist = async () => {
        if (editor.current) await editor.current.persist();
    };

    useStepGuard(guard, {
        dirty: canManage && (editing || extras !== null),
        save: async () => {
            if (problem !== null) {
                toast.error(t(`campaigns.coupon.problems.${problem}`, { max: options.coupons?.max_days }));
                return false;
            }
            await persist();
            if (extras) await actions.update.mutateAsync(extras);
            return true;
        },
    });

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

    const switchTo = (key: MessageKey) =>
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
            setRemoving(false);
            onGo('message', 'A');
        });

    /** Un mensaje de Plantillas (de antes de la 0.62.0) se copia a la campaña para editarlo sin tocar el original. */
    const editCopy = () =>
        void run('copy', async () => {
            if (!message) return;
            await start.mutateAsync({ variant, from: 'template', template_id: message.id });
        });

    /** Vuelve a proponer el mensaje sin cupón a partir del que lo lleva (0.94.0): lo escrito en este se borra. */
    const proposeAgain = () =>
        void run('again', async () => {
            await need.save.mutateAsync({ again: true });
            setAskingAgain(false);
            toast.success(t('couponNeed.version.againToast'));
        });

    const complete = message !== null && messagesComplete(campaign) && problem === null;
    const hints = [...messageCouponHints(campaign.messages ?? [], message?.owned && showsCoupon !== null ? { id: message.id, shows_coupon: showsCoupon } : null), ...options.templates];
    const canAdd = canManage && nextKey !== null && message !== null && !isPlain;
    const tabs: MessageKey[] = [...(isAb || campaign.coupon_need ? variants.map((v) => v.key) : []), ...(campaign.coupon_need ? (['plain'] as const) : [])];

    const heading = (
        <div className="igr:flex igr:min-w-0 igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-2">
            <h2 className="igr:text-section igr:font-semibold">{t('campaigns.message.title')}</h2>
            {tabs.length > 1 ? (
                <SegmentedControl<MessageKey>
                    size="sm"
                    label={t(campaign.coupon_need ? 'couponNeed.version.label' : 'campaigns.message.versionsLabel')}
                    value={variant}
                    onChange={switchTo}
                    options={tabs.map((key) => ({ value: key, label: !isAb && key !== 'plain' ? t('couponNeed.version.coupon') : messageLabel(t, key) }))}
                />
            ) : null}
            {isAb && canManage && variant !== 'A' && !isPlain ? (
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
    );

    return (
        <div className="igr:space-y-4">
            {message === null ? (
                <>
                    {heading}
                    <EmptyState
                        icon={LayoutTemplate}
                        title={isAb ? t('campaigns.message.none') : t('campaigns.message.noneYet')}
                        description={t('campaigns.message.noneHelp')}
                        action={
                            canManage ? (
                                <Button type="button" onClick={() => onLeave('content', variant)}>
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
                    onDirtyChange={setEditing}
                    onShowsCoupon={setShowsCoupon}
                    accountId={campaign.channel_account_id}
                    toolbarStart={heading}
                    toolbarEnd={
                        canManage ? (
                            <MoreMenu label={t('campaigns.message.more')}>
                                <DropdownMenuItem onSelect={() => onLeave('content', variant)}>
                                    <LayoutTemplate />
                                    {t('campaigns.message.changeDesign')}
                                </DropdownMenuItem>
                                <DropdownMenuItem onSelect={() => setSaveAsOpen(true)}>
                                    <BookmarkPlus />
                                    {t('campaigns.message.saveAsTemplate')}
                                </DropdownMenuItem>
                                {isPlain ? (
                                    <DropdownMenuItem onSelect={() => setAskingAgain(true)}>
                                        <RotateCcw />
                                        {t('couponNeed.version.again')}
                                    </DropdownMenuItem>
                                ) : null}
                            </MoreMenu>
                        ) : null
                    }
                />
            ) : (
                <div className="igr:space-y-3">
                    {heading}
                    <Callout
                        tone="info"
                        title={t('campaigns.message.libraryTitle', { name: message.name })}
                        action={
                            canManage ? (
                                <>
                                    <Button type="button" size="sm" variant="outline" onClick={editCopy} loading={busy === 'copy'}>
                                        <Copy />
                                        {t('campaigns.message.editCopy')}
                                    </Button>
                                    <Button type="button" size="sm" variant="ghost" onClick={() => onLeave('content', variant)}>
                                        {t('campaigns.message.changeDesign')}
                                    </Button>
                                </>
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

            {/* El cupón, la prueba A/B y el grupo de control son de los otros mensajes; si el cupón tiene algo mal, se ve para poder arreglarlo. */}
            {isPlain && problem === null ? (
                <p className="igr:text-support igr:text-muted-foreground">{t('couponNeed.version.help')}</p>
            ) : (
                <MessageExtras
                    options={options}
                    canManage={canManage}
                    variants={variants}
                    hints={hints}
                    currency={options.workspace.currency}
                    workspaceId={workspace.id}
                    coupon={coupon}
                    onCoupon={setCoupon}
                    ab={ab}
                    onAb={setAb}
                    holdout={holdout}
                    onHoldout={setHoldout}
                    adding={busy === 'variant'}
                    onAddVariant={canAdd ? addVariant : undefined}
                />
            )}

            <StepActions>
                <StepButtons
                    saving={moving === 'schedule'}
                    canManage={canManage}
                    disabled={!complete || busy !== null || moving !== null}
                    onBack={() => onLeave('content', variant)}
                    onNext={() => onLeave('schedule')}
                />
            </StepActions>

            {message?.owned ? <SaveAsTemplateDialog open={saveAsOpen} onOpenChange={setSaveAsOpen} templateId={message.id} defaultName={campaign.name} beforeSave={persist} /> : null}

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
            <ConfirmDialog
                open={askingAgain}
                onOpenChange={setAskingAgain}
                title={t('couponNeed.version.againTitle')}
                description={t('couponNeed.version.againHelp')}
                confirmLabel={t('couponNeed.version.again')}
                loading={busy === 'again'}
                onConfirm={proposeAgain}
            />
        </div>
    );
}
