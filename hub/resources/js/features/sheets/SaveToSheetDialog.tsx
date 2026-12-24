import { CalendarDays, ClipboardList, CreditCard, ExternalLink, type LucideIcon, ShoppingBag, Target, Users } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useLocation } from 'react-router';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Stepper } from '@/components/ui/checklist';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import type { IconTone } from '@/components/ui/icon-tile';
import { Select } from '@/components/ui/input';
import { ErrorState, FieldError } from '@/components/ui/misc';
import { SegmentedControl } from '@/components/ui/segmented';
import { ServiceMark } from '@/components/ui/service-mark';
import { Skeleton } from '@/components/ui/skeleton';
import { useStepFocus } from '@/hooks/useStepFocus';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { sheetMessage, type SheetsOverview, useConnectSheets, useSheets } from './api';
import {
    type Days,
    DAYS,
    defaultDays,
    dropDraft,
    type ExportChoices,
    firstTarget,
    formValue,
    isComplete,
    keepDraft,
    knownTarget,
    type SaveDraft,
    type SaveTarget,
    savedAs,
    type SheetExport,
    type SheetSubject,
    targetOf,
    useExportActions,
    useExportChoices,
    useExportPreview,
    useSheetExports,
} from './exports';
import { SheetState } from './SheetState';
import { SheetTable } from './SheetTable';
import { usePickSheet } from './usePickSheet';

export interface SaveToSheetProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    /** Lo de la pantalla desde donde se abre. Sin nada, se pregunta. */
    target?: SaveTarget | null;
    /** Lo que quedó a medias al ir a Google a dar el permiso. */
    draft?: SaveDraft | null;
}

/**
 * «Guardar en una hoja» (0.90.0, docs/diseno/conexiones-abiertas.md §2.2): qué guardar, en qué hoja y cómo queda, con las últimas filas de
 * verdad a la vista. Lo elegido de fábrica ya sirve: se termina sin leer nada. Sin la cuenta de Google conectada también se ve cómo va a
 * quedar, y lo elegido espera a que la persona vuelva de dar el permiso.
 */
export function SaveToSheetDialog({ open, onOpenChange, target = null, draft = null }: SaveToSheetProps) {
    const [dirty, setDirty] = useState(false);
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="igr:max-w-3xl" dirty={dirty}>
                <Wizard target={target} draft={draft} onDirty={setDirty} onClose={() => onOpenChange(false)} />
            </DialogContent>
        </Dialog>
    );
}

type Common = { target: SaveTarget | null; draft: SaveDraft | null; onDirty: (dirty: boolean) => void; onClose: () => void };

function Wizard(props: Common) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const overview = useSheets(workspace.id);
    const choices = useExportChoices(workspace.id);
    const saved = useSheetExports(workspace.id);
    const failed = blockedByError(overview) ? overview : choices;
    return overview.data && choices.data && !saved.isPending ? (
        <Steps {...props} overview={overview.data} choices={choices.data} saved={saved.data?.data ?? []} />
    ) : (
        <>
            <Head />
            {blockedByError(failed) ? (
                <ErrorState
                    error={failed.error}
                    onRetry={() => {
                        void overview.refetch();
                        void choices.refetch();
                    }}
                />
            ) : (
                <div className="igr:space-y-3" aria-busy aria-label={t('common.loading')}>
                    <Skeleton className="igr:h-10 igr:w-full" />
                    <Skeleton className="igr:h-52 igr:w-full" />
                </div>
            )}
        </>
    );
}

function Head() {
    const { t } = useTranslation();
    return (
        <DialogHeader>
            <DialogTitle>{t('sheets.save.title')}</DialogTitle>
            <DialogDescription>{t('sheets.save.description')}</DialogDescription>
        </DialogHeader>
    );
}

type Step = 'what' | 'where' | 'how';
/** Una hoja nueva, una que ya se usa aquí u otra de su Google. */
type Where = { kind: 'new' | 'used' | 'mine'; id: string | null; name: string };
const NEW: Where = { kind: 'new', id: null, name: '' };

