<?php

declare(strict_types=1);

namespace App\Domain\Cases\Support;

use App\Domain\Capture\Support\CaptureUrls;
use App\Domain\Capture\Support\WhatsAppNumber;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Workspaces\Models\Workspace;

/**
 * «Recibirlo por WhatsApp» (0.91.0, docs/diseno/casos-pqr-ayuda.md §5): el mensaje ya escrito que la persona manda desde su teléfono, con el
 * número de su caso en el «(ref: C…)» del final. Que escriba ella es lo que comprueba quién es, y se le contesta sin plantilla. La respuesta es
 * de servicio: Meta la cobra solo pasadas las gratis de cada mes (docs/cumplimiento.md §5.1).
 *
 * - `proof` lleva una clave que solo muestra la página del caso: quien la manda tenía el enlace. Son 12 caracteres.
 * - `ask` es de quien perdió su enlace y no prueba nada: se le contesta solo si ese WhatsApp es del contacto del caso. Son 10.
 *
 * El alfabeto es el de `WaCodes`, sin letras ni números que se confunden. Las otras referencias miden 4 a 8 y no empiezan por `C`.
 */
final class CaseClaim
{
    private const ALPHABET = 'ACDEFGHJKMNPQRTUVWXY34679';

    /** Los caracteres del número: caben casi diez millones de casos por negocio. */
    private const DIGITS = 5;

    /** El enlace de la página de un caso; null sin un WhatsApp conectado que reciba el mensaje. */
    public static function url(Workspace $workspace, SupportCase $case): ?string
    {
        return self::link($workspace, (string) __('Quiero recibir aquí las novedades de mi caso :number', ['number' => $case->number]), self::proof($case));
    }

    /** El de quien perdió su enlace, con el número que escribió. No dice si ese caso existe. */
    public static function askUrl(Workspace $workspace, int $number): ?string
    {
        return self::link($workspace, (string) __('Quiero el enlace de mi caso :number', ['number' => $number]), self::ask($number));
    }

    public static function proof(SupportCase $case): string
    {
        return 'C'.self::digits($case->number).self::sign('case|'.$case->workspace_id.'|'.strtoupper($case->id), 6);
    }

    public static function ask(int $number): string
    {
        return 'C'.self::digits($number).self::sign('ask|'.$number, 4);
    }

    /**
     * El caso del que habla el mensaje: su número y, si la trae, la clave de la página.
     *
     * @return array{number: int, proof: string|null}|null
     */
    public static function in(?string $text): ?array
    {
        if ($text === null || preg_match('/\bref:\s*(C['.self::ALPHABET.']{9}(?:['.self::ALPHABET.']{2})?)\b/i', $text, $m) !== 1) {
            return null;
        }
        $code = strtoupper($m[1]);
        $number = 0;
        foreach (str_split(substr($code, 1, self::DIGITS)) as $char) {
            $number = $number * strlen(self::ALPHABET) + (int) strpos(self::ALPHABET, $char);
        }
        if (strlen($code) === 10) {
            return hash_equals(self::ask($number), $code) ? ['number' => $number, 'proof' => null] : null;
        }

        return ['number' => $number, 'proof' => $code];
    }

    /** ¿Ese mensaje lo contestamos nosotros? El agente, la bienvenida y los pasos del chat no lo miran. */
    public static function is(?string $text): bool
    {
        return self::in($text) !== null;
    }

    public static function proves(SupportCase $case, ?string $proof): bool
    {
        return $proof !== null && hash_equals(self::proof($case), $proof);
    }

    private static function link(Workspace $workspace, string $text, string $code): ?string
    {
        $account = WhatsAppNumber::account(null);
        $digits = $account !== null ? WhatsAppNumber::digits($workspace, $account) : null;

        return $digits !== null ? CaptureUrls::waMe($digits, $text, $code) : null;
    }

    private static function digits(int $number): string
    {
        $out = '';
        for ($i = 0; $i < self::DIGITS; $i++) {
            $out = self::ALPHABET[$number % strlen(self::ALPHABET)].$out;
            $number = intdiv($number, strlen(self::ALPHABET));
        }

        return $out;
    }

    private static function sign(string $of, int $length): string
    {
        $bytes = hash_hmac('sha256', 'igr-case-claim|'.$of, (string) config('app.key'), true);
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            // Dos bytes por letra: casi sin preferencia por las primeras del alfabeto.
            $out .= self::ALPHABET[(ord($bytes[$i * 2]) * 256 + ord($bytes[$i * 2 + 1])) % strlen(self::ALPHABET)];
        }

        return $out;
    }
}
