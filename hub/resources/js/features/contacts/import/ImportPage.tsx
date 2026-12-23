import { ArrowLeft, ArrowRight, Check, Download, FileSpreadsheet, ShieldAlert, ShieldCheck, Smartphone, Upload } from 'lucide-react';
import type { TFunction } from 'i18next';
import { useId, useRef, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CardContent, CardDescription, CardFooter, CardHeader, CardTitle } from '@/components/ui/card';
import { Stepper } from '@/components/ui/checklist';
import { IconTile } from '@/components/ui/icon-tile';
import { Input, Select, Textarea } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { EmptyState, ErrorState, FieldError, PageHeader } from '@/components/ui/misc';
import { Table, TBody, TD, TH, THead, TR } from '@/components/ui/table';
import { useStepFocus } from '@/hooks/useStepFocus';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useWorkspace } from '@/hooks/useWorkspace';
import { formatDate, formatNumber } from '@/lib/format';
import { cn } from '@/lib/cn';
import { dropUnsaved } from '@/lib/unsaved';
import { useContactAbilities } from '../abilities';
import { useSites } from '@/api/queries';
import { useRadioGroup, type RadioOption } from '@/hooks/useRadioGroup';
import {
    type ConsentChannel,
    type DateColumn,
    type ImportField,
    type ImportPreview,
    LEGAL_BASES,
    type LegalBasis,
    useDeclareHistoryConsent,
    useImports,
    usePreviewImport,
    useStartImport,
} from '../api';
import { errorMessage } from '../errors';
import { type ContactField, useContactFields } from '../fields';
import { CONSENT_CHANNELS } from '../labels';
import { type ConsentDraft, STANDARD_FIELDS, consentPayload, consentProblems, customKey, initialMapping, isCustom, mappingProblems, isDateField, perRowConsentFields, toCsv } from './mapping';
import { ImportStatusBadge } from './StatusBadge';

/** CSV, Excel y contactos del celular (0.33.0, K15): el hub convierte los dos últimos a CSV. */
const FILE_ACCEPT = '.csv,.xlsx,.vcf,text/csv,text/plain,text/vcard,text/x-vcard,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

const STEPS = ['upload', 'map', 'consent', 'confirm'] as const;
type Step = (typeof STEPS)[number];

const NO_CONSENT: ConsentDraft = { mode: null, channels: [], source: '', date: '', legalBasis: '' };

