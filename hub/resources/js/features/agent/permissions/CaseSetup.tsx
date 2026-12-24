import { type SyntheticEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field } from '@/components/ui/field';
import { Select, Textarea } from '@/components/ui/input';
import { TOUCH_LINE } from '@/components/ui/touch';
import { useSaveCaseSettings } from '@/features/cases/api';
import { useCasePeople, useCaseTeams } from '@/features/cases/people';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import type { ActionMode } from '../actions';
import { handoffLink } from '../origin';
import { caseDetail, type OwnThing } from './permissions';

/*
 * «Abrir un caso» en Agente → Acciones (0.92.0, docs/diseno/casos-pqr-ayuda.md §3): al prenderlo se dice cuándo lo abre y a quién le llega. Lo
 * primero va con el permiso del agente; lo segundo es el mismo ajuste de Casos → Ajustes, y vale también para los que llegan por la página.
 */

/** Lo más largo que se guarda (`OwnThings::CASE_WHEN_MAX`): va en cada respuesta del agente. */
const WHEN_MAX = 500;

/** Lo que manda `agent/permissions` de esta fila. */
export interface CaseDetail {
    /** Cuándo lo abre, con las palabras del negocio o las de siempre. */
    when: string;
    default: string;
    custom: boolean;
    kinds: string[];
    /** A quién le llegan; null, a quien los tome. */
    to: { type: 'person' | 'team'; id: string; name: string } | null;
    /** Hoy las quejas pasan derecho a una persona, así que el agente no alcanza a preguntar nada. */
    complaints_pass: boolean;
}

/** Lo que se eligió en la ventana. `who`: `usr_…`, `itm_…` o vacío. */
export interface CaseSetup {
    detail: CaseDetail;
    /** Quien la prende ya leyó qué significa que algo se haga solo. */
    understood: boolean;
}

type OpenMode = Exclude<ActionMode, 'off'>;

/** Con quién quedó y cuándo lo abre, debajo de la fila; y lo que hoy le impide abrirlos. */
export function CaseSummary({ row }: { row: OwnThing }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const c = caseDetail(row);
    if (c === null || row.mode === 'off') return null;
    return (
        <>
            <dl className="igr:space-y-1 igr:pt-1 igr:text-support">
                <div>
                    <dt className="igr:inline igr:text-muted-foreground">{t('casesAgent.when')}</dt> <dd className="igr:inline igr:break-words">{c.when}</dd>
                </div>
                <div>
                    <dt className="igr:inline igr:text-muted-foreground">{t('casesAgent.to')}</dt> <dd className="igr:inline igr:break-words">{c.to?.name ?? t('casesAgent.anyone')}</dd>
                </div>
            </dl>
            {c.complaints_pass ? (
                <p className="igr:text-support igr:text-warning">
                    {t('casesAgent.passes')}{' '}
                    <Link className={cn('igr:font-medium igr:text-primary igr:hover:underline', TOUCH_LINE)} to={handoffLink(workspace.id)}>
                        {t('casesAgent.passesGo')}
                    </Link>
                </p>
            ) : null}
        </>
    );
}

/** Prenderlo, o cambiar cuándo y a quién. La primera vez que algo se hace solo se explica aquí mismo: una ventana y no dos. */
export function CaseSetupDialog({ mode, setup, on, loading, onClose, onSave }: { mode: OpenMode | null; setup: CaseSetup; on: boolean; loading: boolean; onClose: () => void; onSave: (mode: OpenMode, when: string) => void }) {
    const { t } = useTranslation();
    return (
        <Dialog open={mode !== null} onOpenChange={(o) => (!o ? onClose() : undefined)}>
            {mode !== null ? (
                <DialogContent className="igr:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>{t('casesAgent.title')}</DialogTitle>
                        <DialogDescription>{t(`casesAgent.how.${mode}`)}</DialogDescription>
                    </DialogHeader>
                    <SetupForm mode={mode} setup={setup} on={on} loading={loading} onClose={onClose} onSave={onSave} />
                </DialogContent>
            ) : null}
        </Dialog>
    );
}

