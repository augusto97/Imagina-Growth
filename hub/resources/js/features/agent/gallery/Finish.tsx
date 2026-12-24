import { ArrowLeft, Pause, SlidersHorizontal, Trash2 } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Field } from '@/components/ui/field';
import { BoxFold } from '@/components/ui/fold';
import { Input, Textarea } from '@/components/ui/input';
import { MoreMenu } from '@/components/ui/more-menu';
import { SheetFooter } from '@/components/ui/sheet';
import { ACTION_LIMITS, type ActionKind } from '../actions';
import { ActionPermission } from '../permissions/ActionPermission';
import { MODE_ICON } from '../permissions/PermissionSelect';
import { DataText, type DataWord } from './DataText';
import type { ProblemAt } from './Fill';
import type { FootButton } from './model';
import type { SheetDraft, WizardStep } from './types';
import type { WizardState } from './useWizard';

/* Lo que va al final de cada asistente (0.90.0): cómo se llama, cuándo la usa, lo que lee el cliente y los botones de abajo. */

type Words = Pick<SheetDraft, 'name' | 'when' | 'confirm' | 'done'>;

/** Cómo la usa, en qué momento y cómo se llama: ya vienen escritos, y se cambian si hace falta. */
export function NameFields({ draft, set, problemAt, wizard, kind }: { draft: Words; set: (patch: Partial<Words>) => void; problemAt: ProblemAt; wizard: WizardState; kind: ActionKind }) {
    const { t } = useTranslation();
    return (
        <fieldset className="igr:min-w-0 igr:space-y-4 igr:border-t igr:pt-5">
            <legend className="igr:sr-only">{t('actionGallery.finish.title')}</legend>
            <h3 className="igr:text-heading igr:font-semibold igr:text-foreground">{t('actionGallery.finish.title')}</h3>
            <HowItIsUsed wizard={wizard} kind={kind} />
            <Field label={t('actionGallery.finish.when')} hint={t('actionGallery.finish.whenHelp')} error={problemAt('when')}>
                {(a) => <Textarea {...a} rows={3} className="igr:min-h-0" value={draft.when} onChange={(e) => set({ when: e.target.value })} />}
            </Field>
            <Field label={t('actionGallery.finish.name')} hint={t('actionGallery.finish.nameHelp')} error={problemAt('name')}>
                {(a) => <Input {...a} value={draft.name} maxLength={ACTION_LIMITS.name} onChange={(e) => set({ name: e.target.value })} />}
            </Field>
        </fieldset>
    );
}

/** El permiso con el que va a trabajar: el que ya tiene o, en una nueva, el que se sugiere según lo que hace. */
const permissionOf = (wizard: WizardState, kind: ActionKind) => wizard.current?.permission ?? (kind === 'read' ? 'alone' : 'customer');

/**
 * El permiso (docs/diseno/conexiones-abiertas.md §5). En una que ya se usa, el selector de siempre: cambia en el momento, sin guardar lo demás. En
 * una que todavía no, cómo va a empezar y dónde se cambia: es una decisión menos para terminarla.
 */
function HowItIsUsed({ wizard, kind }: { wizard: WizardState; kind: ActionKind }) {
    const { t } = useTranslation();
    if (wizard.current?.status === 'active') return <ActionPermission a={wizard.current} canManage onNeedsTest={() => undefined} onChanged={wizard.setCurrent} />;
    const mode = permissionOf(wizard, kind);
    const Icon = MODE_ICON[mode];
    return (
        <div className="igr:min-w-0">
            <p className="igr:text-caption igr:font-medium igr:text-muted-foreground">{t('actionPermission.label')}</p>
            <p className="igr:mt-1.5 igr:flex igr:items-center igr:gap-2 igr:text-support igr:font-medium igr:text-foreground">
                <Icon className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                {t(`actionPermission.modes.${mode}.name`)}
            </p>
            <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">
                {t(`actionPermission.modes.${mode}.${kind}`)} {t('actionGallery.finish.changeLater')}
            </p>
        </div>
    );
}

