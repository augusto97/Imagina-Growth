import { useTranslation } from 'react-i18next';
import { Input, Select, Textarea } from '@/components/ui/input';
import { CHAT_COLOR, chatColor, chatProactive } from '../model';
import type { ChatProactive, OnsiteOptions, WidgetContent, WidgetDesign, WidgetDraft } from '../types';
import { Check, Field, MultiCheck, Section } from './fields';

interface Props {
    draft: WidgetDraft;
    variant: number;
    options: OnsiteOptions | undefined;
    onChange: (draft: WidgetDraft) => void;
}

/** Tipos de página donde puede salir el globo de «¿Te ayudo?» si las opciones del hub aún no llegan. */
const PAGE_TYPES = ['product', 'cart', 'category', 'home'];

/**
 * Editor del chat con tu agente (`web_chat`, docs/diseno/chat-web.md §3.5): textos, «Seguir por WhatsApp», la apertura
 * cuando duda y el color y la posición de la burbuja. No hay campos, cupón ni éxito: el chat pide los datos solo, y
 * tampoco variantes A/B.
 */
export function WebChatEditor({ draft, variant, options, onChange }: Props) {
    const { t } = useTranslation();
    const current = draft.variants[variant] ?? draft.variants[0];
    if (!current) return null;
    const update = (patch: { content?: Partial<WidgetContent>; design?: Partial<WidgetDesign> }) =>
        onChange({
            ...draft,
            variants: draft.variants.map((v, i) => (i === variant ? { ...v, content: { ...v.content, ...patch.content }, design: { ...v.design, ...patch.design } } : v)),
        });
    const c = current.content;
    const proactive = chatProactive(c);
    const setProactive = (patch: Partial<ChatProactive>) => update({ content: { proactive: { ...proactive, ...patch } } });
    // Nunca en el pago (§2): el globo no se ofrece ahí.
    const pageTypes = (options?.page_types ?? PAGE_TYPES).filter((p) => p !== 'checkout');
    const color = chatColor(current.design);

    return (
        <div className="igr:space-y-5">
            <Section title={t('onsite.editor.webChat.texts')} description={t('onsite.editor.webChat.textsHelp')}>
                <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                    <Field label={t('onsite.editor.webChat.title')}>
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
                <Check checked={c.whatsapp ?? false} onChange={(whatsapp) => update({ content: { whatsapp } })} help={t('onsite.editor.webChat.whatsappHelp')}>
                    {t('onsite.editor.webChat.whatsapp')}
                </Check>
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
                                {(id) => <Input id={id} type="number" min={5} max={600} value={proactive.delay} onChange={(e) => setProactive({ delay: Number(e.target.value) })} />}
                            </Field>
                        </div>
                        <Field label={t('onsite.editor.webChat.proactive.pages')} help={t('onsite.editor.webChat.proactive.pagesHelp')}>
                            {() => (
                                <MultiCheck values={pageTypes} selected={proactive.page_types} onChange={(page_types) => setProactive({ page_types })} label={(v) => t(`onsite.pageTypes.${v}`)} />
                            )}
                        </Field>
                    </>
                ) : null}
            </Section>

            <Section title={t('onsite.editor.design.title')}>
                <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                    <Field label={t('onsite.editor.webChat.color')} help={t('onsite.editor.webChat.colorHelp')}>
                        {(id) => (
                            <div className="igr:flex igr:items-center igr:gap-2">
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
                    <Field label={t('onsite.editor.design.position')}>
                        {(id) => (
                            <Select id={id} value={current.design.position === 'left' ? 'left' : 'right'} onChange={(e) => update({ design: { position: e.target.value } })}>
                                {(['right', 'left'] as const).map((p) => (
                                    <option key={p} value={p}>
                                        {t(`onsite.editor.design.positions.${p}`)}
                                    </option>
                                ))}
                            </Select>
                        )}
                    </Field>
                </div>
            </Section>
        </div>
    );
}
