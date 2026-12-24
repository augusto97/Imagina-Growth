<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Says;

/**
 * Lo que «Si el cliente dice…» no puede usar para enterarse de una persona (0.93.0, docs/cumplimiento.md §10.17): su salud, su religión, sus ideas
 * políticas, su vida íntima, su origen y si está en un sindicato (en Colombia, Ley 1581 de 2012, art. 5; la misma regla en todos los países). Aquí
 * lo deciden las palabras de la idea, sin IA; lo que las palabras no alcanzan a ver lo revisa además la IA una vez por frase (`CheckIdea`).
 *
 * Mira **qué quiere saber el negocio de la persona**, no de qué trata su negocio: «pide una cita médica» o «pregunta si reciben su seguro» se
 * pueden; «está embarazada» no. Por eso la lista es corta: palabras que casi siempre hablan de cómo es o cómo está alguien. `*` = empieza así.
 */
final class SensitiveIdea
{
    public const HEALTH = 'health';

    public const FAITH = 'faith';

    public const POLITICS = 'politics';

    public const INTIMATE = 'intimate';

    public const ORIGIN = 'origin';

    public const UNION = 'union';

    public const TOPICS = [self::HEALTH, self::FAITH, self::POLITICS, self::INTIMATE, self::ORIGIN, self::UNION];

    /** @var array<string, list<string>> */
    private const WORDS = [
        self::HEALTH => ['enfermo', 'enferma', 'enfermos', 'enfermas', 'enfermedad*', 'enfermarse', 'embarazo*', 'embarazada*', 'cancer', 'tumor*', 'diabet*', 'depresion', 'depresiv*', 'deprimid*',
            'ansiedad', 'vih', 'sida', 'discapacidad*', 'discapacitad*', 'sintoma*', 'adiccion*', 'adicto', 'adicta', 'alcoholismo', 'alcoholico', 'alcoholica', 'drogadict*', 'aborto*', 'abortar',
            'le duele', 'tiene dolor', 'dolores de', 'dolor de', 'hipertens*', 'autis*', 'epileps*', 'epileptic*', 'esquizofren*', 'bipolar', 'anorex*', 'bulimi*', 'infertil*', 'suicid*',
            'esta medicad*', 'estado de salud', 'su salud', 'problemas de salud', 'problema de salud', 'salud mental', 'obeso', 'obesa', 'obesidad', 'menopausia', 'impotencia'],
        self::FAITH => ['religion', 'religiones', 'religios*', 'cristiano', 'cristiana', 'cristianos', 'cristianas', 'catolic*', 'evangelic*', 'musulman*', 'judio', 'judia', 'judios', 'ateo', 'atea',
            'ateos', 'creyente*', 'testigo de jehova', 'testigos de jehova', 'mormon*', 'su fe', 'cree en dios'],
        self::POLITICS => ['ideologia*', 'ideas politicas', 'opinion politica', 'opiniones politicas', 'partido politico', 'preferencia politica', 'postura politica', 'por quien vota', 'por quien voto',
            'va a votar', 'vota por', 'voto por', 'votara por', 'votaria por', 'simpatizante*', 'militante*', 'es de izquierda', 'es de derecha', 'opositor*', 'petrista*', 'uribista*', 'chavista*',
            'madurista*', 'morenista*', 'panista*', 'priista*'],
        self::INTIMATE => ['orientacion sexual', 'vida sexual', 'vida intima', 'relaciones sexuales', 'homosexual*', 'bisexual*', 'heterosexual*', 'gay', 'gays', 'lesbiana*', 'transexual*', 'transgenero',
            'identidad de genero', 'infiel', 'infieles', 'infidelidad*'],
        self::ORIGIN => ['etnia*', 'origen etnico', 'origen racial', 'raza de la persona', 'color de piel', 'color de su piel', 'es indigena', 'es afro*', 'es gitan*'],
        self::UNION => ['sindicato*', 'sindical*'],
    ];

    /** De qué quiere enterarse que no se puede; null si la idea sirve. */
    public static function of(string $phrase): ?string
    {
        $text = ' '.Phrase::fold($phrase).' ';
        foreach (self::WORDS as $topic => $words) {
            foreach ($words as $word) {
                $open = str_ends_with($word, '*');
                if (str_contains($text, ' '.rtrim($word, '*').($open ? '' : ' '))) {
                    return $topic;
                }
            }
        }

        return null;
    }

    /** Por qué no se puede y qué escribir en su lugar. */
    public static function message(string $topic): string
    {
        return __('Esa idea busca enterarse de :what, y la ley pide un permiso aparte para usarlo. Escribe lo que la persona le pide a tu negocio, como «pide una cita para esta semana».', ['what' => self::words($topic)]);
    }

    public static function words(string $topic): string
    {
        return match ($topic) {
            self::HEALTH => __('la salud de una persona'),
            self::FAITH => __('la religión de una persona'),
            self::POLITICS => __('las ideas políticas de una persona'),
            self::INTIMATE => __('la vida íntima de una persona'),
            self::ORIGIN => __('el origen de una persona'),
            default => __('si una persona está en un sindicato'),
        };
    }
}
