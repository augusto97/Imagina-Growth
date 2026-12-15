import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import type { ReactNode } from 'react';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Workspace } from '@/api/types';
import { TooltipProvider } from '@/components/ui/tooltip';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import { api } from '@/lib/api';
import i18n from '@/lib/i18n';
import { useToasts } from '@/stores/toast';
import { Composer } from './Composer';
import type { ConversationAccount, ConversationDetail, InboxUpload } from './types';

/* Grabar y enviar una nota de voz desde el editor (0.37.0): el micrófono junto a «Enviar», la barra mientras se graba,
 * «Escuchar antes» y «Enviar», y lo que dice cuando no se puede. El micrófono y MediaRecorder son de mentira: devuelven
 * una grabación real de Chromium (WebM con Opus) que el editor pasa a Ogg antes de subirla. */

const workspace = {
    id: 'ws_1',
    name: 'Envíos La 14',
    slug: 'envios',
    account_id: 'acc_1',
    country: 'CO',
    timezone: 'America/Bogota',
    currency: 'COP',
    locale: 'es-CO',
    settings: {},
    status: 'active',
    role: 'owner',
    abilities: ['viewWorkspace', 'useInbox', 'manageInbox'],
    capabilities: { store: false, services: true },
    business_type: 'services',
    requires_two_factor: false,
} as unknown as Workspace;

const me = {
    user: { id: 'usr_1', name: 'Dueño', email: 'dueno@imagina.co', locale: 'es-CO', two_factor_enabled: true, two_factor_pending: false, is_platform_admin: false },
    workspaces: [workspace],
    require_two_factor: false,
};

const webm = readFileSync(join(process.cwd(), 'tests/fixtures/voice/nota.webm'));

const official: ConversationAccount = {
    name: 'WhatsApp',
    provider: 'meta_cloud',
    official: true,
    templates: true,
    buttons: true,
    media: true,
    media_types: ['image', 'video', 'document', 'audio'],
    options_as: 'buttons',
};

function detail(patch: Partial<ConversationDetail> = {}): ConversationDetail {
    return {
        id: 'cnv_1',
        contact: { id: 'cnt_1', name: 'Laura Gómez', relationship: null },
        channel: 'whatsapp',
        window_state: 'open',
        human_agent_until: null,
        status: 'open',
        assignee: null,
        labels: [],
        intent: null,
        ai_mode: 'off',
        handoff_reason: null,
        unread_count: 0,
        last_message_at: new Date().toISOString(),
        awaiting_since: null,
        window_expires_at: new Date(Date.now() + 20 * 3_600_000).toISOString(),
        window_open: true,
        first_response_seconds: null,
        preview: { direction: 'in', text: '¿Me explicas cómo llego?', at: new Date().toISOString() },
        account: official,
        messages: [],
        has_more: false,
        notes: [],
        ...patch,
    };
}

function wrap(node: ReactNode) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } });
    return (
        <QueryClientProvider client={client}>
            <TooltipProvider>
                <MemoryRouter>
                    <WorkspaceContext.Provider value={{ workspace, me }}>{node}</WorkspaceContext.Provider>
                </MemoryRouter>
            </TooltipProvider>
        </QueryClientProvider>
    );
}

function answerGets() {
    return vi.spyOn(api, 'get').mockImplementation((path: string) =>
        Promise.resolve(path === '/api/me' ? me : path.endsWith('/inbox/quick-replies') ? { data: [] } : path.endsWith('/later') ? { reminders: [], scheduled: [], presets: [] } : {}),
    );
}

/* El reloj de la grabación: cada prueba lo mueve a mano. */
let clock = 0;

class FakeRecorder {
    static instances: FakeRecorder[] = [];
    static supported: (m: string) => boolean = (m) => m === 'audio/webm;codecs=opus';
    static isTypeSupported(m: string) {
        return FakeRecorder.supported(m);
    }
    state: 'inactive' | 'recording' = 'inactive';
    ondataavailable: ((e: { data: Blob }) => void) | null = null;
    onstop: (() => void) | null = null;
    constructor(
        public stream: MediaStream,
        public options: MediaRecorderOptions,
    ) {
        FakeRecorder.instances.push(this);
    }
    start() {
        this.state = 'recording';
    }
    stop() {
        this.state = 'inactive';
        this.ondataavailable?.({ data: new Blob([webm], { type: 'audio/webm' }) });
        this.onstop?.();
    }
}

const stopTrack = vi.fn();
const getUserMedia = vi.fn();

