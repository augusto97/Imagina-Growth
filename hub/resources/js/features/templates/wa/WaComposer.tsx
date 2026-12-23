import { Plus, Sparkles, Trash2 } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardHeading } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Checkbox, Input, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { copilotError } from '@/features/copilot/CopilotDialog';
import { useDebounced } from '@/hooks/useDebounced';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import type { TemplateCategory, WaButton, WaCompose } from '../api';
import { PhoneMock, WaBubble } from '../editor/MessageMock';
import { VariablePicker } from '../editor/VariablePicker';
import { useWaLivePreview, useWriteWhatsApp, type WaWriteResult } from './api';
import { VOICE_CALL_DAYS, VOICE_CALL_DEFAULT_DAYS, VOICE_CALL_TEXT_MAX, bubbleButtons, callsOff, canAddButton, composeButtonTypes, withButtonType, withPermission } from './calls';
import { bracketMeanings, usedTokens, waIssues } from './tokens';
import { UrlField } from './UrlField';
import { useTokenText, useWaDictionary } from './useTokenText';

/*
 * El editor de un WhatsApp (0.28.0, revisión M2, M9 y M5): el texto con los datos como fichas legibles, pedirle el texto
 * a la IA, el pie y los botones, y al lado la burbuja con los datos de un cliente real. Lo usan el editor de Plantillas
 * y el asistente de campañas. Con las llamadas de WhatsApp activas en un número oficial (0.36.0, `calls`) ofrece el botón
 * «Llamar por WhatsApp» y «Pedir permiso para llamar» (reglas en `calls.ts`). La IA solo escribe el texto: nunca agrega
 * esos botones.
 */

export interface WaComposeValue {
    body_text: string;
    category: TemplateCategory;
    wa_compose: WaCompose;
}

export const EMPTY_COMPOSE: WaCompose = { footer: null, buttons: [] };

const MAX_BODY = 1024;

/** Lo que diría la IA en el texto si no supo de dónde sale un dato: «[lo que significa]» para elegirlo. */
export function aiText(res: WaWriteResult): string {
    return res.text ?? bracketMeanings(res.body, res.variables);
}

/**
 * `calls`: se ofrecen el botón de llamar y el permiso (la plantilla dice `wa_numbers.calls`; sin ella, el espacio de
 * trabajo: `workspace.calls.enabled`). `top` y `after`: lo que va antes y después del mensaje, en su misma columna.
 */
export function WaComposer({
    value,
    onChange,
    disabled = false,
    errors = {},
    top,
    after,
    calls,
}: {
    value: WaComposeValue;
    onChange: (patch: Partial<WaComposeValue>) => void;
    disabled?: boolean;
    errors?: Record<string, string>;
    top?: ReactNode;
    after?: ReactNode;
    calls?: boolean;
}) {
    const { dict } = useWaDictionary();
    const { workspace } = useWorkspace();
    if (!dict) return <Skeleton className="igr:h-[420px] igr:rounded-xl" />;
    return <ComposerBody value={value} onChange={onChange} disabled={disabled} errors={errors} top={top} after={after} calls={calls ?? workspace.calls?.enabled === true} />;
}

