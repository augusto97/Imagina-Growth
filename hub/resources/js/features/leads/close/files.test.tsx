import { cleanup, screen, waitFor, within } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import '@/lib/i18n';
import { TooltipProvider } from '@/components/ui/tooltip';
import { api, ApiError } from '@/lib/api';
import { useToasts } from '@/stores/toast';
import { MessageActions } from '@/features/inbox/MessageActions';
import type { ChatMessage } from '@/features/inbox/types';
import { fileSize, uploadProblem } from './files';
import { LeadFilesCard } from './LeadFilesCard';
import { answers, open, workspace } from './testing';
import type { LeadFile, LeadFiles } from './types';

/* Los archivos de una venta (0.92.0): se ven, se suben y se guardan desde el chat. */

const limits: LeadFiles['limits'] = { files: 10, fileMb: 10, totalMb: 40, max: 30 };
const file = (n: number, more: Partial<LeadFile> = {}): LeadFile => ({ id: `lfi_${n}`, name: `Plano ${n}.pdf`, mime: 'application/pdf', size: 72_000, image: false, from: 'upload', conversation: null, added_by: 'Laura', at: '2027-11-22T15:30:00Z', ...more });
const sized = (name: string, mb: number) => Object.defineProperty(new File(['x'], name, { type: 'application/pdf' }), 'size', { value: mb * 1024 * 1024 });

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    useToasts.setState({ toasts: [] });
});

describe('los topes, antes de subir', () => {
    it('dice cuánto pesa cada uno', () => {
        expect([fileSize(12, 'es-CO'), fileSize(72_000, 'es-CO'), fileSize(1_500_000, 'es-CO')]).toEqual(['1 KB', '70 KB', '1,4 MB']);
    });

    it('dice cuál pesa de más, cuántos caben y si juntos no pasan', () => {
        expect(uploadProblem([sized('a.pdf', 1)], 0, limits)).toBeNull();
        expect(uploadProblem([sized('a.pdf', 1), sized('video.mp4', 14)], 0, limits)).toEqual({ key: 'heavy', values: { name: 'video.mp4', max: 10 } });
        expect(uploadProblem(Array.from({ length: 11 }, () => sized('a.pdf', 1)), 0, limits)?.key).toBe('many');
        expect(uploadProblem([sized('a.pdf', 1), sized('b.pdf', 1)], 29, limits)).toEqual({ key: 'full', values: { max: 30, have: 29 } });
        expect(uploadProblem(Array.from({ length: 6 }, () => sized('a.pdf', 8)), 0, limits)?.key).toBe('together');
    });
});

describe('los archivos en la ficha', () => {
    it('dice quién lo guardó y de qué chat viene; la foto se ve y lo demás se baja', async () => {
        answers({ 'leads/ld_1/files': { files: [file(1, { name: 'Foto del 22 de noviembre.jpg', mime: 'image/jpeg', image: true, from: 'chat', conversation: 'cnv_7' }), file(2, { added_by: null })], limits } });
        open(<LeadFilesCard leadId="ld_1" />);
        const photo = await screen.findByRole('link', { name: 'Foto del 22 de noviembre.jpg' });
        expect(photo.getAttribute('href')).toBe('/api/w/ws_1/leads/files/lfi_1?view=1');
        expect(photo.getAttribute('target')).toBe('_blank');
        expect(screen.getByRole('link', { name: 'Plano 2.pdf' }).getAttribute('href')).toBe('/api/w/ws_1/leads/files/lfi_2');
        expect(screen.getByRole('link', { name: 'Ver el chat' }).getAttribute('href')).toBe('/w/ws_1/bandeja/cnv_7');
        expect(screen.getByText(/^70 KB · Laura · .*22/)).toBeTruthy();
    });

    it('sube varios a la vez y dice cuántos quedaron; uno muy pesado no sale', async () => {
        answers({ 'leads/ld_1/files': { files: [], limits } });
        const post = vi.spyOn(api, 'post').mockResolvedValue({ saved: 1, already: 1 });
        const user = open(<LeadFilesCard leadId="ld_1" />);
        expect(await screen.findByText(/no se borra cuando se vencen los archivos del chat/)).toBeTruthy();
        const input = screen.getByLabelText('Subir archivos');
        await user.upload(input, sized('video.pdf', 14));
        expect((await screen.findByRole('alert')).textContent).toBe('«video.pdf» pesa más de 10 MB.');
        expect(post).not.toHaveBeenCalled();
        await user.upload(input, [sized('a.pdf', 1), sized('b.pdf', 1)]);
        await waitFor(() => expect(post).toHaveBeenCalledTimes(1));
        expect(post.mock.calls[0]?.[0]).toBe('/api/w/ws_1/leads/ld_1/files');
        expect((post.mock.calls[0]?.[1] as FormData).getAll('files[]')).toHaveLength(2);
        await waitFor(() => expect(useToasts.getState().toasts[0]?.title).toBe('Se guardó 1 archivo'));
        expect(useToasts.getState().toasts[0]?.description).toBe('1 ya estaba guardado.');
        expect(screen.queryByRole('alert')).toBeNull();
    });

    it('borrar pide confirmar, porque no se puede recuperar', async () => {
        answers({ 'leads/ld_1/files': { files: [file(1)], limits } });
        const remove = vi.spyOn(api, 'delete').mockResolvedValue({ ok: true });
        const user = open(<LeadFilesCard leadId="ld_1" />);
        await user.click(await screen.findByRole('button', { name: 'Borrar «Plano 1.pdf»' }));
        const dialog = screen.getByRole('alertdialog');
        expect(remove).not.toHaveBeenCalled();
        await user.click(within(dialog).getByRole('button', { name: 'Borrar' }));
        await waitFor(() => expect(remove).toHaveBeenCalledWith('/api/w/ws_1/leads/files/lfi_1'));
    });

    it('con muchos, muestra los primeros y el resto detrás de un botón', async () => {
        answers({ 'leads/ld_1/files': { files: Array.from({ length: 9 }, (_, i) => file(i + 1)), limits } });
        const user = open(<LeadFilesCard leadId="ld_1" />);
        expect(await screen.findAllByRole('listitem')).toHaveLength(5);
        await user.click(screen.getByRole('button', { name: 'Ver 4 más' }));
        expect(screen.getAllByRole('listitem')).toHaveLength(9);
    });
});