/** Importación de contactos (CSV, Excel o .vcf) con mapeo de columnas y declaración de consentimiento obligatoria (M03). */
export function ImportPage() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const can = useContactAbilities();
    const navigate = useNavigate();
    const preview = usePreviewImport(workspace.id);
    const start = useStartImport(workspace.id);
    const own = useContactFields(workspace.id, can.edit).data?.data ?? [];
    const [step, setStep] = useState<Step>('upload');
    const stepBox = useStepFocus(step);
    const [file, setFile] = useState<File | null>(null);
    const [data, setData] = useState<ImportPreview | null>(null);
    const [mapping, setMapping] = useState<Record<string, ImportField>>({});
    const [suggested, setSuggested] = useState(mapping);
    const [consent, setConsent] = useState<ConsentDraft>(NO_CONSENT);
    const [showErrors, setShowErrors] = useState(false);
    const [today] = useState(() => new Intl.DateTimeFormat('en-CA', { timeZone: workspace.timezone }).format(new Date()));
    // Las columnas que corrigió y lo que declaró: lo que el archivo ya traía resuelto no hace falta cuidarlo.
    useUnsaved(data !== null && (mapping !== suggested || consent !== NO_CONSENT));

    if (!can.edit) {
        return <EmptyState icon={ShieldAlert} title={t('contacts.import.forbidden')} description={t('contacts.import.forbiddenHelp')} />;
    }

    const choose = (picked: File) => {
        setFile(picked);
        preview.mutate(picked, {
            onSuccess: (result) => {
                const guess = initialMapping(result.headers, result.suggested);
                setData(result);
                setMapping(guess);
                setSuggested(guess);
                setStep('map');
            },
        });
    };

    const problems = mappingProblems(mapping);
    const perRow = perRowConsentFields(mapping);
    // Una columna de consentimiento por fila necesita la declaración (de dónde salió y cómo se obtuvo).
    const consentIssues = perRow.length > 0 && consent.mode === 'none' ? ['needsDeclaration' as const] : consentProblems(consent, today);
    const next = () => {
        if ((step === 'map' && problems.length > 0) || (step === 'consent' && consentIssues.length > 0)) {
            setShowErrors(true);
            return;
        }
        setShowErrors(false);
        setStep(STEPS[STEPS.indexOf(step) + 1] ?? step);
    };
    const prev = () => {
        setShowErrors(false);
        setStep(STEPS[STEPS.indexOf(step) - 1] ?? step);
    };
    const submit = () => {
        if (!file) {
            return;
        }
        start.mutate(
            { file, mapping, consent: consentPayload(consent) },
            {
                onSuccess: (created) => {
                    dropUnsaved();
                    void navigate(`/w/${workspace.id}/contactos/importar/${created.id}`);
                },
            },
        );
    };

    return (
        <>
            <PageHeader title={t('contacts.import.title')} description={t('contacts.import.description')} />

            <Stepper
                className="igr:mb-6"
                steps={STEPS.map((s, i) => ({ key: s, title: t(`contacts.import.step.${s}`), status: s === step ? 'current' : STEPS.indexOf(step) > i ? 'done' : 'todo' }))}
            />

            <div ref={stepBox}>
                {step === 'upload' && (
                    <>
                        <UploadStep onFile={choose} loading={preview.isPending} error={preview.isError ? errorMessage(preview.error, t) : null} />
                        <HistoryConsentCard today={today} />
                        <RecentImports />
                    </>
                )}

                {step === 'map' && data && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('contacts.import.map.title')}</CardTitle>
                            <CardDescription>{t('contacts.import.map.description', { file: file?.name ?? '' })}</CardDescription>
                            <FileNotes preview={data} />
                        </CardHeader>
                        <Table>
                            <THead>
                                <TR className="igr:hover:bg-transparent">
                                    <TH>{t('contacts.import.map.column')}</TH>
                                    <TH>{t('contacts.import.map.sample')}</TH>
                                    <TH className="igr:w-72">{t('contacts.import.map.field')}</TH>
                                </TR>
                            </THead>
                            <TBody>
                                {data.headers.map((header, col) => (
                                    <TR key={header}>
                                        <TD className="igr:font-medium">{header}</TD>
                                        <TD className="igr:max-w-64 igr:truncate igr:text-caption igr:text-muted-foreground">
                                            {data.rows
                                                .map((r) => r[col] ?? '')
                                                .filter((v) => v !== '')
                                                .slice(0, 3)
                                                .join(' · ') || '—'}
                                        </TD>
                                        <TD>
                                            <FieldPicker header={header} own={own} value={mapping[header] ?? 'ignore'} onChange={(field) => setMapping({ ...mapping, [header]: field })} />
                                            {isDateField(mapping[header] ?? 'ignore', own) && data.dates ? <DateReading reading={data.dates[header]} /> : null}
                                        </TD>
                                    </TR>
                                ))}
                            </TBody>
                        </Table>
                        <CardContent className="igr:pt-3">
                            {showErrors &&
                                problems.map((p, i) => (
                                    <FieldError
                                        key={i}
                                        message={
                                            p.code === 'needsIdentifier'
                                                ? t('contacts.import.map.needsIdentifier')
                                                : p.code === 'duplicate'
                                                  ? t('contacts.import.map.duplicate', { field: fieldLabel(p.field, t, own), headers: p.headers.join(', ') })
                                                  : t('contacts.import.map.invalidCustom', { header: p.header })
                                        }
                                    />
                                ))}
                            <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">
                                {t('contacts.import.map.phoneHelp', { country: t(`countries.${workspace.country}`, { defaultValue: workspace.country }) })}
                            </p>
                        </CardContent>
                        <WizardFooter onBack={prev} onNext={next} />
                    </Card>
                )}

                {step === 'consent' && (
                    <ConsentStep
                        draft={consent}
                        onChange={setConsent}
                        today={today}
                        problems={showErrors ? consentIssues : []}
                        perRow={perRow.length > 0}
                        fromPhone={data?.kind === 'vcf'}
                        onBack={prev}
                        onNext={next}
                    />
                )}

                {step === 'confirm' && data && file && (
                    <Card>
                        <CardHeader>
                            <CardTitle>{t('contacts.import.confirm.title')}</CardTitle>
                            <CardDescription>{t('contacts.import.confirm.description')}</CardDescription>
                        </CardHeader>
                        <CardContent className="igr:space-y-4 igr:text-support">
                            <Summary label={t('contacts.import.confirm.file')}>
                                <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                                    <FileSpreadsheet className="igr:size-4 igr:text-muted-foreground" />
                                    {file.name}
                                    <span className="igr:text-muted-foreground">· {formatNumber(Math.ceil(file.size / 1024), workspace.locale)} KB</span>
                                </span>
                            </Summary>
                            <Summary label={t('contacts.import.confirm.columns')}>
                                <div className="igr:flex igr:flex-wrap igr:gap-1">
                                    {Object.entries(mapping)
                                        .filter(([, f]) => f !== 'ignore')
                                        .map(([header, f]) => (
                                            <Badge key={header} variant="secondary">
                                                {header} → {fieldLabel(f, t, own)}
                                            </Badge>
                                        ))}
                                </div>
                                {Object.values(mapping).some((f) => f === 'ignore') && (
                                    <p className="igr:mt-1 igr:text-caption igr:text-muted-foreground">
                                        {t('contacts.import.confirm.ignored', { count: Object.values(mapping).filter((f) => f === 'ignore').length })}
                                    </p>
                                )}
                            </Summary>
                            <Summary label={t('contacts.import.confirm.consent')}>
                                {consent.mode === 'declared' ? (
                                    <span className="igr:inline-flex igr:flex-wrap igr:items-center igr:gap-1.5">
                                        <ShieldCheck className="igr:size-4 igr:text-success-icon" />
                                        {t('contacts.import.confirm.consentDeclared', {
                                            channels: consent.channels.map((c) => t(`contacts.consentChannels.${c}`)).join(', '),
                                            date: formatDate(consent.date, workspace.locale, workspace.timezone),
                                        })}
                                        <span className="igr:w-full igr:text-caption igr:text-muted-foreground">«{consent.source.trim()}»</span>
                                    </span>
                                ) : (
                                    <span className="igr:inline-flex igr:items-center igr:gap-1.5">
                                        <ShieldAlert className="igr:size-4 igr:text-warning-icon" />
                                        {t('contacts.import.confirm.consentNone')}
                                    </span>
                                )}
                            </Summary>
                            {start.isError && <ErrorState error={start.error} />}
                        </CardContent>
                        <CardFooter className="igr:justify-between">
                            <Button variant="ghost" onClick={prev}>
                                <ArrowLeft />
                                {t('common.back')}
                            </Button>
                            <Button loading={start.isPending} onClick={submit}>
                                <Upload />
                                {t('contacts.import.confirm.start')}
                            </Button>
                        </CardFooter>
                    </Card>
                )}
            </div>
        </>
    );
}

