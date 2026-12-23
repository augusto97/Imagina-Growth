import { Bot } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { useAgentSettings } from '@/features/agent/api';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { toast } from '@/stores/toast';
import { useGiveBackMany } from './api';

/**
 * «Devolver varios a la IA» (0.77.0), en la vista de los que esperan a una persona: tras una caída de la IA quedaban
 * decenas de chats por devolver uno a uno. Elige (`picks`; null = sin elegir todavía) y los devuelve de una vez.
 */
export function GiveBackBar({ eligible, picks, onPicks }: { eligible: string[]; picks: string[] | null; onPicks: (picks: string[] | null) => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const agent = useAgentSettings(workspace.id).data?.settings;
    const giveBack = useGiveBackMany(workspace.id);
    if (!agent?.enabled || agent.default_mode === 'off') return null;
    if (picks === null) {
        return (
            <div className="igr:border-b igr:px-3 igr:py-1.5">
                <Button size="sm" variant="ghost" className="igr:px-2 igr:text-caption igr:pointer-coarse:h-10" onClick={() => onPicks([])}>
                    <Bot aria-hidden />
                    {t('inbox.giveBack.offer')}
                </Button>
            </div>
        );
    }
    const chosen = picks.filter((id) => eligible.includes(id));
    const all = chosen.length === eligible.length;
    const submit = () =>
        giveBack.mutate(chosen, {
            onSuccess: ({ returned, skipped }) => {
                const rest = skipped > 0 ? t('inbox.giveBack.skipped', { count: skipped }) : undefined;
                if (returned > 0) toast.success(t('inbox.giveBack.done', { count: returned }), rest);
                else toast.error(t('inbox.giveBack.none'), rest);
                onPicks(null);
            },
            onError: (e) => toast.error(t('inbox.giveBack.none'), isApiError(e) ? e.message : undefined),
        });
    return (
        <div role="group" aria-label={t('inbox.giveBack.offer')} className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5 igr:border-b igr:bg-muted/50 igr:px-3 igr:py-2">
            <p className="igr:basis-full igr:text-caption igr:text-muted-foreground">{t('inbox.giveBack.pick')}</p>
            <Button size="sm" className="igr:pointer-coarse:h-10" disabled={chosen.length === 0} loading={giveBack.isPending} onClick={submit}>
                <Bot aria-hidden />
                {chosen.length > 0 ? t('inbox.giveBack.submit', { count: chosen.length }) : t('inbox.aiBar.giveBack')}
            </Button>
            <Button size="sm" variant="ghost" className="igr:pointer-coarse:h-10" disabled={giveBack.isPending} onClick={() => onPicks(all ? [] : eligible)}>
                {t(all ? 'inbox.giveBack.clear' : 'inbox.giveBack.all')}
            </Button>
            <Button size="sm" variant="ghost" className="igr:pointer-coarse:h-10" disabled={giveBack.isPending} onClick={() => onPicks(null)}>
                {t('inbox.giveBack.cancel')}
            </Button>
        </div>
    );
}