function SetupForm({ mode, setup, on, loading, onClose, onSave }: { mode: OpenMode; setup: CaseSetup; on: boolean; loading: boolean; onClose: () => void; onSave: (mode: OpenMode, when: string) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { detail } = setup;
    const [when, setWhen] = useState(detail.when);
    const had = detail.to?.id ?? '';
    const [who, setWho] = useState(had);
    const save = useSaveCaseSettings(workspace.id);
    const people = useCasePeople(workspace.id).data?.data ?? [];
    const teams = useCaseTeams(workspace.id).data?.data ?? [];
    // Mientras carga la lista, quien ya los recibe se ve elegido.
    const more = detail.to !== null && ![...people, ...teams].some((p) => p.id === detail.to?.id) ? detail.to : null;
    const explain = mode === 'alone' && !setup.understood;
    const busy = loading || save.isPending;
    const submit = (e: SyntheticEvent) => {
        e.preventDefault();
        if (busy) return;
        const text = when.trim();
        // Vacío o igual al de siempre: el de siempre.
        const next = text === detail.default ? '' : text;
        const done = () => onSave(mode, next);
        // Primero a quién: si eso no queda, no se prende nada.
        if (who === had) done();
        else save.mutate({ owner: who.startsWith('usr_') ? who : null, team: who.startsWith('itm_') ? who : null }, { onSuccess: done });
    };
    return (
        <form className="igr:space-y-4" onSubmit={submit} noValidate>
            <Field label={t('casesAgent.whenLabel')} hint={t('casesAgent.whenHint')}>
                {(field) => <Textarea {...field} rows={3} maxLength={WHEN_MAX} readOnly={busy} placeholder={detail.default} value={when} onChange={(e) => setWhen(e.target.value)} />}
            </Field>
            {when.trim() !== detail.default ? (
                <Button type="button" variant="link" size="sm" className="igr:-mt-2 igr:h-auto igr:px-0" disabled={busy} onClick={() => setWhen(detail.default)}>
                    {t('casesAgent.whenBack')}
                </Button>
            ) : null}
            <Field label={t('casesAgent.whoLabel')} hint={t(`casesAgent.whoHint.${who === '' ? 'anyone' : who.startsWith('itm_') ? 'team' : 'person'}`)} error={save.isError ? errorMessage(save.error, t) : undefined}>
                {(field) => (
                    <Select {...field} disabled={busy} value={who} onChange={(e) => (setWho(e.target.value), save.reset())}>
                        <option value="">{t('casesAgent.whoAnyone')}</option>
                        {more !== null ? <option value={more.id}>{more.name}</option> : null}
                        {teams.length > 0 ? (
                            <optgroup label={t('casesAgent.teams')}>
                                {teams.map((g) => (
                                    <option key={g.id} value={g.id}>
                                        {g.name}
                                    </option>
                                ))}
                            </optgroup>
                        ) : null}
                        {people.length > 0 ? (
                            <optgroup label={t('casesAgent.people')}>
                                {people.map((p) => (
                                    <option key={p.id} value={p.id}>
                                        {p.name}
                                    </option>
                                ))}
                            </optgroup>
                        ) : null}
                    </Select>
                )}
            </Field>
            <p className="igr:text-support igr:text-muted-foreground">
                {t('casesAgent.days')}{' '}
                <Link className={cn('igr:font-medium igr:text-primary igr:hover:underline', TOUCH_LINE)} to={`/w/${workspace.id}/casos/ajustes`}>
                    {t('casesAgent.daysGo')}
                </Link>
            </p>
            {explain ? (
                <ul className="igr:list-disc igr:space-y-1.5 igr:pl-5 igr:text-support igr:text-muted-foreground">
                    <li>{t('casesAgent.alone.nobody')}</li>
                    <li>{t('casesAgent.alone.promise')}</li>
                    <li>{t('casesAgent.alone.change')}</li>
                </ul>
            ) : null}
            <DialogFooter>
                <Button type="button" variant="outline" disabled={busy} onClick={onClose}>
                    {t('common.cancel')}
                </Button>
                <Button type="submit" loading={busy}>
                    {t(explain ? 'casesAgent.alone.confirm' : on ? 'common.save' : 'casesAgent.turnOn')}
                </Button>
            </DialogFooter>
        </form>
    );
}
