import { lazy, Suspense, useCallback, useMemo } from 'react';
import { useTranslation } from 'react-i18next';
import { Callout } from '@/components/ui/callout';
import { Card } from '@/components/ui/card';
import { HelpTip } from '@/components/ui/help-tip';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useBusiness } from '@/features/contacts/business';
import { SuggestSubjectButton, SuggestVariantsButton } from '@/features/copilot/Suggest';
import { useDebounced } from '@/hooks/useDebounced';
import { PHONE_QUERY, useMedia } from '@/hooks/useMedia';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { useSubjectPreview } from '../api';
import { PREHEADER_MAX, SUBJECT_MAX, hasLiquid, insertAt, visibleLength } from '../content';
import type { Draft } from './draft';
import type { EmailCanvasHandle, EmailOutput } from './EmailCanvas';
import { VariablePicker } from './VariablePicker';

/*
 * El correo en el editor (0.62.0: compartido entre Plantillas y el paso «Tu mensaje» de las campañas): asunto y
 * preencabezado con sus variables y el lienzo de arrastrar y soltar, que se carga aparte.
 */

const EmailCanvas = lazy(() => import('./EmailCanvas'));

/** El alto del lienzo: casi toda la pantalla en el escritorio. */
const CANVAS_HEIGHT = 'igr:h-[900px] igr:md:h-[calc(100vh-208px)] igr:md:min-h-[600px]';

/** El campo por id: los componentes de UI compartidos no reenvían `ref`. */
function fieldById(id: string): HTMLInputElement | HTMLTextAreaElement | null {
    return document.getElementById(id) as HTMLInputElement | HTMLTextAreaElement | null;
}

/**
 * Una fila de la tarjeta de asunto y preencabezado (0.61.0): el nombre a la izquierda, el campo sin borde hasta pasar el
 * mouse, el conteo y el selector de variables que inserta en el cursor. Con variables, debajo cómo se verá.
 */
export function LiquidField({
    id,
    label,
    value,
    onChange,
    disabled,
    max,
    error,
    help,
    rendered,
    actions,
}: {
    id: string;
    label: string;
    value: string;
    onChange: (v: string) => void;
    disabled: boolean;
    max: number;
    error?: string | undefined;
    help?: string;
    /** El texto con los datos de ejemplo (0.59.0): se muestra debajo solo si el campo lleva variables. */
    rendered?: string | null | undefined;
    /** Botones al final de la fila (sugerir asuntos, variantes A/B). */
    actions?: React.ReactNode;
}) {
    const { t } = useTranslation();
    // Lo que ve quien recibe (sin las etiquetas de Liquid), la misma cuenta de la revisión.
    const length = visibleLength(value);
    return (
        <div className="igr:px-3 igr:py-2 igr:sm:px-4">
            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1 igr:md:flex-nowrap">
                <div className="igr:flex igr:w-full igr:shrink-0 igr:items-center igr:gap-1 igr:md:w-32">
                    <Label htmlFor={id} className="igr:text-[13px] igr:font-medium igr:text-muted-foreground">
                        {label}
                    </Label>
                    {help ? <HelpTip content={help} label={help} /> : null}
                </div>
                <Input
                    id={id}
                    value={value}
                    onChange={(e) => onChange(e.target.value)}
                    disabled={disabled}
                    aria-invalid={error ? true : undefined}
                    className="igr:h-9 igr:min-w-0 igr:flex-1 igr:border-transparent igr:bg-transparent igr:px-2 igr:shadow-none igr:hover:border-border igr:focus-visible:border-input igr:focus-visible:bg-card"
                />
                <span className={length > max ? 'igr:shrink-0 igr:text-xs igr:tabular-nums igr:text-warning' : 'igr:shrink-0 igr:text-xs igr:tabular-nums igr:text-muted-foreground'} aria-live="polite">
                    {t('templates.fields.chars', { n: length, max })}
                </span>
                <VariablePicker
                    size="icon"
                    disabled={disabled}
                    label={t('templates.variables.insertIn', { field: label })}
                    onPick={(expr) => {
                        const el = fieldById(id);
                        const r = insertAt(value, el?.selectionStart ?? value.length, el?.selectionEnd ?? value.length, expr);
                        onChange(r.value);
                        requestAnimationFrame(() => {
                            el?.focus();
                            el?.setSelectionRange(r.caret, r.caret);
                        });
                    }}
                />
                {actions ? <div className="igr:flex igr:shrink-0 igr:items-center igr:gap-1">{actions}</div> : null}
            </div>
            {rendered && hasLiquid(value) ? (
                <p className="igr:truncate igr:pt-1 igr:text-xs igr:text-muted-foreground igr:md:pl-[140px]" title={rendered}>
                    <span className="igr:font-medium igr:text-foreground">{t('templates.fields.looksLike')}</span> {rendered}
                </p>
            ) : null}
            <FieldError message={error} />
        </div>
    );
}

