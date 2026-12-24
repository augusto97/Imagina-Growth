import { chatPieces } from '@/features/agent/chatText';
import { chatInitial } from './model';

/* Lo que repiten los momentos de la vista previa del chat (`ChatPreview.tsx`): la foto, el nombre de quien escribe y su burbuja. */

export function Avatar({ name, photo, online, away = false }: { name: string; photo: string | null; online?: boolean; away?: boolean }) {
    return (
        <span className="av" aria-hidden>
            {photo ? <img src={photo} alt="" referrerPolicy="no-referrer" /> : chatInitial(name)}
            {online ? <span className={away ? 'dt dz' : 'dt'} /> : null}
        </span>
    );
}

/** El texto con el formato de WhatsApp (*negrita*, _cursiva_ y enlaces), sin HTML, como `rich()` del navegador. */
function Rich({ text }: { text: string }) {
    return (
        <>
            {chatPieces(text).map((p, i) =>
                p.kind === 'bold' ? (
                    <b key={i}>{p.text}</b>
                ) : p.kind === 'italic' ? (
                    <i key={i}>{p.text}</i>
                ) : p.kind === 'strike' ? (
                    <s key={i}>{p.text}</s>
                ) : p.kind === 'mono' ? (
                    <code key={i}>{p.text}</code>
                ) : p.kind === 'link' ? (
                    <a key={i} href={p.text} target="_blank" rel="noopener noreferrer nofollow">
                        {p.text}
                    </a>
                ) : (
                    <span key={i}>{p.text}</span>
                ),
            )}
        </>
    );
}

export function Bubble({ from, text, time }: { from: 'visitor' | 'agent'; text: string; time?: string }) {
    return (
        <div className={from === 'visitor' ? 'm v' : 'm'}>
            <Rich text={text} />
            {time ? <time className="tm">{time}</time> : null}
        </div>
    );
}

export function Name({ name, photo }: { name: string; photo: string | null }) {
    return (
        <div className="nm">
            <Avatar name={name} photo={photo} />
            <span>{name}</span>
        </div>
    );
}
