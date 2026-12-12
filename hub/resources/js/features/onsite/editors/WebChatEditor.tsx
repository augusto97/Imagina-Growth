import { Lightbulb, Plus, X } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Input, Textarea } from '@/components/ui/input';
import { SegmentedControl } from '@/components/ui/segmented';
import { cn } from '@/lib/cn';
import { useAudience } from '../audience';
import { CHAT_COLOR, CHAT_OFFSET, CHAT_SUGGESTIONS, CHAT_SWATCHES, chatAvatar, chatColor, chatInitial, chatProactive, chatSettings, chatTextColor } from '../model';
import type { ChatContactMode, ChatLauncher, ChatMode, ChatProactive, OnsiteOptions, WidgetContent, WidgetDesign, WidgetDraft } from '../types';
import { callsOffered } from '../waButton';
import { Check, Field, MultiCheck, Section } from './fields';
import { CallOption } from './WaButtonEditor';

interface Props {
    draft: WidgetDraft;
    variant: number;
    options: OnsiteOptions | undefined;
    onChange: (draft: WidgetDraft) => void;
}

/** Tipos de página donde puede salir el globo de «¿Te ayudo?» si las opciones del hub aún no llegan. */
const PAGE_TYPES = ['product', 'cart', 'category', 'home'];
const CONTACT_MODES: ChatContactMode[] = ['handoff', 'early', 'off'];

/**
 * Editor del chat con tu agente (`web_chat`, docs/diseno/chat-web.md §3.5 y §7): la apariencia (color, tema, botón,
 * foto, lado y separación), la bienvenida (textos y preguntas sugeridas), lo que pasa durante la conversación (cuándo
 * pedir el WhatsApp o el correo, la calificación, el sonido y «Seguir por WhatsApp») y la apertura cuando duda. No hay
 * campos, cupón ni variantes A/B: el chat pide los datos solo.
 */
