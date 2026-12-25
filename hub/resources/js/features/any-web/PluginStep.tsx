import { ArrowLeft } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { FieldError } from '@/components/ui/misc';
import { ConnectCodePanel } from '@/features/connect/ConnectCodePanel';
import { Abilities } from './Abilities';
import type { WebAbilities } from './types';

/** WordPress y WooCommerce van con el plugin de siempre; quien no puede instalar plugins ve qué se pierde y sigue con el código. */
export function PluginStep({ workspaceId, url, shop, onCant, onBack, title: Title }: { workspaceId: string; url: string; shop: boolean; onCant: () => void; onBack: () => void; title: 'h2' | 'h3' }) {
    const { t } = useTranslation();
    return (
        <div className="igr:space-y-5">
            <div>
                <Title className="igr:text-section igr:font-semibold" data-step-title>
                    {t(shop ? 'anyWeb.plugin.titleShop' : 'anyWeb.plugin.title')}
                </Title>
                <p className="igr:text-support igr:text-muted-foreground">{t('anyWeb.plugin.body')}</p>
            </div>
            <ConnectCodePanel workspaceId={workspaceId} waiting store={shop} siteUrl={url} />
            <div className="igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-2 igr:border-t igr:pt-4">
                <Button type="button" variant="ghost" size="sm" onClick={onBack}>
                    <ArrowLeft aria-hidden />
                    {t('anyWeb.back')}
                </Button>
                <Button type="button" variant="link" size="sm" onClick={onCant}>
                    {t('anyWeb.plugin.cant')}
                </Button>
            </div>
        </div>
    );
}

export function WithoutPlugin({ abilities, onUse, busy, error, onBack, title: Title }: { abilities: WebAbilities; onUse: () => void; busy: boolean; error: string | undefined; onBack: () => void; title: 'h2' | 'h3' }) {
    const { t } = useTranslation();
    return (
        <div className="igr:space-y-5">
            <div>
                <Title className="igr:text-section igr:font-semibold" data-step-title>
                    {t('anyWeb.plugin.without.title')}
                </Title>
                <p className="igr:text-support igr:text-muted-foreground">{t('anyWeb.plugin.without.body')}</p>
            </div>
            <Abilities abilities={abilities} works={t('anyWeb.abilities.works')} missing={t('anyWeb.abilities.missingWordPress')} className="igr:rounded-lg igr:bg-muted/50 igr:p-4" />
            <FieldError message={error} />
            <div className="igr:flex igr:flex-wrap igr:gap-2">
                <Button type="button" onClick={onUse} loading={busy}>
                    {t('anyWeb.plugin.without.use')}
                </Button>
                <Button type="button" variant="ghost" onClick={onBack}>
                    {t('anyWeb.plugin.without.stay')}
                </Button>
            </div>
        </div>
    );
}
