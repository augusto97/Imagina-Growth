import { CalendarCheck, ChevronRight, Coins, CreditCard, Globe, LoaderCircle, MapPin, MessagesSquare, Share2, TrendingUp, UserPlus, type LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { CARD_ROW, CARD_ROW_LINK, Card, CardHeading } from '@/components/ui/card';
import { Skeleton } from '@/components/ui/skeleton';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { blockedByError } from '@/lib/staleQuery';
import { toast } from '@/stores/toast';
import { useQuickAsk, useQuickQuestions } from './api';

/*
 * Respuestas al instante (0.61.0): preguntas comunes del negocio que la plataforma responde directo con sus cifras (el
 * catálogo de métricas, `POST ai/ask/quick`), sin gastar IA. Funcionan aunque la IA esté apagada o sin cupo; la
 * respuesta queda en el historial con su gráfico y se puede fijar.
 */

const ICON: Record<string, LucideIcon> = {
    sales_30d: TrendingUp,
    sales_by_channel: Share2,
    chat_sales: MessagesSquare,
    sales_by_city: MapPin,
    payment_methods: CreditCard,
    leads_30d: UserPlus,
    appointments_30d: CalendarCheck,
    chats_month: MessagesSquare,
    visits_by_channel: Globe,
};

/** Las preguntas en filas que se tocan (`limit`, solo las primeras) y, al pie, `footer`. */
export function QuickQuestions({ goToAnswers = false, limit, footer }: { goToAnswers?: boolean; limit?: number; footer?: ReactNode }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const canUse = workspace.abilities.includes('useAi');
    const list = useQuickQuestions(workspace.id, canUse);
    const ask = useQuickAsk(workspace.id);
    const navigate = useNavigate();
    if (!canUse || blockedByError(list) || (list.data !== undefined && list.data.length === 0)) {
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
        <Card className="igr:overflow-hidden">
            <CardHeading title={t('intelligence.quick.title')} description={t('intelligence.quick.help')} />
            {list.isPending ? (
                <div className="igr:grid igr:gap-3 igr:border-t igr:px-4 igr:py-3.5 igr:sm:px-5" aria-busy>
                    {Array.from({ length: limit ?? 4 }, (_, i) => (
                        <Skeleton key={i} className="igr:h-5 igr:max-w-md" />
                    ))}
                </div>
            ) : (
                // De a dos por fila si caben; la última siempre llena la suya, sin huecos.
                <ul className="igr:flex igr:flex-wrap igr:gap-px igr:border-t igr:bg-border">
                    {list.data.slice(0, limit).map((q) => {
                        const Icon = ICON[q.key] ?? Coins;
                        const busy = ask.isPending && ask.variables === q.key;
                        return (
                            <li key={q.key} className="igr:flex igr:min-w-0 igr:flex-[1_1_22rem] igr:bg-card">
                                <button
                                    type="button"
                                    onClick={() => run(q.key)}
                                    disabled={ask.isPending}
                                    aria-busy={busy || undefined}
                                    className={cn(CARD_ROW, CARD_ROW_LINK, 'igr:group igr:w-full igr:text-left igr:text-support igr:disabled:cursor-wait')}
                                >
                                    {busy ? (
                                        <LoaderCircle className="igr:size-4 igr:shrink-0 igr:animate-spin igr:text-primary" aria-hidden />
                                    ) : (
                                        <Icon className="igr:size-4 igr:shrink-0 igr:text-muted-foreground" aria-hidden />
                                    )}
                                    <span className="igr:min-w-0 igr:flex-1 igr:font-medium">{q.question}</span>
                                    <ChevronRight className="igr:size-4 igr:shrink-0 igr:text-muted-foreground/60 igr:transition-colors igr:group-hover:text-foreground" aria-hidden />
                                </button>
                            </li>
                        );
                    })}
                </ul>
            )}
            {footer}
        </Card>
    );
}
