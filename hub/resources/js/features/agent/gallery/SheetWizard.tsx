import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { useSheetFile, useSheets } from '@/features/sheets/api';
import { useWorkspace } from '@/hooks/useWorkspace';
import type { AgentAction } from '../actions';
import { useSheetTable } from './api';
import type { DataWord } from './DataText';
import { CustomerTexts, NameFields, WizardFoot } from './Finish';
import { galleryIcon } from './icons';
import { askedList, CODE_NAME, fixStep, knownOfTable, namedBy, newSheetDraft, sampleOf, settle, sheetChanged, sheetDraftOf, sheetPayload, sheetPrint, sheetProblems } from './model';
import { forgetSheet, recallSame, rememberSheet } from './pending';
import { ProblemNote } from './ProblemNote';
import { ColumnsStep, SheetStep } from './SheetSteps';
import { NoteTest, SearchTest } from './SheetTests';
import { type Fix, type SheetDraft, sheetDetail, type SheetUse, type Trouble, type WizardStep } from './types';
import { useWizard } from './useWizard';
import { useChatWords } from './words';
import { StepTitle, Wizard } from './Wizard';

const placeOf = (d: SheetDraft): string => (d.sheet === null ? '' : `${d.sheet.file_id}#${String(d.sheet.tab_id)}#${String(d.row ?? '')}`);

/**
 * «Buscar en una hoja» y «Anotar en una hoja» (0.90.0, docs/diseno/conexiones-abiertas.md §2.3 y §2.4), en tres pasos: la hoja, las columnas y la
 * prueba. Lo que se lleva hecho queda en la pestaña del navegador, para poder ir a conectar Google Sheets y volver.
 */