export type EmailDraft = Pick<Draft, 'subject' | 'preheader' | 'body_mjml' | 'editor_state' | 'category'>;

/** Asunto, preencabezado y lienzo. `canvasClassName` cambia el alto del lienzo. */
export function EmailEditor({
    draft,
    set,
    canEdit,
    canvas,
    errors,
    canvasClassName,
}: {
    draft: EmailDraft;
    set: (patch: Partial<Draft>) => void;
    canEdit: boolean;
    canvas: React.RefObject<EmailCanvasHandle | null>;
    errors: Record<string, string>;
    canvasClassName?: string;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { store, services } = useBusiness();
    // Sin datos del tipo de negocio todavía (null), se ofrecen todos los bloques.
    const business = useMemo(() => ({ store: store || !services, services: services || !store }), [store, services]);
    const phone = useMedia(PHONE_QUERY);
    const onChange = useCallback((out: EmailOutput) => set({ body_mjml: out.mjml, body_html: out.html, editor_state: out.state }), [set]);
    // «Crear con IA» con «Usar también el asunto y el preencabezado».
    const onSubjectLines = useCallback((lines: { subject: string; preheader: string }) => set(lines), [set]);
    const subject = useDebounced(draft.subject, 400);
    const preheader = useDebounced(draft.preheader, 400);
    const inbox = useSubjectPreview(workspace.id, subject, preheader);

    return (
        <div className="igr:space-y-3">
            {/* Asunto y preencabezado en una tarjeta fina, como la cabecera de un correo; la IA al final del asunto. */}
            <Card className="igr:divide-y igr:py-0.5">
                <LiquidField
                    id="tpl-subject"
                    label={t('templates.fields.subject')}
                    value={draft.subject}
                    onChange={(v) => set({ subject: v })}
                    disabled={!canEdit}
                    max={SUBJECT_MAX}
                    error={errors.subject}
                    rendered={inbox.data?.subject}
                    actions={
                        canEdit ? (
                            <>
                                <SuggestSubjectButton onPick={(subject, preheader) => set({ subject, preheader })} />
                                {draft.subject.trim() !== '' ? <SuggestVariantsButton text={draft.subject} kind="subject" onPick={(subject) => set({ subject })} /> : null}
                            </>
                        ) : null
                    }
                />
                <LiquidField
                    id="tpl-preheader"
                    label={t('templates.fields.preheaderShort')}
                    value={draft.preheader}
                    onChange={(v) => set({ preheader: v })}
                    disabled={!canEdit}
                    max={PREHEADER_MAX}
                    error={errors.preheader}
                    help={t('templates.fields.preheaderHelp')}
                    rendered={inbox.data?.preheader}
                />
            </Card>
            {phone ? <Callout tone="info" title={t('templates.editor.phoneTitle')}>{t('templates.editor.phoneHelp')}</Callout> : null}
            {/* El lienzo con su barra (Escritorio o Celular, variables, deshacer, contornos, código) y las pestañas a la derecha. */}
            <div className={cn(CANVAS_HEIGHT, canvasClassName)}>
                <Suspense fallback={<CanvasSkeleton />}>
                    <EmailCanvas
                        ref={canvas}
                        mjml={draft.body_mjml}
                        state={draft.editor_state}
                        readOnly={!canEdit}
                        business={business}
                        brand={workspace.brand_kit?.color ?? workspace.branding?.primary_color ?? null}
                        category={draft.category}
                        onSubjectLines={canEdit ? onSubjectLines : undefined}
                        onChange={onChange}
                    />
                </Suspense>
            </div>
            <FieldError message={errors.body_html} />
        </div>
    );
}

/** Mientras carga el editor: la barra, el correo al centro y el panel de la derecha, con su forma real. */
export function CanvasSkeleton() {
    return (
        <div className="igr:flex igr:h-full igr:flex-col igr:overflow-hidden igr:rounded-xl igr:border igr:bg-card" aria-hidden="true">
            <div className="igr:flex igr:h-12 igr:items-center igr:gap-2 igr:border-b igr:px-3">
                <Skeleton className="igr:h-8 igr:w-52" />
                <Skeleton className="igr:ml-auto igr:h-8 igr:w-24" />
                <Skeleton className="igr:size-8" />
            </div>
            <div className="igr:flex igr:min-h-0 igr:flex-1">
                <div className="igr:flex-1 igr:bg-muted igr:p-8">
                    <Skeleton className="igr:mx-auto igr:h-full igr:max-w-[600px] igr:bg-card" />
                </div>
                <div className="igr:hidden igr:w-[296px] igr:space-y-3 igr:border-l igr:p-3 igr:md:block igr:xl:w-[332px]">
                    <Skeleton className="igr:h-8" />
                    <div className="igr:grid igr:grid-cols-2 igr:gap-2">
                        {Array.from({ length: 8 }, (_, i) => (
                            <Skeleton key={i} className="igr:h-[88px]" />
                        ))}
                    </div>
                </div>
            </div>
        </div>
    );
}