function Steps({ target: given, draft, onDirty, onClose, overview, choices, saved }: Common & { overview: SheetsOverview; choices: ExportChoices; saved: SheetExport[] }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { pathname, search } = useLocation();
    const files = overview.files;
    // Sin otra hoja que ofrecer no se pregunta: se crea una nueva.
    const steps: Step[] = overview.connected && (files.length > 0 || overview.picker) ? ['what', 'where', 'how'] : ['what', 'how'];
    const asked = knownTarget(draft?.target ?? given, choices);
    const [began] = useState<Step>(!isComplete(asked) ? 'what' : draft ? 'how' : (steps[1] ?? 'how'));
    const [step, setStep] = useState(began);
    const [target, setTarget] = useState<SaveTarget | null>(asked ?? firstTarget(choices, saved));
    const [where, setWhere] = useState<Where>(NEW);
    const [picked, setPicked] = useState<string[] | null>(draft?.columns ?? null);
    const [since, setSince] = useState<Days | null>(draft?.days ?? null);
    const [missing, setMissing] = useState(false);
    const [done, setDone] = useState<SheetExport | null>(null);
    const box = useStepFocus(done ? 'done' : step);
    const preview = useExportPreview(workspace.id, target);
    const { save } = useExportActions(workspace.id);
    const connect = useConnectSheets(workspace.id);

    if (done) return <Done box={box} sheet={done} from={draft?.from ?? null} onClose={onClose} />;

    const here = steps.indexOf(step);
    const known = preview.data;
    const columns = picked ?? known?.columns.filter((c) => c.chosen).map((c) => c.key) ?? [];
    const days = since ?? (known ? defaultDays(known.counts) : 0);
    const past = known?.counts[days] ?? 0;
    const already = target ? savedAs(saved, target) : undefined;

    const change = (next: SaveTarget) => {
        setTarget(next);
        setPicked(null);
        setSince(null);
        setMissing(false);
        onDirty(false);
    };
    const go = (to: Step | undefined) => {
        save.reset();
        setMissing(false);
        if (to) setStep(to);
    };
    const next = () => {
        const ready = step === 'what' ? isComplete(target) : where.kind === 'new' || where.id !== null;
        if (ready) go(steps[here + 1]);
        else setMissing(true);
    };
    const finish = () => {
        if (!target || columns.length === 0) return setMissing(true);
        if (!overview.connected) {
            keepDraft(workspace.id, { target, columns: picked, days: since, from: draft?.from ?? (pathname.endsWith('/conexiones') ? null : pathname + search) });
            return connect.mutate();
        }
        save.mutate(
            { ...target, columns, days, file_id: where.id },
            {
                onSuccess: (sheet) => {
                    dropDraft(workspace.id);
                    onDirty(false);
                    setDone(sheet);
                },
            },
        );
    };
    const failure = save.error ?? connect.error;

    return (
        <>
            <Head />
            <Stepper
                className="igr:mt-1 igr:mb-5"
                steps={steps.map((s, i) => ({ key: s, title: t(`sheets.save.steps.${s}`), status: i === here ? 'current' : i < here ? 'done' : 'todo' }))}
            />
            <div ref={box} className="igr:space-y-4">
                {/* En «Qué guardar» lo dice cada opción; en los demás, solo donde se empezó: quien siguió ya lo leyó. */}
                {step !== 'what' && step === began && already ? <Already sheet={already} /> : null}
                {step === 'what' ? <WhatStep choices={choices} saved={saved} target={target} onChange={change} missing={missing} /> : null}
                {step === 'where' ? <WhereStep overview={overview} fileName={known?.file} where={where} onChange={setWhere} missing={missing} onPicked={() => setMissing(false)} /> : null}
                {step === 'how' ? (
                    blockedByError(preview) ? (
                        <ErrorState error={preview.error} onRetry={() => void preview.refetch()} />
                    ) : known ? (
                        <>
                            <div>
                                <h3 className="igr:text-heading igr:font-semibold">{t('sheets.save.how.title')}</h3>
                                <p className="igr:mt-0.5 igr:text-support igr:text-muted-foreground">
                                    {where.kind === 'new' ? t('sheets.save.how.inNew', { what: known.what, file: known.file }) : t('sheets.save.how.inFile', { what: known.what, file: where.name })}{' '}
                                    {t('sheets.save.how.copy')}
                                </p>
                            </div>
                            <div>
                                <SheetTable
                                    preview={known}
                                    columns={columns}
                                    onChange={(list) => {
                                        setPicked(list);
                                        setMissing(false);
                                        onDirty(true);
                                    }}
                                />
                                {missing && columns.length === 0 ? <FieldError message={t('sheets.save.how.none')} /> : null}
                            </div>
                            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-4 igr:gap-y-2">
                                <p className="igr:text-support igr:font-medium">{t('sheets.save.how.since')}</p>
                                <SegmentedControl
                                    label={t('sheets.save.how.since')}
                                    value={String(days)}
                                    onChange={(value) => setSince(DAYS.find((d) => String(d) === value) ?? 0)}
                                    options={DAYS.map((d) => ({ value: String(d), label: t(`sheets.save.how.days.${d}`) }))}
                                />
                                <p className="igr:w-full igr:text-support igr:text-muted-foreground" aria-live="polite">
                                    {past === 0
                                        ? t('sheets.save.how.sinceNone')
                                        : past > known.past_max
                                          ? t('sheets.save.how.sinceMost', { most: formatNumber(known.past_max, workspace.locale) })
                                          : t('sheets.save.how.sinceSome', { count: past })}
                                </p>
                            </div>
                        </>
                    ) : (
                        <Skeleton className="igr:h-64 igr:w-full" />
                    )
                ) : null}
                {failure ? (
                    <Callout tone="danger" title={t('sheets.save.failed')}>
                        {sheetMessage(failure) ?? t('errors.generic')}
                    </Callout>
                ) : null}
            </div>
            <DialogFooter className="igr:items-center">
                {/* Pegado al botón, que es lo único que siempre se ve: qué lleva la hoja o, si falta la cuenta, qué va a pasar. */}
                {step === 'how' ? (
                    <p className={cn('igr:mr-auto igr:min-w-0 igr:flex-1 igr:basis-64', overview.connected ? 'igr:text-support' : 'igr:text-caption igr:text-muted-foreground')}>
                        {t(overview.connected ? 'sheets.save.how.care' : 'sheets.save.connectNote')}
                    </p>
                ) : null}
                {here > 0 ? (
                    <Button type="button" variant="ghost" onClick={() => go(steps[here - 1])}>
                        {t('common.back')}
                    </Button>
                ) : (
                    <Button type="button" variant="ghost" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                )}
                {step === 'how' ? (
                    <Button type="button" onClick={finish} loading={save.isPending || connect.isPending} disabled={!known}>
                        {t(overview.connected ? 'sheets.save.start' : overview.status === 'expired' ? 'sheets.save.reconnect' : 'sheets.save.connect')}
                    </Button>
                ) : (
                    <Button type="button" onClick={next}>
                        {t('common.continue')}
                    </Button>
                )}
            </DialogFooter>
        </>
    );
}