export function SheetWizard({ type, action, startAt, variables, onBack, onDone, onDirty }: { type: SheetUse; action: AgentAction | null; startAt: WizardStep; variables: readonly string[]; onBack: (() => void) | null; onDone: () => void; onDirty: (dirty: boolean) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const ws = workspace.id;
    const lookup = type === 'sheet_lookup';
    const id = action?.id ?? null;
    const [base] = useState(() =>
        action
            ? sheetDraftOf(action)
            : newSheetDraft(type, {
                  name: t(`actionGallery.new.${type}.name`),
                  when: t(`actionGallery.new.${type}.when`),
                  done: lookup ? '' : t('actionGallery.new.sheet_append.done', { code: `{{${CODE_NAME}}}` }),
              }),
    );
    const [kept] = useState(() => recallSame(ws, type, id));
    const [draft, setDraft] = useState(kept?.draft ?? base);
    const [resumed, setResumed] = useState(kept !== null);
    const [round, setRound] = useState(0);
    const set = (patch: Partial<SheetDraft>) => setDraft((d) => ({ ...d, ...patch }));

    const read = useSheetTable(ws, { sheet: draft.sheet, row: draft.row, action: id });
    const table = draft.sheet === null ? undefined : read.query.data;
    // La hoja que se acaba de leer se asienta sobre lo elegido: al cambiar de hoja queda lo que también está en la nueva.
    const [settled, setSettled] = useState(() => (action !== null || kept !== null ? { place: placeOf(draft), read: '' } : null));
    if (table !== undefined) {
        const now = { place: placeOf(draft), read: `${String(table.header_row)}#${String(table.empty)}` };
        if (settled?.place !== now.place || settled.read !== now.read) {
            setSettled(now);
            setDraft(settle(draft, table, settled !== null && settled.place !== now.place));
        }
    }

    const payload = sheetPayload(draft);
    const print = sheetPrint(draft);
    const changed = sheetChanged(draft, base);
    const wizard = useWizard({
        kind: 'sheet-actions',
        action,
        startAt: kept?.step ?? startAt,
        app: null,
        payload,
        problems: sheetProblems(draft, table ?? null, variables),
        print,
        savedPrint: action === null ? null : sheetPrint(base),
        changed,
        onDone,
    });
    useEffect(() => onDirty(changed), [changed, onDirty]);
    // «Seguimos donde la dejaste» se dice al llegar; al pasar a otro paso ya no hace falta.
    if (resumed && wizard.step !== (kept?.step ?? startAt)) setResumed(false);

    const offline = useSheets(ws).data?.connected === false;
    const { step } = wizard;
    useEffect(() => {
        if (offline || (changed && draft.sheet !== null)) rememberSheet(ws, { draft, step, action: id });
        else if (recallSame(ws, type, id) !== null) forgetSheet(ws);
    }, [ws, type, id, offline, changed, draft, step]);

    const file = useSheetFile(ws, lookup || offline ? null : (draft.sheet?.file_id ?? null)).data;
    const url = file === undefined || draft.sheet === null ? null : `${file.url.split('#')[0] ?? file.url}#gid=${String(draft.sheet.tab_id)}`;
    const known = table === undefined ? [] : knownOfTable(table);
    const by = namedBy(draft.said, known);
    const example = known.find((k) => k.title === draft.said[by]?.title && k.n === draft.said[by].n)?.example ?? '';
    const asked = askedList(draft.filled);
    const chat = useChatWords();
    const data: DataWord[] = asked.map((f) => ({ key: f.key, label: f.label, sample: sampleOf(f) === '' ? f.label : sampleOf(f) }));
    const problem = current(wizard.current)?.problem ?? null;
    const goFix = (fix: Fix | null) => {
        const to = fixStep(fix);
        if (to !== null) wizard.go(to);
    };
    const test = { payload, print, ready: wizard.ready, onProven: wizard.proven, onRefused: wizard.refuse, onFix: (trouble: Trouble) => goFix(trouble.fix) };

    return (
        <Wizard
            icon={galleryIcon(type)}
            title={wizard.current?.name ?? t(`actionGallery.cards.${type}.name`)}
            help={t(`actionGallery.cards.${type}.does`)}
            current={wizard.current}
            changed={changed}
            steps={[t('actionGallery.steps.sheet'), t(lookup ? 'actionGallery.steps.columns' : 'actionGallery.steps.data'), t('actionGallery.steps.test')]}
            step={step}
            onStep={wizard.go}
            flagged={wizard.flagged}
            onBack={onBack}
            notice={
                <>
                    {resumed ? (
                        <Callout
                            tone="info"
                            action={
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    onClick={() => {
                                        setDraft(base);
                                        setSettled(action === null ? null : { place: placeOf(base), read: '' });
                                        setRound((r) => r + 1);
                                        setResumed(false);
                                        wizard.go(startAt);
                                    }}
                                >
                                    {t('actionGallery.pending.restart')}
                                </Button>
                            }
                        >
                            {t('actionGallery.pending.resumed')}
                        </Callout>
                    ) : null}
                    {wizard.trouble ? (
                        <ProblemNote trouble={wizard.trouble} onFix={() => goFix(wizard.trouble?.fix ?? null)} />
                    ) : problem !== null && !wizard.current?.down && !changed ? (
                        <ProblemNote trouble={problem} onFix={() => goFix(problem.fix)} />
                    ) : null}
                </>
            }
            foot={<WizardFoot wizard={wizard} onBack={action === null ? wizard.go : null} />}
        >
            {step === 0 ? (
                <SheetStep draft={draft} onPick={(sheet) => set({ sheet, row: null })} onRow={(row) => set({ row })} read={read} error={wizard.problemAt('sheet')} round={round} />
            ) : step === 1 ? (
                <ColumnsStep draft={draft} set={set} read={read} problemAt={wizard.problemAt} onSheet={() => wizard.go(0)} />
            ) : (
                <>
                    <StepTitle title={t(lookup ? 'actionGallery.search.title' : 'actionGallery.note.title')} help={t(lookup ? 'actionGallery.search.help' : 'actionGallery.note.intro')} />
                    {lookup ? <SearchTest {...test} example={example.slice(0, 80)} by={by} /> : <NoteTest {...test} fields={asked} url={url} />}
                    <NameFields draft={draft} set={set} problemAt={wizard.problemAt} wizard={wizard} kind={lookup ? 'read' : 'write'} />
                    {lookup ? null : (
                        <CustomerTexts
                            draft={draft}
                            set={set}
                            problemAt={wizard.problemAt}
                            wizard={wizard}
                            confirmWords={[...data, ...chat]}
                            doneWords={[{ key: CODE_NAME, label: t('actionGallery.words.code'), sample: 'AB12-CD34' }, ...data, ...chat]}
                        />
                    )}
                </>
            )}
        </Wizard>
    );
}

const current = (action: AgentAction | null) => (action === null ? null : sheetDetail(action));
