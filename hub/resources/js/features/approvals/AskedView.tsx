import { Send } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { CopyButton } from '@/components/ui/copy-field';
import { DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { toast } from '@/stores/toast';
import { useApprovalActions } from './api';
import type { ApprovalRequest } from './types';

/** ¿Se ve ahí la sesión de este panel? En el dominio propio del negocio no, y el enlace se abre como lo abre cualquiera. */
const seesPanel = (link: string): boolean => new URL(link, window.location.href).host === window.location.host;

/**
 * Con qué se le manda (0.94.0): por WhatsApp, el mensaje listo para mandarlo desde el teléfono de quien la pide; por correo o en la app, lo que
 * ya le llegó. El enlace siempre se puede copiar. `again`: se abrió para mandarlo otra vez, no recién pedida.
 */
export function AskedView({ request: r, title, again = false, onClose }: { request: ApprovalRequest; title: string; again?: boolean; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const { resend } = useApprovalActions(workspace.id);
    const whatsapp = r.channel === 'whatsapp';
    const failed = r.channel === 'email' && r.sent_at === null;
    const contact = r.share?.contact ?? '';
    // Quien la pide abre el enlace para ver cómo quedó: ahí no puede responder por nadie.
    const looks = r.share !== null && !r.can_answer && seesPanel(r.share.link);
    const notes = [again ? '' : t('approvals.sent.then'), looks ? t('approvals.sent.youLook', { who: r.who }) : ''].filter(Boolean).join(' ');

    const repeat = () =>
        resend.mutate(r.id, {
            onSuccess: (after) => {
                if (after.channel === 'email' && after.sent_at === null) toast.error(t('approvals.sent.emailFailed'));
                else toast.success(t(`approvals.sent.${r.channel === 'app' ? 'appAgain' : 'emailAgain'}`, { who: r.who, contact }));
                onClose();
            },
            onError: (e) => toast.error(errorMessage(e, t)),
        });

    return (
        <>
            <DialogHeader>
                <DialogTitle>{title}</DialogTitle>
                <DialogDescription>{again ? t('approvals.sent.againHelp') : t('approvals.sent.help', { count: r.items.length })}</DialogDescription>
            </DialogHeader>
            <div className="igr:space-y-4">
                {whatsapp && r.share ? (
                    <div className="igr:space-y-2.5">
                        <p className="igr:text-support igr:font-medium">{t('approvals.sent.whatsapp', { contact })}</p>
                        <p className="igr:rounded-xl igr:bg-muted/60 igr:px-3.5 igr:py-3 igr:text-support igr:break-words igr:whitespace-pre-line">{r.share.text}</p>
                        <div className="igr:flex igr:flex-wrap igr:gap-2">
                            {r.share.whatsapp ? (
                                <Button asChild>
                                    <a href={r.share.whatsapp} target="_blank" rel="noopener noreferrer">
                                        <Send aria-hidden />
                                        {t('approvals.sent.openWhatsapp')}
                                    </a>
                                </Button>
                            ) : null}
                            <CopyButton value={r.share.text}>{t('approvals.sent.copyMessage')}</CopyButton>
                        </div>
                    </div>
                ) : failed ? (
                    <Callout tone="warning">{t('approvals.sent.emailFailed')}</Callout>
                ) : again ? null : (
                    <p className="igr:text-body">{t(`approvals.sent.${r.channel === 'app' ? 'app' : 'email'}`, { contact })}</p>
                )}
                {r.share && !whatsapp ? (
                    <div className="igr:flex igr:flex-wrap igr:gap-2">
                        {again && !(r.channel === 'email' && !r.can_email) ? (
                            <Button type="button" loading={resend.isPending} onClick={repeat}>
                                <Send aria-hidden />
                                {t(`approvals.sent.${r.channel === 'app' ? 'appButton' : 'emailButton'}`)}
                            </Button>
                        ) : null}
                        <CopyButton value={r.share.link} variant={failed ? 'default' : 'outline'}>
                            {t('approvals.sent.copyLink')}
                        </CopyButton>
                    </div>
                ) : null}
                {notes ? <p className="igr:text-support igr:text-muted-foreground">{notes}</p> : null}
            </div>
            <DialogFooter>
                {/* Si falta mandárselo, lo principal es eso y no cerrar. */}
                <Button type="button" variant={again ? 'ghost' : whatsapp || failed ? 'outline' : 'default'} onClick={onClose}>
                    {again ? t('common.close') : t('approvals.sent.done')}
                </Button>
            </DialogFooter>
        </>
    );
}
