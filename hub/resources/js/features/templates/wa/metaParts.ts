import type { WaTemplate } from '@/features/channels/api';

/** El encabezado, el cuerpo, el pie y los botones de una plantilla de Meta, para su burbuja (los {{1}} quedan a la vista). */
export function metaParts(tpl: Pick<WaTemplate, 'components'>): { header: string | null; body: string; footer: string | null; buttons: { text: string; url: boolean; call: boolean }[] } {
    const find = (type: string) => tpl.components.find((c) => c.type.toUpperCase() === type);
    return {
        header: find('HEADER')?.text ?? null,
        body: find('BODY')?.text ?? '',
        footer: find('FOOTER')?.text ?? null,
        buttons: (find('BUTTONS')?.buttons ?? []).map((b) => ({ text: b.text ?? '', url: b.type.toUpperCase() === 'URL', call: b.type.toUpperCase() === 'VOICE_CALL' })),
    };
}
