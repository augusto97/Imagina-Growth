import { Inbox, Monitor, Pause, Pencil, Plus, QrCode, Rocket, Save, Trash2, Undo2 } from 'lucide-react';
import { useEffect, useId, useMemo, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useParams } from 'react-router';
import { useSites } from '@/api/queries';
import { StaleLine } from '@/components/StaleLine';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { ConfirmDialog } from '@/components/ui/confirm-dialog';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenuItem } from '@/components/ui/dropdown-menu';
import { Input, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { PageHeader } from '@/components/ui/misc';
import { MoneyInput } from '@/components/ui/money-input';
import { MoreMenu } from '@/components/ui/more-menu';
import { SegmentedControl } from '@/components/ui/segmented';
import { Skeleton } from '@/components/ui/skeleton';
import { LinkChip } from '@/features/capture/LinkChip';
import { QrShare } from '@/features/capture/QrShare';
import { errorMessage } from '@/features/contacts/errors';
import { EmbedCode } from '@/features/onsite/EmbedCode';
import { MissingOrError } from '@/features/onsite/Missing';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useCan, useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { dropUnsaved } from '@/lib/unsaved';
import { toast } from '@/stores/toast';
import { plusTax } from '@/lib/plusTax';
import { PlusTaxCheck } from '@/components/PlusTaxCheck';
import { quoteQrPaths, useCalculator, useCalculators, useQuoteMutations } from './api';
import { formatRange, momentFor, multiplierToPct, newField, pctToMultiplier, QUOTE_SECTIONS, sampleAnswers, type QuoteMoment, type QuoteSection } from './model';
import { EmojiInput } from './PricesEditor';
import { QuoteCopy } from './QuoteCopy';
import { QuotePagePreview } from './QuotePagePreview';
import { statusVariant } from './QuotesPage';
import type { Calculator, CalculatorStatus, Estimate, FieldType, QuoteCaptureSettings, QuoteCopyChannels, QuoteDefinition, QuoteField, QuoteOption } from './types';

/**
 * Editor de una calculadora (0.61.0, al nivel del editor del chat de la web): cabecera con el estado, el enlace (copiar y
 * abrir), el QR y Publicar; a la izquierda, las partes (Preguntas, Precios, Contacto y Dónde) en un control segmentado;
 * a la derecha, la página del cotizador como la ve el cliente, en las preguntas o en el resultado con el rango en la
 * moneda del negocio, calculado en el hub con lo que hay en pantalla.
 */
export function QuoteEditorPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { calculatorId = '' } = useParams();
    const calc = useCalculator(workspace.id, calculatorId);
    const list = useCalculators(workspace.id);
    const back = `/w/${workspace.id}/en-el-sitio/cotizador`;
    // La parte que se edita vive aquí: al guardar, el editor se vuelve a montar con lo guardado y sigue en la misma parte.
    const [section, setSection] = useState<QuoteSection>('questions');

    if (blockedByError(calc)) {
        return (
            <>
                <PageHeader title={t('quotes.title')} />
                <MissingOrError
                    error={calc.error}
                    onRetry={() => void calc.refetch()}
                    title={t('quotes.missing.title')}
                    description={t('quotes.missing.description')}
                    back={back}
                    backLabel={t('quotes.missing.back')}
                />
            </>
        );
    }
    if (calc.isPending || list.isPending) {
        return (
            <div className="igr:space-y-4" aria-busy>
                <Skeleton className="igr:h-4 igr:w-40" />
                <Skeleton className="igr:h-8 igr:w-72" />
                <div className="igr:grid igr:gap-6 igr:xl:grid-cols-2">
                    <Skeleton className="igr:h-[560px] igr:rounded-xl" />
                    <Skeleton className="igr:h-[560px] igr:rounded-xl igr:max-xl:hidden" />
                </div>
            </div>
        );
    }
    return (
        <>
            <StaleLine query={calc} />
            <Editor
                key={calc.data.id + (calc.data.updated_at ?? '')}
                calc={calc.data}
                canManage={list.data?.can_manage ?? false}
                sites={list.data?.sites ?? []}
                copy={list.data?.copy}
                currency={list.data?.currency ?? workspace.currency}
                back={back}
                section={section}
                onSection={setSection}
            />
        </>
    );
}

