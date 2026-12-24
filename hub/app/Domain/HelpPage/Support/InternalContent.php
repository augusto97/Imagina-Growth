<?php

declare(strict_types=1);

namespace App\Domain\HelpPage\Support;

use App\Domain\Intelligence\Ai\Agent\Support\UnfilledBlanks;

/**
 * **Lo que parece interno** en un texto del negocio (0.91.0, docs/diseno/casos-pqr-ayuda.md §6): lo que se escribió para el agente o para el equipo
 * y no para un cliente. Va sin IA, con frases completas y no con palabras sueltas: «nuestro costo» se aparta y «el costo del envío» no. No decide
 * nada: la pantalla lo pone aparte, dice por qué y una persona elige. Un texto nuevo pasa por aquí antes de quedar a la vista de cualquiera.
 *
 * Cada hallazgo lleva `mark`, la huella de lo encontrado: con ella se recuerda lo que una persona ya leyó y aceptó, y corregir otra parte del
 * texto no lo vuelve a apartar.
 *
 * @phpstan-type Finding array{kind: string, text: string, mark: string}
 */
final class InternalContent
{
    /** Los motivos, del que más importa al que menos. `chat` no sale del texto: lo pone `HelpItems` a lo que se aprendió de un chat. */
    public const KINDS = ['secret', 'cost', 'hidden', 'internal', 'supplier', 'team_email', 'email', 'account', 'phone', 'instruction', 'blank', 'chat'];

    private const SNIPPET = 90;

