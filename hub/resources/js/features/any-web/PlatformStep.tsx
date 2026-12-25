import { ArrowRight, CircleCheck } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import type { SitePlatform } from '@/api/types';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { ChoiceCard } from '@/components/ui/choice-card';
import { FieldError } from '@/components/ui/misc';
import { useStepFocus } from '@/hooks/useStepFocus';
import { Abilities } from './Abilities';
import { isShop, isWordPress, PLATFORMS } from './logic';
import { PlatformMark } from './PlatformMark';
import type { WebLook } from './types';

interface Props {
    workspaceId: string;
    look: WebLook;
    platform: SitePlatform | null;
    onPlatform: (platform: SitePlatform) => void;
    onContinue: (platform: SitePlatform) => void;
    busy: boolean;
    error: string | undefined;
    onBack: () => void;
    title: 'h2' | 'h3';
}

/** Con qué está hecha, qué va a funcionar ahí y qué no. Lo que reconocimos siempre se puede cambiar; si no se pudo mirar, se elige y se sigue. */
export function PlatformStep({ workspaceId, look, platform, onPlatform, onContinue, busy, error, onBack, title: Title }: Props) {
    const { t } = useTranslation();
    const name = useId();
    const [choosing, setChoosing] = useState(platform === null || platform !== look.platform);
    const [missing, setMissing] = useState(false);
    const box = useStepFocus(choosing ? 'list' : 'known');
    const address = look.address ?? '';
    const known = look.known;
    if (known && !known.removed && known.status !== 'disconnected' && !known.can_switch) {
        return (
            <div className="igr:space-y-4">
                <div className="igr:flex igr:items-start igr:gap-3">
                    <CircleCheck className="igr:mt-1 igr:size-5 igr:shrink-0 igr:text-success-icon" aria-hidden />
                    <div className="igr:min-w-0">
                        <Title className="igr:text-section igr:font-semibold" data-step-title>
                            {t('anyWeb.platform.known.connected.title')}
                        </Title>
                        <p className="igr:text-support igr:text-muted-foreground">{t('anyWeb.platform.known.connected.body', { address: known.address })}</p>
                    </div>
                </div>
                <div className="igr:flex igr:flex-wrap igr:gap-2">
                    <Button asChild>
                        <Link to={`/w/${workspaceId}/sitios/${known.id}`}>
                            {t('anyWeb.platform.known.connected.open')}
                            <ArrowRight aria-hidden />
                        </Link>
                    </Button>
                    <Button type="button" variant="ghost" onClick={onBack}>
                        {t('anyWeb.platform.otherAddress')}
                    </Button>
                </div>
            </div>
        );
    }

    const recognized = look.platform;
    const wordpress = platform !== null && isWordPress(platform);
    const abilities = platform !== null && !wordpress ? look.abilities[platform] : null;
    const title =
        choosing || recognized === null ? t('anyWeb.platform.ask') : t(isShop(recognized) ? 'anyWeb.platform.shop' : 'anyWeb.platform.web', { platform: t(`anyWeb.names.${recognized}`) });
    const go = () => {
        if (platform === null) setMissing(true);
        else onContinue(platform);
    };
    return (
        <div ref={box} className="igr:space-y-5">
            <div className="igr:flex igr:items-start igr:gap-3">
                {platform !== null && !choosing ? <PlatformMark platform={platform} /> : null}
                <div className="igr:min-w-0 igr:flex-1">
                    <Title className="igr:text-section igr:font-semibold" data-step-title>
                        {title}
                    </Title>
                    <p className="igr:flex igr:flex-wrap igr:items-center igr:gap-x-2 igr:text-support igr:text-muted-foreground">
                        <span className="igr:min-w-0 igr:break-all">{address}</span>
                        <Button type="button" variant="link" size="sm" className="igr:h-auto igr:px-0" onClick={onBack}>
                            {t('anyWeb.platform.otherAddress')}
                        </Button>
                    </p>
                </div>
                {choosing ? null : (
                    <Button type="button" variant="outline" size="sm" className="igr:shrink-0" onClick={() => setChoosing(true)}>
                        {t('anyWeb.platform.change')}
                    </Button>
                )}
            </div>
            <Notes look={look} address={address} />
            {choosing ? (
                <fieldset>
                    <legend className="igr:sr-only">{t('anyWeb.platform.legend')}</legend>
                    <div className="igr:grid igr:gap-2 igr:sm:grid-cols-2">
                        {PLATFORMS.map((p) => (
                            <ChoiceCard
                                key={p}
                                name={name}
                                value={p}
                                size="sm"
                                checked={platform === p}
                                onChange={() => {
                                    setMissing(false);
                                    onPlatform(p);
                                }}
                                leading={<PlatformMark platform={p} size="sm" />}
                                title={t(`anyWeb.names.${p}`)}
                            />
                        ))}
                    </div>
                    <FieldError message={missing ? t('anyWeb.platform.pick') : undefined} />
                </fieldset>
            ) : null}
            {platform === 'wix' && look.needs_domain ? (
                <Callout tone="warning" title={t('anyWeb.platform.needsDomain.title')}>
                    {t('anyWeb.platform.needsDomain.body', { address })}
                </Callout>
            ) : null}
            {abilities ? (
                <>
                    <Abilities abilities={abilities} works={t('anyWeb.abilities.works')} missing={t('anyWeb.abilities.missing')} className="igr:rounded-lg igr:bg-muted/50 igr:p-4" />
                    {abilities.reads_consent ? null : (
                        <Callout tone="neutral" title={t('anyWeb.cookies.title')}>
                            {t('anyWeb.cookies.body')}
                        </Callout>
                    )}
                </>
            ) : null}
            <FieldError message={error} />
            <Button type="button" onClick={go} loading={busy}>
                {t('anyWeb.platform.continue')}
                <ArrowRight aria-hidden />
            </Button>
        </div>
    );
}

/** Lo que conviene saber antes de elegir: por qué no se pudo mirar, a dónde lleva la dirección y si ya había estado aquí. */
function Notes({ look, address }: { look: WebLook; address: string }) {
    const { t } = useTranslation();
    const known = look.known;
    const lines = [
        look.redirected_from !== null ? t('anyWeb.platform.redirected', { from: look.redirected_from, address }) : null,
        look.reading !== null ? t(`anyWeb.platform.reading.${look.reading}`, { address }) : look.platform === null ? t('anyWeb.platform.askHelp') : null,
        look.reading !== null && look.platform === null ? t('anyWeb.platform.pickAndGo') : null,
    ].filter((line): line is string => line !== null);
    return (
        <>
            {known ? <Callout tone="info">{t(known.removed || known.status === 'disconnected' ? 'anyWeb.platform.known.back' : 'anyWeb.platform.known.silent')}</Callout> : null}
            {lines.length > 0 ? <p className="igr:text-support igr:text-muted-foreground">{lines.join(' ')}</p> : null}
        </>
    );
}
