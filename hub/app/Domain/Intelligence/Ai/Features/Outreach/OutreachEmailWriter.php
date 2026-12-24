<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Features\Outreach;

use App\Domain\Intelligence\Ai\Copilot\ContentWriter;
use App\Domain\Intelligence\Ai\Copilot\Support\BrandTone;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Data\AiResult;
use App\Domain\Intelligence\Ai\Support\NarrativeWriter;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Str;

/**
 * El correo de una campaña de «Para hoy» (0.89.0, inteligencia.md §6.5): la IA reescribe el asunto, el preencabezado, el título y la entrada
 * del diseño de la galería con el tono de la marca y para lo que es (invitar a volver, una fecha). Función `content`.
 *
 * **No inventa nada:** parte del texto de la galería y no puede prometer algo que no esté ahí (un descuento, un regalo, una novedad, un envío),
 * ni poner cifras, enlaces u otros datos. No recibe a quién se le escribe ni montos. Si algo no cumple se le pide corregir una vez, y si
 * insiste, no hay IA o falla, queda el texto de la galería.
 */
final class OutreachEmailWriter
{
    public const FEATURE = 'content';

    /** Hasta dónde llega cada texto; al modelo se le pide menos. */
    public const MAX = ['subject' => 80, 'preheader' => 120, 'headline' => 80, 'intro' => 320];

    /** Lo que solo se puede decir si ya lo dice el texto de la galería («verte de nuevo» no anuncia nada). */
    private const PROMISE = '/\b(descuent\w*|cup[oó]n\w*|gratis|gratuit\w*|promoci[oó]n\w*|promo|rebaj\w*|regal\w*|obsequi\w*|ofert\w*|ahorr\w*|2x1|(?<!\bde )nuev[oa]s?|noved\w*|colecci[oó]n\w*|lanzamient\w*|estren\w*|env[ií]o\w*|garant[ií]\w*|cuotas?|sorte\w*|premi\w*|bonos?|exclusiv\w*|limitad\w*|[uú]ltim[oa]s)\b|%/iu';

    /** El nombre del cliente, que solo abre una frase: sin nombre queda «Hola,». */
    private const NAME = '/^\{\{\s*contacto\.nombre\s*(?:\|[^}]*)?\}\}\s*,\s*/u';

    private const OPENING = "{{ contacto.nombre | default: 'Hola' }}, ";

    public function __construct(private readonly NarrativeWriter $writer, private readonly BrandTone $tone) {}

    /**
     * @param  string  $purpose  para qué es, en una frase
     * @param  array<string, string>  $base  los textos del diseño, de donde salen las promesas y las cifras que se pueden decir
     * @return array{copy: array<string, string>, source: 'ai'|'gallery', reason: string|null} sin IA, `copy` vacío: queda el texto de la galería
     */
    public function write(Workspace $workspace, string $purpose, array $base): array
    {
        $base = array_map(fn (string $text) => trim((string) preg_replace('/\{\{[^}]*\}\}/u', '', str_replace('{{ tienda.nombre }}', (string) $workspace->name, $text)), " ,\t\n"), array_intersect_key($base, self::MAX + ['body' => 0, 'cta' => 0, 'products_title' => 0]));
        $facts = ['negocio' => (string) $workspace->name, 'para_que' => $purpose, 'texto_base' => $base];
        $tone = $this->tone->cached($workspace);
        $request = AiRequest::ask($workspace->id, self::FEATURE, self::system(), (string) json_encode($facts + ['tono_de_marca' => $tone === null ? null : array_intersect_key($tone, array_flip(['summary', 'traits', 'do', 'dont']))], JSON_UNESCAPED_UNICODE), self::schema());
        $problem = null;
        for ($try = 1; $try <= 2; $try++) {
            $result = $this->writer->write($request, $facts, fn (): string => '', fn (AiResult $r): string => ContentWriter::validatedText($r), exact: true);
            if (! $result->fromAi() || $result->json === null) {
                return ['copy' => [], 'source' => 'gallery', 'reason' => (string) ($result->validation['fallback_reason'] ?? 'numbers')];
            }
            $copy = self::clean($result->json);
            $problem = self::problem($copy, implode(' ', [$purpose, ...array_values($base)]));
            if ($problem === null) {
                return ['copy' => $copy, 'source' => 'ai', 'reason' => null];
            }
            $request = $request->followUp((string) json_encode($result->json, JSON_UNESCAPED_UNICODE), $problem.' Escríbelo otra vez con las mismas reglas.');
        }

        return ['copy' => [], 'source' => 'gallery', 'reason' => 'rules'];
    }