    /** Sobre el texto en minúsculas y sin tildes. */
    private const PHRASES = [
        'cost' => [
            '\bnuestros? costos?\b(?!\s+(?:de|del|por)\s+(?:el\s+|la\s+)?(?:envio|domicilio|entrega|despacho|flete|transporte|instalacion|servicio|consulta|cita|visita|matricula|inscripcion))',
            '\b(?:precio|valor) (?:de|al) costo\b',
            '\bcostos? (?:real(?:es)?|internos?|netos?|unitarios?|de (?:compra|produccion|fabrica(?:cion)?|importacion|adquisicion|la mercancia|proveedor(?:es)?))\b',
            '\bnos (?:cuestan?|costo|costaron|salen? (?:en|a|por)|salio (?:en|a|por))\b[^.\n]{0,40}',
            '\bmargen(?:es)?\b(?! de error)[^.\n]{0,25}\d\s?%',
            '\bmargen(?:es)? (?:de (?:ganancia|utilidad|contribucion|venta)|brutos?|netos?)\b',
            '\butilidad(?:es)? (?:brutas?|netas?|por (?:venta|unidad|producto))\b[^.\n]{0,25}',
            '\bganancias? (?:brutas?|netas?|por (?:unidad|venta|producto))\b[^.\n]{0,25}',
            '\b(?:nos|le|les) ganamos\b[^.\n]{0,25}(?:\d\s?%|\$\s?\d)',
            '\b(?:puedes|podemos|puede) bajar(?:le|les|lo|la)?\b[^.\n]{0,40}',
            '\b(?:descuento|precio) (?:maximo|minimo) (?:autorizado|permitido|que (?:puedes|podemos)|para negociar)\b[^.\n]{0,20}',
            '\bprecio interno\b',
            '\bcomision(?:es)? (?:del?|de los|para el|para los|por) (?:vendedor(?:es)?|asesor(?:es)?|empleados?)\b',
        ],
        'secret' => [
            // Con el valor al lado: «Tu contraseña debe tener 8 caracteres» no lo es.
            '\b(?:contrasena|password|clave|pin)\b(?:\s+(?!es\b)[\w-]+){0,4}\s*(?::|=|\bes\b)\s*["«“\']?(?=\S*\d)\S{4,}',
            '\busuario\s*[:=]\s*\S+[\s,;\/y-]{1,5}(?:contrasena|password|clave)\s*[:=]\s*\S+',
            '\b(?:api[ _-]?key|access[ _-]?token|llave (?:privada|secreta)|clave (?:privada|secreta))\b',
            '(?<![\w.\/=&?%-])(?=[a-z0-9_-]*\d)(?=[a-z0-9_-]*[a-z])[a-z0-9_-]{32,}',
        ],
        'hidden' => [
            '\bno (?:se )?(?:le |les |lo |la )(?:digas|diga|digan|digamos|cuentes|menciones|reveles|informes|muestres|comentes)\b[^.\n]{0,40}',
            '\b(?:no|nunca|jamas) (?:digas|decir(?:le|les|lo|selo)?|menciones|mencionar(?:lo|le|les)?|reveles|revelar(?:lo|le)?)\b[^.\n]{0,40}',
            '\b(?:no|nunca|jamas) (?:mostrar(?:lo|le)?|muestres|compartir(?:lo)?|compartas|informar(?:le)?|contar(?:le)?|cuentes|publicar(?:lo)?)\b[^.\n]{0,20}\b(?:al cliente|a los clientes|con (?:el|los) clientes?)\b',
            '\bno (?:es|son) para (?:el |los |las )?(?:clientes?|publico)\b',
            '\bque (?:el|la|los) (?:clientes?|persona) no (?:se enteren?|lo sepan?|sepan?|se de cuenta|se den cuenta)\b',
        ],
        'internal' => [
            '\b(?:solo|solamente|unicamente|exclusiv[oa]|exclusivamente) (?:para |del? )?(?:nosotros|el equipo|uso interno|los asesores|los vendedores|los empleados|el personal)\b',
            '\b(?:uso|nota|dato|documento) intern[oa]\b',
            '\binformacion (?:interna|reservada)\b',
            '(?:^|\n|\()\s*confidencial\b',
            '\besto es confidencial\b',
        ],
        'supplier' => [
            '\bnuestr[oa]s? proveedor(?:es|a|as)?\b[^.\n]{0,40}',
            '\bproveedor(?:es|a|as)?\s*:\s*\S+[^.\n]{0,30}',
            '\b(?:listas?|listado|directorio|datos|contactos?|telefonos?|correos?|precios) (?:de |del )(?:los |las |mis |cada )?proveedor(?:es|a|as)?\b[^.\n]{0,30}',
            // «Brochas: proveedor de Medellín»; «somos proveedores de ferreterías» le habla a un cliente.
            ':\s*(?:el |la |un |una )?proveedor(?:a|as)?\b[^.\n]{0,30}',
            '\b(?:compramos|pedimos|traemos|importamos|encargamos|compra|pide)\b[^.\n]{0,20}\bproveedor(?:es|a|as)?\b[^.\n]{0,25}',
        ],
        'instruction' => [
            // «Dile a un amigo» le habla a un cliente; «dile al cliente», al agente.
            '\b(?:dile|diles|digale|digales|preguntale|preguntales|ofrecele|ofreceles|mandale|mandales|enviale|enviales|respondele|recomiendale|recuerdale|cuentale|pidele|pideles|explicale|aclarale|agendale|pasalo|pasala|escalalo)\b(?!\s+(?:[\w-]+\s+){0,3}a\s+(?:tus?|un|una|unos|alguien|quien)\b)[^.\n]{0,40}',
            '\bsi (?:el|la|un|una) (?:cliente|persona|usuario|contacto) (?:pregunta|insiste|escribe|dice|se queja|no contesta|no responde)\b[^.\n]{0,40}',
            '\b(?:responde|contesta|saluda) (?:siempre|que|con|asi)\b[^.\n]{0,40}',
            '\beres (?:un|una|el|la) (?:asistente|agente|vendedor|vendedora|asesor|asesora)\b',
        ],
    ];

