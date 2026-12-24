import { CircleEllipsis } from 'lucide-react';
import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ChoiceCard } from '@/components/ui/choice-card';
import { FieldError } from '@/components/ui/misc';
import { kitIcon } from './icons';
import { suggestedKit } from './logic';
import type { KitOption } from './types';

/** «Ninguno de estos»: sigue paso a paso, como siempre. */
export const NO_KIT = 'ninguno';

/**
 * «¿Cuál se parece más al tuyo?» (0.89.0): los oficios de su tipo de negocio, el que más se parece marcado, y «Ninguno de estos».
 * Va en el primer paso de la configuración, debajo de a qué se dedica.
 */
export function KitPicker({ kits, value, onChange, applied, missing, onOpen }: { kits: KitOption[]; value: string | null; onChange: (kit: string) => void; applied: string | null; missing: boolean; onOpen: (kit: string) => void }) {
    const { t } = useTranslation();
    const group = useId();
    const suggested = applied === null ? suggestedKit(kits) : null;
    return (
        <fieldset id="wizard-kit" className="igr:mt-8 igr:scroll-mt-6" aria-describedby={`${group}-hint${missing ? ` ${group}-error` : ''}`}>
            <legend className="igr:text-body igr:font-semibold igr:text-foreground">{t('kits.pick.title')}</legend>
            <p id={`${group}-hint`} className="igr:mt-1 igr:text-support igr:text-muted-foreground">
                {t('kits.pick.hint')}
            </p>
            <div className="igr:mt-3 igr:grid igr:gap-2.5 igr:sm:grid-cols-2">
                {kits.map((kit) => (
                    <ChoiceCard
                        key={kit.key}
                        name="kit"
                        value={kit.key}
                        size="sm"
                        checked={value === kit.key}
                        onChange={onChange}
                        icon={kitIcon(kit.icon)}
                        title={kit.name}
                        description={kit.summary}
                        badge={
                            kit.key === applied ? (
                                <Badge variant="success">{t('kits.pick.applied')}</Badge>
                            ) : kit.key === suggested ? (
                                <Badge variant="brand">{t('kits.pick.suggested')}</Badge>
                            ) : undefined
                        }
                    />
                ))}
                <ChoiceCard
                    name="kit"
                    value={NO_KIT}
                    size="sm"
                    checked={value === NO_KIT}
                    onChange={onChange}
                    icon={CircleEllipsis}
                    tone="slate"
                    title={t('kits.pick.none')}
                    description={t('kits.pick.noneHint')}
                />
            </div>
            {applied !== null && value === applied ? (
                <Button variant="link" className="igr:mt-1" onClick={() => onOpen(applied)}>
                    {t('kits.card.open')}
                </Button>
            ) : null}
            <FieldError id={`${group}-error`} className="igr:mt-2" message={missing ? t('kits.pick.missing') : undefined} />
        </fieldset>
    );
}