/** Lo que lee el cliente antes y después, en las que cambian algo. Sin tocarlo, sirve como viene. */
export function CustomerTexts({ draft, set, problemAt, wizard, confirmWords, doneWords }: { draft: Words; set: (patch: Partial<Words>) => void; problemAt: ProblemAt; wizard: WizardState; confirmWords: readonly DataWord[]; doneWords: readonly DataWord[] }) {
    const { t } = useTranslation();
    // Lo de antes solo lo lee si es él quien confirma.
    const asks = permissionOf(wizard, 'write') === 'customer' || problemAt('confirm_template') !== undefined;
    const wrong = problemAt('confirm_template') !== undefined || problemAt('done_template') !== undefined;
    const [opened, setOpened] = useState(wrong);
    if (wrong && !opened) setOpened(true);
    return (
        <BoxFold label={t('actionGallery.finish.texts')} hint={t('actionGallery.finish.textsHelp')} defaultOpen={opened} bodyClassName="igr:space-y-4">
            {asks ? (
                <DataText
                    label={t('actionGallery.finish.confirm')}
                    hint={t('actionGallery.finish.confirmHelp')}
                    optional
                    error={problemAt('confirm_template')}
                    value={draft.confirm}
                    lines={3}
                    words={confirmWords}
                    placeholder={t('actionGallery.finish.confirmEmpty')}
                    onChange={(confirm) => set({ confirm })}
                />
            ) : null}
            <DataText label={t('actionGallery.finish.done')} error={problemAt('done_template')} value={draft.done} lines={2} words={doneWords} placeholder={t('agent.actions.placeholders.done')} onChange={(done) => set({ done })} />
        </BoxFold>
    );
}

/** Los botones de abajo: el principal es siempre lo que sigue y, si todavía no se puede, dice por qué. */
export function WizardFoot({ wizard, onBack, onWhole = null }: { wizard: WizardState; onBack: ((step: WizardStep) => void) | null; /** Cambiarla toda con el editor de siempre. */ onWhole?: (() => void) | null }) {
    const { t } = useTranslation();
    const { current, foot, step } = wizard;
    const reasonId = useId();
    const [asking, setAsking] = useState(false);
    const reason = foot.reason === null || foot.reason === 'same' ? null : t(foot.reason === 'untested' && current?.status === 'active' ? 'actionGallery.foot.changed' : `actionGallery.foot.${foot.reason}`);
    const label = (b: FootButton) => t(b === 'activate' && current !== null && foot.secondary !== 'draft' ? 'agent.actions.activate' : `actionGallery.foot.buttons.${b}`);
    return (
        <SheetFooter className="igr:items-center">
            {current ? (
                <MoreMenu label={t('actionGallery.foot.more')} align="start" className="igr:mr-auto">
                    {current.status === 'active' ? (
                        <DropdownMenuItem onSelect={wizard.pause} disabled={wizard.pausing}>
                            <Pause aria-hidden />
                            {t('agent.actions.pause')}
                        </DropdownMenuItem>
                    ) : null}
                    {onWhole ? (
                        <DropdownMenuItem onSelect={onWhole}>
                            <SlidersHorizontal aria-hidden />
                            {t('actionGallery.foot.whole')}
                        </DropdownMenuItem>
                    ) : null}
                    <DropdownMenuItem className="igr:text-destructive" onSelect={() => setAsking(true)}>
                        <Trash2 aria-hidden />
                        {t('agent.actions.delete')}
                    </DropdownMenuItem>
                </MoreMenu>
            ) : onBack && step > 0 ? (
                <Button type="button" variant="ghost" className="igr:mr-auto" onClick={() => onBack(step === 2 ? 1 : 0)}>
                    <ArrowLeft aria-hidden />
                    <span className="igr:max-sm:sr-only">{t('actionGallery.foot.previous')}</span>
                </Button>
            ) : null}
            {foot.secondary !== null ? (
                <Button type="button" variant="outline" disabled={wizard.saving} onClick={() => wizard.act(foot.secondary ?? 'next')}>
                    {label(foot.secondary)}
                </Button>
            ) : null}
            <Button type="button" loading={wizard.saving} disabled={foot.reason !== null} aria-describedby={reason === null ? undefined : reasonId} onClick={() => wizard.act(foot.primary)}>
                {label(foot.primary)}
            </Button>
            {reason === null ? null : (
                <p id={reasonId} className="igr:w-full igr:text-right igr:text-caption igr:text-muted-foreground">
                    {reason}
                </p>
            )}
            {current ? (
                <ConfirmDialog
                    open={asking}
                    onOpenChange={setAsking}
                    tone="danger"
                    title={t('agent.actions.deleteTitle', { name: current.name })}
                    description={t(current.type === 'sheet_append' ? 'actionGallery.deleteSheet' : 'agent.actions.deleteBody')}
                    confirmLabel={t('agent.actions.delete')}
                    loading={wizard.deleting}
                    onConfirm={wizard.remove}
                />
            ) : null}
        </SheetFooter>
    );
}
