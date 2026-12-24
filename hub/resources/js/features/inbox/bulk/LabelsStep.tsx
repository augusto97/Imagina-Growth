import { X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { MAX_STEP_LABELS } from '../labels';
import { LabelBox, useLabelName } from './LabelBox';

/** Las etiquetas elegidas, cada una con su ✕, y el cuadro para elegir más. También en «Etiquetar el chat» de una automatización (0.93.0). */
export function LabelsStep({ id, title, value, openNow, onChange }: { id: string; title: string; value: string[]; openNow: boolean; onChange: (labels: string[]) => void }) {
    const { t } = useTranslation();
    const name = useLabelName();
    const [open, setOpen] = useState(openNow);
    const full = value.length >= MAX_STEP_LABELS;
    const toggle = (label: string) => onChange(value.includes(label) ? value.filter((l) => l !== label) : [...value, label]);
    return (
        <div role="group" aria-label={title} className="igr:flex igr:flex-wrap igr:items-center igr:gap-1.5 igr:py-0.5">
            {value.length > 0 ? (
                <ul className="igr:flex igr:max-w-full igr:flex-wrap igr:gap-1.5">
                    {value.map((label) => (
                        <li key={label} className="igr:flex igr:h-8 igr:max-w-full igr:items-center igr:rounded-full igr:border igr:bg-muted/60 igr:pl-3 igr:text-support">
                            <span className="igr:truncate">{name(label)}</span>
                            <button
                                type="button"
                                aria-label={t('inboxBulk.steps.removeLabel', { label: name(label) })}
                                onClick={() => toggle(label)}
                                className="igr:flex igr:size-8 igr:shrink-0 igr:items-center igr:justify-center igr:rounded-full igr:text-muted-foreground igr:outline-none igr:hover:text-foreground igr:focus-visible:ring-2 igr:focus-visible:ring-ring igr:pointer-coarse:size-10"
                            >
                                <X className="igr:size-3.5" aria-hidden />
                            </button>
                        </li>
                    ))}
                </ul>
            ) : null}
            <DropdownMenu open={open} onOpenChange={setOpen}>
                <DropdownMenuTrigger asChild aria-haspopup="dialog">
                    <Button id={id} type="button" size="sm" variant="outline">
                        {t('inboxBulk.steps.pickLabels')}
                    </Button>
                </DropdownMenuTrigger>
                <LabelBox
                    title={title}
                    first={value}
                    state={(label) => value.includes(label)}
                    blocked={(label) => full && !value.includes(label)}
                    canAdd={!full}
                    onToggle={toggle}
                    onAdd={toggle}
                    onDone={() => setOpen(false)}
                >
                    {full ? <p className="igr:px-2 igr:text-caption igr:text-muted-foreground">{t('inboxBulk.steps.maxLabels', { count: MAX_STEP_LABELS })}</p> : null}
                </LabelBox>
            </DropdownMenu>
        </div>
    );
}