function fieldLabel(field: string, t: TFunction, own: readonly ContactField[]): string {
    if (!isCustom(field)) {
        return t(`contacts.import.fields.${field}`);
    }
    const key = field.slice('custom:'.length);
    return own.find((f) => f.key === key)?.label ?? t('contacts.import.fields.customNamed', { key });
}

/** Cómo se leyó la primera fecha de la columna (0.78.0): un «05/03/1990» mal entendido se ve antes de importar. */
function DateReading({ reading }: { reading: DateColumn | undefined }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    if (!reading) {
        return <p className="igr:mt-1.5 igr:text-caption igr:text-destructive">{t('contacts.import.map.datesUnread')}</p>;
    }
    return (
        <div className="igr:mt-1.5 igr:space-y-0.5 igr:text-caption igr:text-muted-foreground">
            <p>
                {t('contacts.import.map.dateRead', {
                    raw: reading.raw,
                    date: new Intl.DateTimeFormat(workspace.locale, { dateStyle: 'long', timeZone: 'UTC' }).format(new Date(`${reading.value}T00:00:00Z`)),
                })}
            </p>
            {reading.order === 'mdy' ? <p>{t('contacts.import.map.monthFirst')}</p> : null}
            {reading.unread > 0 ? <p className="igr:text-destructive">{t('contacts.import.map.datesSkipped', { count: reading.unread, formatted: formatNumber(reading.unread, workspace.locale) })}</p> : null}
        </div>
    );
}