    /** Un número al lado de estas palabras es para pagar, no para llamar. */
    private const ACCOUNT = '/\b(?:cuentas?|ahorros|corriente|clabe|nequi|daviplata|bre-?b|llave|convenio|pago movil)\b[^\n\d]{0,40}(\+?\d[\d\s.\-]{5,}\d)/u';

    private const EMAIL = '/[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}/i';

    private const NUMBER = '/(?<![\w.,$#\/@=-])\(?\+?\(?\d[\d\s().\-]{5,}\d(?![\w%\/])/u';

    /** @return list<Finding> */
    public static function find(string $text, OwnContacts $own): array
    {
        $plain = self::plain($text);
        $found = [];
        foreach (self::PHRASES as $kind => $patterns) {
            $taken = [];
            foreach ($patterns as $pattern) {
                // Lo que sigue de la frase llega hasta el punto, pero no se corta en el de «8.500».
                preg_match_all('/'.str_replace('[^.\n]', '(?:[^.\n]|\.(?=\d))', $pattern).'/u', $plain, $m, PREG_OFFSET_CAPTURE);
                foreach ($m[0] as [$match, $at]) {
                    // Todas, no la primera: si mañana aparece otra, la que alguien ya leyó no la tapa. La misma frase no sale por dos patrones.
                    if (array_filter($taken, fn (array $t): bool => $at < $t[1] && $at + strlen($match) > $t[0]) === []) {
                        $taken[] = [$at, $at + strlen($match)];
                        $found[] = [$kind, $at, self::finding($kind, $text, $plain, $match, $at, self::words($match))];
                    }
                }
            }
        }
        array_push($found, ...self::contacts($text, $plain, $own));
        foreach (UnfilledBlanks::in($text) as $blank) {
            $found[] = ['blank', (int) strpos($text, $blank), ['kind' => 'blank', 'text' => $blank, 'mark' => self::mark('blank', $blank)]];
        }
        $rank = array_flip(self::KINDS);
        usort($found, fn (array $a, array $b): int => [$rank[$a[0]], $a[1]] <=> [$rank[$b[0]], $b[1]]);

        return array_values(array_column(array_column($found, 2), null, 'mark'));
    }

    /** Lo que se dice de cada motivo en la pantalla. */
    public static function label(string $kind): string
    {
        return (string) match ($kind) {
            'secret' => __('Trae una clave o un usuario.'),
            'cost' => __('Habla de tus costos, de lo que ganas o de hasta dónde puedes bajar el precio.'),
            'hidden' => __('Dice que no se le cuente al cliente.'),
            'internal' => __('Dice que es solo para el equipo.'),
            'supplier' => __('Nombra a un proveedor.'),
            'team_email' => __('Trae el correo de alguien de tu equipo.'),
            'email' => __('Trae un correo que no es el de contacto de tu negocio.'),
            'account' => __('Trae un número de cuenta o para pagar.'),
            'phone' => __('Trae un teléfono que no es el de tu negocio.'),
            'instruction' => __('Parece una instrucción para tu agente, no una respuesta para tus clientes.'),
            'blank' => __('Le falta un dato por llenar.'),
            default => __('Salió de un chat: puede tener un dato de esa persona.'),
        };
    }

    /** @return list<string> los correos del texto, en minúsculas */
    public static function emails(string $text): array
    {
        preg_match_all(self::EMAIL, $text, $m);

        return array_values(array_unique(array_map(fn (string $email): string => mb_strtolower(rtrim($email, '.')), $m[0])));
    }

    /** @return list<string> lo que por su forma puede ser un teléfono, como está escrito */
    public static function numbers(string $text): array
    {
        preg_match_all(self::NUMBER, $text, $m);

        return array_values(array_filter(array_map(trim(...), $m[0]), self::looksLikePhone(...)));
    }

