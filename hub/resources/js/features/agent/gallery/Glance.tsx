import { useTranslation } from 'react-i18next';
import { IconTile } from '@/components/ui/icon-tile';
import { SheetBody, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { ActionStatusBadge, DownCallout } from '../ActionDown';
import type { AgentAction } from '../actions';
import { galleryIcon } from './icons';
import { ActionSource } from './CardParts';

/** Una acción de hojas para quien no la puede cambiar (0.90.0): qué hace, cuándo la usa y con qué hoja. */
export function SheetGlance({ action }: { action: AgentAction }) {
    const { t } = useTranslation();
    const { icon, tone } = galleryIcon(action.type);
    return (
        <>
            <SheetHeader>
                <div className="igr:flex igr:min-w-0 igr:items-start igr:gap-3">
                    <IconTile icon={icon} tone={tone} />
                    <div className="igr:min-w-0">
                        <SheetTitle className="igr:flex igr:flex-wrap igr:items-center igr:gap-2">
                            <span className="igr:min-w-0 igr:break-words">{action.name}</span>
                            <ActionStatusBadge a={action} />
                        </SheetTitle>
                        <SheetDescription>{t(`actionGallery.cards.${action.type}.does`)}</SheetDescription>
                    </div>
                </div>
            </SheetHeader>
            <SheetBody className="igr:space-y-5">
                {action.down ? <DownCallout down={action.down} /> : null}
                <section className="igr:space-y-1">
                    <h3 className="igr:text-support igr:font-semibold igr:text-foreground">{t('actionGallery.finish.when')}</h3>
                    <p className="igr:text-support igr:break-words igr:text-muted-foreground">{action.when}</p>
                </section>
                <ActionSource a={action} />
                <p className="igr:text-caption igr:text-muted-foreground">{t('agent.actions.onlyAdmins')}</p>
            </SheetBody>
        </>
    );
}
