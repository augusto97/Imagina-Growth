import { Lightbulb, Plus, X } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Input, Select, Textarea } from '@/components/ui/input';
import { SegmentedControl } from '@/components/ui/segmented';
import { describeHours } from '@/features/settings/hours';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { useAudience } from '../audience';
import { CHAT_SECTIONS, type ChatSection, deviceChoice, devicesFor, iconPath, LAUNCHER_FONTS, LAUNCHER_HEADERS, LAUNCHER_ICONS, type LauncherIcon, launcherSettings, RANGE } from '../launcher';
import { CHAT_COLOR, CHAT_SUGGESTIONS, CHAT_SWATCHES, chatAvatar, chatColor, chatInitial, chatProactive, chatSettings, chatTextColor, linesToList } from '../model';
import type { ChatContactMode, ChatMode, ChatProactive, OnsiteOptions, WidgetContent, WidgetDesign, WidgetDraft } from '../types';
import { callsOffered, shortHour, WA_DEFAULTS, waHours } from '../waButton';
import { Check, Field, MultiCheck, Section } from './fields';
import { IdentityPart } from './IdentityPart';
import { Choice, ColorPick, NumberField, PlacementFields, RuleField, ShadowAndAnimation, ShapeField, SizeField } from './LauncherFields';
import { CallOption } from './WaButtonEditor';

interface Props {
    draft: WidgetDraft;
    variant: number;
    options: OnsiteOptions | undefined;
    onChange: (draft: WidgetDraft) => void;
    /** La parte que se edita, para que la vista previa muestre su momento (sin ella, la lleva el editor). */
    section?: ChatSection;
    onSection?: (section: ChatSection) => void;
}

/** Tipos de página donde puede salir el globo de «¿Te ayudo?» si las opciones del hub aún no llegan. */
const PAGE_TYPES = ['product', 'cart', 'category', 'home'];
const CONTACT_MODES: ChatContactMode[] = ['handoff', 'early', 'off'];
/** Los textos de las tarjetas que se pueden cambiar (`WidgetSchema::WEB_CHAT_MORE_TEXTS`) y su texto de siempre. */
const CARD_TEXTS = [
    ['whatsapp_title', 60, 'waTitle'],
    ['whatsapp_body', 120, 'waBody'],
    ['contact_title', 60, 'contactTitle'],
    ['contact_body', 140, 'contactBody'],
    ['rating_title', 60, 'rateTitle'],
    ['rating_body', 140, 'rateBody'],
] as const;
const CARD_LABEL: Record<(typeof CARD_TEXTS)[number][0], string> = {
    whatsapp_title: 'whatsappTitle',
    whatsapp_body: 'whatsappBody',
    contact_title: 'contactTitle',
    contact_body: 'contactBody',
    rating_title: 'ratingTitle',
    rating_body: 'ratingBody',
};

/**
 * Editor del chat con tu agente (`web_chat`, docs/diseno/chat-web.md §3.5, §7 y §8) en seis partes, cada una con su
 * momento en la vista previa: Apariencia (color, tema y letra), Botón (forma, ícono o imagen, tamaño, colores, sombra,
 * animación, no leídos y la burbuja de saludo), Ventana (tamaño, cabecera, burbujas, quién atiende y «en línea» según
 * el horario), Textos (todos) y Comportamiento (cuándo aparece, abrir solo, dónde sale, posición por dispositivo y lo
 * que pasa durante la conversación) y Comprobar quién es (0.90.0, `IdentityPart`). Sin campos, cupón ni variantes A/B: el
 * chat pide los datos solo.
 */
