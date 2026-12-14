// Ventana gratis de los anuncios de clic a WhatsApp (0.45.0, hub `Messaging\Support\AdFreeWindow`): quien llega de un
// anuncio le da al negocio 24 h para responder; si responde a tiempo, Meta no cobra los mensajes por unas horas más.

export interface AdWindow {
    free_until: string | null;
    reply_by: string | null;
    hours: number;
}

export type AdWindowLine =
    | { kind: 'free'; at: string; hours: number }
    | { kind: 'reply'; at: string; hours: number };

/** Lo que dice el panel del chat, o null si ya no aplica (la ventana pasó o no vino de un anuncio). */
export function adWindowLine(w: AdWindow | null | undefined, now: Date = new Date()): AdWindowLine | null {
    if (!w) {
        return null;
    }
    if (w.free_until && new Date(w.free_until).getTime() > now.getTime()) {
        return { kind: 'free', at: w.free_until, hours: w.hours };
    }
    if (w.reply_by && new Date(w.reply_by).getTime() > now.getTime()) {
        return { kind: 'reply', at: w.reply_by, hours: w.hours };
    }

    return null;
}
