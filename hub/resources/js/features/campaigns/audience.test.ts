import { describe, expect, it } from 'vitest';
import { businessGroups } from '@/features/flows/business';
import { type Group, groupChoices } from './audience';

const group = (id: string, name: string, member_count: number, over: Partial<Group> = {}): Group => ({ id, name, member_count, is_system: true, folder: null, audience: null, ...over });

const groups = [
    group('1', 'Nunca usan cupón', 40, { audience: 'store' }),
    group('2', 'Ya fueron a una cita', 96, { audience: 'services' }),
    group('3', 'Con WhatsApp', 733),
    group('4', 'Convenio Éxito', 9, { is_system: false }),
    group('5', 'Recién llegados', 0, { is_system: false }),
    group('6', 'Dormidos', 0),
];

describe('los grupos que se ofrecen al elegir a quién', () => {
    const names = (r: { list: Group[]; empty: Group[] }) => [r.list.map((g) => g.name), r.empty.map((g) => g.name)];

    it('los propios primero, los automáticos por personas y los vacíos aparte; nada de otro tipo de negocio', () => {
        expect(names(groupChoices(groups, 'services', []))).toEqual([
            ['Convenio Éxito', 'Con WhatsApp', 'Ya fueron a una cita'],
            ['Recién llegados', 'Dormidos'],
        ]);
        expect(names(groupChoices(groups, 'store', []))[0]).toEqual(['Convenio Éxito', 'Con WhatsApp', 'Nunca usan cupón']);
        expect(names(groupChoices(groups, 'both', []))[0]).toHaveLength(4);
    });

    it('los que ya estaban elegidos van arriba, aunque estén vacíos o sean de otro tipo', () => {
        expect(names(groupChoices(groups, 'services', ['1', '6']))).toEqual([
            ['Nunca usan cupón', 'Dormidos', 'Convenio Éxito', 'Con WhatsApp', 'Ya fueron a una cita'],
            ['Recién llegados'],
        ]);
    });

    it('busca sin tildes ni mayúsculas', () => {
        expect(names(groupChoices(groups, 'services', [], 'exito'))).toEqual([['Convenio Éxito'], []]);
    });

    it('en las automatizaciones, la misma regla sin cambiar el orden', () => {
        expect(businessGroups(groups, 'services').map((g) => g.id)).toEqual(['2', '3', '4', '5', '6']);
        expect(businessGroups(groups, 'services', ['1']).map((g) => g.id)).toEqual(['1', '2', '3', '4', '5', '6']);
    });
});
