import type { KnowledgeSource } from './knowledge';

/*
 * Los archivos que el agente le puede mandar a un cliente (0.87.0, docs/diseno/agente-pregunta-equipo.md §4): qué se puede marcar y
 * con qué nombre le llega. La regla es del hub (`SendableFiles`); aquí solo se muestra antes de guardar.
 */

/** Ejemplos de «Cuándo»: sirven en una tienda, un restaurante, una clínica o una inmobiliaria. */
export const WHEN_EXAMPLES = ['prices', 'menu', 'prepare', 'plans'] as const;

export interface Sending {
    on: boolean;
    when: string;
    name: string;
}

export const sendingOf = (source: KnowledgeSource | undefined): Sending => ({ on: source?.sendable === true, when: source?.send_when ?? '', name: source?.send_name ?? '' });

const extension = (fileName: string) => (fileName.includes('.') ? (fileName.split('.').pop() ?? '').toLowerCase() : '');

export const isPhotoFile = (fileName: string) => ['jpg', 'jpeg', 'png', 'webp'].includes(extension(fileName));

/** Un PDF o una foto: lo que reciben WhatsApp, Messenger, Instagram y el chat de la web. */
export const canBeSent = (fileName: string) => extension(fileName) === 'pdf' || isPhotoFile(fileName);

const cleanName = (name: string) =>
    name
        .replace(/[\\/:*?"<>|\p{C}]+/gu, ' ')
        .replace(/\s+/g, ' ')
        .replace(/^[ .]+|[ .]+$/g, '')
        .replace(/\.(?:pdf|jpe?g|png|webp)$/i, '')
        .slice(0, 80)
        .trim();

/** El título de una foto sin título: el comienzo de «Qué trae», no «IMG_2041». */
const photoTitle = (about: string) => {
    const first = (about.trim().split(/[.:;\n]/)[0] ?? '').trim();
    return first.length <= 60 ? first : first.slice(0, 60).replace(/\s+\S*$/, '').replace(/[ ,]+$/, '');
};

/** Con qué nombre le llega: el que escribió el negocio, el título o el del archivo. De una foto nueva, sin la extensión: la pone el hub. */
export function sentAs(file: { name: string; title: string; about: string; fileName: string; saved?: string | null }): string {
    const photo = isPhotoFile(file.fileName);
    const names = [file.name, file.title, photo ? photoTitle(file.about) : '', file.fileName];
    const label = names.map(cleanName).find((name) => name !== '') ?? '';
    const ending = photo ? extension(file.saved ?? '') : extension(file.fileName);
    return label === '' || ending === '' ? label : `${label}.${ending}`;
}