function Summary({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="igr:grid igr:gap-1 igr:sm:grid-cols-[160px_1fr]">
            <p className="igr:text-muted-foreground">{label}</p>
            <div>{children}</div>
        </div>
    );
}

function WizardFooter({ onBack, onNext }: { onBack: () => void; onNext: () => void }) {
    const { t } = useTranslation();
    return (
        <CardFooter className="igr:justify-between">
            <Button variant="ghost" onClick={onBack}>
                <ArrowLeft />
                {t('common.back')}
            </Button>
            <Button onClick={onNext}>
                {t('common.continue')}
                <ArrowRight />
            </Button>
        </CardFooter>
    );
}

function UploadStep({ onFile, loading, error }: { onFile: (file: File) => void; loading: boolean; error: string | null }) {
    const { t } = useTranslation();
    const input = useRef<HTMLInputElement | null>(null);
    const [over, setOver] = useState(false);
    const tips = [t('contacts.import.upload.tip1'), t('contacts.import.upload.tip2'), t('contacts.import.upload.tip3')];

    return (
        <div className="igr:grid igr:items-start igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_380px]">
            {/* La zona del archivo es la tarjeta: antes era una caja punteada dentro de otra (0.84.0). */}
            <div>
                <div
                    onDragOver={(e) => {
                        e.preventDefault();
                        setOver(true);
                    }}
                    onDragLeave={() => setOver(false)}
                    onDrop={(e) => {
                        e.preventDefault();
                        setOver(false);
                        const dropped = e.dataTransfer.files[0];
                        if (dropped) {
                            onFile(dropped);
                        }
                    }}
                    className={cn(
                        'igr:flex igr:flex-col igr:items-center igr:rounded-xl igr:border igr:border-dashed igr:bg-card igr:px-5 igr:py-10 igr:text-center igr:transition-colors igr:sm:py-14',
                        over && 'igr:border-primary igr:bg-primary/5',
                    )}
                >
                    <IconTile icon={FileSpreadsheet} tone="emerald" size="lg" className="igr:mb-3" />
                    <h2 className="igr:text-section igr:font-semibold">{t('contacts.import.upload.title')}</h2>
                    <p className="igr:mt-1 igr:max-w-md igr:text-support igr:text-muted-foreground">{t('contacts.import.upload.help')}</p>
                    <input
                        ref={input}
                        type="file"
                        accept={FILE_ACCEPT}
                        className="igr:sr-only"
                        aria-label={t('contacts.import.upload.choose')}
                        onChange={(e) => {
                            const picked = e.target.files?.[0];
                            if (picked) {
                                onFile(picked);
                            }
                            e.target.value = '';
                        }}
                    />
                    <Button className="igr:mt-5" loading={loading} onClick={() => input.current?.click()}>
                        <Upload />
                        {t('contacts.import.upload.choose')}
                    </Button>
                    <FieldError message={error ?? undefined} />
                </div>
                <ul className="igr:mt-4 igr:grid igr:gap-2.5 igr:px-1 igr:text-support igr:text-muted-foreground igr:sm:grid-cols-3">
                    {tips.map((tip) => (
                        <li key={tip} className="igr:flex igr:gap-2">
                            <Check aria-hidden className="igr:mt-0.5 igr:size-3.5 igr:shrink-0 igr:text-success-icon" />
                            <span>{tip}</span>
                        </li>
                    ))}
                </ul>
            </div>
            <SampleFile />
        </div>
    );
}

/** Celdas angostas: las cuatro columnas del ejemplo caben en el celular sin deslizar. */
const SAMPLE_CELL = 'igr:px-1.5 igr:first:pl-2.5 igr:last:pr-2.5 igr:sm:first:pl-2.5 igr:sm:last:pr-2.5';

/**
 * «Así debe verse tu archivo» (0.61.0): una tabla de ejemplo con las columnas que el hub reconoce solas, la plantilla para
 * descargar y cómo sacar los contactos del celular.
 */