function ComposerBody({
    value,
    onChange,
    disabled,
    errors,
    top,
    after,
    calls,
}: {
    value: WaComposeValue;
    onChange: (patch: Partial<WaComposeValue>) => void;
    disabled: boolean;
    errors: Record<string, string>;
    top?: ReactNode;
    after?: ReactNode;
    calls: boolean;
}) {
    const { t } = useTranslation();
    const { text, dict, sample, write, insert } = useTokenText(value.body_text, (body_text) => onChange({ body_text }));
    const used = usedTokens(text, dict);
    const issues = waIssues(value.body_text).filter((i) => i !== 'empty');
    const compose = value.wa_compose;
    const setCompose = (patch: Partial<WaCompose>) => onChange({ wa_compose: { ...compose, ...patch } });
    const setButton = (i: number, patch: Partial<WaButton>) => setCompose({ buttons: compose.buttons.map((b, j) => (j === i ? { ...b, ...patch } : b)) });

    return (
        <div className="igr:grid igr:items-start igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_340px]">
            <div className="igr:min-w-0 igr:space-y-4">
                {top}
                <Card>
                    <CardHeading title={t('templates.wa.compose.title')} description={t('templates.wa.compose.help')} className="igr:grid-cols-1" />
                    <div className="igr:space-y-2 igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5">
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                            <Label htmlFor="wa-compose-body">{t('templates.wa.compose.body')}</Label>
                            {disabled ? null : (
                                <div className="igr:flex igr:flex-wrap igr:gap-2">
                                    <WaWriteWithAi category={value.category} onText={(body, category) => onChange({ body_text: body, category })} />
                                    <VariablePicker
                                        label={t('templates.wa.compose.addData')}
                                        onPick={(expr) => (expr.includes('{%') ? void toast.error(t('templates.wa.compose.noLists')) : insert(expr, 'wa-compose-body'))}
                                    />
                                </div>
                            )}
                        </div>
                        <Textarea
                            id="wa-compose-body"
                            rows={7}
                            value={text}
                            disabled={disabled}
                            onChange={(e) => write(e.target.value)}
                            placeholder={t('templates.wa.compose.placeholder')}
                            aria-invalid={errors.body_text ? true : undefined}
                            aria-describedby="wa-compose-count"
                        />
                        <FieldError message={errors.body_text} htmlFor="wa-compose-body" />
                        <div className="igr:flex igr:items-start igr:justify-between igr:gap-3">
                            {used.length === 0 ? (
                                <p className="igr:text-caption igr:text-muted-foreground">{t('templates.wa.compose.noData')}</p>
                            ) : (
                                <ul className="igr:flex igr:min-w-0 igr:flex-wrap igr:gap-1.5" aria-label={t('templates.wa.compose.usedData')}>
                                    {used.map((d) => (
                                        <li key={d.label} className="igr:rounded-full igr:bg-brand-soft igr:px-2 igr:py-0.5 igr:text-caption igr:text-brand-soft-foreground">
                                            {d.label}
                                            {d.example ? <span className="igr:text-muted-foreground"> · {d.example}</span> : null}
                                        </li>
                                    ))}
                                </ul>
                            )}
                            <span id="wa-compose-count" className={cn('igr:shrink-0 igr:text-caption igr:tabular-nums', value.body_text.length > MAX_BODY ? 'igr:text-destructive' : 'igr:text-muted-foreground')}>
                                {t('templates.wa.compose.count', { count: text.length, max: MAX_BODY })}
                            </span>
                        </div>
                        {issues.length > 0 ? (
                            <ul className="igr:space-y-0.5 igr:text-caption igr:text-warning">
                                {issues.map((i) => (
                                    <li key={i}>{t(`templates.wa.compose.issues.${i}`)}</li>
                                ))}
                            </ul>
                        ) : null}
                    </div>
                </Card>
                <Card>
                    <CardHeading title={t('templates.wa.compose.extrasTitle')} description={t('templates.wa.compose.extrasHelp')} className="igr:grid-cols-1" />
                    <div className="igr:space-y-4 igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5">
                        <Field label={t('templates.wa.compose.footer')} error={errors['wa_compose.footer']}>
                            {(field) => <Input {...field} value={compose.footer ?? ''} maxLength={60} disabled={disabled} placeholder={t('templates.wa.compose.footerPlaceholder')} onChange={(e) => setCompose({ footer: e.target.value || null })} />}
                        </Field>
                        {calls || compose.call_permission ? (
                            <div>
                                <label className="igr:flex igr:items-start igr:gap-2.5 igr:text-body">
                                    <Checkbox className="igr:mt-1" checked={compose.call_permission === true} disabled={disabled} aria-describedby="wa-compose-permission" onChange={(e) => onChange({ wa_compose: withPermission(compose, e.target.checked) })} />
                                    <span className="igr:font-medium">{t('templates.wa.compose.calls.permission')}</span>
                                </label>
                                <p id="wa-compose-permission" className="igr:pl-[26px] igr:text-support igr:text-muted-foreground">
                                    {t('templates.wa.compose.calls.permissionHelp')}
                                </p>
                                <FieldError message={errors['wa_compose.call_permission']} />
                            </div>
                        ) : null}
                        {callsOff(compose, calls) ? <Callout tone="warning">{t('templates.wa.compose.calls.off')}</Callout> : null}
                        {compose.buttons.map((b, i) => (
                            <div key={i} role="group" aria-label={t('templates.wa.compose.buttonGroup', { n: i + 1 })} className="igr:grid igr:gap-3 igr:rounded-lg igr:bg-muted/60 igr:p-3 igr:sm:grid-cols-2">
                                <Field label={t('templates.wa.compose.buttonType')}>
                                    {(field) => (
                                        <div className="igr:flex igr:gap-2">
                                            <Select
                                                {...field}
                                                value={b.type}
                                                disabled={disabled}
                                                onChange={(e) => setCompose({ buttons: compose.buttons.map((x, j) => (j === i ? withButtonType(x, e.target.value as WaButton['type'], t('templates.wa.compose.calls.voiceDefault')) : x)) })}
                                            >
                                                {composeButtonTypes(compose, calls, b.type).map((type) => (
                                                    <option key={type} value={type}>
                                                        {t(`templates.wa.compose.buttonTypes.${type}`)}
                                                    </option>
                                                ))}
                                            </Select>
                                            {/* En el celular va junto al tipo; desde `sm`, al final de la fila del texto. */}
                                            <RemoveButton n={i + 1} disabled={disabled} onRemove={() => setCompose({ buttons: compose.buttons.filter((_, j) => j !== i) })} className="igr:sm:hidden" />
                                        </div>
                                    )}
                                </Field>
                                <Field label={t('templates.wa.compose.buttonText', { n: i + 1 })} error={errors[`wa_compose.buttons.${i}.text`]}>
                                    {(field) => (
                                        <div className="igr:flex igr:gap-2">
                                            <Input
                                                {...field}
                                                value={b.text}
                                                maxLength={b.type === 'VOICE_CALL' ? VOICE_CALL_TEXT_MAX : 25}
                                                disabled={disabled}
                                                placeholder={b.type === 'VOICE_CALL' ? t('templates.wa.compose.calls.voiceDefault') : t('templates.wa.compose.buttonTextPlaceholder')}
                                                onChange={(e) => setButton(i, { text: e.target.value })}
                                            />
                                            <RemoveButton n={i + 1} disabled={disabled} onRemove={() => setCompose({ buttons: compose.buttons.filter((_, j) => j !== i) })} className="igr:max-sm:hidden" />
                                        </div>
                                    )}
                                </Field>
                                {b.type === 'URL' ? (
                                    <div className="igr:sm:col-span-2">
                                        <UrlField n={i + 1} value={b.url ?? ''} disabled={disabled} error={errors[`wa_compose.buttons.${i}.url`]} onChange={(url) => setButton(i, { url })} />
                                    </div>
                                ) : null}
                                {b.type === 'VOICE_CALL' ? (
                                    <div className="igr:sm:col-span-2">
                                        <Field label={t('templates.wa.compose.calls.days', { n: i + 1 })} error={errors[`wa_compose.buttons.${i}.ttl_days`]} hint={t('templates.wa.compose.calls.voiceHelp')}>
                                            {(field) => (
                                                <Select {...field} value={String(b.ttl_days ?? VOICE_CALL_DEFAULT_DAYS)} disabled={disabled} onChange={(e) => setButton(i, { ttl_days: Number(e.target.value) })}>
                                                    {VOICE_CALL_DAYS.map((d) => (
                                                        <option key={d} value={d}>
                                                            {t('templates.wa.compose.calls.daysOption', { count: d })}
                                                        </option>
                                                    ))}
                                                </Select>
                                            )}
                                        </Field>
                                    </div>
                                ) : null}
                            </div>
                        ))}
                        <FieldError message={errors['wa_compose.buttons'] ?? errors.wa_compose} />
                        {canAddButton(compose) && !disabled ? (
                            <Button type="button" variant="outline" size="sm" onClick={() => setCompose({ buttons: [...compose.buttons, { type: 'QUICK_REPLY', text: '' }] })}>
                                <Plus />
                                {t('templates.wa.compose.addButton')}
                            </Button>
                        ) : null}
                        {compose.call_permission ? <p className="igr:text-support igr:text-muted-foreground">{t('templates.wa.compose.calls.permissionNoButtons')}</p> : null}
                    </div>
                </Card>
                {after}
            </div>
            <div className="igr:lg:sticky igr:lg:top-4">
                <WaLiveBubble value={value} sample={sample} />
            </div>
        </div>
    );
}

