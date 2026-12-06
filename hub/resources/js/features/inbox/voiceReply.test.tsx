import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import type { ChatMessage } from './types';
import { VoiceReplyNote } from './Understanding';
import { voiceReplyView } from './understanding';

/* La respuesta de la IA en nota de voz en la bandeja (0.24.0, docs/diseno/voz.md §2 «Bandeja»). */

const message = (patch: Partial<ChatMessage> = {}): ChatMessage => ({
    id: 'msg_1',
    direction: 'out',
    kind: 'service',
    source: 'inbox',
    type: 'audio',
    text: null,
    edited: false,
    template: null,
    status: 'sent',
    author: { kind: 'ai', name: 'Asistente IA' },
    attachments: [],
    failed_reason: null,
    media_url: null,
    at: '2026-12-06T15:00:00Z',
    delivered_at: null,
    read_at: null,
    ...patch,
});

const LONG = 'Claro que sí, el galón de pintura azul cuesta ochenta y cinco mil pesos y te llega mañana antes del mediodía si pagas hoy.';

afterEach(cleanup);

describe('voiceReplyView', () => {
    it('dice lo que se dijo, plegado si es largo, con la duración', () => {
        const view = voiceReplyView(message({ voice: { spoken: `  ${LONG} `, voice: 'aldo', seconds: 7.6 } }));
        expect(view).toMatchObject({ kind: 'voice', spoken: LONG, long: true, duration: '0:08' });
        expect(view && view.kind === 'voice' ? view.preview.endsWith('…') : false).toBe(true);
        expect(voiceReplyView(message({ voice: { spoken: 'Claro, te llega mañana.', voice: null, seconds: null } }))).toEqual({
            kind: 'voice',
            spoken: 'Claro, te llega mañana.',
            preview: 'Claro, te llega mañana.',
            long: false,
            duration: null,
        });
    });

    it('dice por qué salió por escrito y nunca en un entrante', () => {
        expect(voiceReplyView(message({ voice_failed: 'timeout' }))).toEqual({ kind: 'failed', reason: 'timeout' });
        expect(voiceReplyView(message({ voice_failed: 'algo_raro' }))).toEqual({ kind: 'failed', reason: 'error' });
        expect(voiceReplyView(message({ direction: 'in', voice: { spoken: 'Hola', voice: null, seconds: 1 } }))).toBeNull();
        expect(voiceReplyView(message())).toBeNull();
    });
});

describe('VoiceReplyNote', () => {
    it('muestra «La IA respondió con voz» y despliega lo que dijo', () => {
        render(<VoiceReplyNote m={message({ voice: { spoken: LONG, voice: 'aldo', seconds: 7.6 } })} />);
        const toggle = screen.getByRole('button', { name: /La IA respondió con voz/ });
        expect(toggle).toHaveTextContent('0:08');
        expect(toggle).toHaveAttribute('aria-expanded', 'false');
        expect(screen.getByTestId('voice-reply')).not.toHaveTextContent('antes del mediodía');
        fireEvent.click(toggle);
        expect(toggle).toHaveAttribute('aria-expanded', 'true');
        expect(screen.getByTestId('voice-reply')).toHaveTextContent('antes del mediodía si pagas hoy.');
    });

    it('avisa que la voz falló y se envió por escrito', () => {
        render(<VoiceReplyNote m={message({ type: 'text', text: 'Claro, te llega mañana.', voice_failed: 'limit' })} />);
        expect(screen.getByTestId('voice-failed')).toHaveTextContent('No se pudo generar la voz: se envió por escrito · se acabó el cupo de voz de hoy');
        expect(screen.queryByTestId('voice-reply')).toBeNull();
    });

    it('no pinta nada en un mensaje sin voz', () => {
        const { container } = render(<VoiceReplyNote m={message({ type: 'text', text: 'Hola' })} />);
        expect(container).toBeEmptyDOMElement();
    });
});