function installBrowser({ secure = true }: { secure?: boolean } = {}) {
    Object.defineProperty(window, 'isSecureContext', { configurable: true, value: secure });
    Object.defineProperty(navigator, 'mediaDevices', { configurable: true, value: { getUserMedia } });
    vi.stubGlobal('MediaRecorder', FakeRecorder);
    getUserMedia.mockResolvedValue({ getTracks: () => [{ stop: stopTrack }] });
}

/** Lo que el editor mandó al hub, en orden. */
let posted: { path: string; body: unknown }[] = [];

/** Lo que subió: el archivo y si va como nota de voz. */
function uploads() {
    return posted.filter((p) => p.path.endsWith('/attachments')).map((p) => p.body as FormData);
}
function sends() {
    return posted.filter((p) => p.path.endsWith('/messages')).map((p) => p.body as Record<string, unknown>);
}

const voiceUpload: InboxUpload = { id: 'upl_1', name: 'nota-de-voz.ogg', kind: 'audio', mime: 'audio/ogg', size: 3024, voice: true };

function answerPosts() {
    vi.spyOn(api, 'post').mockImplementation((path: string, body?: unknown) => {
        posted.push({ path, body });
        return Promise.resolve(path.endsWith('/attachments') ? voiceUpload : path.endsWith('/messages') ? { status: 'queued', message: null } : { ok: true });
    });
}

beforeEach(async () => {
    await i18n.changeLanguage('es-CO');
    useToasts.setState({ toasts: [] });
    FakeRecorder.instances = [];
    posted = [];
    FakeRecorder.supported = (m: string) => m === 'audio/webm;codecs=opus';
    clock = 1_000;
    vi.spyOn(performance, 'now').mockImplementation(() => clock);
    URL.createObjectURL = vi.fn(() => 'blob:nota');
    URL.revokeObjectURL = vi.fn();
    stopTrack.mockClear();
    getUserMedia.mockReset();
    installBrowser();
});

afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

async function startRecording() {
    await userEvent.click(screen.getByRole('button', { name: 'Grabar nota de voz' }));
    await screen.findByRole('group', { name: 'Grabando nota de voz' });
}

/** Un botón de la barra de la grabación (el editor queda escondido con CSS, que jsdom no aplica). */
function bar(name: string) {
    return within(screen.getByRole('group', { name: 'Grabando nota de voz' })).getByRole('button', { name });
}

