import { CircleEllipsis } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ChoiceCard } from '@/components/ui/choice-card';
import { FieldError } from '@/components/ui/misc';
import { kitIcon } from './icons';
import { KitSearch } from './KitSearch';
import { inList, searchKits } from './logic';
import type { KitChoice } from './useKitChoice';

/** «Ninguno de estos»: sigue paso a paso, como siempre. */
export const NO_KIT = 'ninguno';

/**
 * «¿Cuál se parece más al tuyo?» (0.89.0): los oficios de su tipo de negocio, el que más se parece marcado, y «Ninguno de estos».
 * Va en el primer paso de la configuración, debajo de a qué se dedica. Cada tarjeta dice para quién es; lo que hará el agente se lee
 * debajo, del que está elegido. Quien no ve el suyo lo busca entre todos; si es de otro tipo de negocio (`vertical`, su nombre), se marca
 * arriba y se dice.
 */
export function KitPicker({ choice, vertical, onOpen }: { choice: KitChoice; vertical: string; onOpen: (kit: string) => void }) {
    const { t } = useTranslation();
    const group = useId();
    const [query, setQuery] = useState('');
    const found = searchKits(choice.all, query);
    const chosen = choice.all.find((k) => k.key === choice.value);
    return (
        <fieldset id="wizard-kit" className="igr:mt-8 igr:scroll-mt-6" aria-describedby={`${group}-hint${choice.missing ? ` ${group}-error` : ''}`}>
            <legend className="igr:text-body igr:font-semibold igr:text-foreground">{t('kits.pick.title')}</legend>
            <p id={`${group}-hint`} className="igr:mt-1 igr:text-support igr:text-muted-foreground">
                {t('kits.pick.hint')}
            </p>
            <KitSearch className="igr:mt-3" value={query} onChange={setQuery} found={found?.length ?? null} />
            <div className="igr:mt-3 igr:grid igr:gap-2.5 igr:sm:grid-cols-2">
                {(found?.length ? found : choice.options).map((kit) => (
                    <ChoiceCard
                        key={kit.key}
                        name="kit"
                        value={kit.key}
                        size="sm"
                        checked={choice.value === kit.key}
                        onChange={choice.choose}
                        icon={kitIcon(kit.icon)}
                        title={kit.name}
                        description={kit.examples}
                        badge={
                            kit.key === choice.applied ? (
                                <Badge variant="success">{t('kits.pick.applied')}</Badge>
                            ) : kit.key === choice.suggested ? (
                                <Badge variant="brand">{t('kits.pick.suggested')}</Badge>
                            ) : undefined
                        }
                    />
                ))}
                <ChoiceCard
                    name="kit"
                    value={NO_KIT}
                    size="sm"
                    checked={choice.value === NO_KIT}
                    onChange={choice.choose}
                    icon={CircleEllipsis}
                    tone="slate"
                    title={t('kits.pick.none')}
                    description={t('kits.pick.noneHint')}
                />
            </div>
            <p role="status" className="igr:mt-3 igr:text-support igr:text-pretty igr:text-muted-foreground">
                {chosen ? t('kits.pick.about', { name: chosen.name, does: inList(chosen.summary) }) : null}
                {choice.moved ? ` ${t(choice.moved === 'both' ? 'kits.pick.movedBoth' : 'kits.pick.moved', { type: t('onboarding.wizard.business.types.both.title'), vertical })}` : null}
            </p>
            {choice.applied !== null && choice.value === choice.applied ? (
                <Button variant="link" className="igr:mt-1" onClick={() => onOpen(choice.applied ?? '')}>
                    {t('kits.card.open')}
                </Button>
            ) : null}
            <FieldError id={`${group}-error`} className="igr:mt-2" message={choice.missing ? t('kits.pick.missing') : undefined} />
        </fieldset>
    );
}
