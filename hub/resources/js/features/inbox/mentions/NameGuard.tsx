import { StickyNote } from 'lucide-react';
import { type KeyboardEvent, type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useWorkspace } from '@/hooks/useWorkspace';
import type { ConversationDetail } from '../types';
import { type Mate, namesIn, withoutNames } from './names';

/** Un mensaje que está por salir (o por programarse) y qué hacer con cada respuesta. */
export interface Stop {
    written: string;
    kind: 'send' | 'later';
    /** Aunque el texto quede vacío hay algo que enviar: un archivo o una ubicación. */
    rest: boolean;
    /** Sigue, con lo escrito ya sin el nombre. */
    go: (clean: string) => void;
    /** Lo escrito queda como nota interna: al cliente no le llega. */
    asNote: () => void;
}

/** Con «Enter» oprimido, el botón que recibe el foco no contesta solo la pregunta que esa misma tecla abrió. */
const notHeld = (e: KeyboardEvent) => {
    if (e.repeat) e.preventDefault();
};

/**
 * «¿Esto era para tu equipo?» (0.88.0, docs/diseno/equipo-en-orden.md §3): un mensaje para el cliente que nombra a alguien del equipo no
 * sale hasta decidir. Casi siempre era una nota, así que «Dejarlo como nota» va primero; lo otro es enviarlo sin el nombre.
 */
export function useNameGuard(c: ConversationDetail, mates: readonly Mate[]): { stops: (stop: Stop) => boolean; dialog: ReactNode } {
    const { t } = useTranslation();
    const { workspace } = useWorkspace();
    const [stop, setStop] = useState<Stop | null>(null);
    const clean = stop === null ? '' : withoutNames(stop.written, mates);
    const names = stop === null ? [] : [...new Set(namesIn(stop.written, mates).map((f) => `«@${f.label}»`))];
    const answer = (then: () => void) => () => {
        setStop(null);
        then();
    };

    return {
        stops: (next) => {
            if (namesIn(next.written, mates).length === 0) return false;
            setStop(next);
            return true;
        },
        dialog: (
            <Dialog open={stop !== null} onOpenChange={(open) => !open && setStop(null)}>
                <DialogContent role="alertdialog" className="igr:sm:max-w-xl" onKeyDown={notHeld}>
                    <DialogHeader>
                        <DialogTitle>{t('named.ask.title')}</DialogTitle>
                        <DialogDescription>
                            {t('named.ask.body', { names: new Intl.ListFormat(workspace.locale, { type: 'conjunction' }).format(names), name: c.contact?.name ?? t('inbox.unknownContact') })}
                        </DialogDescription>
                    </DialogHeader>
                    {stop && clean !== '' ? (
                        <div className="igr:text-support">
                            <p className="igr:text-muted-foreground">{t('named.ask.without')}</p>
                            <p className="igr:mt-1 igr:max-h-32 igr:overflow-y-auto igr:border-l-2 igr:pl-3 igr:break-words igr:whitespace-pre-wrap">{clean}</p>
                        </div>
                    ) : null}
                    <DialogFooter>
                        <Button type="button" variant="ghost" className="igr:pointer-coarse:h-10" onClick={answer(() => undefined)}>
                            {t('named.ask.keep')}
                        </Button>
                        {stop && (clean !== '' || stop.rest) ? (
                            <Button type="button" variant="outline" className="igr:pointer-coarse:h-10" onClick={answer(() => stop.go(clean))}>
                                {t(`named.ask.${stop.kind}`)}
                            </Button>
                        ) : null}
                        <Button type="button" autoFocus className="igr:pointer-coarse:h-10" onClick={answer(() => stop?.asNote())}>
                            <StickyNote aria-hidden />
                            {t('named.ask.asNote')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        ),
    };
}
