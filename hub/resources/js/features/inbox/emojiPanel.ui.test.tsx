// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import i18n from '@/lib/i18n';
import { CATALOG, EMOJI_GROUPS, named, recentEmojis, rememberEmoji, SALES_EMOJIS, savedTone, searchEmojis, withTone } from './emojiCatalog';
import { EmojiPanel } from './EmojiPanel';

/* El catálogo completo de emojis del chat (0.80.0): todos los de Unicode, con buscador en español, recientes y tono. */

const all = EMOJI_GROUPS.flatMap((g) => CATALOG[g]);
const chars = (query: string) => searchEmojis(query).map((e) => e.char);

beforeEach(async () => {
    localStorage.clear();
    await i18n.changeLanguage('es-CO');
});
afterEach(cleanup);

describe('el catálogo', () => {
    it('trae todos los de Unicode, sin repetir y con nombre', () => {
        expect(all.length).toBeGreaterThan(1900);
        expect(new Set(all.map((e) => e.char)).size).toBe(all.length);
        expect(all.every((e) => e.name !== '' && e.char !== '')).toBe(true);
        expect(['🇨🇴', '🇲🇽', '🇻🇪', '🐶', '🍕', '⚽', '🏳️‍🌈', '#️⃣', '🫶'].every((c) => all.some((e) => e.char === c))).toBe(true);
        // Los de vender y los guardados se reconocen por su nombre.
        expect(named(SALES_EMOJIS).filter((e) => e.words === '')).toEqual([]);
    });

    it('se busca en español, sin tildes y a medias; primero el que se llama así', () => {
        expect(chars('camion')).toContain('🚚');
        expect(chars('Colombia')[0]).toBe('🇨🇴');
        expect(chars('coraz')).toContain('❤️');
        expect(chars('corazón azul')).toContain('💙');
        expect(chars('carro')).toContain('🚗');
        expect(chars('perro')[0]).toBe('🐕');
        expect(chars('🍕')).toEqual(['🍕']);
        expect(chars('xyzxyz')).toEqual([]);
        expect(chars('  ')).toEqual([]);
        expect(searchEmojis('corazón', (e) => e.char !== '❤️').map((e) => e.char)).not.toContain('❤️');
    });

    it('el tono de piel va donde Unicode dice, y solo en los que lo admiten', () => {
        const find = (char: string) => all.find((e) => e.char === char) ?? { char: '', toned: false };
        expect(withTone(find('👍'), 3)).toBe('👍🏽');
        expect(withTone(find('☝️'), 1)).toBe('☝🏻');
        expect(withTone(find('👩‍💻'), 5)).toBe('👩🏿‍💻');
        expect(withTone(find('🍕'), 3)).toBe('🍕');
        expect(withTone(find('👍'), 0)).toBe('👍');
    });

    it('recuerda los últimos sin repetirlos y aguanta un recuerdo dañado', () => {
        for (const c of ['🍕', '🐶', '🍕']) rememberEmoji(c);
        expect(recentEmojis()).toEqual(['🍕', '🐶']);
        for (let i = 0; i < 40; i += 1) rememberEmoji(all[i]?.char ?? '');
        expect(recentEmojis()).toHaveLength(16);
        localStorage.setItem('igr-emoji-recent', '{"no":1}');
        expect(recentEmojis()).toEqual([]);
        localStorage.setItem('igr-emoji-recent', 'basura');
        expect(recentEmojis()).toEqual([]);
        localStorage.setItem('igr-emoji-tone', '99');
        expect(savedTone()).toBe(0);
    });
});

describe('el cuadro de emojis', () => {
    it('muestra las categorías, elige varios y los deja en «Usados hace poco»', () => {
        const onPick = vi.fn();
        const { unmount } = render(<EmojiPanel onPick={onPick} />);
        expect(screen.queryByRole('region', { name: 'Usados hace poco' })).toBeNull();
        expect(screen.getByRole('button', { name: 'Banderas' })).toBeTruthy();
        fireEvent.click(within(screen.getByRole('region', { name: 'Comida y bebida' })).getByRole('button', { name: 'pizza' }));
        fireEvent.click(within(screen.getByRole('region', { name: 'Banderas' })).getByRole('button', { name: /Colombia/ }));
        expect(onPick.mock.calls).toEqual([['🍕'], ['🇨🇴']]);
        unmount();
        render(<EmojiPanel onPick={onPick} />);
        expect(within(screen.getByRole('region', { name: 'Usados hace poco' })).getAllByRole('button').map((b) => b.textContent)).toEqual(['🇨🇴', '🍕']);
    });

    it('busca, y Enter pone el primero', async () => {
        const user = userEvent.setup();
        const onPick = vi.fn();
        render(<EmojiPanel onPick={onPick} />);
        const search = screen.getByRole('textbox', { name: 'Buscar un emoji' });
        await user.type(search, 'venezuela');
        await waitFor(() => expect(screen.queryByRole('region', { name: 'Banderas' })).toBeNull());
        await user.keyboard('{Enter}');
        expect(onPick).toHaveBeenCalledWith('🇻🇪');
        await user.clear(search);
        await user.type(search, 'qqqq');
        expect(await screen.findByText(/No encontramos ese emoji/)).toBeTruthy();
    });

    it('con las flechas se llega a cualquiera', async () => {
        const user = userEvent.setup();
        render(<EmojiPanel onPick={vi.fn()} />);
        await user.click(screen.getByRole('textbox', { name: 'Buscar un emoji' }));
        await user.keyboard('{ArrowDown}{ArrowRight}{ArrowDown}');
        expect(document.activeElement?.textContent).toBe(SALES_EMOJIS[9]);
        await user.keyboard('{ArrowUp}{ArrowUp}');
        expect(document.activeElement).toBe(screen.getByRole('textbox', { name: 'Buscar un emoji' }));
    });

    it('el tono elegido se aplica y se recuerda', async () => {
        const user = userEvent.setup();
        const onPick = vi.fn();
        render(<EmojiPanel onPick={onPick} />);
        await user.click(screen.getByRole('button', { name: 'Tono de piel' }));
        // El foco pasa a los tonos y, al elegir, vuelve a su botón: con el teclado no se pierde el lugar.
        await waitFor(() => expect(screen.getByRole('radio', { name: 'Sin tono' })).toHaveFocus());
        await user.click(screen.getByRole('radio', { name: 'Medio' }));
        await waitFor(() => expect(screen.getByRole('button', { name: 'Tono de piel' })).toHaveFocus());
        fireEvent.click(within(screen.getByRole('region', { name: 'Personas y manos' })).getByRole('button', { name: 'pulgar hacia arriba' }));
        expect(onPick).toHaveBeenCalledWith('👍🏽');
        expect(savedTone()).toBe(3);
    });
});