describe('el micrófono junto a «Enviar»', () => {
    it('graba, pasa a Ogg y la envía como nota de voz con lo escrito después', async () => {
        answerGets();
        answerPosts();
        render(wrap(<Composer c={detail()} />));

        await userEvent.type(screen.getByRole('textbox'), 'Te explico cómo llegar');
        await startRecording();
        expect(getUserMedia.mock.calls[0]?.[0]).toMatchObject({ audio: { channelCount: 1, echoCancellation: true, noiseSuppression: true } });
        expect(FakeRecorder.instances[0]?.options).toEqual({ mimeType: 'audio/webm;codecs=opus', audioBitsPerSecond: 32_000 });
        // Mientras graba, el texto y la barra del editor se esconden: solo queda la barra de la grabación.
        expect(screen.getByRole('textbox').closest('[class~="igr:hidden"]')).not.toBeNull();
        expect(screen.getByRole('button', { name: 'Grabar nota de voz' }).closest('[class~="igr:hidden"]')).not.toBeNull();

        clock += 3_000;
        await userEvent.click(bar('Enviar'));

        await waitFor(() => expect(sends()).toHaveLength(2));
        const [form] = uploads();
        const file = form?.get('file') as File;
        expect(form?.get('voice')).toBe('1');
        expect(file.type).toBe('audio/ogg');
        expect(file.name).toMatch(/^nota-de-voz-\d{4}-\d{2}-\d{2}-\d{4}\.ogg$/);
        const head = new Uint8Array(await file.arrayBuffer());
        expect(String.fromCharCode(...head.subarray(28, 36))).toBe('OpusHead');
        // El audio no lleva pie: lo escrito sale después, como un texto aparte.
        expect(sends()[0]).toMatchObject({ type: 'media', upload_id: 'upl_1' });
        expect(sends()[0]?.text).toBeUndefined();
        expect(sends()[1]).toMatchObject({ type: 'text', text: 'Te explico cómo llegar' });
        expect(stopTrack).toHaveBeenCalled();
        expect(screen.getByRole('textbox')).toHaveValue('');
    });

    it('«Escuchar antes» la deja lista con su reproductor y sale con «Enviar»', async () => {
        answerGets();
        answerPosts();
        const { container } = render(wrap(<Composer c={detail()} />));

        await startRecording();
        clock += 2_000;
        await userEvent.click(bar('Escuchar antes'));

        expect(await screen.findByText(/^Nota de voz ·/)).toBeInTheDocument();
        expect(container.querySelector('audio')).toHaveAttribute('src', 'blob:nota');
        expect(container.querySelector('audio')).toHaveAttribute('aria-label', 'Nota de voz');
        expect(sends()).toHaveLength(0);
        expect(screen.getByRole('textbox')).toHaveAttribute('placeholder', 'Escribe algo para enviar después del audio (opcional)…');

        await userEvent.click(screen.getByRole('button', { name: /^Enviar$/ }));
        await waitFor(() => expect(sends()).toHaveLength(1));
        expect(sends()[0]).toMatchObject({ type: 'media', upload_id: 'upl_1' });
    });

    it('«Descartar» y Esc no suben nada y apagan el micrófono', async () => {
        answerGets();
        answerPosts();
        render(wrap(<Composer c={detail()} />));

        await startRecording();
        clock += 2_000;
        await userEvent.click(bar('Descartar'));
        await screen.findByRole('button', { name: 'Grabar nota de voz' });
        expect(stopTrack).toHaveBeenCalledTimes(1);

        await startRecording();
        clock += 2_000;
        act(() => {
            fireEvent.keyDown(window, { key: 'Escape' });
        });
        await screen.findByRole('button', { name: 'Grabar nota de voz' });
        expect(stopTrack).toHaveBeenCalledTimes(2);
        expect(uploads()).toHaveLength(0);
    });

    it('una grabación de un toque no sale', async () => {
        answerGets();
        answerPosts();
        render(wrap(<Composer c={detail()} />));

        await startRecording();
        clock += 300;
        await userEvent.click(bar('Enviar'));
        await waitFor(() => expect(useToasts.getState().toasts.map((t) => t.title)).toContain('La nota de voz quedó muy corta.'));
        expect(uploads()).toHaveLength(0);
    });

    it('sin permiso del micrófono dice cómo darlo', async () => {
        answerGets();
        answerPosts();
        getUserMedia.mockRejectedValue(new DOMException('no', 'NotAllowedError'));
        render(wrap(<Composer c={detail()} />));

        await userEvent.click(screen.getByRole('button', { name: 'Grabar nota de voz' }));
        await waitFor(() =>
            expect(useToasts.getState().toasts.map((t) => t.title)).toContain('Permite el micrófono en tu navegador para grabar (en el candado junto a la dirección).'),
        );
        expect(screen.getByRole('button', { name: 'Grabar nota de voz' })).toBeEnabled();
    });

    it('Safari de antes graba MP4: sale como audio, sin marcarla como nota de voz', async () => {
        answerGets();
        answerPosts();
        FakeRecorder.supported = (m: string) => m === 'audio/mp4';
        render(wrap(<Composer c={detail()} />));

        await startRecording();
        clock += 2_000;
        await userEvent.click(bar('Escuchar antes'));
        await waitFor(() => expect(uploads()).toHaveLength(1));
        const [form] = uploads();
        expect(form?.get('voice')).toBeNull();
        expect((form?.get('file') as File).type).toBe('audio/mp4');
    });
});

describe('cuando no se puede grabar', () => {
    it('fuera de la ventana de 24 h no se ofrece el editor libre', () => {
        answerGets();
        render(wrap(<Composer c={detail({ window_state: 'closed', window_open: false, window_expires_at: new Date(Date.now() - 60_000).toISOString() })} />));
        expect(screen.queryByRole('button', { name: 'Grabar nota de voz' })).toBeNull();
    });

    it('un canal que no recibe audios lo dice', () => {
        answerGets();
        render(wrap(<Composer c={detail({ account: { ...official, media_types: ['image', 'document'] } })} />));
        const mic = screen.getByRole('button', { name: 'Grabar nota de voz' });
        expect(mic).toBeDisabled();
        expect(mic).toHaveAttribute('title', 'Este canal no recibe audios.');
    });

    it('sin HTTPS el navegador no deja grabar', () => {
        installBrowser({ secure: false });
        answerGets();
        render(wrap(<Composer c={detail()} />));
        const mic = screen.getByRole('button', { name: 'Grabar nota de voz' });
        expect(mic).toBeDisabled();
        expect(mic.getAttribute('title')).toMatch(/^Tu navegador no deja grabar audio aquí/);
    });

    it('en una nota interna no aparece', async () => {
        answerGets();
        render(wrap(<Composer c={detail()} />));
        await userEvent.click(screen.getByRole('tab', { name: /Nota interna/ }));
        expect(screen.queryByRole('button', { name: 'Grabar nota de voz' })).toBeNull();
    });
});
