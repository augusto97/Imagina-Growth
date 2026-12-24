import { describe, expect, it } from 'vitest';
import cases from '../../../../tests/fixtures/sales-quotes/totals.json';
import { quoteTotals, type QuoteLineInput, type QuoteTermsInput } from './totals';

/** Los mismos casos que pasa el hub (`tests/Unit/SalesQuotes/QuoteTotalsTest.php`): si uno de los dos cambia una regla, el otro falla. */
describe('las cuentas de una cotización mientras se escribe', () => {
    it.each(cases)('suma igual que el hub: $name', ({ lines, terms, totals }) => {
        expect(quoteTotals(lines as QuoteLineInput[], terms as QuoteTermsInput)).toEqual(totals);
    });

    const line = (over: Partial<QuoteLineInput>): QuoteLineInput => ({ quantity: '1', price: '1000', discount_type: 'percent', discount: null, tax_rate: null, optional: false, chosen: false, ...over });
    const terms: QuoteTermsInput = { currency: 'COP', taxes: 'none', tax_rate: null, deposit_type: 'none', deposit: null };

    it('con un número a medio escribir no se cae', () => {
        expect(quoteTotals([line({ quantity: '2.' }), line({ quantity: '' }), line({ quantity: '1', price: '' }), line({ discount: 'x' })], terms).total).toBe('3000.00');
        expect(quoteTotals([line({})], { ...terms, deposit_type: 'percent', deposit: null }).deposit).toBe('0.00');
    });

    it('un anticipo de más de 100 % mientras se escribe no pasa del total', () => {
        expect(quoteTotals([line({})], { ...terms, deposit_type: 'percent', deposit: '500' }).deposit).toBe('1000.00');
    });
});