function SampleFile() {
    const { t } = useTranslation();
    const headers = t('contacts.import.sample.headers').split(';');
    const rows = [t('contacts.import.sample.r1'), t('contacts.import.sample.r2'), t('contacts.import.sample.r3')].map((r) => r.split(';'));
    const download = () => {
        const url = URL.createObjectURL(new Blob([toCsv([headers, ...rows])], { type: 'text/csv;charset=utf-8' }));
        const a = document.createElement('a');
        a.href = url;
        a.download = t('contacts.import.sample.filename');
        a.click();
        URL.revokeObjectURL(url);
    };

    return (
        <Card className="igr:p-4">
            <div className="igr:flex igr:items-center igr:justify-between igr:gap-2">
                <h2 className="igr:text-body igr:font-semibold">{t('contacts.import.sample.title')}</h2>
                <Badge variant="outline">{t('contacts.import.sample.badge')}</Badge>
            </div>
            <p className="igr:mt-1 igr:text-support igr:text-muted-foreground">{t('contacts.import.sample.help')}</p>
            <div className="igr:mt-3 igr:overflow-hidden igr:rounded-lg igr:border">
                <Table className="igr:text-caption">
                    <caption className="igr:sr-only">{t('contacts.import.sample.caption')}</caption>
                    <THead>
                        <TR>
                            {headers.map((h) => (
                                <TH key={h} className={SAMPLE_CELL}>
                                    {h}
                                </TH>
                            ))}
                        </TR>
                    </THead>
                    <TBody>
                        {rows.map((row, i) => (
                            <TR key={i}>
                                {row.map((cell, j) => (
                                    <TD key={j} className={cn(SAMPLE_CELL, 'igr:h-9 igr:py-1.5 igr:whitespace-nowrap igr:text-muted-foreground')}>
                                        {cell}
                                    </TD>
                                ))}
                            </TR>
                        ))}
                    </TBody>
                </Table>
            </div>
            <Button variant="outline" size="sm" className="igr:mt-3 igr:w-full" onClick={download}>
                <Download />
                {t('contacts.import.sample.download')}
            </Button>
            <div className="igr:mt-4 igr:flex igr:gap-2.5 igr:border-t igr:pt-3">
                <Smartphone aria-hidden className="igr:mt-0.5 igr:size-4 igr:shrink-0 igr:text-muted-foreground" />
                <p className="igr:text-caption igr:text-muted-foreground">{t('contacts.import.upload.fromPhoneHelp')}</p>
            </div>
        </Card>
    );
}

/** Lo que el hub avisó del archivo: contactos del .vcf sin cómo escribirles y un archivo que pasó del tope. */
function FileNotes({ preview }: { preview: ImportPreview }) {
    const { t } = useTranslation();
    const dropped = preview.dropped ?? 0;
    if (dropped === 0 && !preview.truncated) {
        return null;
    }
    return (
        <Callout tone="warning" className="igr:mt-2">
            {dropped > 0 && <p>{t('contacts.import.map.dropped', { count: dropped })}</p>}
            {preview.truncated && <p>{t('contacts.import.map.truncated')}</p>}
        </Callout>
    );
}

function FieldPicker({ header, own, value, onChange }: { header: string; own: readonly ContactField[]; value: ImportField; onChange: (field: ImportField) => void }) {
    const { t } = useTranslation();
    // Un campo propio del negocio se elige por su nombre; «Otro dato» es uno que todavía no existe y pide su clave.
    const custom = isCustom(value) && !own.some((f) => `custom:${f.key}` === value);
    return (
        <div className="igr:flex igr:gap-2">
            <Select
                aria-label={t('contacts.import.map.fieldFor', { header })}
                value={custom ? '__custom' : value}
                className={value === 'ignore' ? 'igr:text-muted-foreground' : undefined}
                onChange={(e) => onChange(e.target.value === '__custom' ? `custom:${customKey(header) || 'campo'}` : (e.target.value as ImportField))}
            >
                <option value="ignore">{t('contacts.import.fields.ignore')}</option>
                {STANDARD_FIELDS.map((f) => (
                    <option key={f} value={f}>
                        {t(`contacts.import.fields.${f}`)}
                    </option>
                ))}
                {own.length > 0 ? (
                    <optgroup label={t('contacts.import.fields.own')}>
                        {own.map((f) => (
                            <option key={f.id} value={`custom:${f.key}`}>
                                {f.label}
                            </option>
                        ))}
                    </optgroup>
                ) : null}
                <option value="__custom">{t('contacts.import.fields.custom')}</option>
            </Select>
            {custom && (
                <Input
                    aria-label={t('contacts.import.map.customKey', { header })}
                    className="igr:w-36 igr:font-mono igr:text-caption"
                    value={value.slice('custom:'.length)}
                    onChange={(e) =>
                        onChange(
                            `custom:${e.target.value
                                .toLowerCase()
                                .replace(/[^a-z0-9_]/g, '_')
                                .slice(0, 40)}`,
                        )
                    }
                />
            )}
        </div>
    );
}

