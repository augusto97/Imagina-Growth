import { useMemo, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { StaleLine } from '@/components/StaleLine';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ErrorState } from '@/components/ui/misc';
import { Skeleton } from '@/components/ui/skeleton';
import { useUnsaved } from '@/hooks/useUnsaved';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { useApplyKit, useKit } from './api';
import type { KitWords } from './Filled';
import { KitBlanks } from './KitBlanks';
import { KitDone } from './KitDone';
import { KitReview } from './KitReview';
import { answersInput, currentValues, missingBlanks, partMode } from './logic';
import { UndoKit } from './UndoKit';
import type { KitApplied, KitPartKey } from './types';

export type KitView = 'review' | 'blanks' | 'done';

/** Lo que cada pantalla le pasa a su marco: el de los pasos de la primera vez o el de la página de Configuración. */
export interface KitFrameProps {
    view: KitView;
    title: ReactNode;
    description?: ReactNode;
    onBack?: () => void;
    onNext?: () => void;
    nextLabel?: string;
    busy?: boolean;
    footerNote?: ReactNode;
    children: ReactNode;
}

/**
 * «Negocio listo por oficio» de principio a fin (0.89.0, docs/diseno/se-mantiene-solo.md §5.1), en tres pantallas: qué queda listo, los
 * datos que nadie más sabe y, ya aplicado, el agente para probarlo. Nada se guarda hasta «Dejar todo listo», y todo queda en
 * borrador. Lo usan el primer paso de la configuración y Configuración → Tu negocio.
 */
