import { useQuery } from '@tanstack/react-query';
import { Download, ImageOff } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { wsPath } from '@/api/queries';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Skeleton } from '@/components/ui/skeleton';
import { errorMessage } from '@/features/contacts/errors';
import { useWorkspace } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import { blockedByError } from '@/lib/staleQuery';
import { inboxKeys } from '../api';
import type { MailInfo } from '../types';
import { PeopleRow } from './MailParts';

interface Original {
    /** La página del correo, ya limpia (`MailHtml` del hub) y con su propia política de seguridad; null si solo traía texto. */
    html: string | null;
    text: string | null;
    /** Cuántas imágenes de afuera hay sin cargar. */
    outside: number;
}

/*
 * El marco no ejecuta nada: sin `allow-scripts`, `allow-forms` ni `allow-same-origin`, lo de adentro no tiene la sesión ni ve el panel.
 * Los dos permisos que lleva son solo para que un enlace que la persona toca se abra en otra pestaña.
 */
const SANDBOX = 'allow-popups allow-popups-to-escape-sandbox';

/**
 * «Ver el correo original» (0.96.0, docs/diseno/correo-que-entra.md §4): como lo mandó, con sus colores y sus tablas, encerrado. Las
 * imágenes de afuera esperan a que la persona las pida: quien lo mandó puede saber que se abrió.
 */
export default function MailOriginalDialog({ conversationId, messageId, mail, onClose }: { conversationId: string; messageId: string; mail: MailInfo; onClose: () => void }) {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [images, setImages] = useState(false);
    const path = `${wsPath(workspace.id)}/inbox/conversations/${conversationId}/messages/${messageId}/original`;
    const original = useQuery({
        queryKey: inboxKeys.mailOriginal(workspace.id, messageId, images),
        queryFn: ({ signal }) => api.get<{ data: Original }>(images ? `${path}?images=1` : path, signal).then((r) => r.data),
        // Al pedir las imágenes, el correo sigue a la vista mientras llegan.
        placeholderData: (before) => before,
        staleTime: Infinity,
        gcTime: 0,
    });
    const page = original.data;
    const title = mail.subject.trim() === '' ? t('inboxEmail.subject.none') : mail.subject;
    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="igr:max-w-3xl igr:sm:top-[5vh]" dirty={false}>
                <DialogHeader>
                    <DialogTitle className="igr:break-words">{title}</DialogTitle>
                    <DialogDescription asChild>
                        <dl className="igr:space-y-0.5">
                            <PeopleRow label={t('inboxEmail.people.from')} people={mail.from ? [mail.from] : []} />
                            <PeopleRow label={t('inboxEmail.people.to')} people={mail.to} />
                            <PeopleRow label={t('inboxEmail.people.cc')} people={mail.cc} />
                        </dl>
                    </DialogDescription>
                </DialogHeader>
                <div className="igr:space-y-3">
                    {blockedByError(original) ? <Callout tone="danger">{errorMessage(original.error, t)}</Callout> : null}
                    {original.isPending ? <Skeleton className="igr:h-[55dvh] igr:w-full igr:rounded-xl" /> : null}
                    {page && page.outside > 0 && !images ? (
                        <Callout
                            icon={ImageOff}
                            title={t('inboxEmail.original.images', { count: page.outside })}
                            action={
                                <Button size="sm" variant="outline" onClick={() => setImages(true)}>
                                    {t('inboxEmail.original.show')}
                                </Button>
                            }
                        >
                            {t('inboxEmail.original.imagesWhy')}
                        </Callout>
                    ) : null}
                    {page?.html ? (
                        // Siempre sobre blanco, también en oscuro: así lo pensó quien lo mandó. `color-scheme` evita que el navegador le ponga fondo negro.
                        <iframe title={t('inboxEmail.original.frame', { subject: title })} sandbox={SANDBOX} referrerPolicy="no-referrer" srcDoc={page.html} className="igr:h-[52dvh] igr:w-full igr:rounded-xl igr:border igr:bg-white igr:[color-scheme:light]" />
                    ) : page ? (
                        <div className="igr:max-h-[60dvh] igr:overflow-y-auto igr:rounded-xl igr:border igr:p-4 igr:whitespace-pre-wrap igr:break-words" tabIndex={0} role="group" aria-label={t('inboxEmail.original.frame', { subject: title })}>
                            {page.text ?? t('inboxEmail.only.empty')}
                        </div>
                    ) : null}
                    {page ? (
                        <div className="igr:mt-1 igr:flex igr:flex-wrap igr:items-center igr:justify-between igr:gap-3">
                            <p className="igr:min-w-0 igr:flex-1 igr:basis-60 igr:text-caption igr:text-muted-foreground">{t(mail.download ? 'inboxEmail.original.safe' : 'inboxEmail.original.noDownload')}</p>
                            {mail.download ? (
                                <Button variant="outline" size="sm" asChild>
                                    <a href={`${path}.eml`} download>
                                        <Download aria-hidden />
                                        {t('inboxEmail.original.download')}
                                    </a>
                                </Button>
                            ) : null}
                        </div>
                    ) : null}
                </div>
            </DialogContent>
        </Dialog>
    );
}
