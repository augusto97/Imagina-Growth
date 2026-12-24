import { Check } from 'lucide-react';
import { useId } from 'react';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/cn';
import { OutcomeDot } from './OutcomeDot';
import type { Outcome } from './types';

/** Los resultados del negocio para dejar uno elegido antes de cerrar varios chats (0.88.0). Tocar el elegido lo suelta. */
export function OutcomePicker({ title, help, outcomes, value, onChange }: { title: string; help: string; outcomes: Outcome[]; value: Outcome | null; onChange: (next: Outcome | null) => void }) {
    const id = useId();
    return (
        <div role="group" aria-labelledby={`${id}-title`} aria-describedby={`${id}-help`} className="igr:space-y-2">
            <div>
                <p id={`${id}-title`} className="igr:text-support igr:font-medium">
                    {title}
                </p>
                <p id={`${id}-help`} className="igr:text-caption igr:text-muted-foreground">
                    {help}
                </p>
            </div>
            <div className="igr:grid igr:grid-cols-2 igr:gap-2">
                {outcomes.map((o) => {
                    const chosen = o.key === value?.key;
                    return (
                        <Button
                            key={o.key}
                            type="button"
                            variant="outline"
                            aria-pressed={chosen}
                            onClick={() => onChange(chosen ? null : o)}
                            className={cn('igr:h-10 igr:justify-start igr:gap-2.5 igr:px-3 igr:font-normal igr:pointer-coarse:h-12', chosen && 'igr:border-primary igr:bg-brand-soft/40 igr:font-medium')}
                        >
                            <OutcomeDot color={o.color} className="igr:size-2.5" />
                            <span className="igr:min-w-0 igr:flex-1 igr:truncate igr:text-left">{o.name}</span>
                            {chosen ? <Check className="igr:text-primary" aria-hidden /> : null}
                        </Button>
                    );
                })}
            </div>
        </div>
    );
}