    /**
     * @param  array<mixed>  $json
     * @return array<string, string>
     */
    private static function clean(array $json): array
    {
        $out = [];
        foreach (array_keys(self::MAX) as $field) {
            $text = trim((string) preg_replace('/\s+/u', ' ', is_string($json[$field] ?? null) ? $json[$field] : ''));
            $out[$field] = preg_match(self::NAME, $text) === 1 ? self::OPENING.preg_replace(self::NAME, '', $text) : $text;
        }

        return $out;
    }

    /**
     * Lo que no cumple, dicho para que la IA lo corrija; null si se puede enviar.
     *
     * @param  array<string, string>  $copy
     */
    private static function problem(array $copy, string $said): ?string
    {
        foreach ($copy as $field => $text) {
            $plain = str_replace(self::OPENING, '', $text);
            if ($plain === '' || mb_strlen($plain) > self::MAX[$field]) {
                return $plain === '' ? 'Falta «'.$field.'».' : '«'.$field.'» pasa de '.self::MAX[$field].' caracteres.';
            }
            if (preg_match('~[{}<>\[\]*#]|https?:|www\.|\b[\w-]+\.(com|co|mx|ve|net|org|shop|store)\b|@~iu', $plain) === 1) {
                return 'No uses enlaces, etiquetas, corchetes ni variables; el nombre del cliente solo va al comienzo, seguido de una coma.';
            }
        }
        $stems = fn (string $text): array => array_unique(array_map(fn (string $word) => mb_substr(Str::ascii(mb_strtolower($word)), 0, 5), preg_match_all(self::PROMISE, $text, $found) > 0 ? $found[0] : []));
        $new = array_diff($stems(implode(' ', $copy)), $stems($said));

        return $new === [] ? null : 'No ofrezcas ni anuncies nada que no esté en «texto_base» (descuentos, regalos, novedades, envíos, garantías, plazos).';
    }

    private static function system(): string
    {
        return 'Escribes, en nombre de un negocio de Latinoamérica, los textos de un correo para sus clientes. Recibes para qué es («para_que»), el texto que ya se iba a enviar («texto_base») y, si lo hay, el tono de la marca. '
            .'Reescribe el texto base para que suene a este negocio: español neutro, cercano, claro y breve, tuteando. Conserva la idea y no agregues nada que no esté ahí. '
            ."\n- `subject`: el asunto, máximo 55 caracteres. Que diga de qué se trata, sin mayúsculas sostenidas ni exageraciones."
            ."\n- `preheader`: lo que se lee junto al asunto, máximo 90 caracteres, sin repetirlo."
            ."\n- `headline`: el título del correo, máximo 50 caracteres."
            ."\n- `intro`: una o dos frases, máximo 240 caracteres, que inviten a tocar el botón o a mirar lo que sigue abajo."
            ."\nPuedes empezar «subject» o «intro» con {{ contacto.nombre }}, seguido de una coma. Ninguna otra variable, y en ningún otro lugar. "
            .'No nombres productos ni servicios. No ofrezcas descuentos, regalos, envíos, garantías, novedades ni plazos que no estén en el texto base. No pongas cifras, fechas ni enlaces que no estén ahí. '
            .'No digas cuánto ha gastado la persona ni cuánto tiempo lleva sin venir o sin comprar. No firmes con el nombre de una persona.';
    }

    /** @return array<string, mixed> */
    private static function schema(): array
    {
        return ['type' => 'object', 'additionalProperties' => false, 'required' => array_keys(self::MAX), 'properties' => array_map(fn () => ['type' => 'string'], self::MAX)];
    }
}
