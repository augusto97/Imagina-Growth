import { ExternalLink, ImagePlus, Monitor, QrCode, Smartphone, Trash2 } from 'lucide-react';
import { useEffect, useId, useMemo, useRef, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Card, CardHeading } from '@/components/ui/card';
import { CopyButton } from '@/components/ui/copy-field';
import { DeviceFrame, type PreviewDevice } from '@/components/ui/device-frame';
import { Field } from '@/components/ui/field';
import { InlineFold } from '@/components/ui/fold';
import { Checkbox, Input, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { PagePreviewFrame } from '@/components/ui/page-preview';
import { SegmentedControl } from '@/components/ui/segmented';
import { Switch } from '@/components/ui/switch';
import { TOUCH_ICON, TOUCH_TALL } from '@/components/ui/touch';
import { useDebounced } from '@/hooks/useDebounced';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { websCan } from '@/lib/webs';
import { toast } from '@/stores/toast';
import { errorMessage } from '@/features/contacts/errors';
import { SaveBar } from '@/components/SaveBar';
import { useAgendaMutations } from './api';
import { NoticeSetupCard } from './NoticeSetupCard';
import { onPublicPage, pageOpens, usesPersonalLinks } from './rules';
import { pageSettingsPayload, emailMode, withEmailMode, type EmailMode } from './pageModel';
import type { BookingOverview, BookingSettings, PageImages } from './types';

const CHANNELS = ['whatsapp', 'email', 'sms'] as const;
const TEMPLATES = ['confirmation', 'reminder', 'rescheduled', 'cancelled'] as const;
const COLORS = { blue: '#2563eb', indigo: '#4f46e5', purple: '#7c3aed', pink: '#db2777', red: '#e11d48', orange: '#ea580c', green: '#16a34a', teal: '#0d9488', night: '#0f172a' } as const;
const HEX = /^#[0-9a-fA-F]{6}$/;

/**
 * La página de reservas (0.59.0): a la izquierda todo lo que se personaliza (enlace, marca, textos, qué se muestra, qué
 * datos se piden, qué pasa después y los avisos); a la derecha la vista previa en vivo con los cambios sin guardar
 * (`POST bookings/page-preview`), en celular o computador y en el paso de reservar o en la confirmación. Va por temas, una tarjeta
 * cada uno, y con cambios «Guardar» se queda a la vista en toda la página (0.84.0, `SaveBar`).
 */
export function PageTab({ data, onServices }: { data: BookingOverview; onServices: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { saveSettings } = useAgendaMutations(workspace.id);
    const [form, setForm] = useState<BookingSettings>(data.settings);
    const [saved, setSaved] = useState<BookingSettings>(data.settings);
    const set = <K extends keyof BookingSettings>(k: K, v: BookingSettings[K]) => setForm((f) => ({ ...f, [k]: v }));
    const payload = useMemo(() => pageSettingsPayload(form), [form]);
    const disabled = !data.can_manage;
    const id = useId();
    // Solo lo que sale en la página pública (0.79.0).
    const firstSlug = data.services.find(onPublicPage)?.slug;
    // Sin nada que agendar, la página no abre: en lugar del enlace y la vista previa, el camino a crear un servicio (0.81.0).
    const opens = pageOpens(data.services);
    const askUrl = usesPersonalLinks(data.services) ? `${data.page_url}/mi-enlace` : null;
    const shortcode = firstSlug ? `[igr_booking service="${firstSlug}"]` : '[igr_booking]';
    const redirectInvalid = (form.redirect_url ?? '').trim() !== '' && !/^https:\/\/\S+\.\S+/.test((form.redirect_url ?? '').trim());
    const colorInvalid = form.color !== null && form.color !== '' && !HEX.test(form.color);
    // Lo mal escrito también es un cambio: al guardar se dice en su campo.
    const dirty = redirectInvalid || colorInvalid || JSON.stringify(payload) !== JSON.stringify(pageSettingsPayload(saved));
    const [tried, setTried] = useState(false);

    const save = () => {
        setTried(redirectInvalid || colorInvalid);
        if (redirectInvalid || colorInvalid) return;
        saveSettings.mutate(payload, {
            onSuccess: (res) => {
                toast.success(t('agenda.page.saved'));
                setForm(res.settings);
                setSaved(res.settings);
            },
            onError: (e) => toast.error(errorMessage(e, t)),
        });
    };

    useUnsaved(dirty, save, { within: ['pestana'] });

    // «Pedir el correo siempre» desde «Así avisamos» (lote 0.4.0): sin WhatsApp, el correo es la única forma de avisar.
    const requireEmail = () => {
        setForm((f) => ({ ...f, require_email: true, ask_email: true }));
        saveSettings.mutate(
            { require_email: true, ask_email: true },
            {
                onSuccess: (res) => {
                    toast.success(t('notices.setup.requireEmailSaved'));
                    setSaved(res.settings);
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    };
    const chooseTemplate = () => {
        const el = document.getElementById('igr-booking-templates');
        if (el instanceof HTMLDetailsElement) el.open = true;
        el?.scrollIntoView({ behavior: 'smooth', block: 'start' });
        el?.querySelector('input')?.focus();
    };

    return (
        <div className={cn(dirty && 'igr:[&_button]:scroll-mb-24 igr:[&_input]:scroll-mb-24 igr:[&_textarea]:scroll-mb-24')}>
            <div className="igr:grid igr:items-start igr:gap-5 igr:xl:grid-cols-[minmax(0,1fr)_23rem]">
                <div className="igr:min-w-0 igr:space-y-4">
                    <Group title={t('agenda.page.groups.link')}>
                        <Switch checked={form.enabled} disabled={disabled} onCheckedChange={(v) => set('enabled', v)} label={t('agenda.page.enabled')} description={t('agenda.page.enabledHelp')} />
                        {opens ? (
                            <>
                                <div className="igr:flex igr:items-center igr:gap-1.5">
                                    <LinkInput value={data.page_url} label={t('agenda.page.link')} />
                                    <Button variant="outline" size="icon" className="igr:shrink-0" asChild>
                                        <a href={data.page_url} target="_blank" rel="noreferrer" aria-label={t('agenda.openPage')}>
                                            <ExternalLink />
                                        </a>
                                    </Button>
                                </div>
                                {askUrl !== null ? (
                                    <div className="igr:space-y-1.5">
                                        <p className="igr:text-support igr:font-medium">{t('agenda.rules.ask.title')}</p>
                                        <div className="igr:flex igr:items-center igr:gap-1.5">
                                            <LinkInput value={askUrl} label={t('agenda.rules.ask.title')} />
                                        </div>
                                        <p className="igr:text-caption igr:text-muted-foreground">{t('agenda.rules.ask.help')}</p>
                                    </div>
                                ) : null}
                                <InlineFold
                                    label={
                                        <span className="igr:inline-flex igr:items-center igr:gap-1.5 igr:text-muted-foreground igr:hover:text-foreground">
                                            <QrCode className="igr:size-3.5" aria-hidden />
                                            {t('agenda.page.moreShare')}
                                        </span>
                                    }
                                >
                                    <div className="igr:mt-3 igr:grid igr:gap-4 igr:sm:grid-cols-[auto_minmax(0,1fr)]">
                                        <div className="igr:flex igr:items-center igr:gap-3">
                                            <img src={data.page_qr} alt={t('agenda.page.qr')} className="igr:size-24 igr:rounded-md igr:border igr:bg-white igr:p-1" />
                                            <Button variant="link" size="sm" className="igr:px-0" asChild>
                                                <a href={data.page_qr} download="reservas-qr.svg">
                                                    {t('agenda.page.downloadQr')}
                                                </a>
                                            </Button>
                                        </div>
                                        <div className="igr:min-w-0 igr:space-y-1">
                                            {/* El código corto es del plugin (0.95.0): en otra web, el enlace de arriba en un botón. */}
                                            {websCan(workspace, 'commands') ? (
                                                <>
                                                    <p className="igr:font-medium">{t('agenda.page.onSite')}</p>
                                                    <p className="igr:text-caption igr:text-muted-foreground">{t('agenda.page.onSiteHelp')}</p>
                                                    <div className="igr:flex igr:items-center igr:gap-1.5">
                                                        <code className="igr:min-w-0 igr:flex-1 igr:truncate igr:rounded igr:bg-muted igr:px-2 igr:py-1.5 igr:text-caption">{shortcode}</code>
                                                        <CopyButton value={shortcode} variant="ghost" size="icon" className="igr:size-8 igr:shrink-0" />
                                                    </div>
                                                </>
                                            ) : (
                                                <p className="igr:text-caption igr:text-muted-foreground">{t('agenda.page.onOtherSite')}</p>
                                            )}
                                            <p className="igr:text-caption igr:text-muted-foreground">{t('agenda.page.domainHelp')}</p>
                                        </div>
                                    </div>
                                </InlineFold>
                            </>
                        ) : (
                            <div className="igr:space-y-2 igr:text-support">
                                <p>{t(data.services.length === 0 ? 'agenda.page.noServices' : 'agenda.page.noneOnPage')}</p>
                                {data.can_manage ? (
                                    <Button size="sm" variant="outline" onClick={onServices}>
                                        {t(data.services.length === 0 ? 'agenda.setup.cta' : 'agenda.page.seeServices')}
                                    </Button>
                                ) : null}
                            </div>
                        )}
                    </Group>

                    <Group title={t('agenda.page.groups.brand')}>
                        <fieldset>
                            <legend className="igr:mb-1.5 igr:text-support igr:font-medium">{t('agenda.page.color')}</legend>
                            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                                <button
                                    type="button"
                                    aria-pressed={form.color === null}
                                    disabled={disabled}
                                    onClick={() => set('color', null)}
                                    className={cn(
                                        'igr:h-7 igr:rounded-full igr:border igr:px-2.5 igr:text-caption igr:font-medium igr:whitespace-nowrap',
                                        TOUCH_TALL,
                                        form.color === null ? 'igr:border-primary/50 igr:bg-brand-soft igr:text-brand-soft-foreground' : 'igr:text-muted-foreground igr:hover:bg-accent',
                                    )}
                                >
                                    {t('agenda.page.colorBrand')}
                                </button>
                                {Object.entries(COLORS).map(([name, value]) => (
                                    <button
                                        key={value}
                                        type="button"
                                        aria-pressed={form.color?.toLowerCase() === value}
                                        aria-label={t(`agenda.page.colors.${name}`)}
                                        disabled={disabled}
                                        onClick={() => set('color', value)}
                                        className={cn(
                                            'igr:size-7 igr:rounded-full igr:border igr:border-black/10 igr:ring-offset-2 igr:ring-offset-card igr:dark:border-white/25 igr:focus-visible:outline-none igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                                            TOUCH_ICON,
                                            form.color?.toLowerCase() === value ? 'igr:ring-2 igr:ring-foreground/70' : '',
                                        )}
                                        style={{ background: value }}
                                    />
                                ))}
                                <label
                                    className={cn('igr:relative igr:size-7 igr:cursor-pointer igr:overflow-hidden igr:rounded-full igr:border igr:bg-[conic-gradient(red,yellow,lime,cyan,blue,magenta,red)] igr:has-focus-visible:ring-2 igr:has-focus-visible:ring-ring', TOUCH_ICON)}
                                    title={t('agenda.page.colorCustom')}
                                >
                                    <span className="igr:sr-only">{t('agenda.page.colorCustom')}</span>
                                    <input
                                        type="color"
                                        className="igr:absolute igr:inset-0 igr:size-full igr:cursor-pointer igr:opacity-0"
                                        value={form.color && HEX.test(form.color) ? form.color : '#2563eb'}
                                        disabled={disabled}
                                        onChange={(e) => set('color', e.target.value)}
                                    />
                                </label>
                                <Input
                                    id={`${id}-color`}
                                    aria-label={t('agenda.page.colorHex')}
                                    className="igr:h-7 igr:w-24 igr:font-mono igr:text-caption"
                                    maxLength={7}
                                    value={form.color ?? ''}
                                    placeholder="#2563eb"
                                    disabled={disabled}
                                    onChange={(e) => set('color', e.target.value || null)}
                                />
                            </div>
                            <FieldError htmlFor={`${id}-color`} className="igr:mt-1.5" message={tried && colorInvalid ? t('agenda.page.colorInvalid') : undefined} />
                        </fieldset>
                        {data.images_supported ? (
                            <div className="igr:grid igr:gap-4 igr:sm:grid-cols-2">
                                <ImageField kind="logo" url={data.images.logo} disabled={disabled} />
                                <ImageField kind="cover" url={data.images.cover} disabled={disabled} />
                            </div>
                        ) : null}
                    </Group>

                    <Group title={t('agenda.page.groups.texts')}>
                        <Field label={t('agenda.page.pageTitle')}>
                            {(field) => (
                                <Input
                                    {...field}
                                    value={form.page_title ?? ''}
                                    maxLength={120}
                                    disabled={disabled}
                                    placeholder={t('agenda.page.pageTitlePlaceholder')}
                                    onChange={(e) => set('page_title', e.target.value)}
                                />
                            )}
                        </Field>
                        <Field label={t('agenda.page.intro')}>
                            {(field) => <Textarea {...field} rows={2} value={form.intro ?? ''} maxLength={600} disabled={disabled} onChange={(e) => set('intro', e.target.value)} />}
                        </Field>
                        <Field label={t('agenda.page.policy')} hint={t('agenda.page.policyHint')}>
                            {(field) => (
                                <Textarea
                                    {...field}
                                    rows={2}
                                    value={form.policy ?? ''}
                                    maxLength={1000}
                                    disabled={disabled}
                                    placeholder={t('agenda.page.policyPlaceholder')}
                                    onChange={(e) => set('policy', e.target.value)}
                                />
                            )}
                        </Field>
                    </Group>

                    <Group title={t('agenda.page.groups.fields')}>
                        <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                            <Switch size="sm" checked={form.show_price} disabled={disabled} onCheckedChange={(v) => set('show_price', v)} label={t('agenda.page.showPrice')} />
                            <Switch size="sm" checked={form.show_duration} disabled={disabled} onCheckedChange={(v) => set('show_duration', v)} label={t('agenda.page.showDuration')} />
                            <Switch size="sm" checked={form.require_phone} disabled={disabled} onCheckedChange={(v) => set('require_phone', v)} label={t('agenda.page.requirePhone')} />
                            <Switch size="sm" checked={form.ask_notes} disabled={disabled} onCheckedChange={(v) => set('ask_notes', v)} label={t('agenda.page.askNotes')} />
                        </div>
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1.5">
                            <span className="igr:text-support igr:font-medium">{t('agenda.page.email')}</span>
                            <SegmentedControl<EmailMode>
                                size="sm"
                                label={t('agenda.page.email')}
                                value={emailMode(form)}
                                onChange={(mode) => !disabled && setForm((f) => withEmailMode(f, mode))}
                                options={(['off', 'optional', 'required'] as const).map((m) => ({ value: m, label: t(`agenda.page.emailModes.${m}`) }))}
                            />
                        </div>
                        {form.ask_notes ? (
                            <Field label={t('agenda.page.notesLabel')}>
                                {(field) => (
                                    <Input
                                        {...field}
                                        value={form.notes_label ?? ''}
                                        maxLength={120}
                                        disabled={disabled}
                                        placeholder={t('agenda.page.notesLabelPlaceholder')}
                                        onChange={(e) => set('notes_label', e.target.value)}
                                    />
                                )}
                            </Field>
                        ) : null}
                        <fieldset>
                            <legend className="igr:text-support igr:font-medium">{t('agenda.page.consents')}</legend>
                            <p className="igr:text-caption igr:text-muted-foreground">{t('agenda.page.consentsHelp')}</p>
                            <div className="igr:mt-1.5 igr:flex igr:flex-wrap igr:gap-x-4">
                                {CHANNELS.map((c) => (
                                    <label key={c} className={cn('igr:flex igr:items-center igr:gap-2 igr:text-support', TOUCH_TALL)}>
                                        <Checkbox
                                            checked={form.consent_channels.includes(c)}
                                            disabled={disabled}
                                            onChange={(e) => set('consent_channels', e.target.checked ? [...form.consent_channels, c] : form.consent_channels.filter((x) => x !== c))}
                                        />
                                        {t(`agenda.channel.${c}`)}
                                    </label>
                                ))}
                            </div>
                        </fieldset>
                        <p className="igr:text-caption igr:text-muted-foreground">{t('agenda.page.questionsHint')}</p>
                    </Group>

                    <Group title={t('agenda.page.groups.after')}>
                        <Field label={t('agenda.page.successMessage')} hint={t('agenda.page.successMessageHint')}>
                            {(field) => (
                                <Textarea
                                    {...field}
                                    rows={2}
                                    value={form.success_message ?? ''}
                                    maxLength={300}
                                    disabled={disabled}
                                    placeholder={t('agenda.page.successMessagePlaceholder')}
                                    onChange={(e) => set('success_message', e.target.value)}
                                />
                            )}
                        </Field>
                        <Field label={t('agenda.page.redirect')} optional hint={t('agenda.page.redirectHint')} error={tried && redirectInvalid ? t('agenda.page.redirectInvalid') : undefined}>
                            {(field) => (
                                <Input {...field} type="url" inputMode="url" value={form.redirect_url ?? ''} maxLength={500} disabled={disabled} placeholder="https://" onChange={(e) => set('redirect_url', e.target.value)} />
                            )}
                        </Field>
                    </Group>

                    <Group title={t('agenda.page.groups.notices')}>
                        <fieldset>
                            <legend className="igr:text-support igr:font-medium">{t('agenda.page.reminders')}</legend>
                            <p className="igr:text-caption igr:text-muted-foreground">{t('agenda.page.remindersHelp')}</p>
                            <div className="igr:mt-1.5 igr:flex igr:flex-wrap igr:items-center igr:gap-3">
                                {[0, 1].map((i) => (
                                    <span key={i} className="igr:flex igr:items-center igr:gap-1.5 igr:text-support">
                                        <Input
                                            type="number"
                                            min={1}
                                            max={72}
                                            className="igr:h-8 igr:w-16"
                                            value={form.reminder_hours[i] ?? ''}
                                            disabled={disabled}
                                            aria-label={t('agenda.page.reminderN', { n: i + 1 })}
                                            onChange={(e) => {
                                                const next = [...form.reminder_hours];
                                                next[i] = Number(e.target.value);
                                                set(
                                                    'reminder_hours',
                                                    next.filter((h) => h > 0),
                                                );
                                            }}
                                        />
                                        <span className="igr:text-muted-foreground">{t('agenda.page.hoursBefore')}</span>
                                    </span>
                                ))}
                            </div>
                        </fieldset>
                        <Switch checked={form.auto_no_show} disabled={disabled} onCheckedChange={(v) => set('auto_no_show', v)} label={t('agenda.page.autoNoShow')} description={t('agenda.page.autoNoShowHelp')} />
                        <InlineFold id="igr-booking-templates" className="igr:scroll-mt-6" label={<span className="igr:font-medium igr:text-muted-foreground igr:hover:text-foreground">{t('agenda.page.waTemplates')}</span>}>
                            <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">{t('agenda.page.waTemplatesHelp')}</p>
                            <div className="igr:mt-2 igr:grid igr:gap-2 igr:sm:grid-cols-2">
                                {TEMPLATES.map((k) => (
                                    <div key={k} className="igr:space-y-1">
                                        <Label htmlFor={`${id}-tpl-${k}`} className="igr:text-caption">
                                            {t(`agenda.page.tpl.${k}`)}
                                        </Label>
                                        <Input
                                            id={`${id}-tpl-${k}`}
                                            className="igr:h-8"
                                            value={form.whatsapp_templates[k] ?? ''}
                                            placeholder="tpl_…"
                                            disabled={disabled}
                                            onChange={(e) => set('whatsapp_templates', { ...form.whatsapp_templates, [k]: e.target.value.trim() === '' ? null : e.target.value.trim() })}
                                        />
                                    </div>
                                ))}
                            </div>
                        </InlineFold>
                    </Group>

                    <NoticeSetupCard onRequireEmail={requireEmail} onChooseTemplate={chooseTemplate} saving={saveSettings.isPending} />
                </div>
                {opens ? <LivePreview data={data} payload={payload} canPreview={data.can_manage} /> : null}
            </div>
            {data.can_manage ? (
                // Al ancho del formulario: la vista previa de al lado queda libre.
                <SaveBar
                    dirty={dirty}
                    className="igr:xl:mr-97"
                    saving={saveSettings.isPending}
                    onSave={save}
                    onDiscard={() => {
                        setForm(saved);
                        setTried(false);
                    }}
                />
            ) : null}
        </div>
    );
}

function Group({ title, children }: { title: string; children: ReactNode }) {
    return (
        <Card>
            <CardHeading title={title} className="igr:pb-0 igr:sm:pb-0" />
            <div className="igr:space-y-4 igr:p-4 igr:pt-3 igr:sm:p-5 igr:sm:pt-3">{children}</div>
        </Card>
    );
}

/** Una dirección para copiar: al tocarla queda elegida completa. */
function LinkInput({ value, label }: { value: string; label: string }) {
    return (
        <>
            <Input readOnly value={value} aria-label={label} onFocus={(e) => e.target.select()} className="igr:min-w-0 igr:flex-1 igr:font-mono igr:text-caption" />
            <CopyButton value={value} variant="outline" size="icon" className="igr:shrink-0" />
        </>
    );
}

/** El logo o la portada: se suben al elegir el archivo (JPG, PNG o WebP; el servidor los reduce) y se quitan con un toque. */
function ImageField({ kind, url, disabled }: { kind: keyof PageImages; url: string | null; disabled: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { uploadImage, deleteImage } = useAgendaMutations(workspace.id);
    const input = useRef<HTMLInputElement>(null);
    const busy = (uploadImage.isPending && uploadImage.variables.kind === kind) || (deleteImage.isPending && deleteImage.variables === kind);
    return (
        <div className="igr:space-y-1.5">
            <p className="igr:text-support igr:font-medium">{t(`agenda.page.images.${kind}`)}</p>
            <div className="igr:flex igr:items-center igr:gap-2.5">
                <button
                    type="button"
                    disabled={disabled || busy}
                    onClick={() => input.current?.click()}
                    className={cn(
                        'igr:grid igr:shrink-0 igr:place-items-center igr:overflow-hidden igr:rounded-lg igr:border igr:border-dashed igr:bg-muted/40 igr:text-muted-foreground igr:transition-colors igr:hover:bg-accent',
                        kind === 'logo' ? 'igr:size-14' : 'igr:h-14 igr:w-24',
                    )}
                    aria-label={t(url ? 'agenda.page.images.replace' : 'agenda.page.images.upload', { what: t(`agenda.page.images.${kind}`) })}
                >
                    {url ? <img src={url} alt="" className={cn('igr:size-full', kind === 'logo' ? 'igr:object-contain igr:p-1' : 'igr:object-cover')} /> : <ImagePlus className="igr:size-5" aria-hidden />}
                </button>
                <div className="igr:min-w-0 igr:space-y-0.5">
                    <p className="igr:text-caption igr:text-muted-foreground">{t(`agenda.page.images.${kind}Hint`)}</p>
                    {url && !disabled ? (
                        <Button
                            variant="ghost"
                            size="sm"
                            className="igr:-ml-2 igr:h-7"
                            loading={deleteImage.isPending && deleteImage.variables === kind}
                            onClick={() => deleteImage.mutate(kind, { onError: (e) => toast.error(errorMessage(e, t)) })}
                        >
                            <Trash2 />
                            {t('agenda.page.images.remove')}
                        </Button>
                    ) : null}
                </div>
            </div>
            <input
                ref={input}
                type="file"
                accept="image/png,image/jpeg,image/webp"
                className="igr:hidden"
                onChange={(e) => {
                    const file = e.target.files?.[0];
                    e.target.value = '';
                    if (!file) return;
                    uploadImage.mutate({ kind, file }, { onSuccess: () => toast.success(t('agenda.page.images.saved')), onError: (err) => toast.error(errorMessage(err, t)) });
                }}
            />
        </div>
    );
}

/**
 * La vista previa en vivo: con cada cambio (y tras una pausa corta) pide una vista con los ajustes sin guardar y la
 * pinta en el marco del celular o del computador. No deja agendar: el marco no corre scripts ni envía formularios.
 */
function LivePreview({ data, payload, canPreview }: { data: BookingOverview; payload: Partial<BookingSettings>; canPreview: boolean }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { preview } = useAgendaMutations(workspace.id);
    const [device, setDevice] = useState<PreviewDevice>('mobile');
    const [step, setStep] = useState<'book' | 'done'>('book');
    const [url, setUrl] = useState<string | null>(null);
    const key = JSON.stringify(payload);
    const debounced = useDebounced(key, 700);
    const images = `${data.images.logo ?? ''}|${data.images.cover ?? ''}`;
    const mutate = preview.mutate;

    useEffect(() => {
        if (!canPreview) return;
        mutate(JSON.parse(debounced) as Partial<BookingSettings>, { onSuccess: (res) => setUrl(res.url) });
    }, [debounced, images, canPreview, mutate]);

    const base = canPreview ? url : data.preview_url;
    const src = base === null ? null : step === 'done' && canPreview ? `${base}${base.includes('?') ? '&' : '?'}paso=confirmacion` : base;
    const height = device === 'mobile' ? 600 : 520;
    return (
        <aside className="igr:min-w-0 igr:space-y-3 igr:xl:sticky igr:xl:top-4" aria-label={t('agenda.page.preview')}>
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                <h2 className="igr:mr-auto igr:text-body igr:font-semibold">{t('agenda.page.preview')}</h2>
                {canPreview ? (
                    <SegmentedControl
                        size="sm"
                        label={t('agenda.page.previewStep')}
                        value={step}
                        onChange={setStep}
                        options={[
                            { value: 'book', label: t('agenda.page.steps.book') },
                            { value: 'done', label: t('agenda.page.steps.done') },
                        ]}
                    />
                ) : null}
                <SegmentedControl
                    size="sm"
                    iconOnly
                    label={t('agenda.page.previewDevice')}
                    value={device}
                    onChange={setDevice}
                    options={[
                        { value: 'mobile', label: t('agenda.page.mobile'), icon: Smartphone },
                        { value: 'desktop', label: t('agenda.page.desktop'), icon: Monitor },
                    ]}
                />
            </div>
            <DeviceFrame device={device} label={t('agenda.page.preview')} url={data.page_url.replace(/^https?:\/\//, '')} height={height}>
                {src === null ? (
                    <div className="igr:grid igr:place-items-center igr:bg-white" style={{ height }}>
                        <span className="igr:size-5 igr:animate-spin igr:rounded-full igr:border-2 igr:border-slate-300 igr:border-t-slate-600" aria-label={t('agenda.page.previewLoading')} />
                    </div>
                ) : (
                    <PagePreviewFrame key={src} device={device} title={t('agenda.page.preview')} src={src} height={height} sandbox="allow-same-origin" />
                )}
            </DeviceFrame>
            <p className="igr:text-caption igr:text-muted-foreground">{t(data.services.some(onPublicPage) ? 'agenda.page.previewHelp' : data.services.some((s) => s.active) ? 'agenda.rules.previewHidden' : 'agenda.page.previewEmpty')}</p>
        </aside>
    );
}
