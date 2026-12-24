import { ArrowRight, Upload } from 'lucide-react';
import { useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Card, CARD_ROWS, CardHeading } from '@/components/ui/card';
import { ChoiceCard } from '@/components/ui/choice-card';
import { Field } from '@/components/ui/field';
import { Fold } from '@/components/ui/fold';
import { Select } from '@/components/ui/input';
import { FieldError } from '@/components/ui/misc';
import { errorMessage } from '@/features/contacts/errors';
import { COUNTRIES, CURRENCIES } from '@/features/onboarding/workspaceOptions';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { formatDate } from '@/lib/format';
import { dateTimeFormat } from '@/lib/intlCache';
import { toast } from '@/stores/toast';
import { type DateOrder, type FileColumn, type ImportChange, type LeadImport, type Match, useAddPeople, useChangeImport } from './api';
import { FileDrop } from './ImportStartPage';
import { bothReadings, repeatedColumns, stepOfGap } from './logic';
import { goToGap, WizardBar } from './WizardBar';

type Changed = Record<number, string>;
const NONE: Changed = {};
const PERSON = ['contact_name', 'first_name', 'last_name', 'phone', 'email', 'company', 'city', 'country', 'tags', 'contact_id'];
const REST = ['note', 'ignore'];

const applied = (columns: FileColumn[], changed: Changed): string[] => columns.map((c, i) => changed[i] ?? c.is);

