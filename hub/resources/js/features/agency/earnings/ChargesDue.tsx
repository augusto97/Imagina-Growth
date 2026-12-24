import { Check } from 'lucide-react';
import { useId, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { cn } from '@/lib/cn';
import { toast } from '@/stores/toast';
import type { AgencyEarningsAccount, DueCharge } from './api';
import { useMarkCharged } from './api';
import { useEarningsText } from './text';

/** Cuántos se ven sin tocar nada. */
const SHOWN = 3;

/** «Hoy te toca cobrarle a…» (0.94.0): los cobros que ya llegaron y nadie ha marcado. «Ya le cobré» los quita de aquí y no cambia ninguna cuenta. */
export function ChargesDue({ account, className, onEmpty }: { account: AgencyEarningsAccount; className: string; onEmpty: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const say = useEarningsText();
    const mark = useMarkCharged(workspace.id);
    const title = useId();
    const heading = useRef<HTMLHeadingElement>(null);
    const [all, setAll] = useState(false);
    const { due, today } = account;
    const failed = (error: unknown) => toast.error(t('errors.title'), isApiError(error) ? error.message : undefined);
    const done = (charges: DueCharge[]) => {
        const clients = charges.map((c) => ({ id: c.id, on: c.on }));
        mark.mutate(
            { clients, charged: true },
            {
                onSuccess: () => {
                    // El renglón que se tocó ya no está: el foco sigue en lo que queda.
                    if (charges.length === due.length) onEmpty();
                    else heading.current?.focus();
                    toast.undo(t('agencyEarnings.due.marked', { count: charges.length, name: charges[0]?.name ?? '' }), t('agencyEarnings.due.undo'), () => mark.mutate({ clients, charged: false }, { onError: failed }));
                },
                onError: failed,
            },
        );
    };
    const shown = all ? due : due.slice(0, SHOWN);
    return (
        <section aria-labelledby={title} className={cn(className, 'igr:space-y-1')}>
            <div className="igr:flex igr:min-h-8 igr:flex-wrap igr:items-center igr:justify-between igr:gap-2">
                <h3 ref={heading} id={title} tabIndex={-1} className="igr:text-support igr:font-semibold igr:outline-none">
                    {due.some((d) => d.on === today) ? t('agencyEarnings.due.today') : t('agencyEarnings.due.late')}
                </h3>
                {due.length > 1 ? (
                    <Button size="sm" variant="ghost" loading={mark.isPending} onClick={() => done(due)}>
                        {t('agencyEarnings.due.all')}
                    </Button>
                ) : null}
            </div>
            <ul className="igr:divide-y">
                {shown.map((d) => (
                    <li key={`${d.id}-${d.on}`} className="igr:flex igr:items-center igr:justify-between igr:gap-3 igr:py-2 igr:text-support">
                        <div className="igr:min-w-0">
                            <p className="igr:font-medium igr:break-words">{d.name}</p>
                            <p className="igr:text-caption igr:text-muted-foreground igr:tabular-nums">
                                {d.on === today ? say.money(d) : t('agencyEarnings.due.since', { amount: say.money(d), date: say.day(d.on, today) })}
                            </p>
                        </div>
                        <Button size="sm" variant="outline" disabled={mark.isPending} onClick={() => done([d])} aria-label={t('agencyEarnings.due.doneName', { name: d.name })}>
                            <Check aria-hidden />
                            {t('agencyEarnings.due.done')}
                        </Button>
                    </li>
                ))}
            </ul>
            {due.length > SHOWN ? (
                <Button size="sm" variant="link" aria-expanded={all} onClick={() => setAll(!all)}>
                    {all ? t('agencyEarnings.due.less') : t('agencyEarnings.due.more', { count: due.length - SHOWN })}
                </Button>
            ) : null}
        </section>
    );
}
