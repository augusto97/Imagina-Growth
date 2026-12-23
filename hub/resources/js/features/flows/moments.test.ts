import { describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import { channelsText, sendMoments, whenText } from './moments';
import type { Graph, GraphNode } from './types';

/* 0.84.0, revisión M14: «Qué va a salir» dice cada mensaje con su momento, contado desde que la persona entra. */

const t = i18n.t.bind(i18n);
const node = (id: string, type: string, config: Record<string, unknown> = {}): GraphNode => ({ id, type, config });
const wait = (id: string, value: number, unit: string) => node(id, 'wait', { mode: 'duration', duration: { value, unit } });
const edge = (from: string, to: string, branch?: string) => (branch === undefined ? { from, to } : { from, to, branch });
const read = (graph: Graph) => sendMoments(graph).map((m) => `${whenText(t, m.when)} · ${channelsText(t, m.sends)}${m.choice ? ' · uno de varios' : ''}`);

describe('cuándo sale cada mensaje', () => {
    it('suma las esperas y junta el correo que sale cuando el WhatsApp no se puede', () => {
        const graph: Graph = {
            nodes: [node('trigger', 'trigger'), wait('w1', 1, 'hours'), node('wa', 'send_whatsapp'), wait('w2', 3, 'hours'), node('em', 'send_email'), wait('w3', 20, 'hours'), node('cpn', 'coupon'), node('wa2', 'send_whatsapp'), node('em2', 'send_email')],
            edges: [edge('trigger', 'w1'), edge('w1', 'wa'), edge('wa', 'w2'), edge('wa', 'w2', 'failed'), edge('w2', 'em'), edge('em', 'w3'), edge('w3', 'cpn'), edge('cpn', 'wa2'), edge('wa2', 'em2', 'failed')],
        };
        expect(read(graph)).toEqual(['1 hora después · WhatsApp', '4 horas después · Correo', '1 día después · WhatsApp o, si no se puede, correo']);
        expect(sendMoments(graph)[2]?.sends.map((n) => n.id)).toEqual(['wa2', 'em2']);
    });

    it('«Elegir canal» es un solo mensaje, no uno por canal', () => {
        const graph: Graph = {
            nodes: [node('trigger', 'trigger'), node('split', 'channel_split', { channels: ['whatsapp', 'email', 'sms'] }), node('wa', 'send_whatsapp'), node('em', 'send_email'), node('sms', 'send_sms'), wait('w', 2, 'days'), node('em2', 'send_email')],
            edges: [edge('trigger', 'split'), edge('split', 'wa', 'whatsapp'), edge('split', 'em', 'email'), edge('split', 'sms', 'sms'), edge('wa', 'w'), edge('em', 'w'), edge('sms', 'w'), edge('w', 'em2')],
        };
        expect(read(graph)).toEqual(['Apenas empieza · WhatsApp o, si no se puede, correo o SMS', '2 días después · Correo']);
    });

    it('con una condición dice que sale uno de varios; si solo decide seguir o no, no', () => {
        const choice: Graph = {
            nodes: [node('trigger', 'trigger'), node('c', 'condition'), node('a', 'send_whatsapp'), node('b', 'send_whatsapp')],
            edges: [edge('trigger', 'c'), edge('c', 'a', 'yes'), edge('c', 'b', 'no')],
        };
        expect(read(choice)).toEqual(['Apenas empieza · WhatsApp · uno de varios', 'Apenas empieza · WhatsApp · uno de varios']);
        const guard: Graph = { nodes: [node('trigger', 'trigger'), node('c', 'condition'), node('a', 'send_email')], edges: [edge('trigger', 'c'), edge('c', 'a', 'yes')] };
        expect(read(guard)).toEqual(['Apenas empieza · Correo']);
    });

    it('lo que depende de una fecha se cuenta desde ella', () => {
        const until = (id: string, value: number, unit: string, direction: string) => node(id, 'wait', { mode: 'until_date', anchor: 'appointment', offset: { value, unit }, direction });
        const graph: Graph = {
            nodes: [node('trigger', 'trigger'), until('d1', 48, 'hours', 'before'), node('wa', 'send_whatsapp'), wait('w', 24, 'hours'), node('em', 'send_email'), until('d2', 1, 'hours', 'after'), node('sms', 'send_sms')],
            edges: [edge('trigger', 'd1'), edge('d1', 'wa'), edge('wa', 'w'), edge('w', 'em'), edge('em', 'd2'), edge('d2', 'sms')],
        };
        expect(read(graph)).toEqual(['2 días antes de la cita · WhatsApp', '1 día antes de la cita · Correo', '1 hora después de la cita · SMS']);
    });

    it('lo que espera algo de la persona lo dice, y si no pasa cuenta el plazo', () => {
        const graph: Graph = {
            nodes: [node('trigger', 'trigger'), node('we', 'wait_event', { event: 'whatsapp.inbound', timeout: { value: 2, unit: 'days' } }), node('thanks', 'chat_reply'), node('ai', 'lead_followup', { channels: ['whatsapp', 'email'] })],
            edges: [edge('trigger', 'we'), edge('we', 'thanks', 'event'), edge('we', 'ai', 'timeout')],
        };
        expect(read(graph)).toEqual(['2 días después · Seguimiento con IA', 'Cuando pasa «Escribió por WhatsApp» · Respuesta en el chat']);
    });

    it('a una hora del día dice la hora, y un recorrido que da vueltas no se queda pensando', () => {
        const graph: Graph = {
            nodes: [node('trigger', 'trigger'), node('hour', 'wait', { mode: 'until_time', hour: 9, minute: 30 }), node('em', 'send_email'), wait('w', 1, 'days')],
            edges: [edge('trigger', 'hour'), edge('hour', 'em'), edge('em', 'w'), edge('w', 'hour')],
        };
        expect(read(graph)).toEqual(['A las 09:30 · Correo']);
        expect(sendMoments({ nodes: [node('trigger', 'trigger')], edges: [] })).toEqual([]);
    });
});
