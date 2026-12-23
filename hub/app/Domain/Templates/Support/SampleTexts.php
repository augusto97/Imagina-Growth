<?php

declare(strict_types=1);

namespace App\Domain\Templates\Support;

use App\Domain\Templates\Library\TemplateLibrary;

/**
 * Los textos de muestra de un correo (0.84.0, modulos.md M08): los que traen los bloques del editor y los diseños de la galería para
 * decir qué va ahí («Escribe aquí tu mensaje…»). Sirven para escribir, no para enviar: con uno todavía puesto, el correo no queda
 * listo y ninguna campaña ni automatización lo manda.
 *
 * Se buscan las frases completas, no la forma «Escribe aquí»: un negocio puede decir «Escribe aquí: wa.me/…» en su correo. Las del
 * editor están también en `resources/js/locales/es-CO/templates.json` (`blockCopy`): una prueba las compara.
 */
final class SampleTexts
{
    /** Bloques del editor: la clave de `templates.blockCopy` y su frase. Las opiniones de ejemplo no son de nadie: tampoco se envían. */
    public const EDITOR = [
        'col1' => 'Escribe aquí tu mensaje. Una idea por párrafo se lee mejor en el celular.',
        'col2Left' => 'Primera columna: un beneficio, un dato o una foto.',
        'col2Right' => 'Segunda columna: otro beneficio o lo que quieras destacar.',
        'col3Text' => 'Explica en una línea por qué le importa a tu cliente.',
        'heroTitle' => 'Algo que tu cliente quiere saber',
        'heroText' => 'Una o dos frases que expliquen lo que gana y lo inviten a seguir.',
        'title' => 'Un título corto y claro',
        'text' => 'Cuenta lo importante en dos o tres frases. Habla de lo que gana tu cliente, no de lo que haces tú.',
        'imageTextText' => 'Describe lo que muestra la foto y por qué le sirve a tu cliente.',
        'testimonialText' => '«Me atendieron rápido y quedé feliz con el resultado. Lo recomiendo.»',
        'newsText' => 'Cuéntalo en dos o tres frases: qué es, para quién es y por qué vale la pena.',
        'reminderText' => 'Escribe aquí el recordatorio: qué, cuándo y qué tiene que hacer tu cliente.',
        'proofQuote1' => '«Excelente atención y muy rápidos. Volvería sin pensarlo.»',
        'proofQuote2' => '«Todo llegó perfecto y me resolvieron cada duda.»',
        'heroImageTitle' => 'Una portada que se ve en todos los correos',
        'heroImageText' => 'Cambia la imagen de fondo en «Estilo» y escribe aquí tu mensaje principal.',
        'textImageTitle' => 'Cuenta algo con una imagen al lado',
        'textImageText' => 'En el celular la imagen queda arriba del texto, así se lee bien en cualquier pantalla.',
    ];

    /** Cifras de ejemplo de los bloques «Cifras» y «Tabla»: pueden ser ciertas, así que solo se avisa. */
    public const EDITOR_FIGURES = ['statNumber1' => '+2.000', 'statNumber2' => '4,9 ★', 'tableValue1' => '$90.000'];

    /** El correo en blanco (`BLANK_EMAIL_MJML`, `features/templates/content.ts`). */
    public const BLANK = 'Escribe aquí tu mensaje.';

    /** Los que traían nueve correos de las automatizaciones hasta la 0.83.0 (los cambia la migración `840801`): puede quedar uno en una campaña o en una copia. */
    private const BEFORE = [
        'Escribe aquí la historia de tu marca: cómo empezaron, qué los hace diferentes y por qué la gente vuelve.',
        'Escribe aquí consejos de uso o cuidado de tus productos.',
        'Escribe aquí uno o dos casos de éxito: qué necesitaba el cliente, qué hicieron y el resultado.',
        'Escribe aquí los horarios, la duración, el valor y lo que incluye.',
        'Escribe aquí dos o tres testimonios cortos con el nombre y lo que lograron.',
        'Describe aquí dos o tres propiedades similares (zona, área, precio) o enlaza tu catálogo.',
        'Escribe aquí la novedad: un servicio nuevo, otra forma de pago o un precio especial.',
        'Escribe aquí los próximos pasos concretos de tu servicio.',
        'Escribe aquí la razón para volver: un servicio nuevo, una revisión de cortesía o un beneficio para clientes que ya nos conocen.',
    ];

    /** La forma de una guía de la biblioteca: solo para reconocerlas en `library.json`, nunca en el correo de un negocio. */
    private const GUIDE = '/^(Escribe|Describe|Cuenta) aquí\b/u';

    /** @var list<string>|null */
    private static ?array $all = null;

    /** El primer texto de muestra que sigue en el correo (su asunto, el texto de al lado o el cuerpo), o null. */
    public static function in(?string ...$parts): ?string
    {
        $text = self::plain(implode(' ', $parts));
        foreach (self::all() as $sample) {
            if (mb_stripos($text, $sample) !== false) {
                return $sample;
            }
        }

        return null;
    }

    /** ¿Sigue alguna cifra de ejemplo? «+2.000 clientes felices» puede ser verdad, pero hay que haberlo pensado. */
    public static function figureIn(?string $body): ?string
    {
        $text = self::plain((string) $body);
        foreach ([[self::EDITOR_FIGURES['statNumber1'], 'clientes felices'], [self::EDITOR_FIGURES['statNumber2'], 'en reseñas'], ['Plan mensual', self::EDITOR_FIGURES['tableValue1']]] as [$first, $then]) {
            if (str_contains($text, $first.' '.$then)) {
                return $first.' '.$then;
            }
        }

        return null;
    }

    /** ¿Esa copia de la biblioteca es una guía de qué escribir? Solo la traen los diseños de la galería, que una persona completa. */
    public static function isGuide(string $text): bool
    {
        return preg_match(self::GUIDE, $text) === 1;
    }

    /** @return list<string> las más largas primero, para nombrar la frase completa */
    public static function all(): array
    {
        if (self::$all === null) {
            $gallery = [];
            foreach (TemplateLibrary::manifest()['templates'] as $entry) {
                foreach ($entry['channel'] === 'email' ? (array) $entry['copy'] : [] as $copy) {
                    array_push($gallery, ...array_values(array_filter(array_map('strval', (array) $copy), self::isGuide(...))));
                }
            }
            $all = array_values(array_unique([...array_values(self::EDITOR), ...self::BEFORE, ...$gallery, self::BLANK]));
            usort($all, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
            self::$all = $all;
        }

        return self::$all;
    }

    /** Lo que se lee: sin etiquetas ni estilos, sin entidades y con un solo espacio (negrita en media frase no la esconde). */
    private static function plain(string $html): string
    {
        $text = (string) preg_replace('~<(style|script|head)\b.*?</\1>|<!--.*?-->~is', ' ', $html);
        $text = html_entity_decode(strip_tags((string) preg_replace('~<(?:br|/p|/div|/td|/tr|/table|/h\d|/li|mj-[a-z-]+|/mj-[a-z-]+)\b[^>]*>~i', ' ', $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/[\s\x{00A0}\x{200B}]+/u', ' ', $text));
    }
}