export function KitFlow({
    kit,
    start = 'review',
    base,
    frame,
    links = true,
    onBack,
    onFinish,
    finishLabel,
    finishing = false,
}: {
    kit: string;
    start?: 'review' | 'blanks';
    base: string;
    /** El marco de cada pantalla. Es una función y no un componente: al cambiar algo de afuera, lo escrito sigue ahí. */
    frame: (props: KitFrameProps) => ReactNode;
    /** Al final, cada cosa lleva a donde se revisa. */
    links?: boolean;
    onBack: () => void;
    onFinish: () => void;
    finishLabel: string;
    finishing?: boolean;
}) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const preview = useKit(workspace.id, kit);
    const apply = useApplyKit(workspace.id, kit);
    const [view, setView] = useState<KitView>(start);
    const [off, setOff] = useState<ReadonlySet<KitPartKey>>(new Set());
    const [typed, setTyped] = useState<Record<string, string>>({});
    const [result, setResult] = useState<KitApplied | null>(null);
    const data = result?.preview ?? preview.data;
    const blanks = useMemo(() => data?.blanks ?? [], [data]);
    const words = useMemo<KitWords>(() => ({ values: currentValues(blanks, typed), labels: Object.fromEntries(blanks.map((b) => [b.key, b.label])) }), [blanks, typed]);
    // Los que faltaban al llegar: un dato no cambia de lugar mientras se escribe.
    const asked = useMemo(() => new Set(missingBlanks(blanks).map((b) => b.key)), [blanks]);
    const input = answersInput(blanks, typed);

    const run = async (only?: KitPartKey[]) => {
        try {
            const next = await apply.mutateAsync({ ...input, ...(only ? { parts: only } : off.size > 0 ? { parts: (data?.parts ?? []).map((p) => p.key).filter((key) => !off.has(key)) } : {}) });
            setTyped({});
            // Al reintentar, lo que ya había quedado sigue en la lista.
            setResult((before) => (before && only ? { ...next, done: { ...before.done, ...next.done } } : next));
            setView('done');
        } catch (e) {
            toast.error(isApiError(e) && e.message !== '' ? e.message : t('errors.generic'));
        }
    };
    // Sin «Guardar y salir»: guardar aquí es aplicar todo el oficio, y eso se decide con su botón.
    useUnsaved(input.answers !== undefined && view !== 'done');

    if (blockedByError(preview)) {
        return frame({ view: 'review', title: t('kits.review.title'), onBack, children: <ErrorState error={preview.error} onRetry={() => void preview.refetch()} /> });
    }
    if (data === undefined) {
        return frame({
            view: 'review',
            title: t('kits.review.title'),
            description: t('kits.review.description'),
            onBack,
            children: (
                <div className="igr:space-y-4" aria-busy>
                    {Array.from({ length: 3 }, (_, i) => (
                        <Skeleton key={i} className="igr:h-44 igr:rounded-xl" />
                    ))}
                </div>
            ),
        });
    }

    if (view === 'done' && result !== null) {
        const nothing = result.failed.length === 0 && Object.values(result.done).every((d) => d.added + d.updated + d.asked === 0);
        return frame({
            view,
            title: t(nothing ? 'kits.done.titleNothing' : 'kits.done.title'),
            description: t(nothing ? 'kits.done.descriptionNothing' : !result.preview.try.available ? 'kits.done.descriptionNoTry' : result.preview.try.live ? 'kits.done.descriptionLive' : 'kits.done.description'),
            onNext: onFinish,
            nextLabel: finishLabel,
            busy: finishing,
            children: (
                <>
                    <KitDone result={result} base={base} links={links} onRetry={() => void run(result.failed.map((f) => f.part).filter((part) => part !== 'profile'))} retrying={apply.isPending} />
                    {result.preview.applied ? (
                        <div className="igr:mt-3">
                            <UndoKit applied={result.preview.applied} onUndone={() => { setResult(null); setView('review'); }} />
                        </div>
                    ) : null}
                </>
            ),
        });
    }

    if (view === 'blanks') {
        return frame({
            view,
            title: asked.size > 0 ? t('kits.blanks.title', { count: asked.size }) : t('kits.blanks.titleKnown'),
            description: t(asked.size > 0 ? 'kits.blanks.description' : 'kits.blanks.descriptionKnown'),
            onBack: () => setView('review'),
            onNext: () => void run(),
            nextLabel: t('kits.blanks.apply'),
            busy: apply.isPending,
            footerNote: asked.size > 0 ? t('kits.blanks.empty') : undefined,
            children: <KitBlanks blanks={blanks} asked={asked} typed={typed} onType={(key, text) => setTyped((now) => ({ ...now, [key]: text }))} parts={data.parts} words={words} base={base} />,
        });
    }

    const nothing = data.parts.every((p) => partMode(p) !== 'choose') && input.answers === undefined;
    // Sin nada que escribir, se aplica desde aquí: la segunda pantalla sobraría. Sin nada que agregar, se sigue de largo.
    const direct = missingBlanks(blanks, typed).length === 0;
    const [go, goLabel] = !direct ? [() => setView('blanks'), t('kits.review.complete')] : nothing ? [onFinish, finishLabel] : [() => void run(), t('kits.review.apply')];
    return frame({
        view: 'review',
        title: t('kits.review.title'),
        description: t(nothing ? 'kits.review.nothing' : 'kits.review.description'),
        onBack,
        onNext: go,
        nextLabel: goLabel,
        busy: apply.isPending || (nothing && finishing),
        children: (
            <div className="igr:space-y-4">
                <StaleLine query={preview} />
                {data.other ? (
                    <Callout tone="neutral" title={t('kits.review.otherTitle', { name: data.other.name })} action={<UndoKit applied={data.other} variant="outline" label={t('kits.review.otherUndo', { name: data.other.name })} onUndone={() => void preview.refetch()} />}>
                        {t('kits.review.otherBody')}
                    </Callout>
                ) : null}
                <KitReview
                    parts={data.parts}
                    off={off}
                    onToggle={(part, on) =>
                        setOff((now) => {
                            const next = new Set(now);
                            if (on) next.delete(part);
                            else next.add(part);
                            return next;
                        })
                    }
                    words={words}
                    base={base}
                    summary={data.kit.summary}
                />
                {direct && blanks.length > 0 ? (
                    <Button variant="link" onClick={() => setView('blanks')}>
                        {t('kits.review.seeBlanks')}
                    </Button>
                ) : null}
            </div>
        ),
    });
}
