import { beforeEach, describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import {
    addWord,
    type CommentAiPageData,
    newExample,
    overlaps,
    pageForm,
    pageProblems,
    type PageForm,
    saveBody,
    savedForm,
    turnOn,
    tryBody,
    type TryResult,
    tryVerdict,
    unknownFigures,
    voiceSample,
    withoutSignature,
} from './aiPage';
import { aiPageData, pageAccount } from './fixtures';

/* La IA en los comentarios (0.86.0): la lógica de la página, sin pintar nada. */
describe('la IA en los comentarios: el formulario de la página', () => {
    it('va y vuelve sin perder nada', () => {
        const data = aiPageData({ style: { signature: '— Equipo', topics: ['La competencia'], examples: [{ id: 'aaaa1111', comment: '¡Qué lindo!', reply: '¡Gracias!' }] } });
        const body = saveBody(pageForm(data), data);
        expect(body.version).toBe(data.version);
        expect(body.style).toEqual(data.style);
        expect(body.accounts).toEqual(data.accounts.map((a) => ({ id: a.id, ...a.settings })));
    });

    it('un ejemplo en blanco no se manda y uno a medias se avisa', () => {
        const data = aiPageData();
        const form: PageForm = { ...pageForm(data), examples: [newExample(), { ...newExample(), comment: '¿Hacen envíos?' }] };
        expect(saveBody(form, data).style.examples).toHaveLength(1);
        expect(pageProblems(form, data).examples).toEqual({ [form.examples[1]?.id ?? '']: 'reply' });
        // Para probar solo van los completos: la prueba no se cae por uno a medio escribir.
        expect(tryBody(form, data, { account: null, network: 'facebook', comment: 'Hola', post: '' }).style.examples).toEqual([]);
    });

    it('el espacio de más no cuenta como cambio y el orden de las cuentas es el de la página', () => {
        const data = aiPageData({ accounts: [pageAccount({ id: 'cha_b' }), pageAccount({ id: 'cha_a' })] });
        const form = pageForm(data);
        const keywords = { ...form, accounts: { ...form.accounts, cha_a: { ...form.accounts.cha_a, keywords: ' precio , precio, info ' } } } as PageForm;
        expect(saveBody(keywords, data).accounts.map((a) => a.id)).toEqual(['cha_b', 'cha_a']);
        expect(saveBody(keywords, data).accounts[1]?.private_keywords).toEqual(['precio', 'info']);
        expect(savedForm({ ...form, signature: '  ' })).toEqual(savedForm(form));
    });

    it('dice lo que falta en cada cuenta', () => {
        const data = aiPageData({ accounts: [pageAccount({ id: 'cha_a', settings: { enabled: true, public: 'off' } }), pageAccount({ id: 'cha_b', settings: { enabled: true, public: 'auto' } })] });
        const problems = pageProblems(pageForm(data), data);
        expect(problems.accounts).toEqual({ cha_a: ['nothing'] });
        expect(problems.any).toBe(true);
        expect(pageProblems(pageForm(aiPageData()), aiPageData()).any).toBe(false);
    });

    it('al encender una cuenta que no hacía nada, deja la respuesta para aprobar: nada sale solo sin elegirlo', () => {
        const [account] = aiPageData({ accounts: [pageAccount({ settings: { enabled: false, public: 'off' } })] }).accounts;
        const off = pageForm(aiPageData({ accounts: account ? [account] : [] })).accounts[account?.id ?? ''];
        if (!off) throw new Error('sin cuenta');
        expect(turnOn(off, true)).toMatchObject({ enabled: true, public: 'review', private: 'off' });
        // Lo que ya había elegido se respeta.
        expect(turnOn({ ...off, private: 'auto' }, true)).toMatchObject({ enabled: true, public: 'off', private: 'auto' });
        expect(turnOn({ ...off, enabled: true, public: 'auto' }, false)).toMatchObject({ enabled: false, public: 'auto' });
    });
});

describe('la IA en los comentarios: dos personas a la vez', () => {
    const base = aiPageData({ accounts: [pageAccount({ id: 'cha_a' })] });
    const mine: PageForm = { ...pageForm(base), tone: 'direct' };

    it('si cambiaron cosas distintas, no choca nada', () => {
        const theirs = { ...pageForm(base), signature: '— Equipo' };
        expect(overlaps(pageForm(base), mine, theirs)).toEqual([]);
    });

    it('si cambiaron lo mismo, dice qué', () => {
        const theirs: PageForm = { ...pageForm(base), tone: 'professional', actions: { ...pageForm(base).actions, price: 'answer' } };
        expect(overlaps(pageForm(base), mine, theirs)).toEqual(['tone']);
        expect(overlaps(pageForm(base), { ...mine, actions: { ...mine.actions, price: 'none' } }, theirs)).toEqual(['tone', 'actions.price']);
        // Los dos dejaron lo mismo: no hay nada que decidir.
        expect(overlaps(pageForm(base), mine, { ...pageForm(base), tone: 'direct' })).toEqual([]);
    });
});

describe('la IA en los comentarios: listas y ejemplos', () => {
    it('suma una palabra limpia y sin repetir', () => {
        expect(addWord(['Barato'], '  gratis   total ', 20)).toEqual(['Barato', 'gratis total']);
        expect(addWord(['Barato'], 'BARATO', 20)).toEqual(['Barato']);
        expect(addWord(['Política'], 'politica', 20)).toEqual(['Política']);
        expect(addWord(['uno'], '   ', 20)).toEqual(['uno']);
        expect(addWord(['uno'], 'dos', 1)).toEqual(['uno']);
    });

    it('avisa de una cifra que la IA no sabe solo mientras el ejemplo siga igual', () => {
        const example = { id: 'aaaa1111', comment: '¿Precio?', reply: 'Vale $99.000' };
        const data = aiPageData({ style: { examples: [example] }, examples_unknown: { aaaa1111: ['$99.000'] } });
        expect(unknownFigures(data, example)).toEqual(['$99.000']);
        expect(unknownFigures(data, { ...example, reply: 'Escríbenos y te contamos' })).toEqual([]);
        expect(unknownFigures(data, { ...example, id: 'bbbb2222' })).toEqual([]);
    });

    it('la firma no se guarda dentro del ejemplo', () => {
        expect(withoutSignature('¡Gracias!\n— Equipo', '— Equipo')).toBe('¡Gracias!');
        expect(withoutSignature('¡Gracias!', '')).toBe('¡Gracias!');
        expect(withoutSignature('¡Gracias!', '— Equipo')).toBe('¡Gracias!');
    });
});

describe('la IA en los comentarios: así suena', () => {
    beforeEach(async () => {
        await i18n.changeLanguage('es-CO');
    });
    const { style } = aiPageData();

    it('la frase cambia con el tono, el trato, el largo, los emojis y la firma', () => {
        const say = (over: Partial<typeof style>) => voiceSample(i18n.t, { ...style, ...over });
        const short = say({});
        expect(say({ length: 'one' }).length).toBeLessThan(short.length);
        expect(say({ length: 'long' }).length).toBeGreaterThan(short.length);
        expect(say({ emojis: 'none' })).not.toMatch(/\p{Extended_Pictographic}/u);
        expect(say({ emojis: 'some' }).match(/\p{Extended_Pictographic}/gu)?.length).toBe(2);
        expect(say({ signature: '— Equipo' }).endsWith('\n— Equipo')).toBe(true);
        const all = (['warm', 'professional', 'cheerful', 'direct'] as const).flatMap((tone) => (['tu', 'usted'] as const).map((address) => say({ tone, address })));
        expect(new Set(all).size).toBe(8);
        expect(all.some((text) => text.includes('comments.'))).toBe(false);
    });
});

describe('la IA en los comentarios: qué pasaría de verdad', () => {
    const result = (over: Partial<TryResult>): TryResult => ({
        intent: 'price',
        topic: null,
        public: 'Hola',
        private: null,
        outcome: 'answered',
        reason: null,
        sends: { public: true, private: false },
        sources: [],
        assumed: false,
        ...over,
    });

    it('lo dice con una clave y un color', () => {
        expect(tryVerdict(result({}))).toEqual({ key: 'answered.public', tone: 'success' });
        expect(tryVerdict(result({ private: 'Hola', sends: { public: true, private: true } }))).toEqual({ key: 'answered.both', tone: 'success' });
        expect(tryVerdict(result({ public: null, private: 'Hola', sends: { public: false, private: true } }))).toEqual({ key: 'answered.private', tone: 'success' });
        expect(tryVerdict(result({ outcome: 'review', sends: { public: false, private: false } }))).toEqual({ key: 'review.all', tone: 'ai' });
        expect(tryVerdict(result({ outcome: 'review', private: 'Hola', sends: { public: false, private: true } }))).toEqual({ key: 'review.public', tone: 'ai' });
        expect(tryVerdict(result({ outcome: 'team', reason: 'complaint', sends: { public: false, private: false } }))).toEqual({ key: 'team.complaint', tone: 'warning' });
        expect(tryVerdict(result({ outcome: 'team', reason: 'algo-nuevo' }))).toEqual({ key: 'team.other', tone: 'warning' });
        expect(tryVerdict(result({ outcome: 'hidden', reason: 'spam', public: null }))).toEqual({ key: 'hidden', tone: 'neutral' });
        expect(tryVerdict(result({ outcome: 'skipped', reason: 'spam', public: null }))).toEqual({ key: 'skipped.spam', tone: 'neutral' });
        expect(tryVerdict(result({ outcome: 'skipped', reason: 'nothing', public: null }))).toEqual({ key: 'skipped.nothing', tone: 'neutral' });
    });

    it('todas las respuestas tienen su texto', () => {
        for (const key of ['answered.public', 'answered.both', 'answered.private', 'review.all', 'review.public', 'team.complaint', 'team.topic', 'team.chosen', 'team.numbers', 'team.words', 'team.long', 'team.refused', 'team.other', 'hidden', 'skipped.spam', 'skipped.nothing']) {
            expect(i18n.exists(`comments.ai.try.verdict.${key}`), key).toBe(true);
        }
    });

    it('la prueba manda la cuenta elegida con los ajustes sin guardar, o solo la red si no hay cuentas', () => {
        const data: CommentAiPageData = aiPageData({ accounts: [pageAccount({ id: 'cha_a', network: 'instagram' })] });
        const form: PageForm = { ...pageForm(data), tone: 'direct' };
        const body = tryBody(form, data, { account: 'cha_a', network: 'facebook', comment: ' ¿Precio? ', post: ' Mesa ' });
        expect(body).toMatchObject({ network: 'instagram', comment: '¿Precio?', post: 'Mesa', account: { public: 'auto' }, style: { tone: 'direct' } });
        const alone = tryBody(form, data, { account: null, network: 'linkedin', comment: '¿Precio?', post: '' });
        expect(alone).toMatchObject({ network: 'linkedin', comment: '¿Precio?', post: null });
        expect('account' in alone).toBe(false);
    });
});
