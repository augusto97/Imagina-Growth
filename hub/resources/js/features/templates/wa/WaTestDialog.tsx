import { Send } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { FieldError } from '@/components/ui/misc';
import { useWorkspace } from '@/hooks/useWorkspace';
import { isApiError } from '@/lib/api';
import { useTestWhatsApp } from './api';

/** El número se recuerda en el navegador de quien lo escribe (nunca se guarda en el hub). */
const PHONE_KEY = 'igr.waTestPhone';

function remembered(): string {
    try {
        return window.localStorage.getItem(PHONE_KEY) ?? '';
    } catch {
        return '';
    }
}

/**
 * «Enviarme una prueba» (0.28.0, M9): la plantilla con datos de ejemplo a mi WhatsApp. Con un número oficial solo sale si
 * Meta la aprobó; no cuenta como marketing y queda registrada como prueba.
 */
export function WaTestDialog({ templateId, open, onOpenChange, beforeSend }: { templateId: string; open: boolean; onOpenChange: (o: boolean) => void; beforeSend?: () => Promise<unknown> }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const test = useTestWhatsApp(workspace.id);
    const [to, setTo] = useState(remembered);
    const error = isApiError(test.error) ? (test.error.fieldErrors.to ?? test.error.message) : undefined;

    const send = async () => {
        try {
            window.localStorage.setItem(PHONE_KEY, to.trim());
        } catch {
            // Sin almacenamiento: solo no se recuerda.
        }
        if (beforeSend) await beforeSend();
        test.mutate({ id: templateId, to: to.trim() });
    };

    return (
        <Dialog
            open={open}
            onOpenChange={(o) => {
                if (!o) test.reset();
                onOpenChange(o);
            }}
        >
            <DialogContent className="igr:max-w-md">
                <form
                    className="igr:space-y-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        void send();
                    }}
                >
                    <DialogHeader>
                        <DialogTitle>{t('templates.wa.test.title')}</DialogTitle>
                        <DialogDescription>{t('templates.wa.test.help')}</DialogDescription>
                    </DialogHeader>
                    <div className="igr:space-y-1.5">
                        <Label htmlFor="wa-test-to">{t('templates.wa.test.to')}</Label>
                        <Input id="wa-test-to" type="tel" inputMode="tel" autoComplete="tel" value={to} maxLength={30} placeholder={t('templates.wa.test.placeholder')} onChange={(e) => setTo(e.target.value)} />
                        <FieldError message={error} />
                    </div>
                    {test.data ? (
                        <Callout tone={test.data.sent ? 'success' : 'warning'} title={test.data.sent ? t('templates.wa.test.sent', { to: test.data.to }) : t('templates.wa.test.notSent')}>
                            {test.data.message}
                        </Callout>
                    ) : null}
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>
                            {t('common.close')}
                        </Button>
                        <Button type="submit" loading={test.isPending} disabled={to.trim().length < 7}>
                            <Send />
                            {t('templates.wa.test.send')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