/** Qué es cada columna del archivo y cómo leer sus fechas, sus valores y sus teléfonos. Casi todo llega reconocido. */
export function ColumnsStep({ job, onBack, onNext }: { job: LeadImport; onBack: () => void; onNext: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [deals, setDeals] = useState(NONE);
    const [people, setPeople] = useState(NONE);
    const [reading, setReading] = useState<Pick<ImportChange, 'order' | 'currency' | 'country'>>({});
    const [asked, setAsked] = useState(false);
    const box = useRef<HTMLDivElement>(null);
    const change = useChangeImport(workspace.id, job.id);
    const { fields, match } = job;
    const dirty = deals !== NONE || people !== NONE || Object.keys(reading).length > 0;
    const save = async (): Promise<LeadImport> => {
        if (!dirty) return job;
        const saved = await change.mutateAsync({ ...(deals !== NONE ? { columns: applied(job.columns, deals) } : {}), ...(people !== NONE ? { people: applied(job.people_columns, people) } : {}), ...reading });
        setDeals(NONE);
        setPeople(NONE);
        setReading({});
        return saved;
    };
    useUnsaved(dirty, save, { within: ['paso'] });
    if (fields === null || match === null) return null;

    const columns = applied(job.columns, deals);
    const twice = [repeatedColumns(columns, fields.many), repeatedColumns(applied(job.people_columns, people), fields.many)];
    const next = () => {
        setAsked(true);
        if (twice.some((r) => r.size > 0)) return goToGap(box.current);
        void save().then(
            (saved) => (saved.missing.some((g) => stepOfGap(g.what) === 'columnas') ? goToGap(box.current) : onNext()),
            (error: unknown) => toast.error(errorMessage(error, t)),
        );
    };
    const filled = columns.filter((_, i) => (job.columns[i]?.filled ?? 0) > 0);
    const [noted, ignored] = [filled.filter((is) => is === 'note').length, filled.filter((is) => is === 'ignore').length];
    const summary = [
        t('leadsImport.columns.known', { count: filled.length - noted - ignored }),
        noted > 0 ? t('leadsImport.columns.noted', { count: noted }) : null,
        ignored > 0 ? t('leadsImport.columns.ignored', { count: ignored }) : null,
    ];
    const gap = (what: string) => job.missing.find((g) => g.what === what);

    return (
        <div ref={box}>
            <div className="igr:grid igr:items-start igr:gap-4 igr:lg:grid-cols-[minmax(0,1fr)_340px]">
                <div className="igr:min-w-0 igr:space-y-4">
                    <FileNotes job={job} />
                    {gap('reach') ? <MissingPeople job={job} message={gap('reach')?.message ?? ''} before={save} /> : null}
                    <Card className="igr:overflow-hidden">
                        <CardHeading title={t('leadsImport.columns.title')} description={summary.filter(Boolean).join(' · ')} />
                        {gap('stages') ? <Gap message={gap('stages')?.message ?? ''} /> : null}
                        <ColumnList columns={job.columns} fields={fields.deals} changed={deals} twice={twice[0] ?? new Map()} onChange={(i, is) => setDeals({ ...deals, [i]: is })} />
                    </Card>
                    {job.people_columns.length > 0 ? (
                        <Card className="igr:overflow-hidden">
                            <CardHeading title={t('leadsImport.columns.people')} description={[job.people_filename, t('leadsImport.columns.peopleHelp')].filter(Boolean).join(' · ')} />
                            {gap('link') ? <Gap message={gap('link')?.message ?? ''} /> : null}
                            <ColumnList columns={job.people_columns} fields={fields.people} changed={people} twice={twice[1] ?? new Map()} onChange={(i, is) => setPeople({ ...people, [i]: is })} />
                        </Card>
                    ) : null}
                </div>
                <HowToRead
                    match={match}
                    reading={reading}
                    phones={columns.includes('phone') || job.people_columns.length > 0}
                    values={columns.includes('value')}
                    missing={asked ? gap('order')?.message : undefined}
                    onChange={(value) => setReading({ ...reading, ...value })}
                />
            </div>
            <WizardBar onBack={onBack}>
                <Button loading={change.isPending} onClick={next}>
                    {t('common.continue')}
                    <ArrowRight aria-hidden />
                </Button>
            </WizardBar>
        </div>
    );
}

/** Lo que no deja seguir, dentro de su tarjeta. */
function Gap({ message }: { message: string }) {
    return (
        <p data-gap className="igr:px-4 igr:pb-3 igr:text-support igr:text-destructive igr:sm:px-5">
            {message}
        </p>
    );
}

/** Lo que conviene saber del archivo: que ya se trajo, que no trae títulos o que algo no se leyó. */
function FileNotes({ job }: { job: LeadImport }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const lines = [
        job.untitled ? t('leadsImport.notes.untitled') : null,
        job.truncated ? t('leadsImport.notes.truncated') : null,
        job.unread.length > 0 ? t('leadsImport.notes.unread', { names: job.unread.join(', ') }) : null,
        job.other_sheets.length > 0 ? t('leadsImport.notes.sheets', { names: job.other_sheets.join(', ') }) : null,
    ].filter((line): line is string => line !== null);
    return (
        <>
            {job.same_file ? (
                <Callout
                    tone="warning"
                    title={t('leadsImport.notes.same', { date: formatDate(job.same_file.at, workspace.locale, workspace.timezone) })}
                    action={
                        <Button variant="outline" size="sm" asChild>
                            <Link to={`/w/${workspace.id}/leads/importar/${job.same_file.id}`}>{t('leadsImport.notes.sameSee')}</Link>
                        </Button>
                    }
                >
                    {t('leadsImport.notes.sameHelp')}
                </Callout>
            ) : null}
            {lines.length > 0 ? (
                <Callout tone="neutral">
                    {lines.map((line) => (
                        <p key={line}>{line}</p>
                    ))}
                </Callout>
            ) : null}
        </>
    );
}

/** El archivo de las ventas no trae cómo contactar a nadie: se pide el de los contactos sin perder lo que se lleva. */
function MissingPeople({ job, message, before }: { job: LeadImport; message: string; before: () => Promise<LeadImport> }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const add = useAddPeople(workspace.id, job.id);
    const [file, setFile] = useState<File | null>(null);
    const send = () => {
        if (file === null) return;
        void before().then(
            () => add.mutate(file),
            (error: unknown) => toast.error(errorMessage(error, t)),
        );
    };
    return (
        <Card data-gap role="group" aria-label={t('leadsImport.gaps.reach')}>
            <CardHeading title={t('leadsImport.gaps.reach')} description={message} />
            <div className="igr:space-y-3 igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5">
                <FileDrop label={t('leadsImport.gaps.reachFile')} file={file} error={add.isError ? errorMessage(add.error, t) : undefined} onFile={(picked) => (add.reset(), setFile(picked))} />
                <Button variant="outline" disabled={file === null} loading={add.isPending} onClick={send}>
                    <Upload aria-hidden />
                    {t('leadsImport.gaps.reachSend')}
                </Button>
            </div>
        </Card>
    );
}

/** Las que traen algo, a la vista; las vacías, plegadas: no hay nada que decidir en ellas. */
function ColumnList({ columns, fields, changed, twice, onChange }: { columns: FileColumn[]; fields: string[]; changed: Changed; twice: ReadonlyMap<number, number>; onChange: (index: number, is: string) => void }) {
    const { t } = useTranslation();
    const rows = columns.map((column, index) => ({ column, index }));
    const empty = rows.filter((r) => r.column.filled === 0);
    const row = ({ column, index }: (typeof rows)[number]) => (
        <ColumnRow
            key={index}
            column={column}
            fields={fields}
            value={changed[index] ?? column.is}
            twice={twice.has(index) ? columns[twice.get(index) ?? 0]?.name : undefined}
            onChange={(is) => onChange(index, is)}
        />
    );
    return (
        <div className={CARD_ROWS}>
            <ul className="igr:divide-y">{rows.filter((r) => r.column.filled > 0).map(row)}</ul>
            {empty.length > 0 ? (
                <Fold label={t('leadsImport.columns.empty', { count: empty.length })} hint={t('leadsImport.columns.emptyHelp')}>
                    <ul className="igr:divide-y igr:border-t">{empty.map(row)}</ul>
                </Fold>
            ) : null}
        </div>
    );
}

function ColumnRow({ column, fields, value, twice, onChange }: { column: FileColumn; fields: string[]; value: string; twice?: string; onChange: (is: string) => void }) {
    const { t } = useTranslation();
    const groups = [
        { key: 'deal', items: fields.filter((f) => !PERSON.includes(f) && !REST.includes(f)) },
        { key: 'person', items: fields.filter((f) => PERSON.includes(f)) },
        { key: 'rest', items: fields.filter((f) => REST.includes(f)) },
    ];
    return (
        <li className="igr:grid igr:items-center igr:gap-x-4 igr:gap-y-2 igr:px-4 igr:py-3 igr:sm:grid-cols-[minmax(0,1fr)_240px] igr:sm:px-5">
            <div className="igr:min-w-0">
                <p className="igr:text-support igr:font-medium igr:break-words">{column.name}</p>
                {column.examples.length > 0 ? <p className="igr:truncate igr:text-caption igr:text-muted-foreground">{t('leadsImport.columns.examples', { examples: column.examples.join(' · ') })}</p> : null}
            </div>
            <div>
                <Select aria-label={t('leadsImport.columns.fieldFor', { name: column.name })} aria-invalid={twice !== undefined || undefined} value={value} className={REST.includes(value) ? 'igr:text-muted-foreground' : undefined} onChange={(e) => onChange(e.target.value)}>
                    {groups
                        .filter((g) => g.items.length > 0)
                        .map((g) => (
                            <optgroup key={g.key} label={t(`leadsImport.columns.groups.${g.key}`)}>
                                {g.items.map((f) => (
                                    <option key={f} value={f}>
                                        {t(`leadsImport.fields.${f}`)}
                                    </option>
                                ))}
                            </optgroup>
                        ))}
                </Select>
                <FieldError message={twice === undefined ? undefined : t('leadsImport.columns.twice', { name: twice })} />
            </div>
        </li>
    );
}

/** Lo que el archivo no dice y hay que saber para leerlo bien: solo sale lo que hace falta. */
function HowToRead({ match, reading, phones, values, missing, onChange }: { match: Match; reading: Pick<ImportChange, 'order' | 'currency' | 'country'>; phones: boolean; values: boolean; missing?: string; onChange: (value: Pick<ImportChange, 'order' | 'currency' | 'country'>) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const dates = !match.order_known && match.example !== null ? bothReadings(match.example) : null;
    const order = reading.order ?? match.order;
    const currency = reading.currency ?? match.currency;
    const country = reading.country ?? match.country;
    const long = (date: Date) => dateTimeFormat(workspace.locale, { dateStyle: 'long', timeZone: 'UTC' }).format(date);
    const asksCurrency = values && match.currencies.length === 0;
    if (dates === null && !asksCurrency && !phones) return null;
    return (
        // Lo que hay que contestar va primero en el celular; si no hay nada que contestar, después de las columnas.
        <Card className={cn('igr:lg:sticky igr:lg:top-4', dates !== null && 'igr:max-lg:order-first')}>
            <CardHeading title={t('leadsImport.how_read.title')} />
            <div className="igr:space-y-4 igr:px-4 igr:pb-4 igr:sm:px-5 igr:sm:pb-5">
                {dates ? (
                    <fieldset data-gap={order === null || undefined}>
                        <legend className="igr:text-support igr:font-medium">{t('leadsImport.how_read.order', { example: match.example })}</legend>
                        <p className="igr:mt-0.5 igr:text-caption igr:text-muted-foreground">{t('leadsImport.how_read.orderHelp')}</p>
                        <div className="igr:mt-2 igr:grid igr:gap-2 igr:sm:grid-cols-2 igr:lg:grid-cols-1">
                            {(['dmy', 'mdy'] as DateOrder[]).map((key) => (
                                <ChoiceCard key={key} name="igr-import-order" value={key} size="sm" checked={order === key} onChange={() => onChange({ order: key })} title={long(dates[key])} />
                            ))}
                        </div>
                        <FieldError className="igr:mt-1.5" message={order === null ? missing : undefined} />
                    </fieldset>
                ) : null}
                {asksCurrency ? (
                    <Field label={t('leadsImport.how_read.currency')} hint={currency === workspace.currency ? t('leadsImport.how_read.currencyHelp') : t('leadsImport.how_read.currencyConvert', { currency: workspace.currency })}>
                        {(field) => (
                            <Select {...field} value={currency} onChange={(e) => onChange({ currency: e.target.value })}>
                                {[...new Set([workspace.currency, currency, ...CURRENCIES])].map((c) => (
                                    <option key={c} value={c}>
                                        {t(`currencies.${c}`, { defaultValue: c })}
                                    </option>
                                ))}
                            </Select>
                        )}
                    </Field>
                ) : null}
                {phones ? (
                    <Field label={t('leadsImport.how_read.country')} hint={t('leadsImport.how_read.countryHelp')}>
                        {(field) => (
                            <Select {...field} value={country} onChange={(e) => onChange({ country: e.target.value })}>
                                {[...new Set([workspace.country, country, ...COUNTRIES])].map((c) => (
                                    <option key={c} value={c}>
                                        {t(`countries.${c}`, { defaultValue: c })}
                                    </option>
                                ))}
                            </Select>
                        )}
                    </Field>
                ) : null}
            </div>
        </Card>
    );
}
