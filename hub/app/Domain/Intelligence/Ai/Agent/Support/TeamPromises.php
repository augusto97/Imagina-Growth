<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use Illuminate\Support\Str;

/**
 * «Lo confirmo con el equipo y te cuento por aquí» (0.87.0): una promesa de volver a escribir. Solo vale si alguien quedó avisado
 * (`ask_team`, `check_later` o el aviso al equipo); si no, el cliente se queda esperando algo que nadie va a mandar.
 *
 * `ReplyStyle::onlyPromises` mira las respuestas que no dicen nada más. Esta mira frase por frase, porque la promesa puede ir al
 * final de una respuesta que sí contestó lo demás. No cuentan una pregunta («¿quieres que lo confirme?»), lo que depende de que el
 * cliente haga algo («mándame tu talla y te cuento») ni un dato que ya se da («te confirmo que sí hay»).
 */
final class TeamPromises
{
    /** Lo que se le pide corregir cuando prometió y nadie quedó avisado. */
    public const CORRECTION = 'Dijiste que confirmas algo o que vuelves a escribir, pero nadie del equipo quedó avisado y tú no vuelves a escribir por tu cuenta. '
        .'Si de verdad te falta un dato del negocio, pregúntaselo al equipo con ask_team y dile a la persona que lo confirmas. Si no te falta nada, contesta ya, sin prometer que vuelves.';

    /** Los verbos con los que se promete averiguar algo, en primera persona o después de «déjame», «voy a»… */
    private const ASKING = '(?:confirm|consult|pregunt|verific|averigu|revis|valid)';

    private const WHO = '(?:equipo|companer[oa]s?|persona|sede|bodega|encargad[oa]s?|asesor[ae]?s?|area|cocina|recepcion|dueno|duena|jefe|jefa|doctora?|especialista|tienda|sucursal)';

    /** Con esto antes, la promesa espera algo del cliente. */
    private const FIRST_THE_CUSTOMER = '/\b(?:(?:di|cuenta|escribe|envia|manda|indica|comparte|pasa|regala|confirma|avisa)(?:me|nos|melo|noslo)|(?:diga|cuente|escriba|envie|mande|indique|comparta|pase|regale|confirme|avise)(?:me|nos|melo|noslo)'
        .'|elige|elija|escoge|escoja|(?:si|cuando|apenas|en cuanto|una vez|al)\s+(?:me|nos|lo|la|quieras?|gustas?|deseas?|desee|prefieras?|prefieres?|quieres?|quiere|tengas?|hagas?|pagues?|realices?|envies?|escribas?|elijas?|confirmes?|recibas?|pagar|hacer))\b/';

    private const TELL = '(?:te|le|les)\s+(?:confirmo|confirmamos|cuento|contamos|aviso|avisamos|digo|decimos|escribo|escribimos|respondo|respondemos|dejo saber)';

    /** «En un momento», «mañana», «apenas tenga la respuesta»: cuándo promete volver. */
    private const LATER = '(?:por aqui|por este (?:chat|medio)|aqui(?: mismo)?|en cuanto|apenas|cuando|en un (?:momento|momentico|momentito|rato|ratico|ratito|instante|minuto)|en unos minutos|en breve|enseguida|en seguida|pronto|mas tarde|luego|manana|hoy mismo|la respuesta|el dato)';

    /** ¿Promete volver con algo? */
    public static function later(string $reply): bool
    {
        foreach (self::sentences($reply) as [$plain]) {
            if (self::promises($plain)) {
                return true;
            }
        }

        return false;
    }

    /** Las frases que prometen volver con algo, tal cual. */
    public static function said(string $reply): string
    {
        return trim(implode('', array_map(fn (array $s): string => $s[1], array_filter(self::sentences($reply), fn (array $s): bool => self::promises($s[0])))));
    }

