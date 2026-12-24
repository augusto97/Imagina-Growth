import { ExternalLink } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useWorkspace } from '@/hooks/useWorkspace';
import { panelBrand, useRuntimeBrand } from '@/lib/brand';

/** Los mismos pasos que manda el correo (`OtherAssistant::steps` del hub): si cambia uno, cambia el otro. */
const STEPS = ['one', 'two', 'three', 'four'] as const;

/**
 * Cómo hacer que los chats de un número vuelvan aquí (0.87.0): se cambia en Meta Business Suite, a mano. Dice también qué pasa con los
 * chats que ya tenía el otro asistente y cómo saber que quedó.
 */
export default function OtherAssistantSteps({ onClose }: { onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const brand = panelBrand(useRuntimeBrand(), workspace.branding).name;
    return (
        <Dialog open onOpenChange={(next) => !next && onClose()}>
            <DialogContent className="igr:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('otherAssistant.steps.title')}</DialogTitle>
                    <DialogDescription>{t('otherAssistant.steps.description')}</DialogDescription>
                </DialogHeader>
                <ol className="igr:list-decimal igr:space-y-2.5 igr:pl-5 igr:text-support igr:text-pretty igr:marker:font-semibold igr:marker:text-muted-foreground">
                    {STEPS.map((step) => (
                        <li key={step} className="igr:pl-1">
                            {t(`otherAssistant.steps.${step}`, { brand })}
                        </li>
                    ))}
                </ol>
                <div className="igr:mt-4 igr:space-y-1.5 igr:border-t igr:pt-3 igr:text-support igr:text-pretty igr:text-muted-foreground">
                    <p className="igr:font-medium igr:text-foreground">{t('otherAssistant.steps.afterTitle')}</p>
                    <p>{t('otherAssistant.steps.after')}</p>
                    <p>{t('otherAssistant.steps.try')}</p>
                </div>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        {t('otherAssistant.steps.done')}
                    </Button>
                    <Button asChild>
                        <a href="https://business.facebook.com/" target="_blank" rel="noopener noreferrer">
                            <ExternalLink aria-hidden />
                            {t('otherAssistant.steps.open')}
                        </a>
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
