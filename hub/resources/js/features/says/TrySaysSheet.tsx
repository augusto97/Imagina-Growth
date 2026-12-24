import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Field } from '@/components/ui/field';
import { Textarea } from '@/components/ui/input';
import { Progress } from '@/components/ui/progress';
import { Sheet, SheetBody, SheetContent, SheetDescription, SheetFooter, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { formatDateTime, formatNumber } from '@/lib/format';
import { blockedByError } from '@/lib/staleQuery';
import { samePhrase, type Trial, type TrialRow, useSays, useStartTrial, useTrial } from './api';
import { aboutMoney, PHRASE_MAX } from './SaysField';

/**
 * «Pruébala con tus chats» (0.93.0): en qué mensajes de las últimas dos semanas habría dicho que sí, con la frase marcada, y unos en los que no.
 * La idea se corrige aquí mismo y se vuelve a probar hasta que atina.
 */
export function TrySaysSheet({ open, phrase, onOpenChange, onUse }: { open: boolean; phrase: string; onOpenChange: (open: boolean) => void; onUse: (phrase: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const says = useSays(workspace.id, open);
    const start = useStartTrial(workspace.id);
    const [idea, setIdea] = useState(phrase);
    const [trialId, setTrialId] = useState<string | null>(null);
    const [from, setFrom] = useState(phrase);
    const query = useTrial(workspace.id, open ? trialId : null);
    const trial = query.data;
    // Si la cambiaron en el campo de afuera, se empieza con esa.
    if (phrase !== from) {
        setFrom(phrase);
        setIdea(phrase);
    }
    const running = start.isPending || trial?.status === 'running';
    const failed = start.error;
    const fieldError = isApiError(failed, 'validation') ? failed.fieldErrors.phrase : undefined;
    const info = says.data?.trial;
    const left = trial?.left ?? info?.left;
    const locale = workspace.locale;
    const run = () => start.mutate(idea, { onSuccess: (next) => setTrialId(next.id) });

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent className="igr:max-w-xl">
                <SheetHeader>
                    <SheetTitle>{t('says.try.title')}</SheetTitle>
                    <SheetDescription>{t('says.try.help')}</SheetDescription>
                </SheetHeader>
                <SheetBody className="igr:space-y-5">
                    <form
                        className="igr:space-y-2"
                        onSubmit={(e) => {
                            e.preventDefault();
                            if (!running && idea.trim() !== '') run();
                        }}
                    >
                        <Field label={t('says.label')} error={fieldError}>
                            {(field) => (
                                <Textarea
                                    {...field}
                                    rows={2}
                                    maxLength={PHRASE_MAX}
                                    value={idea}
                                    onChange={(e) => setIdea(e.target.value.replace(/\n/g, ' '))}
                                    onKeyDown={(e) => {
                                        if (e.key === 'Enter' && !e.nativeEvent.isComposing) {
                                            e.preventDefault();
                                            e.currentTarget.form?.requestSubmit();
                                        }
                                    }}
                                />
                            )}
                        </Field>
                        <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-3 igr:gap-y-1.5">
                            <Button type="submit" size="sm" loading={running} disabled={idea.trim() === '' || left === 0}>
                                {t(trial === undefined ? 'says.try.run' : 'says.try.again')}
                            </Button>
                            {info ? (
                                <span className="igr:min-w-0 igr:flex-1 igr:basis-52 igr:text-caption igr:text-muted-foreground">
                                    {trial === undefined ? `${t(info.cost !== null ? 'says.try.spend' : 'says.try.time', { seconds: info.seconds, money: aboutMoney(info.cost ?? 0, says.data?.cost.currency ?? workspace.currency, locale, t) })} ` : null}
                                    {left !== undefined ? t('says.try.left', { count: left }) : null}
                                </span>
                            ) : null}
                        </div>
                    </form>
                    {failed && fieldError === undefined ? <Callout tone="danger">{errorMessage(failed, t)}</Callout> : null}
                    {blockedByError(query) && trial === undefined ? <Callout tone="danger">{errorMessage(query.error, t)}</Callout> : null}
                    {trial ? <TrialResult trial={trial} /> : null}
                </SheetBody>
                <SheetFooter>
                    <Button variant="ghost" onClick={() => onOpenChange(false)}>
                        {t('common.close')}
                    </Button>
                    {!samePhrase(idea, phrase) && idea.trim() !== '' ? (
                        <Button
                            onClick={() => {
                                onUse(idea.trim());
                                onOpenChange(false);
                            }}
                        >
                            {t('says.try.use')}
                        </Button>
                    ) : null}
                </SheetFooter>
            </SheetContent>
        </Sheet>
    );
}

function TrialResult({ trial }: { trial: Trial }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const n = (value: number) => formatNumber(value, workspace.locale);
    const running = trial.status === 'running';

    return (
        <div className="igr:space-y-5">
            <div className="igr:space-y-2" aria-live="polite">
                {running ? (
                    <>
                        <p className="igr:text-support igr:text-muted-foreground">{trial.total === 0 ? t('says.try.choosing') : t('says.try.reading', { read: n(trial.read), total: n(trial.total) })}</p>
                        <Progress value={trial.total === 0 ? 0 : trial.read / trial.total} label={t('says.try.progress')} />
                    </>
                ) : null}
                {trial.error ? <Callout tone="warning" title={trial.read > 0 ? t('says.try.stopped', { read: n(trial.read), total: n(trial.total) }) : t('says.try.failed')}>{trial.error}</Callout> : null}
                {trial.status === 'done' && trial.total === 0 ? <p className="igr:text-support igr:text-muted-foreground">{t('says.try.noMessages', { days: trial.days })}</p> : null}
                {!running && trial.read > 0 ? (
                    <>
                        <h3 className="igr:text-heading igr:font-semibold">{trial.yes_count === 0 ? t('says.try.none', { count: trial.read, n: n(trial.read) }) : t('says.try.yes', { count: trial.yes_count, n: n(trial.yes_count), total: n(trial.read) })}</h3>
                        <p className="igr:text-support igr:text-muted-foreground">
                            {trial.yes_count === 0 ? t('says.try.noneHelp') : t('says.try.yesHelp')} {trial.found > trial.total ? t('says.try.sample', { found: n(trial.found), total: n(trial.total) }) : null}
                        </p>
                    </>
                ) : null}
            </div>
            {trial.yes.length > 0 ? <Rows rows={trial.yes} label={t('says.try.yesList')} hidden={trial.yes_count - trial.yes.length} /> : null}
            {!running && trial.no.length > 0 ? (
                <section className="igr:space-y-2">
                    <h3 className="igr:text-support igr:font-semibold">{t('says.try.no')}</h3>
                    <Rows rows={trial.no} label={t('says.try.no')} />
                </section>
            ) : null}
        </div>
    );
}

function Rows({ rows, label, hidden = 0 }: { rows: TrialRow[]; label: string; hidden?: number }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    return (
        <>
            <ul aria-label={label} className="igr:divide-y igr:rounded-xl igr:border">
                {rows.map((row) => (
                    <li key={row.id} className="igr:space-y-1 igr:px-3.5 igr:py-3">
                        <p className="igr:flex igr:flex-wrap igr:items-baseline igr:justify-between igr:gap-x-3 igr:text-caption igr:text-muted-foreground">
                            <Link to={`/w/${workspace.id}/bandeja/${row.conversation}`} target="_blank" className="igr:font-medium igr:text-foreground igr:hover:underline">
                                {row.name}
                                <span className="igr:sr-only"> {t('says.try.openChat')}</span>
                            </Link>
                            <span>
                                {row.kind !== null ? `${t(`says.try.kind.${row.kind}`)} · ` : null}
                                {formatDateTime(row.at, workspace.locale)}
                            </span>
                        </p>
                        <p className="igr:text-support igr:break-words">
                            {row.before}
                            {row.mark !== '' ? <mark className="igr:rounded igr:bg-warning-soft igr:px-0.5 igr:font-medium igr:text-foreground">{row.mark}</mark> : null}
                            {row.after}
                        </p>
                    </li>
                ))}
            </ul>
            {hidden > 0 ? <p className="igr:text-caption igr:text-muted-foreground">{t('says.try.more', { count: hidden })}</p> : null}
        </>
    );
}