function RemoveButton({ n, disabled, onRemove, className }: { n: number; disabled: boolean; onRemove: () => void; className?: string }) {
    const { t } = useTranslation();
    const label = t('templates.wa.compose.removeButton', { n });
    return (
        <Button type="button" variant="ghost" size="icon" disabled={disabled} aria-label={label} title={label} onClick={onRemove} className={className}>
            <Trash2 />
        </Button>
    );
}

/** La burbuja como en el celular, con los datos de un cliente real (o de ejemplo). */
export function WaLiveBubble({ value, sample }: { value: WaComposeValue; sample: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const debounced = useDebounced(value, 500);
    const preview = useWaLivePreview(workspace.id, debounced, true);
    const data = preview.data;
    const fresh = data && !preview.isPlaceholderData && debounced === value;
    const body = fresh && data.text ? data.text : sample;
    const buttons = bubbleButtons(value.wa_compose, t('templates.wa.compose.calls.permissionButton')).map((b) => ({ text: b.text, url: b.kind === 'url', call: b.kind === 'call' }));
    return (
        <div className="igr:space-y-2">
            <PhoneMock business={workspace.name}>
                {value.body_text.trim() === '' ? (
                    <p className="igr:self-center igr:pt-24 igr:text-center igr:text-support igr:text-[#667781]">{t('templates.wa.compose.previewEmpty')}</p>
                ) : (
                    <WaBubble body={body} footer={value.wa_compose.footer} buttons={buttons} />
                )}
            </PhoneMock>
            <p className="igr:text-center igr:text-caption igr:text-muted-foreground">
                {blockedByError(preview)
                    ? t('templates.wa.compose.previewError')
                    : data?.contact
                      ? t('templates.wa.compose.previewReal', { name: data.contact.name })
                      : t('templates.wa.compose.previewSample')}
            </p>
        </div>
    );
}

/** «Escribir con IA»: el texto llega al editor, con los datos del selector. */
export function WaWriteWithAi({ category, onText }: { category: TemplateCategory; onText: (text: string, category: TemplateCategory) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canUse = useCan('useAi');
    const write = useWriteWhatsApp(workspace.id);
    const [open, setOpen] = useState(false);
    const [goal, setGoal] = useState('');
    const [offer, setOffer] = useState('');
    const [cat, setCat] = useState<'marketing' | 'utility'>(category === 'marketing' ? 'marketing' : 'utility');
    if (!canUse) return null;
    const run = () =>
        write.mutate(
            { goal, offer: offer || null, category: cat },
            {
                onSuccess: (res) => {
                    onText(aiText(res), res.category);
                    setOpen(false);
                    if (res.text === null) toast.info(t('templates.wa.compose.aiPick'));
                    else toast.success(t('templates.wa.compose.aiDone'));
                },
            },
        );
    return (
        <>
            <Button type="button" size="sm" variant="outline" onClick={() => setOpen(true)}>
                <Sparkles />
                {t('templates.wa.compose.aiWrite')}
            </Button>
            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="igr:max-w-lg">
                    <form
                        className="igr:space-y-4"
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (goal.trim().length >= 3) run();
                        }}
                    >
                        <DialogHeader>
                            <DialogTitle>{t('templates.wa.compose.aiTitle')}</DialogTitle>
                            <DialogDescription>{t('templates.wa.compose.aiHelp')}</DialogDescription>
                        </DialogHeader>
                        <Field label={t('templates.wa.compose.aiGoal')}>
                            {(field) => <Input {...field} value={goal} maxLength={500} autoFocus placeholder={t('templates.wa.compose.aiGoalPlaceholder')} onChange={(e) => setGoal(e.target.value)} />}
                        </Field>
                        <Field label={t('templates.wa.compose.aiOffer')} optional>
                            {(field) => <Input {...field} value={offer} maxLength={300} placeholder={t('templates.wa.compose.aiOfferPlaceholder')} onChange={(e) => setOffer(e.target.value)} />}
                        </Field>
                        <Field label={t('templates.wa.compose.aiCategory')}>
                            {(field) => (
                                <Select {...field} value={cat} onChange={(e) => setCat(e.target.value === 'utility' ? 'utility' : 'marketing')}>
                                    <option value="marketing">{t('templates.categories.marketing')}</option>
                                    <option value="utility">{t('templates.categories.utility')}</option>
                                </Select>
                            )}
                        </Field>
                        <FieldError message={write.isError ? copilotError(write.error, t('templates.wa.compose.aiFailed')) : undefined} />
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setOpen(false)}>
                                {t('common.cancel')}
                            </Button>
                            <Button type="submit" loading={write.isPending} disabled={goal.trim().length < 3}>
                                <Sparkles />
                                {t('templates.wa.compose.aiGo')}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </>
    );
}
