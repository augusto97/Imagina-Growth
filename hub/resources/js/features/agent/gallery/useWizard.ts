import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import type { AgentAction } from '../actions';
import { useActionStatus, useDeleteAction } from '../actionsApi';
import { useSaveReady } from './api';
import { type Foot, type FootButton, fixStep, footOf, problemsOfStep, stepOfPath, troubleOf } from './model';
import type { GalleryApp, Problems, Trouble, WizardStep } from './types';

/** Lo que apenas falta se calla hasta que la persona quiere seguir: nadie ha hecho nada mal todavía. */
const QUIET = new Set(['required', 'missing', 'pickOne', 'pickSheet', 'pickSearch', 'pickColumns', 'optionsRequired']);

const STEPS: readonly WizardStep[] = [0, 1, 2];

export interface WizardState {
    current: AgentAction | null;
    /** Le cambiaron el permiso, que vale en el momento: así quedó. */
    setCurrent: (action: AgentAction) => void;
    step: WizardStep;
    go: (step: WizardStep) => void;
    /** Lo que está mal en ese campo, en palabras; nada, si está bien o todavía no se ha intentado seguir. */
    problemAt: (path: string) => string | undefined;
    flagged: readonly WizardStep[];
    /** Lo que contestó la hoja o la otra app al guardar. */
    trouble: Trouble | null;
    foot: Foot;
    act: (button: FootButton) => void;
    /** ¿Está completo lo de antes de la prueba? Si falta algo, lo señala y lleva allá. */
    ready: () => boolean;
    /** La prueba salió bien con esto (`print`). */
    proven: (print: string) => void;
    /** El hub no aceptó lo que se probó: señala qué. */
    refuse: (error: unknown) => void;
    saving: boolean;
    pausing: boolean;
    deleting: boolean;
    pause: () => void;
    remove: () => void;
}

/**
 * Lo que comparten los asistentes de una hoja y de una app (0.90.0): los tres pasos, qué falta en cada uno, si ya se probó lo que se ve y guardar,
 * activar, pausar o borrar. Cada pantalla pone su borrador y su prueba.
 */
export function useWizard({
    kind,
    action,
    startAt,
    app,
    payload,
    problems,
    print,
    savedPrint,
    changed,
    onDone,
}: {
    kind: 'sheet-actions' | 'app-actions';
    action: AgentAction | null;
    startAt: WizardStep;
    app: GalleryApp | null;
    payload: Record<string, unknown>;
    problems: Problems;
    /** La huella de lo que se ve y la de la guardada: con la misma, la prueba de antes sigue valiendo. */
    print: string;
    savedPrint: string | null;
    changed: boolean;
    /** Se guardó o se borró: ya no hay nada a medias. */
    onDone: () => void;
}): WizardState {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const save = useSaveReady(workspace.id, kind);
    const status = useActionStatus(workspace.id);
    const erase = useDeleteAction(workspace.id);
    const [current, setCurrent] = useState(action);
    const [step, setStep] = useState<WizardStep>(startAt);
    const [tried, setTried] = useState<string | null>(null);
    const [asked, setAsked] = useState<readonly WizardStep[]>([]);
    // Lo que contestó el hub vale mientras no se cambie nada.
    const sent = JSON.stringify(payload);
    const [refused, setRefused] = useState<{ sent: string; fields: Record<string, string>; trouble: Trouble | null } | null>(null);
    const answer = refused?.sent === sent ? refused : null;

    const failing = current?.down != null;
    const kept = current !== null && !failing && print === savedPrint && current.tested_current && current.test_result?.ok === true;
    const foot = footOf({ current: current === null ? null : { status: current.status, failing }, changed, ready: tried === print || kept, step });

    const inStep = (s: WizardStep) => Object.keys(problemsOfStep(problems, s, app)).length > 0;
    const flagged = STEPS.filter((s) => (asked.includes(s) && inStep(s)) || Object.keys(answer?.fields ?? {}).some((path) => stepOfPath(path, app) === s));

    const problemAt = (path: string): string | undefined => {
        const said = answer?.fields[path];
        if (said !== undefined) return said;
        const p = problems[path];
        if (p === undefined) return undefined;
        if ('text' in p) return p.text;
        return QUIET.has(p.key) && !asked.includes(stepOfPath(path, app)) ? undefined : t(`actionGallery.problems.${p.key}`, p.values ?? {});
    };

    /** El primer paso con algo por arreglar, hasta `last`. Lo deja marcado y lleva allá. */
    const stopAt = (last: WizardStep): boolean => {
        const steps = STEPS.filter((s) => s <= last);
        const first = steps.find(inStep);
        setAsked((a) => [...new Set([...a, ...steps])]);
        if (first === undefined) return false;
        setStep(first);
        return true;
    };

    /** Lo que el hub no aceptó, al probar o al guardar: se señala en su paso y, si no es de la otra app, además se dice. */
    const refuse = (e: unknown) => {
        const trouble = troubleOf(e);
        const fields = isApiError(e, 'validation') ? e.fieldErrors : {};
        setRefused({ sent, fields, trouble });
        const [path] = Object.keys(fields);
        const to = trouble ? fixStep(trouble.fix) : path === undefined ? null : stepOfPath(path, app);
        if (to !== null) setStep(to);
        if (trouble === null) toast.error(errorMessage(e, t));
    };

    const store = (button: 'save' | 'draft' | 'activate' | 'resume') => {
        if (stopAt(2)) {
            toast.error(t('agent.actions.fixFirst'));
            return;
        }
        setRefused(null);
        save.mutate(
            { id: current?.id ?? null, payload, activate: button === 'activate' || button === 'resume' },
            {
                onSuccess: (saved) => {
                    if (button === 'activate') toast.success(t('agent.actions.activated'));
                    else if (button === 'resume') toast.success(t('agent.actions.down.back', { name: saved.name }));
                    else toast.success(t(saved.status === 'draft' && current?.status === 'active' ? 'actionGallery.savedOff' : 'agent.actions.saved'));
                    onDone();
                },
                onError: refuse,
            },
        );
    };

    return {
        current,
        setCurrent,
        step,
        go: setStep,
        problemAt,
        flagged,
        trouble: answer?.trouble ?? null,
        foot,
        act: (button) => {
            if (button === 'next') {
                if (!inStep(step)) setStep(step === 0 ? 1 : 2);
                setAsked((a) => (a.includes(step) ? a : [...a, step]));
            } else if (button === 'test') {
                if (!stopAt(1)) setStep(2);
            } else {
                store(button);
            }
        },
        ready: () => !stopAt(1),
        proven: setTried,
        refuse,
        saving: save.isPending,
        pausing: status.isPending,
        deleting: erase.isPending,
        pause: () => {
            if (current === null) return;
            status.mutate(
                { id: current.id, to: 'pause' },
                {
                    onSuccess: (a) => {
                        setCurrent(a);
                        toast.success(t('agent.actions.paused'));
                    },
                    onError: (e) => toast.error(errorMessage(e, t)),
                },
            );
        },
        remove: () => {
            if (current === null) return;
            erase.mutate(current.id, {
                onSuccess: () => {
                    toast.success(t('agent.actions.deleted'));
                    onDone();
                },
                onError: (e) => toast.error(errorMessage(e, t)),
            });
        },
    };
}