/** Ya se está guardando: se dice, con la hoja a un toque, por si era lo que se buscaba. */
function Already({ sheet }: { sheet: SheetExport }) {
    const { t } = useTranslation();
    return (
        <Callout
            tone="info"
            action={
                <Button asChild size="sm" variant="outline">
                    <a href={sheet.url} target="_blank" rel="noopener noreferrer">
                        <ExternalLink aria-hidden />
                        {t('sheets.open')}
                    </a>
                </Button>
            }
        >
            {t('sheets.save.taken', { file: sheet.file.name })}
        </Callout>
    );
}

const SUBJECTS: Record<SheetSubject, { icon: LucideIcon; tone: IconTone }> = {
    leads: { icon: Target, tone: 'indigo' },
    sales: { icon: ShoppingBag, tone: 'emerald' },
    appointments: { icon: CalendarDays, tone: 'sky' },
    charges: { icon: CreditCard, tone: 'violet' },
    contacts: { icon: Users, tone: 'amber' },
    form: { icon: ClipboardList, tone: 'rose' },
};

function WhatStep({ choices, saved, target, onChange, missing }: { choices: ExportChoices; saved: SheetExport[]; target: SaveTarget | null; onChange: (target: SaveTarget) => void; missing: boolean }) {
    const { t } = useTranslation();
    const chosen = choices.subjects.find((s) => s.subject === target?.subject);
    const kinds = (['site', 'landing', 'widget', 'ad'] as const).filter((kind) => choices.forms.some((f) => f.form === kind));
    const already = target ? savedAs(saved, target) : undefined;
    // Cuál formulario hay que decirlo, y esa pregunta queda debajo de todo: en el celular, por fuera de lo que se ve.
    const which = useRef<HTMLDivElement>(null);
    const chose = useRef(false);
    useEffect(() => {
        if (chose.current && target?.subject === 'form') (which.current as Partial<HTMLElement> | null)?.scrollIntoView?.({ behavior: 'smooth', block: 'nearest' });
    }, [target?.subject]);
    return (
        <>
            <fieldset className="igr:min-w-0">
                <legend className="igr:mb-3 igr:text-heading igr:font-semibold">{t('sheets.save.what.title')}</legend>
                <div className="igr:grid igr:gap-2.5 igr:sm:grid-cols-2">
                    {choices.subjects.map(({ subject, name }) => (
                        <ChoiceCard
                            key={subject}
                            name="sheet-subject"
                            value={subject}
                            size="sm"
                            checked={target?.subject === subject}
                            onChange={() => {
                                chose.current = true;
                                onChange(targetOf(subject, choices));
                            }}
                            title={name}
                            description={t(`sheets.save.what.${subject}`)}
                            {...SUBJECTS[subject]}
                            badge={savedAs(saved, { subject }) ? <Badge variant="secondary">{t('sheets.save.what.taken')}</Badge> : undefined}
                        />
                    ))}
                </div>
            </fieldset>
            <div ref={which} className="igr:scroll-mb-24 igr:space-y-4 igr:empty:hidden">
                {target && chosen && chosen.pipelines.length > 0 ? (
                    <Field label={t('sheets.save.what.pipeline')}>
                        {(field) => (
                            <Select {...field} value={target.pipeline_id ?? ''} onChange={(e) => onChange({ subject: target.subject, pipeline_id: e.target.value === '' ? null : e.target.value })}>
                                <option value="">{t('sheets.save.what.allPipelines')}</option>
                                {chosen.pipelines.map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.name}
                                    </option>
                                ))}
                            </Select>
                        )}
                    </Field>
                ) : null}
                {target?.subject === 'form' ? (
                    <Field label={t('sheets.save.what.whichForm')} error={missing ? t('sheets.save.what.formNeeded') : undefined}>
                        {(field) => (
                            <Select
                                {...field}
                                value={formValue(target)}
                                onChange={(e) => {
                                    const form = choices.forms.find((f) => formValue(f) === e.target.value);
                                    onChange(form ? { subject: 'form', form: form.form, form_id: form.form_id, form_key: form.form_key } : { subject: 'form' });
                                }}
                            >
                                <option value="">{t('sheets.save.what.pickForm')}</option>
                                {kinds.map((kind) => (
                                    <optgroup key={kind} label={t(`sheets.save.forms.${kind}`)}>
                                        {choices.forms
                                            .filter((f) => f.form === kind)
                                            .map((f) => (
                                                <option key={formValue(f)} value={formValue(f)}>
                                                    {f.where ? `${f.name} · ${f.where}` : f.name}
                                                </option>
                                            ))}
                                    </optgroup>
                                ))}
                            </Select>
                        )}
                    </Field>
                ) : null}
                {already ? <Already sheet={already} /> : null}
            </div>
        </>
    );
}