function Editor({
    calc,
    canManage,
    sites,
    copy,
    currency,
    back,
    section,
    onSection,
}: {
    calc: Calculator;
    canManage: boolean;
    sites: { id: string; name: string }[];
    copy?: QuoteCopyChannels;
    currency: string;
    back: string;
    section: QuoteSection;
    onSection: (section: QuoteSection) => void;
}) {
    const { t, i18n } = useTranslation();
    const { workspace } = useWorkspace();
    const webs = useSites(workspace.id, useCan('viewSites'));
    const navigate = useNavigate();
    const { save, remove, preview } = useQuoteMutations(workspace.id);
    const tr = (k: string, o?: Record<string, unknown>) => t(k, o ?? {});
    const [name, setName] = useState(calc.name);
    const [siteId, setSiteId] = useState(calc.site_id ?? '');
    const [def, setDef] = useState<QuoteDefinition>(calc.definition);
    const [capture, setCapture] = useState<QuoteCaptureSettings>(calc.capture);
    const [answers, setAnswers] = useState<Record<string, unknown>>(() => sampleAnswers(calc.definition));
    const [estimate, setEstimate] = useState<Estimate | null>(null);
    const [previewError, setPreviewError] = useState<string | null>(null);
    const [confirmDelete, setConfirmDelete] = useState(false);
    const [sharing, setSharing] = useState(false);
    const [moment, setMoment] = useState<QuoteMoment>(momentFor(section));
    const [pane, setPane] = useState<'edit' | 'preview'>('edit');
    const active = calc.status === 'active';
    const cur = def.currency ?? currency;
    const disabled = !canManage;

    // Lo que cambió frente a lo guardado: con cambios aparece la barra de abajo y avisa antes de salir.
    const saved = useMemo(() => JSON.stringify([calc.name, calc.site_id ?? '', calc.definition, calc.capture]), [calc]);
    const dirty = JSON.stringify([name, siteId, def, capture]) !== saved;

    const go = (next: QuoteSection) => {
        onSection(next);
        setMoment(momentFor(next));
    };
    const setD = <K extends keyof QuoteDefinition>(k: K, v: QuoteDefinition[K]) => setDef((d) => ({ ...d, [k]: v }));
    const setC = <K extends keyof QuoteCaptureSettings>(k: K, v: QuoteCaptureSettings[K]) => setCapture((c) => ({ ...c, [k]: v }));
    const setField = (i: number, patch: Partial<QuoteField>) =>
        setD(
            'fields',
            def.fields.map((f, j) => (j === i ? { ...f, ...patch } : f)),
        );
    const setOption = (i: number, o: number, patch: Partial<QuoteOption>) =>
        setField(i, { options: (def.fields[i]?.options ?? []).map((x, j) => (j === o ? { ...x, ...patch } : x)) });
    // Cambiar una respuesta de prueba muestra el resultado con ella.
    const answer = (next: Record<string, unknown>) => {
        setAnswers(next);
        setMoment('result');
    };
    const discard = () => {
        setName(calc.name);
        setSiteId(calc.site_id ?? '');
        setDef(calc.definition);
        setCapture(calc.capture);
    };

    // El desglose: el hub calcula con la definición sin guardar (mismo motor que en el sitio).
    const { mutate: runPreview } = preview;
    useEffect(() => {
        const handle = window.setTimeout(() => {
            runPreview(
                { id: calc.id, answers: sampleAnswers(def, answers), definition: def, kind: calc.kind },
                {
                    onSuccess: (e) => {
                        setEstimate(e);
                        setPreviewError(null);
                    },
                    onError: (e) => {
                        setEstimate(null);
                        setPreviewError(isApiError(e) ? (Object.values(e.fieldErrors)[0] ?? e.message) : t('errors.generic'));
                    },
                },
            );
        }, 400);
        return () => window.clearTimeout(handle);
    }, [def, answers, calc.id, calc.kind, runPreview, t]);

    const persist = (status?: CalculatorStatus) =>
        save.mutate(
            { id: calc.id, data: { name: name.trim(), site_id: siteId === '' ? null : siteId, definition: def, capture, ...(status ? { status } : {}) } },
            {
                onSuccess: () => {
                    toast.success(t(status === 'active' ? 'quotes.editor.published' : status === 'paused' ? 'quotes.editor.paused' : 'quotes.editor.saved'));
                    if (status === 'active') setSharing(true);
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            },
        );
    useUnsaved(canManage && dirty, () => persist());
    const publishing = save.isPending && save.variables.data.status === 'active';

    const actions = canManage ? (
        <>
            {active ? (
                <Button onClick={() => setSharing(true)}>
                    <QrCode aria-hidden />
                    {t('quotes.editor.share')}
                </Button>
            ) : (
                <>
                    <Button variant="outline" size="icon" aria-label={t('quotes.editor.qr')} title={t('quotes.editor.qr')} onClick={() => setSharing(true)}>
                        <QrCode aria-hidden />
                    </Button>
                    <Button onClick={() => persist('active')} loading={publishing}>
                        <Rocket aria-hidden />
                        {dirty ? t('quotes.editor.saveAndPublish') : t('quotes.editor.publish')}
                    </Button>
                </>
            )}
            <MoreMenu label={t('quotes.editor.more')}>
                <DropdownMenuItem asChild>
                    <Link to={`${back}?calculadora=${encodeURIComponent(calc.id)}#cotizaciones`}>
                        <Inbox aria-hidden />
                        {t('quotes.editor.received')}
                    </Link>
                </DropdownMenuItem>
                {active ? (
                    <DropdownMenuItem onSelect={() => persist('paused')}>
                        <Pause aria-hidden />
                        {t('quotes.editor.pause')}
                    </DropdownMenuItem>
                ) : null}
                <DropdownMenuItem className="igr:text-destructive" onSelect={() => setConfirmDelete(true)}>
                    <Trash2 aria-hidden />
                    {t('quotes.editor.delete')}
                </DropdownMenuItem>
            </MoreMenu>
        </>
    ) : null;

    const parts: Record<QuoteSection, () => ReactNode> = {
        questions: () => (
            <>
                <Part>
                    <div>
                        <Label htmlFor="qc-intro">{t('quotes.editor.intro')}</Label>
                        <Input
                            id="qc-intro"
                            className="igr:mt-1"
                            maxLength={200}
                            value={def.intro ?? ''}
                            placeholder={t('quotes.editor.introPlaceholder')}
                            disabled={disabled}
                            onChange={(e) => setD('intro', e.target.value || null)}
                        />
                    </div>
                </Part>
                {calc.kind === 'package' || def.packages.length > 0 ? (
                    <Part title={t('quotes.editor.packages')} description={t('quotes.editor.packagesHelp')}>
                        <div className="igr:space-y-2">
                            {def.packages.map((p, i) => (
                                <div key={i} className="igr:grid igr:items-end igr:gap-2 igr:sm:grid-cols-[3.5rem_1fr_1.4fr_8rem_auto]">
                                    <EmojiInput
                                        value={p.icon}
                                        label={t('quotes.wizard.emoji')}
                                        onChange={(icon) =>
                                            setD(
                                                'packages',
                                                def.packages.map((x, j) => (j === i ? { ...x, icon } : x)),
                                            )
                                        }
                                    />
                                    <Input
                                        aria-label={t('quotes.editor.packageName')}
                                        value={p.label}
                                        disabled={disabled}
                                        placeholder={t('quotes.editor.packageName')}
                                        onChange={(e) =>
                                            setD(
                                                'packages',
                                                def.packages.map((x, j) => (j === i ? { ...x, label: e.target.value } : x)),
                                            )
                                        }
                                    />
                                    <Input
                                        aria-label={t('quotes.editor.packageDescription')}
                                        value={p.description ?? ''}
                                        disabled={disabled}
                                        placeholder={t('quotes.editor.packageDescription')}
                                        onChange={(e) =>
                                            setD(
                                                'packages',
                                                def.packages.map((x, j) => (j === i ? { ...x, description: e.target.value } : x)),
                                            )
                                        }
                                    />
                                    <MoneyInput
                                        aria-label={t('quotes.editor.price')}
                                        currency={cur}
                                        locale={workspace.locale}
                                        value={p.price}
                                        disabled={disabled}
                                        onValueChange={(v) =>
                                            setD(
                                                'packages',
                                                def.packages.map((x, j) => (j === i ? { ...x, price: Number(v) } : x)),
                                            )
                                        }
                                    />
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        aria-label={t('quotes.editor.remove')}
                                        disabled={disabled}
                                        onClick={() =>
                                            setD(
                                                'packages',
                                                def.packages.filter((_, j) => j !== i),
                                            )
                                        }
                                    >
                                        <Trash2 />
                                    </Button>
                                </div>
                            ))}
                        </div>
                        {canManage ? (
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() => setD('packages', [...def.packages, { key: `paquete_${def.packages.length + 1}`, label: '', description: null, price: 0 }])}
                            >
                                <Plus />
                                {t('quotes.editor.addPackage')}
                            </Button>
                        ) : null}
                    </Part>
                ) : null}
                <Part title={t('quotes.editor.questions')} description={t(`quotes.editor.questionsHelp.${calc.kind}`)}>
                    {def.fields.map((f, i) => (
                        <div key={i} className="igr:space-y-2 igr:rounded-lg igr:border igr:bg-muted/20 igr:p-3">
                            <div className="igr:grid igr:items-end igr:gap-2 igr:sm:grid-cols-[3.5rem_1fr_9rem_auto_auto]">
                                <EmojiInput value={f.icon} label={t('quotes.wizard.emoji')} onChange={(icon) => setField(i, { icon })} />
                                <div>
                                    <Label htmlFor={`f-${i}`}>{t('quotes.editor.question')}</Label>
                                    <Input id={`f-${i}`} className="igr:mt-1" value={f.label} disabled={disabled} onChange={(e) => setField(i, { label: e.target.value })} />
                                </div>
                                <div>
                                    <Label htmlFor={`ft-${i}`}>{t('quotes.editor.type')}</Label>
                                    <Select
                                        id={`ft-${i}`}
                                        className="igr:mt-1"
                                        value={f.type}
                                        disabled={disabled}
                                        onChange={(e) =>
                                            setD(
                                                'fields',
                                                def.fields.map((x, j) => (j === i ? { ...newField(e.target.value as FieldType, j, tr), key: x.key, label: x.label } : x)),
                                            )
                                        }
                                    >
                                        {(['number', 'select', 'checkbox'] as const).map((type) => (
                                            <option key={type} value={type}>
                                                {t(`quotes.fieldType.${type}`)}
                                            </option>
                                        ))}
                                    </Select>
                                </div>
                                <label className="igr:flex igr:h-9 igr:items-center igr:gap-1.5 igr:text-support">
                                    <input type="checkbox" className="igr:size-4 igr:accent-primary" checked={f.required} disabled={disabled} onChange={(e) => setField(i, { required: e.target.checked })} />
                                    {t('quotes.editor.required')}
                                </label>
                                <Button
                                    variant="ghost"
                                    size="icon"
                                    aria-label={t('quotes.editor.remove')}
                                    disabled={disabled}
                                    onClick={() =>
                                        setD(
                                            'fields',
                                            def.fields.filter((_, j) => j !== i),
                                        )
                                    }
                                >
                                    <Trash2 />
                                </Button>
                            </div>
                            {f.type === 'number' ? (
                                <div className="igr:grid igr:gap-2 igr:sm:grid-cols-4">
                                    <NumberBox
                                        label={t('quotes.editor.unitPrice', { currency: cur })}
                                        currency={cur}
                                        value={f.unit_price ?? 0}
                                        disabled={disabled}
                                        onChange={(v) => setField(i, { unit_price: v ?? 0 })}
                                    />
                                    <div>
                                        <Label htmlFor={`quote-unit-${i}`} className="igr:text-caption">
                                            {t('quotes.editor.unit')}
                                        </Label>
                                        <Input
                                            id={`quote-unit-${i}`}
                                            className="igr:mt-1"
                                            value={f.unit ?? ''}
                                            maxLength={20}
                                            disabled={disabled}
                                            placeholder="m²"
                                            onChange={(e) => setField(i, { unit: e.target.value || null })}
                                        />
                                    </div>
                                    <NumberBox label={t('quotes.editor.min')} value={f.min ?? 0} disabled={disabled} onChange={(v) => setField(i, { min: v ?? 0 })} />
                                    <NumberBox label={t('quotes.editor.max')} value={f.max ?? null} disabled={disabled} onChange={(v) => setField(i, { max: v })} />
                                </div>
                            ) : (
                                <div className="igr:space-y-1.5">
                                    <div className="igr:grid igr:gap-2 igr:text-caption igr:text-muted-foreground igr:max-sm:hidden igr:sm:grid-cols-[3.5rem_1fr_7rem_6rem_auto]">
                                        <span>{t('quotes.wizard.emoji')}</span>
                                        <span>{t('quotes.editor.option')}</span>
                                        <span>{t('quotes.editor.adds', { currency: cur })}</span>
                                        <span>{t('quotes.wizard.adjust')}</span>
                                        <span className="igr:w-9" />
                                    </div>
                                    {(f.options ?? []).map((o, j) => (
                                        <div key={j} className="igr:grid igr:items-center igr:gap-2 igr:sm:grid-cols-[3.5rem_1fr_7rem_6rem_auto]">
                                            <EmojiInput value={o.icon} label={t('quotes.wizard.emoji')} onChange={(icon) => setOption(i, j, { icon })} />
                                            <Input aria-label={t('quotes.editor.option')} value={o.label} disabled={disabled} onChange={(e) => setOption(i, j, { label: e.target.value })} />
                                            <MoneyInput
                                                aria-label={t('quotes.editor.adds', { currency: cur })}
                                                currency={cur}
                                                locale={workspace.locale}
                                                allowNegative
                                                value={o.price}
                                                disabled={disabled}
                                                onValueChange={(v) => setOption(i, j, { price: Number(v) })}
                                            />
                                            <Input
                                                aria-label={t('quotes.wizard.adjust')}
                                                type="number"
                                                step="5"
                                                value={multiplierToPct(o.multiplier)}
                                                disabled={disabled}
                                                onChange={(e) => setOption(i, j, { multiplier: pctToMultiplier(Number(e.target.value) || 0) })}
                                            />
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                aria-label={t('quotes.editor.remove')}
                                                disabled={disabled || (f.options ?? []).length <= 1}
                                                onClick={() => setField(i, { options: (f.options ?? []).filter((_, k) => k !== j) })}
                                            >
                                                <Trash2 />
                                            </Button>
                                        </div>
                                    ))}
                                    {canManage ? (
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            onClick={() =>
                                                setField(i, {
                                                    options: [
                                                        ...(f.options ?? []),
                                                        {
                                                            value: `op_${(f.options ?? []).length + 1}`,
                                                            label: t('quotes.builder.optionN', { n: (f.options ?? []).length + 1 }),
                                                            price: 0,
                                                            multiplier: 1,
                                                        },
                                                    ],
                                                })
                                            }
                                        >
                                            <Plus />
                                            {t('quotes.editor.addOption')}
                                        </Button>
                                    ) : null}
                                </div>
                            )}
                        </div>
                    ))}
                    {canManage ? (
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                            <span className="igr:text-caption igr:text-muted-foreground">{t('quotes.editor.addQuestion')}</span>
                            {(['number', 'select', 'checkbox'] as const).map((type) => (
                                <Button key={type} size="sm" variant="outline" onClick={() => setD('fields', [...def.fields, newField(type, def.fields.length, tr)])}>
                                    <Plus />
                                    {t(`quotes.fieldType.${type}`)}
                                </Button>
                            ))}
                        </div>
                    ) : null}
                </Part>
            </>
        ),
        prices: () => (
            <>
                <Part title={t('quotes.editor.pricing')} description={t('quotes.editor.pricingHelp')}>
                    <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2 igr:2xl:grid-cols-4">
                        <NumberBox label={t('quotes.editor.base', { currency: cur })} currency={cur} value={def.base_price} disabled={disabled} onChange={(v) => setD('base_price', v ?? 0)} />
                        <NumberBox label={t('quotes.editor.minimum', { currency: cur })} currency={cur} value={def.minimum} disabled={disabled} onChange={(v) => setD('minimum', v ?? 0)} />
                        <NumberBox label={t('quotes.editor.range')} value={def.range_pct} disabled={disabled} onChange={(v) => setD('range_pct', v ?? 0)} />
                        <NumberBox label={t('quotes.editor.round')} currency={cur} value={def.round_to} disabled={disabled} onChange={(v) => setD('round_to', v ?? 0)} />
                    </div>
                    <PlusTaxCheck checked={def.plus_tax === true} disabled={disabled} onChange={(v) => setD('plus_tax', v)} />
                </Part>
                <Part title={t('quotes.editor.try')} description={t('quotes.editor.tryHelp')}>
                    <TryAnswers def={def} answers={answers} onAnswers={answer} />
                    <div className="igr:rounded-lg igr:border igr:bg-muted/40 igr:p-3" aria-live="polite">
                        {estimate ? (
                            <>
                                <p className="igr:text-caption igr:text-muted-foreground">{t('quotes.editor.estimate')}</p>
                                <p className="igr:text-section igr:font-semibold igr:tabular-nums">{plusTax(formatRange(estimate.min, estimate.max, cur, i18n.language), def.plus_tax, estimate.max)}</p>
                                {estimate.lines.length > 0 ? (
                                    <ul className="igr:mt-2 igr:space-y-1 igr:border-t igr:pt-2 igr:text-caption igr:text-muted-foreground">
                                        {estimate.lines.map((l, i) => (
                                            <li key={i} className="igr:flex igr:justify-between igr:gap-2">
                                                <span>{l.label}</span>
                                                <span className="igr:tabular-nums">{formatRange(l.amount, l.amount, cur, i18n.language)}</span>
                                            </li>
                                        ))}
                                    </ul>
                                ) : null}
                            </>
                        ) : (
                            <p className="igr:text-support igr:text-muted-foreground">{previewError ?? t('common.loading')}</p>
                        )}
                    </div>
                    {capture.required ? <p className="igr:text-caption igr:text-muted-foreground">{t('quotes.editor.previewCapture')}</p> : null}
                </Part>
                <Part>
                    <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                        <div>
                            <Label htmlFor="qc-note">{t('quotes.editor.note')}</Label>
                            <Textarea
                                id="qc-note"
                                className="igr:mt-1"
                                rows={2}
                                maxLength={400}
                                value={def.note ?? ''}
                                disabled={disabled}
                                onChange={(e) => setD('note', e.target.value || null)}
                            />
                        </div>
                        <div>
                            <Label htmlFor="qc-internal">{t('quotes.editor.internal')}</Label>
                            <Textarea
                                id="qc-internal"
                                className="igr:mt-1"
                                rows={2}
                                maxLength={2000}
                                value={def.internal_notes ?? ''}
                                disabled={disabled}
                                onChange={(e) => setD('internal_notes', e.target.value || null)}
                            />
                        </div>
                    </div>
                </Part>
            </>
        ),
        contact: () => (
            <>
                <Part title={t('quotes.editor.capture')} description={t('quotes.editor.captureHelp')}>
                    <div className="igr:space-y-3 igr:text-support">
                        <label className="igr:flex igr:items-center igr:gap-2 igr:font-medium">
                            <input type="checkbox" className="igr:size-4 igr:accent-primary" checked={capture.required} disabled={disabled} onChange={(e) => setC('required', e.target.checked)} />
                            {t('quotes.editor.captureRequired')}
                        </label>
                        <fieldset>
                            <legend className="igr:font-medium">{t('quotes.editor.askFor')}</legend>
                            <div className="igr:mt-1.5 igr:flex igr:flex-wrap igr:gap-x-4 igr:gap-y-2">
                                {(['first_name', 'last_name', 'phone', 'email'] as const).map((f) => (
                                    <label key={f} className="igr:flex igr:items-center igr:gap-1.5">
                                        <input
                                            type="checkbox"
                                            className="igr:size-4 igr:accent-primary"
                                            checked={capture.fields.includes(f)}
                                            disabled={disabled}
                                            onChange={(e) => setC('fields', e.target.checked ? [...capture.fields, f] : capture.fields.filter((x) => x !== f))}
                                        />
                                        {t(`quotes.contactField.${f}`)}
                                    </label>
                                ))}
                            </div>
                        </fieldset>
                        <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                            <div>
                                <Label htmlFor="qc-require">{t('quotes.editor.require')}</Label>
                                <Select
                                    id="qc-require"
                                    className="igr:mt-1"
                                    value={capture.require}
                                    disabled={disabled}
                                    onChange={(e) => setC('require', e.target.value as QuoteCaptureSettings['require'])}
                                >
                                    {(['phone_or_email', 'phone', 'email'] as const).map((r) => (
                                        <option key={r} value={r}>
                                            {t(`quotes.require.${r}`)}
                                        </option>
                                    ))}
                                </Select>
                            </div>
                            <div>
                                <Label htmlFor="qc-wa">{t('quotes.editor.whatsapp')}</Label>
                                <Input
                                    id="qc-wa"
                                    className="igr:mt-1"
                                    inputMode="numeric"
                                    placeholder={t('quotes.editor.whatsappPlaceholder')}
                                    value={capture.whatsapp_number ?? ''}
                                    disabled={disabled}
                                    onChange={(e) => setC('whatsapp_number', e.target.value.replace(/\D/g, '') || null)}
                                />
                            </div>
                        </div>
                        <fieldset>
                            <legend className="igr:font-medium">{t('quotes.editor.consents')}</legend>
                            <div className="igr:mt-1.5 igr:flex igr:flex-wrap igr:gap-4">
                                {(['whatsapp', 'email', 'sms'] as const).map((c) => (
                                    <label key={c} className="igr:flex igr:items-center igr:gap-1.5">
                                        <input
                                            type="checkbox"
                                            className="igr:size-4 igr:accent-primary"
                                            checked={capture.consent_channels.includes(c)}
                                            disabled={disabled}
                                            onChange={(e) => setC('consent_channels', e.target.checked ? [...capture.consent_channels, c] : capture.consent_channels.filter((x) => x !== c))}
                                        />
                                        {t(`quotes.channel.${c}`)}
                                    </label>
                                ))}
                            </div>
                        </fieldset>
                        {copy && capture.required ? <QuoteCopy id="qc-copy" copy={copy} capture={capture} disabled={disabled} onTemplate={(v) => setC('whatsapp_template', v)} /> : null}
                    </div>
                </Part>
                <Part title={t('quotes.editor.formTexts')}>
                    <div className="igr:grid igr:gap-3">
                        {(['title', 'cta', 'success'] as const).map((k) => (
                            <div key={k}>
                                <Label htmlFor={`qc-${k}`}>{t(`quotes.editor.texts.${k}`)}</Label>
                                <Input
                                    id={`qc-${k}`}
                                    className="igr:mt-1"
                                    maxLength={200}
                                    value={capture[k] ?? ''}
                                    placeholder={t(`quotes.editor.texts.${k}Placeholder`)}
                                    disabled={disabled}
                                    onChange={(e) => setC(k, e.target.value || null)}
                                />
                            </div>
                        ))}
                    </div>
                </Part>
            </>
        ),
        place: () => (
            <>
                <Part>
                    <div className="igr:grid igr:gap-3 igr:sm:grid-cols-2">
                        <div>
                            <Label htmlFor="qc-name">{t('quotes.editor.name')}</Label>
                            <Input id="qc-name" className="igr:mt-1" value={name} maxLength={160} disabled={disabled} onChange={(e) => setName(e.target.value)} />
                        </div>
                        <div>
                            <Label htmlFor="qc-site">{t('quotes.editor.site')}</Label>
                            <Select id="qc-site" className="igr:mt-1" value={siteId} disabled={disabled} onChange={(e) => setSiteId(e.target.value)}>
                                <option value="">{t('quotes.editor.allSites')}</option>
                                {sites.map((s) => (
                                    <option key={s.id} value={s.id}>
                                        {s.name}
                                    </option>
                                ))}
                            </Select>
                        </div>
                    </div>
                </Part>
                <Part title={t('quotes.share.wordpress')}>
                    <EmbedCode slot="quote" id={calc.id} code={calc.shortcode} label={t('quotes.editor.embed')} help={t('quotes.editor.embedHelp')} sites={webs.data} siteId={siteId === '' ? null : siteId} />
                </Part>
                <Part title={t('quotes.share.title')} description={t('quotes.share.description')}>
                    <div>
                        <Button variant="outline" size="sm" onClick={() => setSharing(true)}>
                            <QrCode aria-hidden />
                            {t('quotes.editor.qr')}
                        </Button>
                    </div>
                </Part>
            </>
        ),
    };

    return (
        <>
            <PageHeader
                title={name.trim() || calc.name}
                meta={<Badge variant={statusVariant(calc.status)}>{t(`quotes.status.${calc.status}`)}</Badge>}
                description={
                    <span className="igr:mt-1 igr:flex igr:min-w-0 igr:flex-wrap igr:items-center igr:gap-x-2.5 igr:gap-y-1">
                        <LinkChip url={calc.page_url} live={active} />
                        {active ? null : <span className="igr:text-caption">{t('quotes.editor.linkInactive')}</span>}
                    </span>
                }
                actions={actions}
            />

            <SegmentedControl
                className="igr:mb-4 igr:xl:hidden"
                label={t('quotes.editor.pane')}
                value={pane}
                onChange={setPane}
                options={[
                    { value: 'edit', label: t('quotes.editor.paneEdit'), icon: Pencil },
                    { value: 'preview', label: t('quotes.editor.panePreview'), icon: Monitor },
                ]}
            />
            <div className="igr:grid igr:items-start igr:gap-6 igr:xl:grid-cols-[minmax(0,1.1fr)_minmax(0,1fr)]">
                <Card className={cn('igr:min-w-0', pane === 'preview' && 'igr:max-xl:hidden')}>
                    <CardContent className="igr:space-y-4 igr:pt-5">
                        <div className="igr:space-y-1.5">
                            <SegmentedControl
                                label={t('quotes.editor.sections.label')}
                                value={section}
                                onChange={go}
                                options={QUOTE_SECTIONS.map((s) => ({ value: s, label: t(`quotes.editor.sections.${s}`) }))}
                            />
                            <p className="igr:text-caption igr:text-muted-foreground">{t(`quotes.editor.sectionHelp.${section}`)}</p>
                        </div>
                        <fieldset disabled={disabled} className="igr:min-w-0 igr:space-y-5 igr:border-t igr:pt-4">
                            <legend className="igr:sr-only">{t(`quotes.editor.sections.${section}`)}</legend>
                            {parts[section]()}
                        </fieldset>
                    </CardContent>
                </Card>
                <aside className={cn('igr:min-w-0 igr:xl:sticky igr:xl:top-4', pane === 'edit' && 'igr:max-xl:hidden')} aria-label={t('quotes.preview.title')}>
                    <QuotePagePreview
                        name={name}
                        kind={calc.kind}
                        definition={def}
                        capture={capture}
                        publicUrl={calc.page_url.replace(/^https?:\/\//, '')}
                        height={620}
                        moment={moment}
                        onMoment={setMoment}
                        answers={answers}
                    />
                </aside>
            </div>

            {dirty && canManage ? (
                <div className="igr:sticky igr:bottom-0 igr:z-10 igr:-mx-4 igr:-mb-5 igr:mt-6 igr:border-t igr:bg-card/95 igr:px-4 igr:py-3 igr:backdrop-blur igr:md:-mx-6 igr:md:-mb-7 igr:md:px-6 igr:lg:-mx-8 igr:lg:px-8">
                    <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                        <p className="igr:min-w-0 igr:flex-1 igr:text-support igr:text-muted-foreground" role="status">
                            {active ? t('quotes.editor.unsavedLive') : t('quotes.editor.unsaved')}
                        </p>
                        <Button variant="ghost" onClick={discard}>
                            <Undo2 aria-hidden />
                            {t('quotes.editor.discard')}
                        </Button>
                        <Button onClick={() => persist()} loading={save.isPending && save.variables.data.status === undefined}>
                            <Save aria-hidden />
                            {t('quotes.editor.saveChanges')}
                        </Button>
                    </div>
                </div>
            ) : null}

            <Dialog open={sharing} onOpenChange={setSharing}>
                <DialogContent className="igr:sm:max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>{active ? t('quotes.share.title') : t('quotes.share.notActive')}</DialogTitle>
                        <DialogDescription>{active ? t('quotes.share.description') : t('quotes.share.notActiveHelp')}</DialogDescription>
                    </DialogHeader>
                    {active ? (
                        <QrShare
                            url={calc.page_url}
                            qr={quoteQrPaths(workspace.id, calc.id)}
                            name={calc.name}
                            linkLabel={t('quotes.share.link')}
                            shareText={t('quotes.share.whatsappText', { name: calc.name })}
                            posterTitle={t('quotes.share.posterTitle')}
                            posterHint={t('quotes.share.posterHint')}
                        />
                    ) : canManage ? (
                        <div className="igr:flex igr:flex-wrap igr:justify-end igr:gap-2">
                            <Button variant="ghost" onClick={() => setSharing(false)}>
                                {t('common.cancel')}
                            </Button>
                            <Button onClick={() => persist('active')} loading={publishing}>
                                <Rocket aria-hidden />
                                {dirty ? t('quotes.editor.saveAndPublish') : t('quotes.editor.publish')}
                            </Button>
                        </div>
                    ) : null}
                </DialogContent>
            </Dialog>
            <ConfirmDialog
                open={confirmDelete}
                onOpenChange={setConfirmDelete}
                title={t('quotes.editor.deleteConfirm')}
                description={t('quotes.editor.deleteBody')}
                confirmLabel={t('quotes.editor.delete')}
                tone="danger"
                loading={remove.isPending}
                onConfirm={() =>
                    remove.mutate(calc.id, {
                        onSuccess: () => {
                            dropUnsaved();
                            void navigate(back);
                        },
                        onError: (e) => {
                            setConfirmDelete(false);
                            toast.error(errorMessage(e, t));
                        },
                    })
                }
            />
        </>
    );
}

/** Las respuestas de prueba (antes «Probar precios»): lo mismo que elige el cliente, en controles compactos. */
function TryAnswers({ def, answers, onAnswers }: { def: QuoteDefinition; answers: Record<string, unknown>; onAnswers: (answers: Record<string, unknown>) => void }) {
    const { t } = useTranslation();
    return (
        <div className="igr:grid igr:gap-3 igr:text-support igr:sm:grid-cols-2">
            {def.packages.length > 0 ? (
                <div>
                    <Label htmlFor="try-package" className="igr:text-caption">
                        {t('quotes.editor.choosePackage')}
                    </Label>
                    <Select id="try-package" className="igr:mt-1" value={typeof answers.package === 'string' ? answers.package : ''} onChange={(e) => onAnswers({ ...answers, package: e.target.value })}>
                        {def.packages.map((p) => (
                            <option key={p.key} value={p.key}>
                                {p.label || '—'}
                            </option>
                        ))}
                    </Select>
                </div>
            ) : null}
            {def.fields.map((f) => (
                <div key={f.key} className={cn(f.type === 'checkbox' && 'igr:sm:col-span-2')}>
                    {f.type === 'checkbox' ? (
                        <fieldset>
                            <legend className="igr:text-caption igr:font-medium">{f.label || '—'}</legend>
                            <div className="igr:mt-1.5 igr:flex igr:flex-wrap igr:gap-x-4 igr:gap-y-1.5">
                                {(f.options ?? []).map((o) => {
                                    const picked = Array.isArray(answers[f.key]) ? (answers[f.key] as string[]) : [];
                                    return (
                                        <label key={o.value} className="igr:flex igr:items-center igr:gap-1.5">
                                            <input
                                                type="checkbox"
                                                className="igr:size-4 igr:accent-primary"
                                                checked={picked.includes(o.value)}
                                                onChange={(e) => onAnswers({ ...answers, [f.key]: e.target.checked ? [...picked, o.value] : picked.filter((v) => v !== o.value) })}
                                            />
                                            {o.label}
                                        </label>
                                    );
                                })}
                            </div>
                        </fieldset>
                    ) : (
                        <>
                            <Label htmlFor={`try-${f.key}`} className="igr:text-caption">
                                {f.label || '—'}
                            </Label>
                            {f.type === 'number' ? (
                                <div className="igr:mt-1 igr:flex igr:items-center igr:gap-2">
                                    <Input
                                        id={`try-${f.key}`}
                                        type="number"
                                        className="igr:w-32"
                                        value={typeof answers[f.key] === 'number' ? (answers[f.key] as number) : ''}
                                        onChange={(e) => onAnswers({ ...answers, [f.key]: e.target.value === '' ? null : Number(e.target.value) })}
                                    />
                                    <span className="igr:text-muted-foreground">{f.unit}</span>
                                </div>
                            ) : (
                                <Select
                                    id={`try-${f.key}`}
                                    className="igr:mt-1"
                                    value={typeof answers[f.key] === 'string' ? (answers[f.key] as string) : ''}
                                    onChange={(e) => onAnswers({ ...answers, [f.key]: e.target.value })}
                                >
                                    {(f.options ?? []).map((o) => (
                                        <option key={o.value} value={o.value}>
                                            {o.label}
                                        </option>
                                    ))}
                                </Select>
                            )}
                        </>
                    )}
                </div>
            ))}
        </div>
    );
}

/** Un grupo de la parte que se edita, separado del siguiente por una línea (sin título si la ayuda de arriba ya lo dice). */
function Part({ title, description, children }: { title?: string; description?: string; children: ReactNode }) {
    return (
        <section className="igr:space-y-3 igr:border-b igr:pb-5 igr:last:border-b-0 igr:last:pb-0">
            {title ? (
                <div>
                    <h2 className="igr:text-body igr:font-semibold">{title}</h2>
                    {description ? <p className="igr:text-caption igr:text-muted-foreground">{description}</p> : null}
                </div>
            ) : null}
            {children}
        </section>
    );
}

function NumberBox({ label, value, onChange, disabled, currency }: { label: string; value: number | null; onChange: (v: number | null) => void; disabled: boolean; currency?: string }) {
    const id = useId();
    const { workspace } = useWorkspace();
    return (
        <div>
            <Label htmlFor={id} className="igr:text-caption">
                {label}
            </Label>
            {currency !== undefined ? (
                <MoneyInput id={id} wrapperClassName="igr:mt-1" currency={currency} locale={workspace.locale} value={value} disabled={disabled} onValueChange={(v) => onChange(v === '' ? null : Number(v))} />
            ) : (
                <Input id={id} className="igr:mt-1" type="number" value={value ?? ''} disabled={disabled} onChange={(e) => onChange(e.target.value === '' ? null : Number(e.target.value))} />
            )}
        </div>
    );
}