function ConsentStep({
    draft,
    onChange,
    today,
    problems,
    perRow,
    fromPhone,
    onBack,
    onNext,
}: {
    draft: ConsentDraft;
    onChange: (draft: ConsentDraft) => void;
    today: string;
    problems: string[];
    perRow: boolean;
    fromPhone: boolean;
    onBack: () => void;
    onNext: () => void;
}) {
    const { t } = useTranslation();
    const mode = useRadioGroup({ value: draft.mode, options: ['declared', 'none'], onChange: (m) => onChange({ ...draft, mode: m }) });

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('contacts.import.consent.title')}</CardTitle>
                <CardDescription>{t('contacts.import.consent.description')}</CardDescription>
            </CardHeader>
            <CardContent className="igr:space-y-3">
                {perRow && <p className="igr:rounded-md igr:bg-muted/60 igr:p-2.5 igr:text-caption igr:text-muted-foreground">{t('contacts.import.consent.perRow')}</p>}
                {fromPhone && <p className="igr:rounded-md igr:bg-muted/60 igr:p-2.5 igr:text-caption igr:text-muted-foreground">{t('contacts.import.consent.fromPhone')}</p>}
                {problems.includes('needsDeclaration') && <FieldError message={t('contacts.import.consent.needsDeclaration')} />}
                <div {...mode.group} aria-label={t('contacts.import.consent.title')} className="igr:grid igr:gap-2 igr:md:grid-cols-2">
                    <ModeOption
                        radio={mode.option('declared')}
                        icon={<ShieldCheck className="igr:size-4 igr:text-success-icon" />}
                        title={t('contacts.import.consent.declared')}
                        help={t('contacts.import.consent.declaredHelp')}
                    />
                    <ModeOption
                        radio={mode.option('none')}
                        icon={<ShieldAlert className="igr:size-4 igr:text-warning-icon" />}
                        title={t('contacts.import.consent.none')}
                        help={t('contacts.import.consent.noneHelp')}
                    />
                </div>
                {problems.includes('chooseMode') && <FieldError message={t('contacts.import.consent.chooseMode')} />}

                {draft.mode === 'declared' && <DeclarationFields draft={draft} onChange={onChange} today={today} problems={problems} />}
            </CardContent>
            <WizardFooter onBack={onBack} onNext={onNext} />
        </Card>
    );
}

