import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { randomToken } from '@/features/platform/settings-model';
import { useWorkspace } from '@/hooks/useWorkspace';
import type { AgentAction } from '../actions';
import { useAppOptions } from './api';
import { ConnectStep } from './AppConnect';
import { DataStep } from './AppData';
import { AppTry } from './AppTry';
import type { DataWord } from './DataText';
import { CustomerTexts, NameFields, WizardFoot } from './Finish';
import { galleryIcon } from './icons';
import { appDraftOf, appPayload, appPrint, appProblems, askedList, connects, fixStep, knownOfApp, sampleOf, settleApp } from './model';
import { ProblemNote } from './ProblemNote';
import { appDetail, type AppDraft, type Fix, type GalleryApp, type WizardStep } from './types';
import { useWizard } from './useWizard';
import { useChatWords } from './words';
import { StepTitle, Wizard } from './Wizard';

/**
 * Una app de la lista (0.90.0, docs/diseno/conexiones-abiertas.md §3), en tres pasos: su clave, los datos y la prueba. La misma pantalla sirve para
 * todas: lo que cambia de una a otra está en su archivo (`resources/actions/*.json`).
 */
export function AppWizard({
    app,
    action,
    startAt,
    variables,
    onBack,
    onDone,
    onDirty,
    onOther,
    onWhole,
}: {
    app: GalleryApp;
    action: AgentAction | null;
    startAt: WizardStep;
    variables: readonly string[];
    onBack: (() => void) | null;
    onDone: () => void;
    onDirty: (dirty: boolean) => void;
    /** «Otra app»: conectarla con un enlace. */
    onOther: () => void;
    /** Cambiarla toda, con el editor de siempre. */
    onWhole: (() => void) | null;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    // Lo que se trae de esa app es de esta vez: al abrirla otra vez, con otra clave, no puede salir lo de antes.
    const [screen] = useState(randomToken);
    const id = action?.id ?? null;
    const [base] = useState(() => appDraftOf(app, action));
    const [draft, setDraft] = useState(base);
    // La clave no va en la memoria de las consultas: lo que cambia con ella es este número.
    const [version, setVersion] = useState(0);
    const detail = action === null ? null : appDetail(action);
    const saved = detail?.saved ?? {};
    const problems = appProblems(app, draft, { saved, variables });
    const payload = appPayload(app, draft);
    const print = appPrint(app, draft);
    const changed = JSON.stringify(payload) !== JSON.stringify(appPayload(app, base));
    const wizard = useWizard({ kind: 'app-actions', action, startAt, app, payload, problems, print, savedPrint: action === null ? null : appPrint(app, base), changed, onDone });
    useEffect(() => onDirty(changed), [changed, onDirty]);

    const connected = app.inputs.filter(connects).every((i) => !(`inputs.${i.key}` in problems));
    const choices = app.inputs.filter((i) => i.type === 'choice');
    const chosen = choices.map((i) => draft.inputs[i.key] ?? '');
    const asking = { screen, round: String(version), enabled: connected && wizard.step > 0, action: id };
    const table = useAppOptions(workspace.id, {
        screen,
        input: 'columns',
        round: [asking.round, ...chosen].join('#'),
        enabled: asking.enabled && app.columns?.reads === true && chosen.every((c) => c !== ''),
        body: { template: draft.template, inputs: draft.inputs, ...(id === null ? {} : { action: id }) },
    });
    // Las columnas que se acaban de traer se asientan sobre lo elegido: al cambiar de tabla queda lo que también está en la nueva.
    const place = [...app.inputs.filter((i) => connects(i) && i.type !== 'secret').map((i) => draft.inputs[i.key] ?? ''), ...chosen].join('#');
    const [settled, setSettled] = useState<{ place: string; at: number } | null>(action === null ? null : { place, at: 0 });
    if (table.data !== undefined && (settled?.place !== place || settled.at !== table.dataUpdatedAt)) {
        setSettled({ place, at: table.dataUpdatedAt });
        setDraft(settleApp(app, draft, table.data, settled !== null && settled.place !== place));
    }

    const input = (key: string, value: string) => {
        setDraft((d) => ({ ...d, inputs: { ...d.inputs, [key]: value } }));
        setVersion((v) => v + 1);
    };
    const forget = (key: string, on: boolean) => {
        setDraft((d) => ({ ...d, forget: on ? [...d.forget, key] : d.forget.filter((k) => k !== key) }));
        setVersion((v) => v + 1);
    };
    const goFix = (fix: Fix | null) => {
        const to = fixStep(fix);
        if (to !== null) wizard.go(to);
    };
    const set = (patch: Partial<AppDraft>) => setDraft((d) => ({ ...d, ...patch }));
    const mode = app.columns?.mode;
    // En una tabla se prueba con algo que sí está en ella: la primera fila, por la columna que se busca.
    const known = mode !== 'say' || app.columns === null || table.data === undefined ? [] : knownOfApp(app.columns, table.data);
    const inTable = known.find((k) => draft.said.some((c) => c.search && c.title === k.title))?.example ?? '';
    const fields = [...draft.fields, ...askedList(draft.filled)].map((f) => (inTable === '' ? f : { ...f, example: inTable }));
    const chat = useChatWords();
    const words: DataWord[] = [...fields.map((f) => ({ key: f.key, label: f.label, sample: sampleOf(f) === '' ? f.label : sampleOf(f) })), ...chat];
    const problem = wizard.current === null ? null : appDetail(wizard.current).problem;

    return (
        <Wizard
            icon={galleryIcon(app.icon)}
            title={wizard.current?.name ?? app.name}
            help={app.does}
            current={wizard.current}
            changed={changed}
            steps={[t('actionGallery.steps.connect'), t(mode === 'say' ? 'actionGallery.steps.columns' : 'actionGallery.steps.data'), t('actionGallery.steps.test')]}
            step={wizard.step}
            onStep={wizard.go}
            flagged={wizard.flagged}
            onBack={onBack}
            notice={
                wizard.trouble ? (
                    <ProblemNote trouble={wizard.trouble} onFix={() => goFix(wizard.trouble?.fix ?? null)} />
                ) : problem !== null && !wizard.current?.down && !changed ? (
                    <ProblemNote trouble={problem} onFix={() => goFix(problem.fix)} />
                ) : null
            }
            foot={<WizardFoot wizard={wizard} onBack={action === null ? wizard.go : null} onWhole={onWhole} />}
        >
            {wizard.step === 0 ? (
                <ConnectStep app={app} draft={draft} saved={saved} onInput={input} onForget={forget} problemAt={wizard.problemAt} onOther={onOther} />
            ) : wizard.step === 1 ? (
                <DataStep app={app} draft={draft} setDraft={setDraft} asking={asking} table={table} problemAt={wizard.problemAt} onFix={(trouble) => goFix(trouble.fix)} onConnect={() => wizard.go(0)} chat={chat} />
            ) : (
                <>
                    <StepTitle title={t('actionGallery.try.title')} help={app.kind === 'read' ? t('actionGallery.try.helpRead') : undefined} />
                    <AppTry
                        app={app}
                        payload={payload}
                        print={print}
                        action={id}
                        fields={fields}
                        ready={wizard.ready}
                        onProven={wizard.proven}
                        onRefused={wizard.refuse}
                        onFix={(trouble) => goFix(trouble.fix)}
                    />
                    <NameFields draft={draft} set={set} problemAt={wizard.problemAt} permission={wizard.current?.permission ?? (app.kind === 'read' ? 'alone' : 'customer')} />
                    {app.kind === 'write' ? <CustomerTexts draft={draft} set={set} problemAt={wizard.problemAt} confirmWords={words} doneWords={words} /> : null}
                </>
            )}
        </Wizard>
    );
}