    /** @return list<array{0: string, 1: int, 2: Finding}> */
    private static function contacts(string $text, string $plain, OwnContacts $own): array
    {
        $out = $paying = [];
        foreach (self::emails($text) as $email) {
            if (! in_array($email, $own->emails, true)) {
                $kind = in_array($email, $own->team, true) ? 'team_email' : 'email';
                $out[] = [$kind, (int) stripos($text, $email), ['kind' => $kind, 'text' => $email, 'mark' => self::mark('email', $email)]];
            }
        }
        preg_match_all(self::ACCOUNT, $plain, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        foreach ($m as $hit) {
            $digits = (string) preg_replace('/\D/', '', $hit[1][0]);
            if (strlen($digits) >= 7 && ! in_array($digits, $paying, true)) {
                $paying[] = $digits;
                $out[] = ['account', $hit[0][1], self::finding('account', $text, $plain, $hit[0][0], $hit[0][1], $digits)];
            }
        }
        foreach (self::numbers($text) as $raw) {
            $phone = OwnContacts::phone($raw, $own->country);
            $digits = (string) preg_replace('/\D/', '', $raw);
            if ($phone !== null && ! in_array($phone, $own->phones, true) && ! in_array($digits, $paying, true)) {
                $out[] = ['phone', (int) strpos($text, $raw), ['kind' => 'phone', 'text' => $raw, 'mark' => self::mark('phone', $phone)]];
            }
        }

        return $out;
    }

    /** Ni una fecha, ni un NIT, ni un precio con puntos de miles, ni una lista de tallas («36 37 38 39»). */
    private static function looksLikePhone(string $raw): bool
    {
        $digits = strlen((string) preg_replace('/\D/', '', $raw));

        return $digits >= 7 && $digits <= 13
            && preg_match('/\d{3}/', $raw) === 1
            && preg_match('/^\d{1,3}(?:\.\d{3})+(?:-\d)?$/', $raw) !== 1
            && preg_match('/^(?:\d{4}[-. ]\d{1,2}[-. ]\d{1,2}|\d{1,2}[-. ]\d{1,2}[-. ]\d{4})$/', $raw) !== 1
            && preg_match('/^(?:19|20)\d{2}\s?-\s?(?:19|20)\d{2}$/', $raw) !== 1;
    }

    /** @return Finding */
    private static function finding(string $kind, string $text, string $plain, string $match, int $byte, string $key): array
    {
        $at = mb_strlen(substr($plain, 0, $byte));
        $length = mb_strlen(rtrim($match));
        // Con lo que sigue hasta el punto: «Nuestro costo» solo no dice qué hay que mirar. Si es larga, unas palabras y «…».
        preg_match('/^(?:[^.\n;]|\.(?=\d))*/u', mb_substr($text, $at + $length, self::SNIPPET), $rest);
        $phrase = trim((string) preg_replace(['/^[\s:;,]+/u', '/\s+/u'], ['', ' '], mb_substr($text, $at, $length).($rest[0] ?? '')));
        if (mb_strlen($phrase) > self::SNIPPET) {
            $phrase = preg_replace('/[\s,:(–-]+\S*$/u', '', mb_substr($phrase, 0, self::SNIPPET)).'…';
        }

        return ['kind' => $kind, 'text' => $phrase, 'mark' => self::mark($kind, $key)];
    }

    /** Las palabras de lo encontrado, sin signos: la misma frase con otra coma es la misma. */
    private static function words(string $match): string
    {
        return implode(' ', array_slice(array_values(array_filter(explode(' ', (string) preg_replace('/[^a-z0-9]+/', ' ', $match)))), 0, 4));
    }

    private static function mark(string $kind, string $value): string
    {
        return $kind.':'.substr(sha1($value), 0, 12);
    }

    /** En minúsculas y sin tildes, letra por letra: cada posición es la misma que en el texto. */
    private static function plain(string $text): string
    {
        $lower = mb_convert_case($text, MB_CASE_LOWER_SIMPLE);

        return strtr($lower, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n', 'à' => 'a', 'è' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u']);
    }
}