function WhereStep({ overview, fileName, where, onChange, missing, onPicked }: { overview: SheetsOverview; fileName: string | undefined; where: Where; onChange: (where: Where) => void; missing: boolean; onPicked: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { pick, picking } = usePickSheet(workspace.id);
    const files = overview.files;
    const choose = async () => {
        const file = await pick();
        if (!file) return;
        onChange({ kind: 'mine', id: file.id, name: file.name });
        onPicked();
    };
    return (
        <>
            <fieldset className="igr:min-w-0">
                <legend className="igr:mb-3 igr:text-heading igr:font-semibold">{t('sheets.save.where.title')}</legend>
                <div className="igr:space-y-2.5">
                    <ChoiceCard
                        name="sheet-where"
                        value="new"
                        size="sm"
                        checked={where.kind === 'new'}
                        onChange={() => onChange(NEW)}
                        title={t('sheets.save.where.new')}
                        description={fileName ? t('sheets.save.where.newHint', { file: fileName }) : ' '}
                        badge={<Badge>{t('sheets.save.where.suggested')}</Badge>}
                    />
                    {files[0] ? (
                        <ChoiceCard
                            name="sheet-where"
                            value="used"
                            size="sm"
                            checked={where.kind === 'used'}
                            onChange={() => onChange({ kind: 'used', id: files[0]?.id ?? null, name: files[0]?.name ?? '' })}
                            title={t('sheets.save.where.used')}
                            description={files.length === 1 ? `«${files[0].name}»` : t('sheets.save.where.usedHint')}
                        />
                    ) : null}
                    {overview.picker ? (
                        <ChoiceCard
                            name="sheet-where"
                            value="mine"
                            size="sm"
                            checked={where.kind === 'mine'}
                            onChange={() => onChange({ kind: 'mine', id: null, name: '' })}
                            title={t('sheets.save.where.mine')}
                            description={where.kind === 'mine' && where.id ? `«${where.name}»` : t('sheets.save.where.mineHint')}
                        />
                    ) : null}
                </div>
            </fieldset>
            {where.kind === 'used' && files.length > 1 ? (
                <Field label={t('sheets.file')}>
                    {(field) => (
                        <Select {...field} value={where.id ?? ''} onChange={(e) => onChange({ kind: 'used', id: e.target.value, name: files.find((f) => f.id === e.target.value)?.name ?? '' })}>
                            {files.map((f) => (
                                <option key={f.id} value={f.id}>
                                    {f.name}
                                </option>
                            ))}
                        </Select>
                    )}
                </Field>
            ) : null}
            {where.kind === 'mine' ? (
                <div>
                    <Button type="button" variant="outline" onClick={() => void choose()} loading={picking}>
                        {t(where.id ? 'sheets.picker.again' : 'sheets.picker.open')}
                    </Button>
                    {missing ? <FieldError message={t('sheets.save.where.mineNeeded')} /> : null}
                </div>
            ) : null}
            {where.kind !== 'new' ? <p className="igr:text-support igr:text-muted-foreground">{t('sheets.save.where.tabNote')}</p> : null}
        </>
    );
}

function Done({ box, sheet: made, from, onClose }: { box: React.RefObject<HTMLDivElement | null>; sheet: SheetExport; from: string | null; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { pathname } = useLocation();
    // Mientras se llena, la lista se pone al día sola.
    const sheet = useSheetExports(workspace.id).data?.data.find((one) => one.id === made.id) ?? made;
    return (
        <div ref={box}>
            <DialogHeader>
                <DialogTitle>{t('sheets.save.done.title')}</DialogTitle>
                <DialogDescription>{t('sheets.save.done.description')}</DialogDescription>
            </DialogHeader>
            <div className="igr:flex igr:items-center igr:gap-3 igr:rounded-xl igr:border igr:p-4">
                <ServiceMark service="google_sheets" />
                <div className="igr:min-w-0 igr:flex-1">
                    <p className="igr:font-medium igr:break-words">{sheet.file.name}</p>
                    <SheetState sheet={sheet} />
                </div>
            </div>
            {pathname.endsWith('/conexiones') ? null : (
                <p className="igr:mt-3 igr:text-support igr:text-muted-foreground">
                    {t('sheets.save.done.see')}{' '}
                    <Link to={`/w/${workspace.id}/conexiones?tarjeta=sheets&hoja=${sheet.id}`} className="igr:font-medium igr:text-primary igr:underline-offset-4 igr:hover:underline">
                        {t('sheets.save.done.seeLink')}
                    </Link>
                    .
                </p>
            )}
            <DialogFooter>
                {from ? (
                    <Button asChild variant="ghost">
                        <Link to={from}>{t('sheets.save.done.back')}</Link>
                    </Button>
                ) : (
                    <Button type="button" variant="ghost" onClick={onClose}>
                        {t('common.close')}
                    </Button>
                )}
                <Button asChild>
                    <a href={sheet.url} target="_blank" rel="noopener noreferrer">
                        <ExternalLink aria-hidden />
                        {t('sheets.open')}
                    </a>
                </Button>
            </DialogFooter>
        </div>
    );
}
