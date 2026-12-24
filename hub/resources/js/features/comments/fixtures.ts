import type { CommentAiSettings } from './ai';
import type { CommentAiPageData, CommentStyle, PageAccount } from './aiPage';

/* Datos de prueba de «La IA en los comentarios»: solo los usan las pruebas. */

const SETTINGS: CommentAiSettings = { enabled: true, public: 'auto', private: 'off', private_scope: 'interest', private_intents: [], private_keywords: [], hide_spam: false, instructions: '' };

const STYLE: CommentStyle = {
    tone: 'warm',
    linkedin_formal: true,
    address: 'auto',
    length: 'short',
    emojis: 'few',
    signature: '',
    actions: { price: 'invite', buy: 'invite', info: 'answer', availability: 'answer', praise: 'answer', other: 'answer' },
    topics: [],
    topic_action: 'team',
    banned: [],
    examples: [],
    use_knowledge: true,
};

export function pageAccount({ settings, ...over }: Partial<Omit<PageAccount, 'settings'>> & { settings?: Partial<CommentAiSettings> } = {}): PageAccount {
    const network = over.network ?? 'facebook';
    return {
        id: 'cha_1',
        name: 'Pinturas La 14',
        active: true,
        comments_since: '2026-12-01T00:00:00Z',
        supports: { private: network !== 'linkedin', hide: network !== 'linkedin' },
        stats: { days: 30, public: 0, private: 0, review: 0, team: 0, hidden: 0 },
        ...over,
        network,
        settings: { ...SETTINGS, ...settings },
    };
}

export function aiPageData({ style, ...over }: Partial<Omit<CommentAiPageData, 'style'>> & { style?: Partial<CommentStyle> } = {}): CommentAiPageData {
    return {
        version: 'v1',
        defaults: STYLE,
        accounts: [pageAccount()],
        knowledge: { profile: 80, faqs: 12, documents: 3, products: 140 },
        examples_unknown: {},
        limits: { signature: 30, topics: 10, topic: 60, banned: 20, banned_word: 30, examples: 12, example_comment: 300, example_reply: 500, instructions: 1000, keywords: 10, keyword: 30, per_hour: 60, reply_days: 7 },
        ai_unavailable: null,
        can_edit: true,
        ...over,
        style: { ...STYLE, ...style },
    };
}
