import { describe, expect, it } from 'vitest';
import { invitationFrom, invitationPath } from './invitation';

/* 0.67.0 (A1): el registro manda el token de la invitación y la prueba del buzón que traía el enlace del correo. */

describe('invitación del registro', () => {
    it('sale de ?invitacion= y ?v=', () => {
        expect(invitationFrom(new URLSearchParams('invitacion=abc&v=p1'), '/onboarding')).toEqual({ token: 'abc', proof: 'p1' });
    });

    it('sale del ?next= que trae la página de la invitación, con o sin la prueba', () => {
        expect(invitationFrom(new URLSearchParams(), '/invitacion/abc?v=p1')).toEqual({ token: 'abc', proof: 'p1' });
        expect(invitationFrom(new URLSearchParams(), '/invitacion/abc')).toEqual({ token: 'abc', proof: null });
    });

    it('sin invitación no manda nada', () => {
        expect(invitationFrom(new URLSearchParams(), '/onboarding')).toBeNull();
        expect(invitationFrom(new URLSearchParams(), '/invitacion/')).toBeNull();
    });

    it('arma el enlace de vuelta a la invitación', () => {
        expect(invitationPath('abc', 'p1')).toBe('/invitacion/abc?v=p1');
        expect(invitationPath('abc', null)).toBe('/invitacion/abc');
    });
});
