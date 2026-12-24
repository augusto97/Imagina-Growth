import { ExternalLink, FolderOpen, Plus } from 'lucide-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Field } from '@/components/ui/field';
import { Input, Select } from '@/components/ui/input';
import { ListInput } from '@/components/ui/list-input';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { blockedByError } from '@/lib/staleQuery';
import { sheetMessage, sheetProblem, type SheetFile, useCreateSheetFile, useSheetFile, useSheets, type SheetPick } from './api';
import { usePickSheet } from './usePickSheet';

/** La tarjeta de Google Sheets en Conexiones. */
export const sheetsCard = (ws: string) => `/w/${ws}/conexiones?tarjeta=sheets`;

/**
 * Elegir una hoja de Google y una de sus pestañas (0.90.0, docs/diseno/conexiones-abiertas.md §2.1): una de las que ya se usan aquí, otra
 * de su Google o una nueva. Sin cuenta conectada dice dónde conectarla; si Google no deja abrir la hoja, dice por qué y qué hacer. Con una
 * sola pestaña no pregunta cuál.
 */
export function SheetChooser({ value, onChange, error }: { value: SheetPick | null; onChange: (pick: SheetPick | null) => void; error?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const sheets = useSheets(workspace.id);
    const [chosen, setChosen] = useState<string | null>(value?.file_id ?? null);
    const [creating, setCreating] = useState(false);
    const { pick, picking } = usePickSheet(workspace.id);
    const file = useSheetFile(workspace.id, sheets.data?.connected ? chosen : null);
    const opened = file.data;
    const picked = value !== null && value.file_id === chosen ? value : null;

    const only = opened !== undefined && opened.tabs.length === 1 && picked === null ? opened : null;
    useEffect(() => {
        const tab = only?.tabs[0];
        if (only && tab) onChange({ file_id: only.id, file_name: only.name, tab_id: tab.id, tab_name: tab.name });
        // `onChange` cambia en cada pintada: lo que decide es la hoja que se acaba de abrir.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [only]);

    if (blockedByError(sheets)) return <ErrorState error={sheets.error} onRetry={() => void sheets.refetch()} />;
    if (sheets.data === undefined) return <Skeleton className="igr:h-24 igr:w-full" />;
    if (!sheets.data.connected) {
        return (
            <Callout
                tone="info"
                title={t('sheets.connect.title')}
                action={
                    <Button asChild size="sm">
                        <Link to={sheetsCard(workspace.id)}>{t('sheets.connect.action')}</Link>
                    </Button>
                }
            >
                {t('sheets.connect.body')}
            </Callout>
        );
    }

    const names = new Map(sheets.data.files.map((f) => [f.id, f.name]));
    if (value) names.set(value.file_id, names.get(value.file_id) ?? value.file_name);
    if (opened) names.set(opened.id, opened.name);
    const files = [...names].map(([id, name]) => ({ id, name }));
    const problem = sheetProblem(file.error);
    const search = async () => {
        const found = await pick();
        if (!found) return;
        setChosen(found.id);
        onChange(null);
    };
    const created = (made: SheetFile) => {
        const tab = made.tabs[0];
        setChosen(made.id);
        setCreating(false);
        onChange(tab ? { file_id: made.id, file_name: made.name, tab_id: tab.id, tab_name: tab.name } : null);
    };

    return (
        <div className="igr:space-y-3">
            <Field label={t('sheets.file')} hint={files.length === 0 ? t('sheets.noFiles') : t('sheets.fileHint')} error={chosen === null ? error : undefined}>
                {(field) => (
                    <Select
                        {...field}
                        value={chosen ?? ''}
                        disabled={files.length === 0}
                        onChange={(e) => {
                            setChosen(e.target.value === '' ? null : e.target.value);
                            onChange(null);
                        }}
                    >
                        <option value="">{t('sheets.pickFile')}</option>
                        {files.map((f) => (
                            <option key={f.id} value={f.id}>
                                {f.name}
                            </option>
                        ))}
                    </Select>
                )}
            </Field>
            {creating ? (
                <NewSheet onCreated={created} onCancel={() => setCreating(false)} />
            ) : (
                <div className="igr:flex igr:flex-wrap igr:gap-2">
                    {sheets.data.picker ? (
                        <Button type="button" size="sm" variant="outline" onClick={() => void search()} loading={picking}>
                            {picking ? null : <FolderOpen aria-hidden />}
                            {t('sheets.picker.open')}
                        </Button>
                    ) : null}
                    <Button type="button" size="sm" variant="outline" onClick={() => setCreating(true)}>
                        <Plus aria-hidden />
                        {t('sheets.create.open')}
                    </Button>
                    {opened ? (
                        <Button asChild size="sm" variant="ghost">
                            <a href={opened.url} target="_blank" rel="noopener noreferrer">
                                <ExternalLink aria-hidden />
                                {t('sheets.open')}
                            </a>
                        </Button>
                    ) : null}
                </div>
            )}
            {file.isLoading ? <Skeleton className="igr:h-9 igr:w-full" /> : null}
            {blockedByError(file) ? (
                <Callout
                    tone="danger"
                    title={t('sheets.cantOpen')}
                    action={
                        problem === 'auth' ? (
                            <Button asChild size="sm" variant="outline">
                                <Link to={sheetsCard(workspace.id)}>{t('sheets.reconnect')}</Link>
                            </Button>
                        ) : (
                            <Button size="sm" variant="outline" onClick={() => void file.refetch()} loading={file.isFetching}>
                                {t('common.retry')}
                            </Button>
                        )
                    }
                >
                    {sheetMessage(file.error) ?? t('errors.generic')}
                </Callout>
            ) : null}
            {opened && opened.tabs.length === 0 ? <Callout tone="warning">{t('sheets.noTabs')}</Callout> : null}
            {opened && opened.tabs.length > 1 ? (
                <Field label={t('sheets.tab')} error={error}>
                    {(field) => (
                        <Select
                            {...field}
                            value={picked?.tab_id ?? ''}
                            onChange={(e) => {
                                const tab = opened.tabs.find((x) => String(x.id) === e.target.value);
                                onChange(tab ? { file_id: opened.id, file_name: opened.name, tab_id: tab.id, tab_name: tab.name } : null);
                            }}
                        >
                            <option value="">{t('sheets.pickTab')}</option>
                            {opened.tabs.map((x) => (
                                <option key={x.id} value={x.id}>
                                    {x.name}
                                </option>
                            ))}
                        </Select>
                    )}
                </Field>
            ) : null}
        </div>
    );
}

/** Una hoja nueva en su Google, con los títulos que diga. Los campos no envían el formulario donde esté el selector. */
function NewSheet({ onCreated, onCancel }: { onCreated: (file: SheetFile) => void; onCancel: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const create = useCreateSheetFile(workspace.id);
    const [name, setName] = useState('');
    const [titles, setTitles] = useState<string[]>([]);
    const [missing, setMissing] = useState(false);
    const submit = () => {
        setMissing(name.trim() === '');
        if (name.trim() !== '') create.mutate({ name: name.trim(), columns: titles.map((title) => ({ title })) }, { onSuccess: onCreated });
    };
    const onKeyDown = (e: React.KeyboardEvent) => {
        if (e.key !== 'Enter') return;
        e.preventDefault();
        submit();
    };
    return (
        <div role="group" aria-label={t('sheets.create.open')} className="igr:space-y-3 igr:rounded-lg igr:border igr:p-3">
            <Field label={t('sheets.create.name')} error={missing ? t('sheets.create.nameNeeded') : undefined}>
                {(field) => <Input {...field} autoFocus value={name} maxLength={100} onChange={(e) => setName(e.target.value)} onKeyDown={onKeyDown} />}
            </Field>
            <Field label={t('sheets.create.titles')} hint={t('sheets.create.titlesHint')} optional>
                {(field) => <ListInput {...field} value={titles} onValueChange={setTitles} onKeyDown={onKeyDown} />}
            </Field>
            {create.isError ? <Callout tone="danger">{sheetMessage(create.error) ?? t('errors.generic')}</Callout> : null}
            <div className="igr:flex igr:flex-wrap igr:gap-2">
                <Button type="button" size="sm" onClick={submit} loading={create.isPending}>
                    {t('sheets.create.action')}
                </Button>
                <Button type="button" size="sm" variant="ghost" onClick={onCancel}>
                    {t('common.cancel')}
                </Button>
            </div>
        </div>
    );
}
