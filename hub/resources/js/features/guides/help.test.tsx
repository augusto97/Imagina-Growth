import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';
import type { Workspace } from '@/api/types';
import type { SettingsSection } from '@/features/platform/settings-api';
import { WorkspaceContext } from '@/hooks/useWorkspace';
import i18n from '@/lib/i18n';
import { ConnectionGuide } from './ConnectionGuide';
import { GuideHelpButton } from './GuideHelpButton';
import { GuideHelpLink } from './GuideHelpLink';
import { GuideHelpContext, useGuideHelp } from './help';
import { CONNECTION_GUIDES, CONNECTION_LINKS, GUIDE_LINKS, GUIDE_SECTIONS, isGuideLink, problemLinks, problemList } from './model';
import { SettingsGuide } from './SettingsGuide';

/* «Ver cómo se arregla» (0.81.0): un error abre la guía en su problema, con el enlace al lugar donde se cambia. */

afterEach(cleanup);

const t = (key: string) => i18n.t(key);
const problems = (base: string) => problemList(i18n.t(`${base}.problems`, { returnObjects: true }));
const bases = [...CONNECTION_GUIDES.map((c) => `guides.connections.${c}`), ...GUIDE_SECTIONS.map((s) => `guides.platform.${s}`)];

describe('los problemas de cada guía', () => {
    it.each(bases)('%s: sin `id` repetidos y con enlaces que existen', (base) => {
        const list = problems(base);
        const ids = list.flatMap((p) => (p.id ? [p.id] : []));
        expect(new Set(ids).size).toBe(ids.length);
        for (const p of list) {
            for (const key of p.links ?? []) expect(isGuideLink(key), `${base}: ${key}`).toBe(true);
            expect(problemLinks(p)).toHaveLength((p.links ?? []).length);
        }
    });

    it('los enlaces de los pasos de Conexiones existen', () => {
        for (const [card, links] of Object.entries(CONNECTION_LINKS)) {
            expect((CONNECTION_GUIDES as readonly string[]).includes(card), card).toBe(true);
            for (const key of links) expect(GUIDE_LINKS[key], key).toBeTruthy();
        }
    });

    it('explica lo que el hub sabe que falla en cada canal y en la clave de IA', () => {
        const ids = (card: string) => problems(`guides.connections.${card}`).map((p) => p.id);
        expect(ids('whatsapp')).toEqual(expect.arrayContaining(['auth', 'permission', 'billing', 'blocked', 'limited', 'number']));
        expect(ids('messenger')).toEqual(expect.arrayContaining(['auth', 'permission', 'blocked']));
        expect(ids('instagram')).toEqual(expect.arrayContaining(['auth', 'permission', 'blocked']));
        expect(ids('email')).toEqual(expect.arrayContaining(['auth', 'permission', 'billing', 'domain']));
        expect(ids('sms')).toEqual(expect.arrayContaining(['billing', 'number', 'twilio_auth', 'infobip_auth', 'bulkgate_auth']));
        expect(ids('payments')).toEqual(expect.arrayContaining(['mercadopago', 'wompi']));
        expect(ids('aiKey')).toEqual(expect.arrayContaining(['auth', 'billing', 'permission', 'model', 'rate_limit']));
        expect(ids('webhooks')).toEqual(expect.arrayContaining(['http_404', 'http_401', 'http_4xx', 'http_redirect', 'http_500', 'url_not_public']));
        expect(ids('actions')).toEqual(expect.arrayContaining(['http_4xx', 'http_5xx', 'timeout', 'connection', 'unsafe_url', 'not_json', 'too_large']));
    });
});

function Screen({ problem, always = false }: { problem: string | string[]; always?: boolean }) {
    const guide = useGuideHelp('guides.connections.google');
    return (
        <GuideHelpContext.Provider value={guide.help}>
            <GuideHelpButton problem={problem} always={always} />
            <ConnectionGuide card="google" focus={guide.focus} />
        </GuideHelpContext.Provider>
    );
}

describe('GuideHelpButton', () => {
    const button = () => screen.queryByRole('button', { name: t('guides.ui.howToFix') });

    it('abre la guía plegada en el problema, resaltado y con su enlace', () => {
        const { container } = render(<Screen problem={['algo_raro', 'ads_scopes']} />);
        expect(container.querySelector('details')).not.toHaveAttribute('open');
        fireEvent.click(button() as HTMLElement);
        expect(container.querySelector('details')).toHaveAttribute('open');
        const focused = container.querySelector('[data-focused]');
        expect(focused).toHaveTextContent('Dice que no diste un permiso');
        expect(focused?.querySelector('a')).toHaveAttribute('href', GUIDE_LINKS.googleLinkedApps);
        // Con un problema abierto, lo que suele fallar va antes que lo que se necesita.
        expect(screen.getByText(t('guides.ui.connection.titleFailing'))).toBeInTheDocument();
        const headings = screen.getAllByRole('heading', { level: 3 }).map((h) => h.textContent);
        expect(headings[0]).toBe(t('guides.ui.connection.problems'));
    });

    it('no sale si la guía no lo explica, salvo que se pida siempre; fuera de una guía no pinta nada', () => {
        render(<Screen problem="algo_raro" />);
        expect(button()).toBeNull();
        cleanup();
        const { container } = render(<Screen problem="algo_raro" always />);
        fireEvent.click(button() as HTMLElement);
        expect(container.querySelector('details')).toHaveAttribute('open');
        expect(container.querySelector('[data-focused]')).toBeNull();
        cleanup();
        render(<GuideHelpButton problem="ads_scopes" always />);
        expect(button()).toBeNull();
    });
});

describe('GuideHelpLink', () => {
    it('desde otra pantalla abre la tarjeta de Conexiones en el problema', () => {
        const workspace = { id: 'ws_1', abilities: [] } as unknown as Workspace;
        render(
            <WorkspaceContext.Provider value={{ workspace, me: {} as never }}>
                <MemoryRouter>
                    <GuideHelpLink card="google" problem="audiences" />
                    <GuideHelpLink card="meta" />
                </MemoryRouter>
            </WorkspaceContext.Provider>,
        );
        expect(screen.getAllByRole('link', { name: t('guides.ui.howToFix') }).map((a) => a.getAttribute('href'))).toEqual([
            '/w/ws_1/conexiones?tarjeta=google&ayuda=audiences',
            '/w/ws_1/conexiones?tarjeta=meta&ayuda=',
        ]);
    });
});

describe('la guía cuando algo falla', () => {
    it('sale abierta y empieza por lo que suele fallar', () => {
        const { container } = render(<ConnectionGuide card="tiktok" failing />);
        expect(container.querySelector('details')).toHaveAttribute('open');
        expect(screen.getAllByRole('heading', { level: 3 })[0]).toHaveTextContent(t('guides.ui.connection.problems'));
    });

    it('la de Plataforma → Ajustes se abre en el problema aunque la sección ya esté lista', () => {
        const section = { key: 'ai', fields: [], info: { configured: true } } as unknown as SettingsSection;
        const { container, rerender } = render(<SettingsGuide section={section} />);
        expect(screen.getByRole('button', { name: t('guides.ui.show') })).toHaveAttribute('aria-expanded', 'false');
        rerender(<SettingsGuide section={section} focus={{ problem: 'auth', at: 1 }} />);
        expect(screen.getByRole('button', { name: t('guides.ui.hide') })).toHaveAttribute('aria-expanded', 'true');
        expect(container.querySelector('[data-focused]')?.querySelector('a')).toHaveAttribute('href', GUIDE_LINKS.anthropicKeys);
    });
});