export function WebChatEditor({ draft, variant, options, onChange, section: controlled, onSection }: Props) {
    const { t } = useTranslation();
    const { store } = useAudience();
    const [own, setOwn] = useState<ChatSection>('look');
    const section = controlled ?? own;
    const current = draft.variants[variant] ?? draft.variants[0];
    if (!current) return null;
    const go = (next: ChatSection) => {
        setOwn(next);
        onSection?.(next);
    };
    const update = (patch: { content?: Partial<WidgetContent>; design?: Partial<WidgetDesign> }) =>
        onChange({
            ...draft,
            variants: draft.variants.map((v, i) => (i === variant ? { ...v, content: { ...v.content, ...patch.content }, design: { ...v.design, ...patch.design } } : v)),
        });
    const setDesign = (design: Partial<WidgetDesign>) => update({ design });
    const c = current.content;
    const s = chatSettings(c, current.design, {
        launcherText: t('onsite.editor.webChat.defaults.launcherText'),
        suggestions: t('onsite.editor.webChat.defaults.suggestions', { returnObjects: true }) as string[],
    });
    const l = launcherSettings('web_chat', current.design);
    const color = chatColor(current.design);
    const agentName = options?.web_chat?.agent_name ?? '';

    const parts: Record<ChatSection, () => ReactNode> = {
        look: () => <Look color={color} mode={s.mode} font={l.font} onDesign={setDesign} />,
        button: () => <ButtonPart imageRaw={current.design.launcher_image_url ?? ''} c={c} s={s} l={l} color={color} options={options} update={update} />,
        window: () => <WindowPart c={c} s={s} l={l} color={color} agentName={agentName} avatarRaw={current.design.avatar_url ?? ''} options={options} update={update} />,
        texts: () => <TextsPart c={c} s={s} store={store} options={options} update={update} />,
        behavior: () => <BehaviorPart draft={draft} c={c} s={s} l={l} options={options} update={update} onDraft={onChange} />,
        who: () => <IdentityPart c={c} options={options} update={update} />,
    };

    return (
        <div className="igr:space-y-4">
            <div className="igr:space-y-1.5">
                <SegmentedControl
                    label={t('onsiteLauncher.sections.label')}
                    value={section}
                    onChange={go}
                    options={CHAT_SECTIONS.map((v) => ({ value: v, label: t(`onsiteLauncher.sections.${v}`) }))}
                />
                <p className="igr:text-caption igr:text-muted-foreground">{t(`onsiteLauncher.sectionHelp.${section}`)}</p>
            </div>
            <div className="igr:space-y-5 igr:border-t igr:pt-4">{parts[section]()}</div>
        </div>
    );
}

type Update = (patch: { content?: Partial<WidgetContent>; design?: Partial<WidgetDesign> }) => void;
type Settings = ReturnType<typeof chatSettings>;
type Launcher = ReturnType<typeof launcherSettings>;

