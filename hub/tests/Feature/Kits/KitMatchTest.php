<?php

use App\Domain\Onboarding\Kits\KitCatalog;

/*
 * A qué oficio se parece un negocio (0.89.0, docs/diseno/se-mantiene-solo.md §5.2): con el nombre basta para sugerirle el suyo sin
 * empatar con otro, un nombre que engaña cae donde debe y lo que no es de ninguno no sugiere nada. Al escribir un oficio, agrega aquí
 * un negocio inventado (uno que podría existir) y los nombres que se le parecen y no son.
 */

/** @return array<string, string> un negocio inventado por oficio */
function kitBusinesses(): array
{
    return [
        'clinica_dental' => 'Centro Odontológico Las Acacias',
        'estetica_spa' => 'Lavanda Estética y Bienestar',
        'consultorio_medico' => 'Dr. Tomás Arbeláez · Medicina Interna',
        'gimnasio' => 'Titán Gym',
        'veterinaria' => 'Clínica Veterinaria Cuatro Patas',
        'ropa_calzado' => 'Boutique Amapola',
        'belleza_cuidado' => 'Rubí Maquillaje y Skincare',
        'hogar_ferreteria' => 'Ferretería El Buen Martillo',
        'restaurante' => 'Parrilla Don Eusebio',
        'hotel' => 'Hostal Brisa de Palma',
        'academia' => 'Instituto de Idiomas Horizonte',
        'inmobiliaria' => 'Puerta Roja Inmobiliaria',
        'taller' => 'Taller Automotriz Hermanos Rueda',
        'abogados_contadores' => 'Andrade y Mora Abogados',
        'servicios_hogar' => 'Plomería y Electricidad El Relevo',
    ];
}

/** El que marca el panel: el que más se parece, si es uno solo (`suggestedKit`, resources/js/features/kits/logic.ts). */
function suggestedFor(string $text): ?string
{
    $scores = KitCatalog::resemblance($text, KitCatalog::all());
    arsort($scores);
    $points = [...array_values($scores), 0, 0];

    return $points[0] > $points[1] ? array_key_first($scores) : null;
}

it('cada oficio tiene su negocio inventado', function () {
    expect(array_keys(kitBusinesses()))->toBe(KitCatalog::keys());
});

it('con el nombre basta para sugerirle el suyo', function (string $key, string $name) {
    expect(suggestedFor($name))->toBe($key);
})->with(fn () => array_map(fn (string $key, string $name): array => [$key, $name], array_keys(kitBusinesses()), kitBusinesses()));

it('un nombre que engaña cae donde debe', function (string $name, string $key) {
    expect(suggestedFor($name))->toBe($key);
})->with([
    'estética dental no es un spa' => ['Estética Dental Doctora Peña', 'clinica_dental'],
    'medicina estética es estética' => ['Medicina Estética Doctora Paola', 'estetica_spa'],
    'un salón de belleza no es una tienda' => ['Salón de Belleza Karina', 'estetica_spa'],
    'una barbería también es de aquí' => ['Barbería El Patio', 'estetica_spa'],
    'las uñas también' => ['Dana Nails Studio', 'estetica_spa'],
    'y un salón que se llama en inglés' => ['Hair Lab Estilistas', 'estetica_spa'],
    'Spartan no es un spa' => ['Spartan Gym', 'gimnasio'],
    'la estética canina es de la veterinaria' => ['Estética Canina Peluditos', 'veterinaria'],
    'un médico de animales no es un consultorio' => ['Centro Médico Veterinario San Roque', 'veterinaria'],
    'medicina veterinaria tampoco' => ['Medicina Veterinaria Los Andes', 'veterinaria'],
    'un spa de mascotas no es un spa' => ['Spa de Mascotas Pelusa', 'veterinaria'],
    'un hotel de mascotas es de la veterinaria' => ['Hotel para Mascotas Patitas', 'veterinaria'],
    'un hotel boutique no vende ropa' => ['Hotel Boutique Casa Azul', 'hotel'],
    'una escuela de belleza enseña' => ['Escuela de Belleza Rosales', 'academia'],
    'un consultorio jurídico no es médico' => ['Consultorio Jurídico Andrade', 'abogados_contadores'],
    'el taller de aires acondicionados va a las casas' => ['Aires Acondicionados El Polo', 'servicios_hogar'],
    'los productos de belleza se venden' => ['Productos de Belleza Lía', 'belleza_cuidado'],
]);

it('lo que no es de ninguno no sugiere nada', function (string $name) {
    expect(suggestedFor($name))->toBeNull();
})->with([
    'una clínica que no es de salud' => 'Clínica del Celular',
    'un nombre bonito' => 'Casa Bella',
    'salud, pero de otra cosa' => 'Óptica Vida y Salud',
    'un taller que no es de carros' => 'Taller de Costura Doña Inés',
    'empieza como «spa»' => 'Spazio Interiores',
    'perros que no van a la veterinaria' => 'Perros Calientes El Paisa',
    'un hogar que no es una tienda' => 'Hogar Geriátrico La Esperanza',
    'un hogar que se muda' => 'Mudanzas Hogar Feliz',
    'un hospital no es un hospedaje' => 'Hospital San Rafael',
    'la mecánica dental no arregla carros' => 'Mecánica Dental Precisa',
]);