/** Canales, origen, cómo se obtuvo y fecha (cumplimiento.md §3.1): los mismos para el CSV y para el historial del plugin. */
function DeclarationFields({ draft, onChange, today, problems }: { draft: ConsentDraft; onChange: (draft: ConsentDraft) => void; today: string; problems: string[] }) {
    const { t } = useTranslation();
    const sourceId = useId();
    const basisId = useId();
    const dateId = useId();
    const toggle = (channel: ConsentChannel) =>
        onChange({ ...draft, channels: draft.channels.includes(channel) ? draft.channels.filter((c) => c !== channel) : [...draft.channels, channel] });

    return (
        <div className="igr:space-y-4 igr:rounded-lg igr:border igr:p-4">
            <fieldset>
                <legend className="igr:text-support igr:font-medium">{t('contacts.import.consent.channels')}</legend>
                <div className="igr:mt-2 igr:flex igr:flex-wrap igr:gap-4">
                    {CONSENT_CHANNELS.map((c) => (
                        <label key={c} className="igr:flex igr:items-center igr:gap-2 igr:text-support">
                            <input type="checkbox" className="igr:size-4 igr:accent-[var(--primary)]" checked={draft.channels.includes(c)} onChange={() => toggle(c)} />
                            {t(`contacts.consentChannels.${c}`)}
                        </label>
                    ))}
                </div>
                {problems.includes('channels') && <FieldError message={t('contacts.import.consent.channelsRequired')} />}
            </fieldset>
            <div className="igr:space-y-1.5">
                <Label htmlFor={sourceId}>{t('contacts.import.consent.source')}</Label>
                <Textarea
                    id={sourceId}
                    maxLength={300}
                    placeholder={t('contacts.import.consent.sourcePlaceholder')}
                    value={draft.source}
                    aria-invalid={problems.includes('source') ? true : undefined}
                    onChange={(e) => onChange({ ...draft, source: e.target.value })}
                />
                <p className="igr:text-caption igr:text-muted-foreground">{t('contacts.import.consent.sourceHelp')}</p>
                {problems.includes('source') && <FieldError message={t('contacts.import.consent.sourceRequired')} />}
            </div>
            <div className="igr:space-y-1.5">
                <Label htmlFor={basisId}>{t('contacts.import.consent.legalBasis')}</Label>
                <Select
                    id={basisId}
                    value={draft.legalBasis ?? ''}
                    aria-invalid={problems.includes('legalBasis') ? true : undefined}
                    onChange={(e) => onChange({ ...draft, legalBasis: e.target.value as LegalBasis | '' })}
                >
                    <option value="">{t('contacts.import.consent.legalBasisChoose')}</option>
                    {LEGAL_BASES.map((b) => (
                        <option key={b} value={b}>
                            {t(`contacts.import.consent.legalBases.${b}`)}
                        </option>
                    ))}
                </Select>
                {problems.includes('legalBasis') && <FieldError message={t('contacts.import.consent.legalBasisRequired')} />}
            </div>
            <div className="igr:space-y-1.5">
                <Label htmlFor={dateId}>{t('contacts.import.consent.date')}</Label>
                <Input
                    id={dateId}
                    type="date"
                    max={today}
                    className="igr:w-44"
                    value={draft.date}
                    aria-invalid={problems.includes('date') || problems.includes('futureDate') ? true : undefined}
                    onChange={(e) => onChange({ ...draft, date: e.target.value })}
                />
                {problems.includes('date') && <FieldError message={t('contacts.import.consent.dateRequired')} />}
                {problems.includes('futureDate') && <FieldError message={t('contacts.import.consent.futureDate')} />}
            </div>
            <p className="igr:rounded-md igr:bg-muted/60 igr:p-2.5 igr:text-caption igr:text-muted-foreground">{t('contacts.import.consent.legal')}</p>
        </div>
    );
}