/** Apariencia: el color de la marca, el tema del panel y la letra. */
function Look({ color, mode, font, onDesign }: { color: string; mode: ChatMode; font: Launcher['font']; onDesign: (d: Partial<WidgetDesign>) => void }) {
    const { t } = useTranslation();
    return (
        <>
            <Field label={t('onsite.editor.webChat.color')} help={t('onsite.editor.webChat.colorHelp')}>
                {(id) => (
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                        {CHAT_SWATCHES.map((sw) => (
                            <button
                                key={sw}
                                type="button"
                                aria-label={t('onsite.editor.webChat.swatch', { color: sw.toUpperCase() })}
                                aria-pressed={color.toLowerCase() === sw}
                                onClick={() => onDesign({ color: sw })}
                                className={cn(
                                    'igr:size-7 igr:rounded-full igr:border igr:border-black/10 igr:ring-offset-2 igr:ring-offset-card igr:transition-shadow igr:dark:border-white/25 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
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
                            onChange={(e) => onDesign({ color: e.target.value.toLowerCase() })}
                            className="igr:h-8 igr:w-10 igr:cursor-pointer igr:rounded igr:border"
                        />
                        <span className="igr:font-mono igr:text-caption igr:text-muted-foreground">{color.toUpperCase()}</span>
                        {color.toLowerCase() !== CHAT_COLOR.toLowerCase() ? (
                            <button
                                type="button"
                                className="igr:text-caption igr:font-medium igr:text-primary igr:underline-offset-2 igr:hover:underline"
                                onClick={() => onDesign({ color: CHAT_COLOR.toLowerCase() })}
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
                    value={mode}
                    onChange={(m: ChatMode) => onDesign({ mode: m })}
                    options={(['light', 'dark', 'auto'] as const).map((m) => ({ value: m, label: t(`onsite.editor.webChat.modes.${m}`) }))}
                />
                <Field label={t('onsiteLauncher.font.label')} help={t('onsiteLauncher.font.help')}>
                    {(id) => (
                        <Select id={id} value={font} onChange={(e) => onDesign({ font: e.target.value })}>
                            {LAUNCHER_FONTS.map((f) => (
                                <option key={f} value={f}>
                                    {t(`onsiteLauncher.font.options.${f}`)}
                                </option>
                            ))}
                        </Select>
                    )}
                </Field>
            </div>
        </>
    );
}

/** Botón: forma, ícono o imagen, tamaño, colores, sombra, animación, no leídos y la burbuja de saludo. */
function ButtonPart({ imageRaw, c, s, l, color, options, update }: { imageRaw: string; c: WidgetContent; s: Settings; l: Launcher; color: string; options: OnsiteOptions | undefined; update: Update }) {
    const { t } = useTranslation();
    const setDesign = (design: Partial<WidgetDesign>) => update({ design });
    const proactive = chatProactive(c);
    const setProactive = (patch: Partial<ChatProactive>) => update({ content: { proactive: { ...proactive, ...patch } } });
    // Nunca en el pago (§2): el globo no se ofrece ahí.
    const pageTypes = (options?.page_types ?? PAGE_TYPES).filter((p) => p !== 'checkout');
    return (
        <>
            <Section>
                <div className="igr:grid igr:gap-4 igr:sm:grid-cols-2">
                    <ShapeField value={l.shape} onChange={setDesign} />
                    {l.shape === 'label' ? (
                        <Field label={t('onsite.editor.webChat.launcherText')}>
                            {(id) => <Input id={id} value={s.launcherText} maxLength={30} onChange={(e) => update({ content: { launcher_text: e.target.value } })} />}
                        </Field>
                    ) : (
                        <SizeField value={l.size} onChange={setDesign} />
                    )}
                </div>
                {l.shape === 'label' ? <SizeField value={l.size} onChange={setDesign} /> : null}
                <IconPicker l={l} imageRaw={imageRaw} options={options} onDesign={setDesign} />
                <div className="igr:grid igr:grid-cols-2 igr:gap-3">
                    <ColorPick label={t('onsiteLauncher.colors.bg')} value={l.bg} fallback={color} onChange={(launcher_bg) => setDesign({ launcher_bg })} />
                    <ColorPick label={t('onsiteLauncher.colors.fg')} value={l.fg} fallback={chatTextColor(l.bg ?? color)} onChange={(launcher_fg) => setDesign({ launcher_fg })} />
                </div>
                <p className="igr:-mt-1 igr:text-caption igr:text-muted-foreground">{t('onsiteLauncher.colors.help')}</p>
                <ShadowAndAnimation s={l} onChange={setDesign} />
                <Check checked={l.badge} onChange={(launcher_badge) => setDesign({ launcher_badge })} help={t('onsiteLauncher.badge.help')}>
                    {t('onsiteLauncher.badge.label')}
                </Check>
            </Section>

            <Section title={t('onsiteLauncher.teaser.title')} description={t('onsite.editor.webChat.proactive.help')}>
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
                                {(id) => <Input id={id} type="number" min={5} max={600} value={proactive.delay} onChange={(e) => setProactive({ delay: Number(e.target.value) })} />}
                            </Field>
                        </div>
                        <Field label={t('onsite.editor.webChat.proactive.pages')} help={t('onsite.editor.webChat.proactive.pagesHelp')}>
                            {() => <MultiCheck values={pageTypes} selected={proactive.page_types} onChange={(page_types) => setProactive({ page_types })} label={(v) => t(`onsite.pageTypes.${v}`)} />}
                        </Field>
                    </>
                ) : null}
            </Section>
        </>
    );
}

/** Los íconos del botón a la vista (el elegido marcado) y el enlace de una imagen propia, que va en su lugar. */
function IconPicker({ l, imageRaw: value, options, onDesign }: { l: Launcher; imageRaw: string; options: OnsiteOptions | undefined; onDesign: (d: Partial<WidgetDesign>) => void }) {
    const { t } = useTranslation();
    const bad = value.trim() !== '' && chatAvatar(value) === null;
    const icons = Object.keys(LAUNCHER_ICONS) as LauncherIcon[];
    return (
        <div className="igr:space-y-2">
            <p className="igr:text-support igr:font-medium" id="chat-icon-label">
                {t('onsiteLauncher.icon.label')}
            </p>
            <div role="group" aria-labelledby="chat-icon-label" className={cn('igr:flex igr:flex-wrap igr:gap-1.5', l.image ? 'igr:opacity-50' : '')}>
                {icons.map((icon) => (
                    <button
                        key={icon}
                        type="button"
                        aria-pressed={l.icon === icon}
                        aria-label={t(`onsiteLauncher.icon.options.${icon}`)}
                        title={t(`onsiteLauncher.icon.options.${icon}`)}
                        onClick={() => onDesign({ launcher_icon: icon })}
                        className={cn(
                            'igr:flex igr:size-9 igr:items-center igr:justify-center igr:rounded-lg igr:border igr:bg-card igr:text-foreground igr:transition-colors igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                            l.icon === icon ? 'igr:border-primary igr:bg-brand-soft/60 igr:text-primary' : 'igr:hover:bg-accent',
                        )}
                    >
                        <svg viewBox="0 0 24 24" className="igr:size-[18px]" fill="currentColor" aria-hidden>
                            <path d={iconPath(icon, options)} />
                        </svg>
                    </button>
                ))}
            </div>
            <Field label={t('onsiteLauncher.icon.image')} help={bad ? undefined : t('onsiteLauncher.icon.imageHelp')}>
                {(id) => (
                    <>
                        <Input
                            id={id}
                            type="url"
                            inputMode="url"
                            value={value}
                            placeholder="https://"
                            maxLength={1000}
                            aria-invalid={bad || undefined}
                            aria-describedby={bad ? `${id}-error` : undefined}
                            onChange={(e) => onDesign({ launcher_image_url: e.target.value.trim() === '' ? null : e.target.value })}
                        />
                        {bad ? (
                            <p id={`${id}-error`} className="igr:mt-1 igr:text-caption igr:text-destructive">
                                {t('onsiteLauncher.icon.imageInvalid')}
                            </p>
                        ) : null}
                    </>
                )}
            </Field>
        </div>
    );
}

/** Ventana: tamaño y esquinas, cabecera, burbujas, quién atiende y «en línea» según el horario. */
function WindowPart({
    c,
    s,
    l,
    color,
    agentName,
    avatarRaw,
    options,
    update,
}: {
    c: WidgetContent;
    s: Settings;
    l: Launcher;
    color: string;
    agentName: string;
    avatarRaw: string;
    options: OnsiteOptions | undefined;
    update: Update;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const setDesign = (design: Partial<WidgetDesign>) => update({ design });
    const avatarBad = avatarRaw.trim() !== '' && chatAvatar(avatarRaw) === null;
    const hours = waHours(options?.wa_button);
    const schedule = describeHours(hours.hours, t, { holidays: true }) ?? '';
    const name = c.agent_name?.trim() || agentName;
    return (
        <>
            <Section title={t('onsiteLauncher.window.size')} description={t('onsiteLauncher.window.sizeHelp')}>
                <div className="igr:grid igr:grid-cols-3 igr:gap-3">
                    <NumberField label={t('onsiteLauncher.window.width')} value={l.width} range={RANGE.width} fallback={RANGE.width.default} onChange={(v) => setDesign({ panel_width: v ?? RANGE.width.default })} />
                    <NumberField label={t('onsiteLauncher.window.height')} value={l.height} range={RANGE.height} fallback={RANGE.height.default} onChange={(v) => setDesign({ panel_height: v ?? RANGE.height.default })} />
                    <NumberField label={t('onsiteLauncher.window.radius')} value={l.radius} range={RANGE.radius} fallback={RANGE.radius.default} onChange={(v) => setDesign({ panel_radius: v ?? RANGE.radius.default })} />
                </div>
            </Section>

            <Section title={t('onsiteLauncher.window.header')}>
                <Choice
                    label={t('onsiteLauncher.window.headerStyle')}
                    value={l.header}
                    onChange={(header) => setDesign({ header })}
                    options={LAUNCHER_HEADERS.map((h) => ({ value: h, label: t(`onsiteLauncher.window.headers.${h}`) }))}
                />
                {l.header !== 'plain' ? (
                    <>
                        <div className="igr:grid igr:grid-cols-2 igr:gap-3">
                            <ColorPick label={t('onsiteLauncher.window.headerColor')} value={l.headerColor} fallback={color} onChange={(header_color) => setDesign({ header_color })} />
                            {l.header === 'gradient' ? (
                                <ColorPick label={t('onsiteLauncher.window.headerColor2')} value={l.headerColor2} fallback={s.shade} onChange={(header_color2) => setDesign({ header_color2 })} />
                            ) : null}
                        </div>
                        <p className="igr:-mt-1 igr:text-caption igr:text-muted-foreground">{t('onsiteLauncher.window.headerHelp')}</p>
                    </>
                ) : null}
                <Check checked={l.headerAlways} onChange={(header_always) => setDesign({ header_always })} help={t('onsiteLauncher.window.headerAlwaysHelp')}>
                    {t('onsiteLauncher.window.headerAlways')}
                </Check>
            </Section>

            <Section title={t('onsiteLauncher.window.bubbles')} description={t('onsiteLauncher.window.bubblesHelp')}>
                <div className="igr:grid igr:grid-cols-2 igr:gap-3">
                    <ColorPick label={t('onsiteLauncher.window.visitor')} value={l.visitorBubble} fallback={color} onChange={(visitor_bubble) => setDesign({ visitor_bubble })} />
                    <ColorPick label={t('onsiteLauncher.window.agent')} value={l.agentBubble} fallback="#F0F0F3" onChange={(agent_bubble) => setDesign({ agent_bubble })} />
                </div>
            </Section>

            <Section title={t('onsiteLauncher.window.who')}>
                <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                    <Field label={t('onsiteLauncher.window.agentName')} help={t('onsiteLauncher.window.agentNameHelp', { name: agentName })}>
                        {(id) => <Input id={id} value={c.agent_name ?? ''} placeholder={agentName} maxLength={40} onChange={(e) => update({ content: { agent_name: e.target.value } })} />}
                    </Field>
                    <Field label={t('onsite.editor.webChat.avatar')} help={avatarBad ? undefined : t('onsite.editor.webChat.avatarHelp')}>
                        {(id) => (
                            <div className="igr:flex igr:items-center igr:gap-2">
                                <span
                                    className="igr:flex igr:size-8 igr:shrink-0 igr:items-center igr:justify-center igr:overflow-hidden igr:rounded-full igr:text-caption igr:font-semibold"
                                    style={{ background: color, color: chatTextColor(color) }}
                                    aria-hidden
                                >
                                    {s.avatar ? <img src={s.avatar} alt="" referrerPolicy="no-referrer" className="igr:size-full igr:object-cover" /> : chatInitial(name || '?')}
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
                                        onChange={(e) => setDesign({ avatar_url: e.target.value.trim() === '' ? null : e.target.value })}
                                    />
                                    {avatarBad ? (
                                        <p id={`${id}-error`} className="igr:mt-1 igr:text-caption igr:text-destructive">
                                            {t('onsite.editor.webChat.avatarInvalid')}
                                        </p>
                                    ) : null}
                                </div>
                            </div>
                        )}
                    </Field>
                </div>
                <Check checked={Boolean(c.status_hours)} onChange={(status_hours) => update({ content: { status_hours } })} help={t('onsiteLauncher.window.statusHelp')}>
                    {t('onsiteLauncher.window.status')}
                </Check>
                {c.status_hours ? (
                    <p className="igr:text-caption igr:text-muted-foreground">
                        {hours.saved ? t('onsiteLauncher.window.hours', { schedule }) : t('onsiteLauncher.window.hoursDefault', { schedule })}{' '}
                        <Link to={`/w/${workspace.id}/ajustes#horario`} className="igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline">
                            {t('onsiteLauncher.window.changeHours')}
                        </Link>
                    </p>
                ) : null}
            </Section>
        </>
    );
}

/** Textos: la bienvenida, las preguntas sugeridas, fuera de horario y las tarjetas (vacío, el de siempre). */
function TextsPart({ c, s, store, options, update }: { c: WidgetContent; s: Settings; store: boolean; options: OnsiteOptions | undefined; update: Update }) {
    const { t } = useTranslation();
    const ideas = t(`onsite.editor.webChat.ideas.${store ? 'store' : 'services'}`, { returnObjects: true }) as string[];
    const suggestions = s.suggestions;
    const setSuggestions = (list: string[]) => update({ content: { suggestions: list.slice(0, CHAT_SUGGESTIONS.max) } });
    const full = suggestions.length >= CHAT_SUGGESTIONS.max;
    const fresh = ideas.filter((idea) => !suggestions.some((q) => q.trim().toLowerCase() === idea.toLowerCase()));
    const when = t('onsite.waButton.tomorrowAt', { hour: shortHour(waHours(options?.wa_button).start) });
    const offline = (c.offline_text?.trim() || WA_DEFAULTS.closed_text).split('{cuando}').join(when);
    return (
        <>
            <Section title={t('onsiteLauncher.texts.start')}>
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
                <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                    <Field label={t('onsite.editor.webChat.placeholder')}>
                        {(id) => <Input id={id} value={c.placeholder ?? ''} maxLength={60} onChange={(e) => update({ content: { placeholder: e.target.value } })} />}
                    </Field>
                    <Field label={t('onsiteLauncher.texts.offline')} help={c.status_hours ? t('onsiteLauncher.texts.offlineHelp', { when: '{cuando}', sample: offline }) : t('onsiteLauncher.texts.offlineOff')}>
                        {(id) => <Input id={id} value={c.offline_text ?? ''} placeholder={WA_DEFAULTS.closed_text} maxLength={80} onChange={(e) => update({ content: { offline_text: e.target.value } })} />}
                    </Field>
                </div>

                <fieldset className="igr:space-y-2">
                    <legend className="igr:text-support igr:font-medium">{t('onsite.editor.webChat.suggestions')}</legend>
                    <p className="igr:text-caption igr:text-muted-foreground">{t('onsite.editor.webChat.suggestionsHelp', { count: CHAT_SUGGESTIONS.max })}</p>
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
                    {fresh.length > 0 ? (
                        <div className="igr:rounded-lg igr:bg-muted/60 igr:p-3">
                            <p className="igr:mb-2 igr:flex igr:items-center igr:gap-1.5 igr:text-caption igr:font-medium igr:text-muted-foreground">
                                <Lightbulb className="igr:size-3.5" aria-hidden />
                                {t('onsite.editor.webChat.ideasTitle')}
                            </p>
                            <div className="igr:flex igr:flex-wrap igr:gap-1.5">
                                {fresh.map((idea) => (
                                    <button
                                        key={idea}
                                        type="button"
                                        disabled={full}
                                        onClick={() => setSuggestions([...suggestions.filter((q) => q.trim() !== ''), idea])}
                                        className="igr:inline-flex igr:items-center igr:gap-1 igr:rounded-full igr:border igr:bg-card igr:px-2.5 igr:py-1 igr:text-caption igr:hover:bg-accent igr:disabled:opacity-50"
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

            <Section title={t('onsiteLauncher.texts.cards')} description={t('onsiteLauncher.texts.cardsHelp')}>
                <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                    {CARD_TEXTS.map(([key, max, fallback]) => (
                        <Field key={key} label={t(`onsiteLauncher.texts.${CARD_LABEL[key]}`)}>
                            {(id) => <Input id={id} value={c[key] ?? ''} placeholder={t(`onsite.preview.chat.${fallback}`)} maxLength={max} onChange={(e) => update({ content: { [key]: e.target.value } })} />}
                        </Field>
                    ))}
                </div>
            </Section>
        </>
    );
}

/** Comportamiento: cuándo aparece, abrir solo, dónde sale, la posición por dispositivo y la conversación. */
function BehaviorPart({
    draft,
    c,
    s,
    l,
    options,
    update,
    onDraft,
}: {
    draft: WidgetDraft;
    c: WidgetContent;
    s: Settings;
    l: Launcher;
    options: OnsiteOptions | undefined;
    update: Update;
    onDraft: (d: WidgetDraft) => void;
}) {
    const { t } = useTranslation();
    const setDesign = (design: Partial<WidgetDesign>) => update({ design });
    const targeting = draft.targeting;
    const setPages = (patch: Partial<WidgetDraft['targeting']['pages']>) => onDraft({ ...draft, targeting: { ...targeting, pages: { ...targeting.pages, ...patch } } });
    return (
        <>
            <Section title={t('onsiteLauncher.behavior.timing')}>
                <RuleField
                    label={t('onsiteLauncher.behavior.appear')}
                    mode={l.appear}
                    value={l.appearAfter}
                    options={(['load', 'time', 'scroll'] as const).map((v) => ({ value: v, label: t(`onsiteLauncher.behavior.appearOptions.${v}`) }))}
                    secondsLabel={t('onsiteLauncher.behavior.seconds')}
                    percentLabel={t('onsiteLauncher.behavior.percent')}
                    onChange={(appear, appear_after) => setDesign({ appear, appear_after })}
                />
                <RuleField
                    label={t('onsiteLauncher.behavior.autoOpen')}
                    help={t('onsiteLauncher.behavior.autoOpenHelp')}
                    mode={l.autoOpen}
                    value={l.autoOpenAfter}
                    options={(['off', 'time', 'scroll'] as const).map((v) => ({ value: v, label: t(`onsiteLauncher.behavior.autoOpenOptions.${v}`) }))}
                    secondsLabel={t('onsiteLauncher.behavior.secondsOpen')}
                    percentLabel={t('onsiteLauncher.behavior.percentOpen')}
                    onChange={(auto_open, auto_open_after) => setDesign({ auto_open, auto_open_after })}
                />
            </Section>

            <Section title={t('onsiteLauncher.behavior.where')}>
                <Choice
                    label={t('onsiteLauncher.behavior.devices')}
                    value={deviceChoice(targeting.devices)}
                    onChange={(choice) => onDraft({ ...draft, targeting: { ...targeting, devices: devicesFor(choice) } })}
                    options={(['all', 'desktop', 'mobile'] as const).map((v) => ({ value: v, label: t(`onsiteLauncher.behavior.deviceOptions.${v}`) }))}
                />
                <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                    <Field label={t('onsite.targeting.pages.include')} help={t('onsite.targeting.pages.patternHelp')}>
                        {(id) => <Textarea id={id} rows={2} defaultValue={targeting.pages.include.join('\n')} placeholder="/tienda/*" onBlur={(e) => setPages({ include: linesToList(e.target.value).slice(0, 50) })} />}
                    </Field>
                    <Field label={t('onsite.targeting.pages.exclude')}>
                        {(id) => <Textarea id={id} rows={2} defaultValue={targeting.pages.exclude.join('\n')} placeholder="/mi-cuenta*" onBlur={(e) => setPages({ exclude: linesToList(e.target.value).slice(0, 50) })} />}
                    </Field>
                </div>
            </Section>

            <Section title={t('onsiteLauncher.behavior.position')} description={t('onsite.editor.webChat.offsetHelp')}>
                <PlacementFields s={l} side={s.position} onChange={setDesign} />
            </Section>

            <Section title={t('onsite.editor.webChat.during')} description={t('onsite.editor.webChat.duringHelp')}>
                <fieldset className="igr:space-y-2">
                    <legend className="igr:text-support igr:font-medium">{t('onsite.editor.webChat.contact')}</legend>
                    <p className="igr:text-caption igr:text-muted-foreground">{t('onsite.editor.webChat.contactHelp')}</p>
                    <div className="igr:grid igr:gap-2 igr:lg:grid-cols-3">
                        {CONTACT_MODES.map((m) => (
                            <label
                                key={m}
                                className={cn(
                                    'igr:flex igr:cursor-pointer igr:items-start igr:gap-2 igr:rounded-lg igr:border igr:p-3 igr:text-support igr:transition-colors',
                                    s.contact === m ? 'igr:border-primary/50 igr:bg-brand-soft/60' : 'igr:hover:bg-accent/60',
                                )}
                            >
                                <input type="radio" name="web-chat-contact" className="igr:mt-0.5" checked={s.contact === m} onChange={() => update({ content: { contact: m } })} />
                                <span>
                                    <span className="igr:block igr:font-medium">{t(`onsite.editor.webChat.contactModes.${m}.title`)}</span>
                                    <span className="igr:block igr:text-caption igr:text-muted-foreground">{t(`onsite.editor.webChat.contactModes.${m}.help`)}</span>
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
        </>
    );
}
