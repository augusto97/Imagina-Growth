import { describe, expect, it } from 'vitest';
import { searchKits } from './logic';
import type { KitOption } from './types';

/* El buscador con los oficios de verdad (resources/kits): lo que escribiría su dueño, y el que tiene que salir de primero. */

const files = import.meta.glob<Omit<KitOption, 'key'> & { match: string[]; search: string[]; position: number }>('../../../kits/*.json', { import: 'default', eager: true });

/** Como en lang/es/onboarding.php: el nombre de un tipo de negocio también dice de qué son. */
const TYPES: Partial<Record<KitOption['vertical'], string>> = { health: 'Salud y bienestar', store: 'Tienda online', hospitality: 'Turismo, hoteles y restaurantes', education: 'Educación', real_estate: 'Inmobiliaria', automotive: 'Automotriz', professional: 'Servicios profesionales', other: 'Otro' };

const kits: KitOption[] = Object.entries(files)
    .map(([path, kit]) => ({ ...kit, key: path.replace(/^.*\/|\.json$/g, '') }))
    .sort((a, b) => a.position - b.position)
    .map((kit) => ({ ...kit, fits: false, score: 0, words: [...kit.match, ...kit.search], type: TYPES[kit.vertical] ?? '' }));

const found = (query: string) => searchKits(kits, query)?.map((k) => k.key);

const SEARCHES: Record<string, string[]> = {
    clinica_dental: ['odontólogo', 'dentista', 'ortodoncia', 'brackets', 'dientes', 'clínica dental', 'consultorio odontológico'],
    estetica_spa: ['spa', 'barbería', 'barbero', 'peluquería', 'peluquera', 'uñas', 'cejas y pestañas', 'depilación láser', 'masajista', 'salón de belleza', 'centro estético', 'clínica estética', 'maquilladora', 'cosmetóloga'],
    consultorio_medico: ['médico', 'doctor', 'doctora', 'pediatra', 'dermatóloga', 'ginecólogo', 'consultorio', 'centro médico', 'especialista', 'cirujano', 'gastroenterólogo'],
    gimnasio: ['gym', 'gimnasio', 'crossfit', 'yoga', 'pilates', 'entrenador personal', 'zumba', 'artes marciales', 'natación'],
    veterinaria: ['veterinario', 'veterinaria', 'mascotas', 'perros', 'gatos', 'peluquería canina', 'tienda de mascotas', 'hotel para perros', 'guardería de mascotas'],
    ropa_calzado: ['ropa', 'zapatos', 'boutique', 'tenis', 'bolsos', 'camisetas', 'uniformes', 'joyería', 'tienda de ropa', 'tienda de zapatos', 'ropa deportiva', 'moda'],
    belleza_cuidado: ['maquillaje', 'cosméticos', 'perfumes', 'skincare', 'cremas', 'shampoo', 'tienda de maquillaje', 'productos de belleza'],
    hogar_ferreteria: ['ferretería', 'herramientas', 'materiales', 'pinturas', 'muebles', 'mueblería', 'pisos', 'cemento', 'lámparas', 'decoración', 'electrodomésticos'],
    restaurante: ['restaurante', 'café', 'bar', 'pizzería', 'comidas rápidas', 'panadería', 'heladería', 'hamburguesas', 'domicilios', 'delivery', 'tacos', 'repostería', 'food truck'],
    hotel: ['hotel', 'hoteles', 'hostal', 'cabañas', 'posada', 'glamping', 'airbnb', 'hospedaje', 'alojamiento', 'turismo', 'finca turística'],
    academia: ['academia', 'cursos', 'inglés', 'idiomas', 'clases de música', 'baile', 'colegio', 'jardín infantil', 'guardería', 'escuela', 'escuela de conducción', 'tutorías', 'profesora'],
    inmobiliaria: ['inmobiliaria', 'bienes raíces', 'finca raíz', 'apartamentos', 'arriendo', 'renta de casas', 'venta de casas', 'lotes', 'constructora', 'departamentos'],
    taller: ['taller', 'taller de carros', 'mecánico', 'carros', 'autos', 'llantas', 'latonería', 'repuestos', 'autolavado', 'motos', 'cambio de aceite'],
    abogados_contadores: ['abogado', 'abogada', 'contador', 'contadora', 'contabilidad', 'impuestos', 'bufete', 'declaración de renta', 'divorcios', 'notaría y abogados'],
    servicios_hogar: ['plomero', 'plomería', 'electricista', 'cerrajero', 'limpieza', 'servicio de aseo', 'aire acondicionado', 'pintor', 'pintura de casas', 'jardinero', 'carpintero', 'maestro de obra', 'fumigación', 'cámaras de seguridad', 'remodelaciones', 'servicios para el hogar'],
};

describe('buscar entre los oficios de verdad', () => {
    it('cada oficio tiene lo que escribiría su dueño', () => {
        expect(Object.keys(SEARCHES).sort()).toEqual(kits.map((k) => k.key).sort());
    });

    it.each(Object.entries(SEARCHES).flatMap(([key, queries]) => queries.map((query) => [query, key] as const)))('«%s» → %s', (query, key) => {
        expect(found(query)?.[0]).toBe(key);
    });

    it('si uno tiene todo lo que se escribió, no salen los que tienen un pedazo', () => {
        for (const query of ['bienes raíces', 'salón de belleza', 'jardín infantil', 'peluquería canina', 'tienda de ropa', 'maestro de obra', 'hotel para perros']) expect(found(query), query).toHaveLength(1);
    });

    it('«tienda», «salud» u «hoteles» a secas muestran los de ese tipo de negocio', () => {
        expect(found('tienda')).toEqual(['ropa_calzado', 'belleza_cuidado', 'hogar_ferreteria']);
        expect(found('salud')).toEqual(['clinica_dental', 'estetica_spa', 'consultorio_medico', 'gimnasio', 'veterinaria']);
        expect(found('hoteles')).toEqual(['hotel', 'restaurante']);
    });

    it('si no lo hay, no inventa uno', () => {
        for (const query of ['psicólogo', 'nutricionista', 'óptica', 'farmacia', 'papelería', 'floristería', 'artesanías', 'agencia de marketing', 'lotería', 'otro']) expect(found(query) ?? [], query).toEqual([]);
    });
});