describe('«Guardar en el negocio» desde el chat', () => {
    const message = (more: Partial<ChatMessage> = {}) =>
        ({ id: 'msg_1', direction: 'in', type: 'image', text: null, at: '2027-11-22T15:30:00Z', attachments: [{ id: 'att_1', kind: 'image', mime: 'image/jpeg', caption: null, ready: true }], ...more }) as unknown as ChatMessage;
    const menu = (m: ChatMessage, ws = workspace) =>
        open(
            <TooltipProvider>
                <MessageActions m={m} conversationId="cnv_1" open onOpenChange={vi.fn()} latest={false} suggestBusy={false} suggesting={false} aiFix={null} />
            </TooltipProvider>,
            ws,
        );

    it('guarda la foto en la venta abierta y ofrece verla', async () => {
        const post = vi.spyOn(api, 'post').mockResolvedValue({ lead: 'ld_9', already: false });
        const user = menu(message());
        await user.click(screen.getByRole('menuitem', { name: 'Guardar en el negocio' }));
        await waitFor(() => expect(post).toHaveBeenCalledWith('/api/w/ws_1/leads/files/from-chat', { attachment: 'att_1' }));
        await waitFor(() => expect(useToasts.getState().toasts[0]).toMatchObject({ title: 'Guardado en los archivos de la venta', action: { label: 'Ver' } }));
    });

    it('si no tiene una venta abierta, dice qué hacer', async () => {
        vi.spyOn(api, 'post').mockRejectedValue(new ApiError(422, 'validation', 'Esta persona no tiene una venta abierta donde guardarlo. Agrégala al embudo primero.'));
        const user = menu(message());
        await user.click(screen.getByRole('menuitem', { name: 'Guardar en el negocio' }));
        await waitFor(() => expect(useToasts.getState().toasts[0]).toMatchObject({ tone: 'error', title: 'Esta persona no tiene una venta abierta donde guardarlo. Agrégala al embudo primero.' }));
    });

    it('no sale si no hay archivo, si todavía no llega o si la persona no usa el embudo', () => {
        const pick = () => screen.queryByRole('menuitem', { name: 'Guardar en el negocio' });
        menu(message({ type: 'text', text: 'Hola', attachments: [] }));
        expect(pick()).toBeNull();
        cleanup();
        menu(message({ text: 'Mira', attachments: [{ id: 'att_1', kind: 'image', mime: 'image/jpeg', caption: null, ready: false }] }));
        expect(pick()).toBeNull();
        cleanup();
        menu(message({ text: 'Mira' }), { ...workspace, abilities: ['useInbox'] } as unknown as typeof workspace);
        expect(pick()).toBeNull();
    });
});
