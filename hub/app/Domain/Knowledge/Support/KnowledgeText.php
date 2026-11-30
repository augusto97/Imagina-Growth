<?php

declare(strict_types=1);

namespace App\Domain\Knowledge\Support;

use Illuminate\Support\Str;

/**
 * **La** normalización de la base de conocimiento: el texto que se indexa (`knowledge_chunks.search_text`) y la
 * pregunta que se busca pasan por aquí, así «¿Hacen envíos a Medellín?» encuentra «Envío a Medellín».
 *
 * - Minúsculas y sin tildes (`Str::ascii`: «ñ» → «n»), solo letras y números.
 * - Plurales simples recortados con una regla que da lo mismo para el singular y el plural: se quita la «s» final,
 *   luego una «e» final después de consonante y una «z» final pasa a «c» («envíos» y «envío» → «envio»;
 *   «colores» y «color» → «color»; «luces» y «luz» → «luc»). No es un lematizador: es barato y consistente.
 * - `terms()` además quita las palabras vacías del español («de», «hola», «tienen», «precio» no) para la búsqueda.
 */
final class KnowledgeText
{
    /** Palabras que no ayudan a buscar (ya en minúsculas y sin tildes, antes de recortar plurales). */
    private const STOPWORDS = [
        'a', 'al', 'algo', 'alguien', 'alguna', 'algunas', 'alguno', 'algunos', 'ante', 'aqui', 'asi', 'aun', 'bien', 'buen', 'buena', 'buenas',
        'bueno', 'buenos', 'cada', 'como', 'con', 'cual', 'cuales', 'cuando', 'cuanto', 'cuanta', 'cuantas', 'cuantos', 'de', 'del', 'desde',
        'dia', 'dias', 'donde', 'dos', 'e', 'el', 'ella', 'ellas', 'ellos', 'en', 'entre', 'era', 'es', 'esa', 'esas', 'ese', 'eso', 'esos',
        'esta', 'estan', 'estar', 'estas', 'este', 'esto', 'estos', 'estoy', 'favor', 'fue', 'gracias', 'hay', 'hace', 'hacen', 'hacer',
        'hasta', 'hola', 'holi', 'la', 'las', 'le', 'les', 'lo', 'los', 'me', 'mi', 'mis', 'mucho', 'muy', 'nada', 'ni', 'no', 'noches', 'nos',
        'nosotros', 'o', 'ok', 'para', 'pero', 'poco', 'por', 'porfa', 'porfavor', 'puede', 'pueden', 'puedo', 'puedes', 'que', 'quiero',
        'quisiera', 'quien', 'saber', 'se', 'ser', 'si', 'sin', 'sobre', 'son', 'su', 'sus', 'tal', 'tambien', 'tardes', 'te', 'tengo',
        'tiene', 'tienen', 'tienes', 'todo', 'todos', 'tu', 'tus', 'u', 'un', 'una', 'unas', 'uno', 'unos', 'usted', 'ustedes', 'va', 'van',
        'vos', 'y', 'ya', 'yo', 'necesito', 'informacion', 'info', 'pregunta', 'consulta', 'manejan', 'ofrecen', 'cuentan',
    ];

    /** Texto para indexar: palabras normalizadas separadas por espacios (todas, sin quitar palabras vacías). */
    public static function normalize(string $text): string
    {
        return implode(' ', array_map(self::stem(...), self::words($text)));
    }

    /**
     * Términos de una pregunta: normalizados, sin palabras vacías ni repetidos (hasta 12).
     *
     * @return list<string>
     */
    public static function terms(string $text): array
    {
        $out = [];
        foreach (self::words($text) as $word) {
            if (in_array($word, self::STOPWORDS, true) || (mb_strlen($word) < 2 && ! ctype_digit($word))) {
                continue;
            }
            $out[self::stem($word)] = true;
        }

        return array_slice(array_keys($out), 0, 12);
    }

    /**
     * Consulta en modo booleano de FULLTEXT: cada término con prefijo (`envio*`), en OR. InnoDB no indexa palabras
     * de menos de 3 letras, así que esas solo cuentan al ordenar.
     *
     * @param  list<string>  $terms
     */
    public static function booleanQuery(array $terms): string
    {
        $parts = [];
        foreach ($terms as $term) {
            $term = (string) preg_replace('/[^a-z0-9]/', '', $term);
            if (strlen($term) >= 3) {
                $parts[] = $term.'*';
            }
        }

        return implode(' ', $parts);
    }

    public static function wordCount(string $text): int
    {
        $n = preg_match_all('/[\p{L}\p{N}]+(?:[.,]\p{N}+)*/u', $text);

        return $n === false ? 0 : $n;
    }

    /** @return list<string> palabras en minúsculas, sin tildes y sin signos */
    private static function words(string $text): array
    {
        $ascii = strtolower(Str::ascii($text));
        $clean = (string) preg_replace('/[^a-z0-9]+/', ' ', $ascii);

        return array_values(array_filter(explode(' ', $clean), fn (string $w) => $w !== ''));
    }

    private static function stem(string $word): string
    {
        if (ctype_digit($word)) {
            return $word;
        }
        if (strlen($word) >= 4 && str_ends_with($word, 's')) {
            $word = substr($word, 0, -1);
        }
        if (strlen($word) >= 4 && str_ends_with($word, 'e') && ! in_array($word[strlen($word) - 2], ['a', 'e', 'i', 'o', 'u'], true)) {
            $word = substr($word, 0, -1);
        }
        if (strlen($word) >= 3 && str_ends_with($word, 'z')) {
            $word = substr($word, 0, -1).'c';
        }

        return $word;
    }
}