    /**
     * Lo que la respuesta da por cierto: a una promesa se le quita lo que va a preguntar. «Déjame confirmar si quedan» no dice que
     * queden; «sí quedan, te lo confirmo con el equipo» sí lo dice.
     */
    public static function asserted(string $reply): string
    {
        $out = '';
        foreach (self::split($reply) as $sentence) {
            $out .= self::promises(self::plain($sentence))
                ? preg_replace('/(?<![\pL])(?:[Ss]i|[Cc]u[aá]nt[oa]s?|[Cc]u[aá]l(?:es)?|[Qq]ué|(?:(?:la|las|el|los|su|sus) )?(?:disponibilidad|existencias?|inventario|stock|precio|valor|costo))(?![\pL])[^.,;:!?]*/u', '', $sentence)
                : $sentence;
        }

        return trim($out);
    }

    /** Una frase, sin tildes y en minúsculas. */
    private static function promises(string $plain): bool
    {
        if (str_contains($plain, '?')) {
            return false;
        }
        $found = [];
        $patterns = [
            // «Lo confirmo con el equipo», «voy a preguntarle a la sede», «ya le pregunté al encargado».
            '/\b(?:(?:dejame|dejeme|permiteme|permitame|voy a|vamos a)\s+(?:(?:un\s+momento\s+)?y\s+)?'.self::ASKING.'ar(?:lo|la|los|las|le|les|te|se|selo)?|(?:lo|la|los|las|le|les|ya|ahora|ahorita)\s+(?:lo\s+|la\s+|le\s+|les\s+)?(?:'.self::ASKING.'(?:o|amos)|pregunte|consulte)|(?:confirmo|consulto|pregunto|verifico|averiguo|reviso|valido))\b[^.!]{0,60}?\b(?:con|al|a)\s+(?:(?:el|la|los|las|mi|mis|nuestr[oa]s?|un|una|otra?)\s+){0,2}'.self::WHO.'\b/',
            // «Ya te confirmo», «en un momento te aviso», «mañana desde las 8 te escribo».
            '/\b(?:ya|ahora|ahorita|enseguida|en seguida|en un (?:momento|momentico|momentito|rato|ratico|ratito|instante|minuto)|en unos minutos|en breve|pronto|mas tarde|manana|hoy mismo|luego)\b(?:[^,;:]|(?<=\d):(?=\d)){0,30}?\b(?:te|le|les)\s+(?:confirmo|confirmamos|aviso|avisamos|escribo|escribimos|respondo|respondemos)\b(?!\s+(?:que|tu|su|el|la|los|las)\b)/',
            // «Te cuento por aquí», «te aviso apenas tenga la respuesta».
            '/\b'.self::TELL.'\s+(?:'.self::LATER.')\b/',
            // «… y te cuento.»
            '/(?:^|\by\s+|\by ya\s+|,\s*)(?:ya\s+)?'.self::TELL.'\s*$/',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $plain, $m, PREG_OFFSET_CAPTURE) === 1) {
                $found[] = $m[0][1];
            }
        }
        if ($found === []) {
            return false;
        }

        // «Mándame la foto y te confirmo»: primero le toca al cliente.
        return preg_match(self::FIRST_THE_CUSTOMER, $plain, $m, PREG_OFFSET_CAPTURE) !== 1 || $m[0][1] > min($found);
    }

    /** @return list<array{0: string, 1: string}> cada frase para comparar (sin tildes, en minúsculas) y tal cual */
    private static function sentences(string $reply): array
    {
        $out = [];
        foreach (self::split($reply) as $sentence) {
            $plain = self::plain($sentence);
            if ($plain !== '') {
                $out[] = [$plain, $sentence];
            }
        }

        return $out;
    }

    private static function plain(string $sentence): string
    {
        return trim(Str::lower(Str::ascii($sentence)), " \t\n\r.!*_~-");
    }

    /**
     * Las frases tal cual: juntas vuelven a dar el mismo texto. El punto de «a. m.» no termina una frase.
     *
     * @return list<string>
     */
    public static function split(string $text): array
    {
        return preg_split('/(?<=[!?])(?=\s|$)|(?<=\n)(?=\S)|(?<=\.)(?<!\b[ap]\.)(?<!\b[ap]\.\sm\.)(?=\s|$)/iu', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
