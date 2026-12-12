import { PhoneCall, Plus, Sparkles, Trash2, X } from 'lucide-react';
import { type ReactNode, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { copilotError } from '@/features/copilot/CopilotDialog';
import { useDebounced } from '@/hooks/useDebounced';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { type TemplateCategory, type WaButton, type WaCompose, useVariableCatalog } from '../api';
import { PhoneMock, WaBubble } from '../editor/MessageMock';
import { VariablePicker } from '../editor/VariablePicker';
import { useWaLivePreview, useWriteWhatsApp, type WaWriteResult } from './api';
import { VOICE_CALL_DAYS, VOICE_CALL_DEFAULT_DAYS, VOICE_CALL_TEXT_MAX, bubbleButtons, callsOff, canAddButton, composeButtonTypes, withButtonType, withPermission } from './calls';
import { bracketMeanings, buildDictionary, extendDictionary, insertToken, normExpr, sampleText, toLiquid, toTokens, usedTokens, waIssues, type WaToken } from './tokens';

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

/** El diccionario de fichas del espacio de trabajo (nombres legibles de cada dato). */
export function useWaDictionary(): { dict: WaToken[] | null } {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const catalog = useVariableCatalog(workspace.id);
    const dict = useMemo(
        () => (catalog.data ? buildDictionary(catalog.data, { 'contacto.nombre': t('templates.wa.compose.friendly.name') }) : null),
        [catalog.data, t],
    );
    return { dict };
}

/** Lo que diría la IA en el texto si no supo de dónde sale un dato: «[lo que significa]» para elegirlo. */
export function aiText(res: WaWriteResult): string {
    return res.text ?? bracketMeanings(res.body, res.variables);
}

/**
 * `calls`: se ofrecen el botón de llamar y el permiso (la plantilla dice `wa_numbers.calls`; sin ella, el espacio de
 * trabajo: `workspace.calls.enabled`).
 */
export function WaComposer({
    value,
    onChange,
    disabled = false,
    errors = {},
    top,
    calls,
}: {
    value: WaComposeValue;
    onChange: (patch: Partial<WaComposeValue>) => void;
    disabled?: boolean;
    errors?: Record<string, string>;
    top?: ReactNode;
    calls?: boolean;
}) {
    const { dict } = useWaDictionary();
    const { workspace } = useWorkspace();
    if (!dict) return <Skeleton className="igr:h-[420px] igr:rounded-xl" />;
    return <ComposerBody base={dict} value={value} onChange={onChange} disabled={disabled} errors={errors} top={top} calls={calls ?? workspace.calls?.enabled === true} />;
}

function ComposerBody({
    base,
    value,
    onChange,
    disabled,
    errors,
    top,
    calls,
}: {
    base: WaToken[];
    value: WaComposeValue;
    onChange: (patch: Partial<WaComposeValue>) => void;
    disabled: boolean;
    errors: Record<string, string>;
    top?: ReactNode;
    calls: boolean;
}) {
    const { t } = useTranslation();
    const dict = useMemo(() => extendDictionary(base, value.body_text), [base, value.body_text]);
    const [text, setText] = useState(() => toTokens(value.body_text, dict));
    const [seen, setSeen] = useState(value.body_text);

    // Un cambio de afuera (la IA, deshacer, otra plantilla) vuelve a armar las fichas (sin efecto: al pintar).
    if (seen !== value.body_text) {
        setSeen(value.body_text);
        if (toLiquid(text, dict) !== value.body_text) setText(toTokens(value.body_text, dict));
    }

    const write = (next: string) => {
        const liquid = toLiquid(next, dict);
        setText(next);
        setSeen(liquid);
        onChange({ body_text: liquid });
    };
    const used = usedTokens(text, dict);
    const issues = waIssues(value.body_text).filter((i) => i !== 'empty');
    const compose = value.wa_compose;
    const setCompose = (patch: Partial<WaCompose>) => onChange({ wa_compose: { ...compose, ...patch } });
    const setButton = (i: number, patch: Partial<WaButton>) => setCompose({ buttons: compose.buttons.map((b, j) => (j === i ? { ...b, ...patch } : b)) });

    return (
        <div className="igr:grid igr:items-start igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_340px]">
            <div className="igr:space-y-4">
                {top}
                <Card>
                    <CardHeader>
                        <CardTitle>{t('templates.wa.compose.title')}</CardTitle>
                        <CardDescription>{t('templates.wa.compose.help')}</CardDescription>
                    </CardHeader>
                    <CardContent className="igr:space-y-3">
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                            <Label htmlFor="wa-compose-body">{t('templates.wa.compose.body')}</Label>
                            <div className="igr:flex igr:gap-2">
                                {!disabled ? <WaWriteWithAi category={value.category} onText={(body, category) => onChange({ body_text: body, category })} /> : null}
                                <VariablePicker
                                    disabled={disabled}
                                    label={t('templates.wa.compose.addData')}
                                    onPick={(expr) => {
                                        if (expr.includes('{%')) {
                                            toast.error(t('templates.wa.compose.noLists'));
                                            return;
                                        }
                                        const token = dict.find((d) => d.expr === normExpr(expr));
                                        if (!token) return;
                                        const el = document.getElementById('wa-compose-body') as HTMLTextAreaElement | null;
                                        const r = insertToken(text, el?.selectionStart ?? text.length, el?.selectionEnd ?? text.length, token.label);
                                        write(r.value);
                                        requestAnimationFrame(() => {
                                            el?.focus();
                                            el?.setSelectionRange(r.caret, r.caret);
                                        });
                                    }}
                                />
                            </div>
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
                        <div className="igr:flex igr:flex-wrap igr:items-start igr:justify-between igr:gap-2">
                            <div className="igr:flex igr:min-w-0 igr:flex-wrap igr:gap-1.5" aria-label={t('templates.wa.compose.usedData')}>
                                {used.length === 0 ? (
                                    <span className="igr:text-caption igr:text-muted-foreground">{t('templates.wa.compose.noData')}</span>
                                ) : (
                                    used.map((d) => (
                                        <span key={d.label} className="igr:inline-flex igr:items-center igr:gap-1 igr:rounded-full igr:bg-brand-soft igr:px-2 igr:py-0.5 igr:text-caption igr:text-brand-soft-foreground">
                                            {d.label}
                                            {d.example ? <span className="igr:text-muted-foreground">· {d.example}</span> : null}
                                        </span>
                                    ))
                                )}
                            </div>
                            <span id="wa-compose-count" className={value.body_text.length > MAX_BODY ? 'igr:text-caption igr:text-destructive' : 'igr:text-caption igr:text-muted-foreground'}>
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
                        <FieldError message={errors.body_text} />
                    </CardContent>
                </Card>
                <Card>
                    <CardHeader>
                        <CardTitle>{t('templates.wa.compose.extrasTitle')}</CardTitle>
                        <CardDescription>{t('templates.wa.compose.extrasHelp')}</CardDescription>
                    </CardHeader>
                    <CardContent className="igr:space-y-3">
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="wa-compose-footer">{t('templates.wa.compose.footer')}</Label>
                            <Input id="wa-compose-footer" value={compose.footer ?? ''} maxLength={60} disabled={disabled} placeholder={t('templates.wa.compose.footerPlaceholder')} onChange={(e) => setCompose({ footer: e.target.value || null })} />
                            <FieldError message={errors['wa_compose.footer']} />
                        </div>
                        {calls || compose.call_permission ? (
                            <div className="igr:space-y-1 igr:rounded-lg igr:bg-muted/60 igr:p-2.5">
                                <label className="igr:flex igr:items-center igr:gap-2 igr:text-support igr:font-medium">
                                    <input type="checkbox" checked={compose.call_permission === true} disabled={disabled} onChange={(e) => onChange({ wa_compose: withPermission(compose, e.target.checked) })} />
                                    <PhoneCall className="igr:size-3.5 igr:text-muted-foreground" aria-hidden />
                                    {t('templates.wa.compose.calls.permission')}
                                </label>
                                <p className="igr:text-caption igr:text-muted-foreground">{t('templates.wa.compose.calls.permissionHelp')}</p>
                                <FieldError message={errors['wa_compose.call_permission']} />
                            </div>
                        ) : null}
                        {callsOff(compose, calls) ? <Callout tone="warning">{t('templates.wa.compose.calls.off')}</Callout> : null}
                        {compose.buttons.map((b, i) => (
                            <div key={i} className="igr:grid igr:gap-2 igr:rounded-lg igr:bg-muted/60 igr:p-2.5 igr:sm:grid-cols-[150px_minmax(0,1fr)_auto]">
                                <Select
                                    aria-label={t('templates.wa.compose.buttonType')}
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
                                <div className="igr:grid igr:gap-2">
                                    <Input
                                        aria-label={t('templates.wa.compose.buttonText', { n: i + 1 })}
                                        value={b.text}
                                        maxLength={b.type === 'VOICE_CALL' ? VOICE_CALL_TEXT_MAX : 25}
                                        disabled={disabled}
                                        placeholder={b.type === 'VOICE_CALL' ? t('templates.wa.compose.calls.voiceDefault') : t('templates.wa.compose.buttonTextPlaceholder')}
                                        onChange={(e) => setButton(i, { text: e.target.value })}
                                    />
                                    {b.type === 'URL' ? (
                                        <Input aria-label={t('templates.wa.compose.buttonUrl', { n: i + 1 })} value={b.url ?? ''} maxLength={500} disabled={disabled} placeholder="https://" onChange={(e) => setButton(i, { url: e.target.value })} />
                                    ) : null}
                                    {b.type === 'VOICE_CALL' ? (
                                        <>
                                            <Select aria-label={t('templates.wa.compose.calls.days', { n: i + 1 })} value={String(b.ttl_days ?? VOICE_CALL_DEFAULT_DAYS)} disabled={disabled} onChange={(e) => setButton(i, { ttl_days: Number(e.target.value) })}>
                                                {VOICE_CALL_DAYS.map((d) => (
                                                    <option key={d} value={d}>
                                                        {t('templates.wa.compose.calls.daysOption', { count: d })}
                                                    </option>
                                                ))}
                                            </Select>
                                            <p className="igr:text-caption igr:text-muted-foreground">{t('templates.wa.compose.calls.voiceHelp')}</p>
                                        </>
                                    ) : null}
                                    <FieldError message={errors[`wa_compose.buttons.${i}.text`] ?? errors[`wa_compose.buttons.${i}.url`] ?? errors[`wa_compose.buttons.${i}.ttl_days`]} />
                                </div>
                                <Button type="button" variant="ghost" size="icon" disabled={disabled} aria-label={t('templates.wa.compose.removeButton', { n: i + 1 })} onClick={() => setCompose({ buttons: compose.buttons.filter((_, j) => j !== i) })}>
                                    <Trash2 className="igr:size-4" />
                                </Button>
                            </div>
                        ))}
                        <FieldError message={errors['wa_compose.buttons'] ?? errors.wa_compose} />
                        {canAddButton(compose) && !disabled ? (
                            <Button type="button" variant="outline" size="sm" onClick={() => setCompose({ buttons: [...compose.buttons, { type: 'QUICK_REPLY', text: '' }] })}>
                                <Plus />
                                {t('templates.wa.compose.addButton')}
                            </Button>
                        ) : null}
                        {compose.call_permission ? <p className="igr:text-caption igr:text-muted-foreground">{t('templates.wa.compose.calls.permissionNoButtons')}</p> : null}
                    </CardContent>
                </Card>
            </div>
            <div className="igr:lg:sticky igr:lg:top-4">
                <WaLiveBubble value={value} sample={sampleText(text, dict)} />
            </div>
        </div>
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
                    <p className="igr:self-center igr:pt-24 igr:text-center igr:text-[13px] igr:text-[#667781]">{t('templates.wa.compose.previewEmpty')}</p>
                ) : (
                    <WaBubble body={body} footer={value.wa_compose.footer} buttons={buttons} />
                )}
            </PhoneMock>
            <p className="igr:text-center igr:text-caption igr:text-muted-foreground">
                {preview.isError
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
                        className="igr:space-y-3"
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (goal.trim().length >= 3) run();
                        }}
                    >
                        <DialogHeader>
                            <DialogTitle>{t('templates.wa.compose.aiTitle')}</DialogTitle>
                            <DialogDescription>{t('templates.wa.compose.aiHelp')}</DialogDescription>
                        </DialogHeader>
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="wa-ai-goal">{t('templates.wa.compose.aiGoal')}</Label>
                            <Input id="wa-ai-goal" value={goal} maxLength={500} autoFocus placeholder={t('templates.wa.compose.aiGoalPlaceholder')} onChange={(e) => setGoal(e.target.value)} />
                        </div>
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="wa-ai-offer">{t('templates.wa.compose.aiOffer')}</Label>
                            <Input id="wa-ai-offer" value={offer} maxLength={300} placeholder={t('templates.wa.compose.aiOfferPlaceholder')} onChange={(e) => setOffer(e.target.value)} />
                        </div>
                        <div className="igr:space-y-1.5">
                            <Label htmlFor="wa-ai-cat">{t('templates.wa.compose.aiCategory')}</Label>
                            <Select id="wa-ai-cat" value={cat} onChange={(e) => setCat(e.target.value === 'utility' ? 'utility' : 'marketing')}>
                                <option value="marketing">{t('templates.categories.marketing')}</option>
                                <option value="utility">{t('templates.categories.utility')}</option>
                            </Select>
                        </div>
                        <FieldError message={write.isError ? copilotError(write.error, t('templates.wa.compose.aiFailed')) : undefined} />
                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setOpen(false)}>
                                <X />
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