/** El historial que importó el plugin llega sin consentimiento: aquí se declara de dónde salió (auditoría F7). */
function HistoryConsentCard({ today }: { today: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const sites = useSites(workspace.id);
    const declare = useDeclareHistoryConsent(workspace.id);
    const [open, setOpen] = useState(false);
    const [site, setSite] = useState('');
    const [draft, setDraft] = useState<ConsentDraft>({ mode: 'declared', channels: [], source: '', date: '', legalBasis: '' });
    const [showErrors, setShowErrors] = useState(false);
    const [done, setDone] = useState(false);
    const siteId = useId();
    const list = sites.data ?? [];
    if (list.length === 0) {
        return null;
    }
    const problems = [...consentProblems(draft, today), ...(site === '' ? ['site'] : [])];
    const submit = () => {
        if (problems.length > 0) {
            setShowErrors(true);
            return;
        }
        const payload = consentPayload(draft);
        if (payload === null) {
            return;
        }
        declare.mutate(
            { site, consent: payload },
            {
                onSuccess: () => {
                    setDone(true);
                    setOpen(false);
                },
            },
        );
    };

    return (
        <Card className="igr:mt-4">
            <CardHeader>
                <CardTitle>{t('contacts.import.history.title')}</CardTitle>
                <CardDescription>{t('contacts.import.history.description')}</CardDescription>
            </CardHeader>
            {open ? (
                <>
                    <CardContent className="igr:space-y-3">
                        <div className="igr:space-y-1.5">
                            <Label htmlFor={siteId}>{t('contacts.import.history.site')}</Label>
                            <Select id={siteId} value={site} onChange={(e) => setSite(e.target.value)} aria-invalid={showErrors && site === '' ? true : undefined}>
                                <option value="">{t('contacts.import.history.chooseSite')}</option>
                                {list.map((s) => (
                                    <option key={s.id} value={s.id}>
                                        {s.name ?? s.host}
                                    </option>
                                ))}
                            </Select>
                            {showErrors && site === '' && <FieldError message={t('contacts.import.history.siteRequired')} />}
                        </div>
                        <DeclarationFields draft={draft} onChange={setDraft} today={today} problems={showErrors ? problems : []} />
                        {declare.isError && <ErrorState error={declare.error} />}
                    </CardContent>
                    <CardFooter className="igr:justify-end igr:gap-2">
                        <Button variant="ghost" onClick={() => setOpen(false)}>
                            {t('common.cancel')}
                        </Button>
                        <Button loading={declare.isPending} onClick={submit}>
                            <ShieldCheck />
                            {t('contacts.import.history.declare')}
                        </Button>
                    </CardFooter>
                </>
            ) : (
                <CardFooter className="igr:justify-between igr:gap-2">
                    <p className="igr:text-caption igr:text-muted-foreground">{done ? t('contacts.import.history.queued') : t('contacts.import.history.none')}</p>
                    <Button variant="outline" onClick={() => setOpen(true)}>
                        {t('contacts.import.history.open')}
                    </Button>
                </CardFooter>
            )}
        </Card>
    );
}

function ModeOption({ radio, icon, title, help }: { radio: RadioOption; icon: ReactNode; title: string; help: string }) {
    return (
        <button
            {...radio}
            className={cn(
                'igr:flex igr:gap-3 igr:rounded-lg igr:border igr:p-3 igr:text-left igr:outline-none igr:transition-colors igr:focus-visible:ring-2 igr:focus-visible:ring-ring',
                radio['aria-checked'] ? 'igr:border-primary igr:bg-primary/5' : 'igr:hover:bg-accent',
            )}
        >
            <span className="igr:mt-0.5">{icon}</span>
            <span>
                <span className="igr:block igr:text-support igr:font-medium">{title}</span>
                <span className="igr:mt-0.5 igr:block igr:text-caption igr:text-muted-foreground">{help}</span>
            </span>
        </button>
    );
}

function RecentImports() {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const imports = useImports(workspace.id);
    if (!imports.data || imports.data.length === 0) {
        return null;
    }
    return (
        <Card className="igr:mt-4">
            <CardHeader>
                <CardTitle>{t('contacts.import.recent')}</CardTitle>
            </CardHeader>
            <Table>
                <THead>
                    <TR className="igr:hover:bg-transparent">
                        <TH>{t('contacts.import.status.file')}</TH>
                        <TH>{t('contacts.import.status.state')}</TH>
                        <TH className="igr:text-right">{t('contacts.import.totals.created')}</TH>
                        <TH className="igr:text-right">{t('contacts.import.totals.updated')}</TH>
                        <TH className="igr:text-right">{t('contacts.import.totals.invalid')}</TH>
                        <TH>{t('contacts.import.status.date')}</TH>
                    </TR>
                </THead>
                <TBody>
                    {imports.data.slice(0, 10).map((imp) => (
                        <TR key={imp.id}>
                            <TD>
                                <Link className="igr:font-medium igr:hover:underline" to={`/w/${workspace.id}/contactos/importar/${imp.id}`}>
                                    {imp.filename}
                                </Link>
                            </TD>
                            <TD>
                                <ImportStatusBadge status={imp.status} />
                            </TD>
                            <TD className="igr:text-right igr:tabular-nums">{formatNumber(imp.totals.created, workspace.locale)}</TD>
                            <TD className="igr:text-right igr:tabular-nums">{formatNumber(imp.totals.updated, workspace.locale)}</TD>
                            <TD className="igr:text-right igr:tabular-nums">{formatNumber(imp.totals.invalid, workspace.locale)}</TD>
                            <TD className="igr:text-muted-foreground">{formatDate(imp.created_at, workspace.locale, workspace.timezone)}</TD>
                        </TR>
                    ))}
                </TBody>
            </Table>
        </Card>
    );
}
