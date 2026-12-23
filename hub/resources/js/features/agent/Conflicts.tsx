import { CopyCheck, Split } from 'lucide-react';
import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useWorkspace } from '@/hooks/useWorkspace';
import { cn } from '@/lib/cn';
import { useCheckKnowledge } from './api';
import { type KnowledgeConflict } from './types';

/**
 * Antes de enseñarle algo (0.14.0, inteligencia.md §6.11): ¿choca o repite algo que ya sabe? Si no hay nada, guarda de
 * una vez. Si hay, muestra con qué choca y deja elegir: reemplazar lo de antes (lo que se puede reemplazar desde aquí:
 * preguntas frecuentes, textos y reglas), guardar los dos o volver a cambiar lo que se escribió. Si la revisión falla,
 * guarda igual: nunca bloquea enseñarle.
 *
 * Uso: `const conflicts = useConflictGuard();` → `conflicts.guard({ text, question, ref }, (replaces) => guardar(replaces))`
 * y pintar `conflicts.dialog`.
 */
export function useConflictGuard(): {
    guard: (input: { text: string; question?: string | null; ref?: string | null }, save: (replaces: string[]) => void) => void;
    checking: boolean;
    dialog: ReactNode;
} {
    const { workspace } = useWorkspace();
    const check = useCheckKnowledge(workspace.id);
    const [found, setFound] = useState<{ conflicts: KnowledgeConflict[]; save: (replaces: string[]) => void } | null>(null);
    const guard = (input: { text: string; question?: string | null; ref?: string | null }, save: (replaces: string[]) => void) => {
        if (input.text.trim() === '') {
            save([]);
            return;
        }
        check.mutate(
            { text: input.text.trim(), question: input.question?.trim() || null, ref: input.ref ?? null },
            {
                onSuccess: (r) => (r.conflicts.length === 0 ? save([]) : setFound({ conflicts: r.conflicts, save })),
                onError: () => save([]),
            },
        );
    };
    const dialog = found ? (
        <ConflictDialog
            conflicts={found.conflicts}
            onSave={(replaces) => {
                const save = found.save;
                setFound(null);
                save(replaces);
            }}
            onClose={() => setFound(null)}
        />
    ) : null;
    return { guard, checking: check.isPending, dialog };
}

export function ConflictDialog({ conflicts, onSave, onClose }: { conflicts: KnowledgeConflict[]; onSave: (replaces: string[]) => void; onClose: () => void }) {
    const { t } = useTranslation();
    const clash = conflicts.some((c) => c.relation === 'conflict');
    const replaceable = conflicts.filter((c) => c.replaceable).map((c) => c.ref);
    const manual = conflicts.some((c) => !c.replaceable);
    return (
        <Dialog open onOpenChange={(open) => (open ? null : onClose())}>
            <DialogContent className="igr:sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>{t(clash ? 'agent.conflicts.titleClash' : 'agent.conflicts.titleRepeat')}</DialogTitle>
                    <DialogDescription>{t(clash ? 'agent.conflicts.helpClash' : 'agent.conflicts.helpRepeat')}</DialogDescription>
                </DialogHeader>
                <ul className="igr:space-y-2.5">
                    {conflicts.map((c) => (
                        <li key={c.ref} className={cn('igr:space-y-1.5 igr:rounded-lg igr:border igr:p-3', c.relation === 'conflict' ? 'igr:border-warning-line igr:bg-warning-soft' : 'igr:bg-muted/30')}>
                            <div className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5">
                                <Badge variant={c.relation === 'conflict' ? 'warning' : 'secondary'}>
                                    {c.relation === 'conflict' ? <Split className="igr:size-3" aria-hidden /> : <CopyCheck className="igr:size-3" aria-hidden />}
                                    {t(`agent.conflicts.relation.${c.relation}`)}
                                </Badge>
                                <span className="igr:text-caption igr:text-muted-foreground">{t(`agent.items.${c.type}`, { defaultValue: t('agent.items.other') })}</span>
                                {c.label && c.type !== 'rule' && c.label !== c.text ? <span className="igr:min-w-0 igr:truncate igr:text-caption igr:font-medium">{c.label}</span> : null}
                            </div>
                            <p className="igr:line-clamp-4 igr:text-support igr:whitespace-pre-line igr:break-words">{c.text}</p>
                            {c.reason ? <p className="igr:text-caption igr:text-muted-foreground">{c.reason}</p> : null}
                        </li>
                    ))}
                </ul>
                {manual ? <p className="igr:text-caption igr:text-muted-foreground">{t('agent.conflicts.manual')}</p> : null}
                <DialogFooter className="igr:flex-wrap igr:gap-2">
                    <Button type="button" variant="ghost" onClick={onClose}>
                        {t('agent.conflicts.change')}
                    </Button>
                    <Button type="button" variant={replaceable.length > 0 ? 'outline' : 'default'} onClick={() => onSave([])}>
                        {t(replaceable.length > 0 ? 'agent.conflicts.keepBoth' : 'agent.conflicts.saveAnyway')}
                    </Button>
                    {replaceable.length > 0 ? (
                        <Button type="button" onClick={() => onSave(replaceable)}>
                            {t('agent.conflicts.replace', { count: replaceable.length })}
                        </Button>
                    ) : null}
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