export function WebChatEditor({ draft, variant, options, onChange }: Props) {
    const { t } = useTranslation();
    const { store } = useAudience();
    const current = draft.variants[variant] ?? draft.variants[0];
    if (!current) return null;
    const update = (patch: { content?: Partial<WidgetContent>; design?: Partial<WidgetDesign> }) =>
        onChange({
            ...draft,
            variants: draft.variants.map((v, i) => (i === variant ? { ...v, content: { ...v.content, ...patch.content }, design: { ...v.design, ...patch.design } } : v)),
        });
    const c = current.content;
    const s = chatSettings(c, current.design, {
        launcherText: t('onsite.editor.webChat.defaults.launcherText'),
        suggestions: t('onsite.editor.webChat.defaults.suggestions', { returnObjects: true }) as string[],
    });
    const proactive = chatProactive(c);
    const setProactive = (patch: Partial<ChatProactive>) => update({ content: { proactive: { ...proactive, ...patch } } });
    // Nunca en el pago (§2): el globo no se ofrece ahí.
    const pageTypes = (options?.page_types ?? PAGE_TYPES).filter((p) => p !== 'checkout');
    const color = chatColor(current.design);
    const avatarRaw = current.design.avatar_url ?? '';
    const avatarBad = avatarRaw.trim() !== '' && chatAvatar(avatarRaw) === null;
    const agentName = options?.web_chat?.agent_name ?? '';
    const ideas = t(`onsite.editor.webChat.ideas.${store ? 'store' : 'services'}`, { returnObjects: true }) as string[];
    const suggestions = s.suggestions;
    const setSuggestions = (list: string[]) => update({ content: { suggestions: list.slice(0, CHAT_SUGGESTIONS.max) } });
    const full = suggestions.length >= CHAT_SUGGESTIONS.max;
    const offset = (v: string) => (v === '' ? CHAT_OFFSET.default : Math.min(CHAT_OFFSET.max, Math.max(CHAT_OFFSET.min, Math.round(Number(v)) || CHAT_OFFSET.default)));

    return (
        <div className="igr:space-y-5">
            <Section title={t('onsite.editor.webChat.appearance')} description={t('onsite.editor.webChat.appearanceHelp')}>
                <Field label={t('onsite.editor.webChat.color')} help={t('onsite.editor.webChat.colorHelp')}>
                    {(id) => (
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                            {CHAT_SWATCHES.map((sw) => (
                                <button
                                    key={sw}
                                    type="button"
                                    aria-label={t('onsite.editor.webChat.swatch', { color: sw.toUpperCase() })}
                                    aria-pressed={color.toLowerCase() === sw}
                                    onClick={() => update({ design: { color: sw } })}
                                    className={cn(
                                        'igr:size-7 igr:rounded-full igr:ring-offset-2 igr:ring-offset-card igr:transition-shadow igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                                        color.toLowerCase() === sw ? 'igr:ring-2 igr:ring-foreground/70' : 'igr:hover:ring-2 igr:hover:ring-border',
                                    )}
                                    style={{ background: sw }}
                                />
                            ))}
                            <span className="igr:mx-1 igr:h-6 igr:w-px igr:bg-border" aria-hidden />
                            <input
                                id={id}
                                type="color"
                                value={color.toLowerCase()}
                                onChange={(e) => update({ design: { color: e.target.value.toLowerCase() } })}
                                className="igr:h-8 igr:w-10 igr:cursor-pointer igr:rounded igr:border"
                            />
                            <span className="igr:font-mono igr:text-xs igr:text-muted-foreground">{color.toUpperCase()}</span>
                            {color.toLowerCase() !== CHAT_COLOR.toLowerCase() ? (
                                <button
                                    type="button"
                                    className="igr:text-xs igr:font-medium igr:text-primary igr:underline-offset-2 igr:hover:underline"
                                    onClick={() => update({ design: { color: CHAT_COLOR.toLowerCase() } })}
                                >
                                    {t('onsite.editor.webChat.colorReset')}
                                </button>
                            ) : null}
                        </div>
                    )}
                </Field>
                <div className="igr:grid igr:gap-4 igr:sm:grid-cols-2">
                    <Choice
                        label={t('onsite.editor.webChat.mode')}
                        help={t('onsite.editor.webChat.modeHelp')}
                        value={s.mode}
                        onChange={(mode: ChatMode) => update({ design: { mode } })}
                        options={(['light', 'dark', 'auto'] as const).map((m) => ({ value: m, label: t(`onsite.editor.webChat.modes.${m}`) }))}
                    />
                    <Choice
                        label={t('onsite.editor.webChat.side')}
                        value={s.position}
                        onChange={(position: 'left' | 'right') => update({ design: { position } })}
                        options={(['right', 'left'] as const).map((p) => ({ value: p, label: t(`onsite.editor.design.positions.${p}`) }))}
                    />
                </div>
                <div className="igr:grid igr:gap-4 igr:sm:grid-cols-2">
                    <Choice
                        label={t('onsite.editor.webChat.launcher')}
                        value={s.launcher}
                        onChange={(launcher: ChatLauncher) => update({ design: { launcher } })}
                        options={(['icon', 'label'] as const).map((l) => ({ value: l, label: t(`onsite.editor.webChat.launchers.${l}`) }))}
                    />
                    {s.launcher === 'label' ? (
                        <Field label={t('onsite.editor.webChat.launcherText')}>
                            {(id) => <Input id={id} value={s.launcherText} maxLength={30} onChange={(e) => update({ content: { launcher_text: e.target.value } })} />}
                        </Field>
                    ) : null}
                </div>
                <Field label={t('onsite.editor.webChat.avatar')} help={avatarBad ? undefined : t('onsite.editor.webChat.avatarHelp')}>
                    {(id) => (
                        <div className="igr:flex igr:items-center igr:gap-3">
                            <span
                                className="igr:flex igr:size-10 igr:shrink-0 igr:items-center igr:justify-center igr:overflow-hidden igr:rounded-full igr:text-sm igr:font-semibold"
                                style={{ background: color, color: chatTextColor(color) }}
                                aria-hidden
                            >
                                {s.avatar ? <img src={s.avatar} alt="" referrerPolicy="no-referrer" className="igr:size-full igr:object-cover" /> : chatInitial(agentName || '?')}
                            </span>
                            <div className="igr:min-w-0 igr:flex-1">
                                <Input
                                    id={id}
                                    type="url"
                                    inputMode="url"
                                    value={avatarRaw}
                                    placeholder="https://"
                                    maxLength={1000}
                                    aria-invalid={avatarBad || undefined}
                                    aria-describedby={avatarBad ? `${id}-error` : undefined}
                                    onChange={(e) => update({ design: { avatar_url: e.target.value.trim() === '' ? null : e.target.value } })}
                                />
                                {avatarBad ? (
                                    <p id={`${id}-error`} className="igr:mt-1 igr:text-xs igr:text-destructive">
                                        {t('onsite.editor.webChat.avatarInvalid')}
                                    </p>
                                ) : null}
                            </div>
                        </div>
                    )}
                </Field>
                <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                    <Field label={t('onsite.editor.webChat.offsetBottom')}>
                        {(id) => (
                            <Input
                                id={id}
                                type="number"
                                min={CHAT_OFFSET.min}
                                max={CHAT_OFFSET.max}
                                value={s.offsetBottom}
                                onChange={(e) => update({ design: { offset_bottom: offset(e.target.value) } })}
                            />
                        )}
                    </Field>
                    <Field label={t('onsite.editor.webChat.offsetSide')}>
                        {(id) => (
                            <Input
                                id={id}
                                type="number"
                                min={CHAT_OFFSET.min}
                                max={CHAT_OFFSET.max}
                                value={s.offsetSide}
                                onChange={(e) => update({ design: { offset_side: offset(e.target.value) } })}
                            />
                        )}
                    </Field>
                </div>
                <p className="igr:-mt-1 igr:text-xs igr:text-muted-foreground">{t('onsite.editor.webChat.offsetHelp')}</p>
            </Section>

            <Section title={t('onsite.editor.webChat.welcome')} description={t('onsite.editor.webChat.welcomeHelp')}>
                <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                    <Field label={t('onsite.editor.webChat.title')} help={t('onsite.editor.webChat.titleHelp')}>
                        {(id) => <Input id={id} value={c.title} maxLength={60} onChange={(e) => update({ content: { title: e.target.value } })} />}
                    </Field>
                    <Field label={t('onsite.editor.webChat.subtitle')} help={t('onsite.editor.webChat.subtitleHelp')}>
                        {(id) => <Input id={id} value={c.subtitle ?? ''} maxLength={80} onChange={(e) => update({ content: { subtitle: e.target.value } })} />}
                    </Field>
                </div>
                <Field label={t('onsite.editor.webChat.greeting')} help={t('onsite.editor.webChat.greetingHelp')}>
                    {(id) => <Textarea id={id} rows={2} value={c.greeting ?? ''} maxLength={300} onChange={(e) => update({ content: { greeting: e.target.value } })} />}
                </Field>
                <Field label={t('onsite.editor.webChat.placeholder')}>
                    {(id) => <Input id={id} value={c.placeholder ?? ''} maxLength={60} onChange={(e) => update({ content: { placeholder: e.target.value } })} />}
                </Field>

                <fieldset className="igr:space-y-2">
                    <legend className="igr:text-[13px] igr:font-medium">{t('onsite.editor.webChat.suggestions')}</legend>
                    <p className="igr:text-xs igr:text-muted-foreground">{t('onsite.editor.webChat.suggestionsHelp', { count: CHAT_SUGGESTIONS.max })}</p>
                    {suggestions.map((q, i) => (
                        <div key={i} className="igr:flex igr:items-center igr:gap-2">
                            <Input
                                value={q}
                                maxLength={CHAT_SUGGESTIONS.length}
                                aria-label={t('onsite.editor.webChat.suggestionN', { n: i + 1 })}
                                onChange={(e) => setSuggestions(suggestions.map((o, j) => (j === i ? e.target.value : o)))}
                            />
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                aria-label={t('onsite.editor.webChat.removeSuggestion', { text: q || t('onsite.editor.webChat.suggestionN', { n: i + 1 }) })}
                                onClick={() => setSuggestions(suggestions.filter((_, j) => j !== i))}
                            >
                                <X className="igr:size-4" aria-hidden />
                            </Button>
                        </div>
                    ))}
                    <Button type="button" variant="outline" size="sm" disabled={full} onClick={() => setSuggestions([...suggestions, ''])}>
                        <Plus className="igr:size-3.5" aria-hidden />
                        {t('onsite.editor.webChat.addSuggestion')}
                    </Button>
                    {ideas.filter((idea) => !suggestions.some((q) => q.trim().toLowerCase() === idea.toLowerCase())).length > 0 ? (
                        <div className="igr:rounded-lg igr:bg-muted/60 igr:p-3">
                            <p className="igr:mb-2 igr:flex igr:items-center igr:gap-1.5 igr:text-xs igr:font-medium igr:text-muted-foreground">
                                <Lightbulb className="igr:size-3.5" aria-hidden />
                                {t('onsite.editor.webChat.ideasTitle')}
                            </p>
                            <div className="igr:flex igr:flex-wrap igr:gap-1.5">
                                {ideas
                                    .filter((idea) => !suggestions.some((q) => q.trim().toLowerCase() === idea.toLowerCase()))
                                    .map((idea) => (
                                        <button
                                            key={idea}
                                            type="button"
                                            disabled={full}
                                            onClick={() => setSuggestions([...suggestions.filter((q) => q.trim() !== ''), idea])}
                                            className="igr:inline-flex igr:items-center igr:gap-1 igr:rounded-full igr:border igr:bg-card igr:px-2.5 igr:py-1 igr:text-xs igr:hover:bg-accent igr:disabled:opacity-50"
                                        >
                                            <Plus className="igr:size-3" aria-hidden />
                                            {idea}
                                        </button>
                                    ))}
                            </div>
                        </div>
                    ) : null}
                </fieldset>
            </Section>

            <Section title={t('onsite.editor.webChat.during')} description={t('onsite.editor.webChat.duringHelp')}>
                <fieldset className="igr:space-y-2">
                    <legend className="igr:text-[13px] igr:font-medium">{t('onsite.editor.webChat.contact')}</legend>
                    <p className="igr:text-xs igr:text-muted-foreground">{t('onsite.editor.webChat.contactHelp')}</p>
                    <div className="igr:grid igr:gap-2 igr:lg:grid-cols-3">
                        {CONTACT_MODES.map((m) => (
                            <label
                                key={m}
                                className={cn(
                                    'igr:flex igr:cursor-pointer igr:items-start igr:gap-2 igr:rounded-lg igr:border igr:p-3 igr:text-[13px] igr:transition-colors',
                                    s.contact === m ? 'igr:border-primary/50 igr:bg-brand-soft/60' : 'igr:hover:bg-accent/60',
                                )}
                            >
                                <input type="radio" name="web-chat-contact" className="igr:mt-0.5" checked={s.contact === m} onChange={() => update({ content: { contact: m } })} />
                                <span>
                                    <span className="igr:block igr:font-medium">{t(`onsite.editor.webChat.contactModes.${m}.title`)}</span>
                                    <span className="igr:block igr:text-xs igr:text-muted-foreground">{t(`onsite.editor.webChat.contactModes.${m}.help`)}</span>
                                </span>
                            </label>
                        ))}
                    </div>
                </fieldset>
                <Check checked={s.rating} onChange={(rating) => update({ content: { rating } })} help={t('onsite.editor.webChat.ratingHelp')}>
                    {t('onsite.editor.webChat.rating')}
                </Check>
                <Check checked={s.sound} onChange={(sound) => update({ content: { sound } })} help={t('onsite.editor.webChat.soundHelp')}>
                    {t('onsite.editor.webChat.sound')}
                </Check>
                <Check checked={s.whatsapp} onChange={(whatsapp) => update({ content: { whatsapp } })} help={t('onsite.editor.webChat.whatsappHelp')}>
                    {t('onsite.editor.webChat.whatsapp')}
                </Check>
                {s.whatsapp && options?.web_chat?.has_whatsapp === false ? <Callout tone="warning">{t('onsite.editor.webChat.whatsappMissing')}</Callout> : null}
                {s.whatsapp && callsOffered(options, c.whatsapp_call) ? (
                    <CallOption on={Boolean(c.whatsapp_call)} options={options} onChange={(whatsapp_call) => update({ content: { whatsapp_call } })} help={t('onsite.editor.webChat.callHelp')} />
                ) : null}
            </Section>

            <Section title={t('onsite.editor.webChat.proactive.title')} description={t('onsite.editor.webChat.proactive.help')}>
                <Check checked={proactive.enabled} onChange={(enabled) => setProactive({ enabled })}>
                    {t('onsite.editor.webChat.proactive.enabled')}
                </Check>
                {proactive.enabled ? (
                    <>
                        <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                            <Field label={t('onsite.editor.webChat.proactive.text')}>
                                {(id) => (
                                    <Input
                                        id={id}
                                        value={proactive.text}
                                        maxLength={60}
                                        placeholder={t('onsite.editor.webChat.proactive.textPlaceholder')}
                                        onChange={(e) => setProactive({ text: e.target.value })}
                                    />
                                )}
                            </Field>
                            <Field label={t('onsite.editor.webChat.proactive.delay')}>
                                {(id) => (
                                    <Input id={id} type="number" min={5} max={600} value={proactive.delay} onChange={(e) => setProactive({ delay: Number(e.target.value) })} />
                                )}
                            </Field>
                        </div>
                        <Field label={t('onsite.editor.webChat.proactive.pages')} help={t('onsite.editor.webChat.proactive.pagesHelp')}>
                            {() => (
                                <MultiCheck
                                    values={pageTypes}
                                    selected={proactive.page_types}
                                    onChange={(page_types) => setProactive({ page_types })}
                                    label={(v) => t(`onsite.pageTypes.${v}`)}
                                />
                            )}
                        </Field>
                    </>
                ) : null}
            </Section>
        </div>
    );
}

/** Elegir entre 2 o 3 opciones a la vista, con su nombre arriba (control segmentado). */
function Choice<T extends string>({
    label,
    help,
    value,
    onChange,
    options,
}: {
    label: string;
    help?: string;
    value: T;
    onChange: (v: T) => void;
    options: { value: T; label: string }[];
}) {
    return (
        <div className="igr:space-y-1.5">
            <p className="igr:text-[13px] igr:font-medium" aria-hidden>
                {label}
            </p>
            <SegmentedControl size="sm" label={label} value={value} onChange={onChange} options={options} />
            {help ? <p className="igr:text-xs igr:text-muted-foreground">{help}</p> : null}
        </div>
    );
}
