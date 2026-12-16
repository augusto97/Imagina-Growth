import { CalendarCheck, Coins, CreditCard, Globe, MapPin, MessagesSquare, Share2, TrendingUp, UserPlus, Zap, type LucideIcon } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { IconTile, type IconTone } from '@/components/ui/icon-tile';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import { useQuickAsk, useQuickQuestions } from './api';

/*
 * Respuestas al instante (0.61.0): preguntas comunes del negocio que la plataforma responde directo con sus cifras (el
 * catálogo de métricas, `POST ai/ask/quick`), sin gastar IA. Funcionan aunque la IA esté apagada o sin cupo; la
 * respuesta queda en el historial con su gráfico y se puede fijar.
 */

const ICON: Record<string, [LucideIcon, IconTone]> = {
    sales_30d: [TrendingUp, 'indigo'],
    sales_by_channel: [Share2, 'sky'],
    chat_sales: [MessagesSquare, 'violet'],
    sales_by_city: [MapPin, 'rose'],
    payment_methods: [CreditCard, 'amber'],
    leads_30d: [UserPlus, 'emerald'],
    appointments_30d: [CalendarCheck, 'teal'],
    chats_month: [MessagesSquare, 'violet'],
    visits_by_channel: [Globe, 'sky'],
};

export function QuickQuestions({ goToAnswers = false, className }: { goToAnswers?: boolean; className?: string }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canUse = workspace.abilities.includes('useAi');
    const list = useQuickQuestions(workspace.id, canUse);
    const ask = useQuickAsk(workspace.id);
    const navigate = useNavigate();
    if (!canUse || list.isError || (list.data !== undefined && list.data.length === 0)) {
        return null;
    }
    const run = (key: string) => {
        if (ask.isPending) return;
        ask.mutate(key, {
            onSuccess: () => {
                if (goToAnswers) void navigate(`/w/${workspace.id}/inteligencia/preguntale`);
            },
            onError: (err) => toast.error(isApiError(err) ? err.message : t('intelligence.ask.failed')),
        });
    };
    return (
        <section aria-labelledby="quick-title" className={className}>
            <div className="igr:flex igr:flex-wrap igr:items-baseline igr:justify-between igr:gap-x-3 igr:gap-y-1">
                <h3 id="quick-title" className="igr:flex igr:items-center igr:gap-1.5 igr:text-[13px] igr:font-semibold">
                    <Zap className="igr:size-3.5 igr:text-warning" aria-hidden />
                    {t('intelligence.quick.title')}
                </h3>
                <p className="igr:text-caption igr:text-muted-foreground">{t('intelligence.quick.help')}</p>
            </div>
            {list.isPending ? (
                <div className="igr:mt-2 igr:grid igr:gap-2 igr:sm:grid-cols-2 igr:xl:grid-cols-3">
                    {Array.from({ length: 3 }, (_, i) => (
                        <Skeleton key={i} className="igr:h-16 igr:rounded-lg" />
                    ))}
                </div>
            ) : (
                <ul className="igr:mt-2 igr:grid igr:gap-2 igr:sm:grid-cols-2 igr:xl:grid-cols-3">
                    {list.data.map((q) => {
                        const [icon, tone] = ICON[q.key] ?? [Coins, 'indigo'];
                        const busy = ask.isPending && ask.variables === q.key;
                        return (
                            <li key={q.key}>
                                <button
                                    type="button"
                                    onClick={() => run(q.key)}
                                    disabled={ask.isPending}
                                    aria-busy={busy}
                                    className={cn(
                                        'igr:flex igr:h-full igr:w-full igr:items-start igr:gap-3 igr:rounded-lg igr:border igr:bg-card igr:p-3 igr:text-left igr:shadow-xs igr:transition-[box-shadow,border-color] igr:outline-none',
                                        'igr:hover:border-primary/30 igr:hover:shadow-sm igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:disabled:cursor-wait',
                                        ask.isPending && !busy && 'igr:opacity-60',
                                    )}
                                >
                                    <IconTile icon={icon} tone={tone} size="sm" />
                                    <span className="igr:min-w-0 igr:flex-1">
                                        <span className="igr:block igr:text-[13px] igr:leading-5 igr:font-medium">{q.question}</span>
                                        <span className="igr:mt-0.5 igr:block igr:text-caption igr:text-muted-foreground">{busy ? t('intelligence.quick.running') : t('intelligence.quick.instant')}</span>
                                    </span>
                                </button>
                            </li>
                        );
                    })}
                </ul>
            )}
        </section>
    );
}
