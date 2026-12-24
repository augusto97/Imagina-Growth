import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { LabelBox } from './LabelBox';
import { type LabelChange, labelCounts, labelsBody, labelState, nextChange } from './labels';
import type { PicksControl } from './usePicks';

/** Lo más que se pone de una vez (`labels_add` del hub). */
const MAX_ADD = 10;

/**
 * Las etiquetas de los chats elegidos: se ve cuál tienen todos, cuál algunos y cuál ninguno, se cambian varias y se guardan de una vez. En
 * un solo chat cada toque guarda (`LabelsMenu`); aquí cada uno sería otra vuelta por todos.
 */
export function BulkLabels({ bulk }: { bulk: PicksControl }) {
    const { t } = useTranslation();
    const { chosen, count, run, busy } = bulk;
    const [changes, setChanges] = useState<ReadonlyMap<string, LabelChange>>(new Map());
    const counts = labelCounts(chosen);
    const fresh = [...changes.keys()].filter((l) => !counts.has(l));
    const saving = busy === 'labels';
    const full = [...changes.values()].filter((c) => c === 'add').length >= MAX_ADD;
    const next = (label: string) => nextChange(counts.get(label) ?? 0, chosen.length, changes.get(label));
    const state = (label: string) => labelState(counts.get(label) ?? 0, chosen.length, changes.get(label));
    const put = (label: string, change: LabelChange | undefined) => {
        const now = new Map(changes);
        if (change === undefined) now.delete(label);
        else now.set(label, change);
        setChanges(now);
    };
    const save = () => (changes.size > 0 ? run({ action: 'labels', ...labelsBody(changes) }) : undefined);
    return (
        <LabelBox
            title={t('inboxBulk.labels.title', { count })}
            side="top"
            first={[...fresh, ...counts.keys()]}
            state={state}
            note={(label) => (state(label) === 'mixed' ? t('inboxBulk.labels.some', { count: counts.get(label) ?? 0, total: chosen.length }) : null)}
            blocked={(label) => saving || (full && next(label) === 'add')}
            canAdd={!full && !saving}
            onToggle={(label) => put(label, next(label))}
            onAdd={(label) => put(label, 'add')}
            onDone={save}
        >
            <Button size="sm" disabled={changes.size === 0} loading={saving} onClick={save}>
                {t('inboxBulk.labels.save')}
            </Button>
        </LabelBox>
    );
}
