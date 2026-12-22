<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Support;

use libphonenumber\PhoneNumberUtil;
use Locale;
use Normalizer;

/**
 * El país de una fila de un archivo de contactos (0.78.0): «MX», «MEX», «México» o «Mexico» son el mismo. Antes se tomaban
 * las dos primeras letras («México» → «ME», Montenegro) y los teléfonos quedaban con el indicativo de otro país.
 */
final class ImportCountry
{
    /** Los códigos de tres letras y las formas de escribirlo que no salen del nombre del país. */
    private const ALIASES = [
        'col' => 'CO', 'mex' => 'MX', 'mejico' => 'MX', 'ven' => 'VE', 'arg' => 'AR', 'bol' => 'BO', 'bra' => 'BR', 'chl' => 'CL', 'cri' => 'CR', 'cub' => 'CU',
        'dom' => 'DO', 'rep dominicana' => 'DO', 'ecu' => 'EC', 'slv' => 'SV', 'esp' => 'ES', 'gtm' => 'GT', 'hnd' => 'HN', 'nic' => 'NI', 'pan' => 'PA',
        'pry' => 'PY', 'per' => 'PE', 'pri' => 'PR', 'ury' => 'UY', 'usa' => 'US', 'eeuu' => 'US', 'ee uu' => 'US', 'e e u u' => 'US', 'can' => 'CA', 'uk' => 'GB',
    ];

    /** @var array<string, string>|null */
    private static ?array $names = null;

    public static function code(string $raw): ?string
    {
        $key = self::key($raw);
        if ($key === '') {
            return null;
        }
        $names = self::names();

        return $names[$key] ?? self::ALIASES[$key] ?? null;
    }

    public static function name(string $code): string
    {
        return Locale::getDisplayRegion('-'.$code, 'es') ?: $code;
    }

    /** @return array<string, string> código y nombre (en español e inglés) → código */
    private static function names(): array
    {
        if (self::$names === null) {
            self::$names = [];
            foreach (PhoneNumberUtil::getInstance()->getSupportedRegions() as $code) {
                foreach ([$code, self::name($code), Locale::getDisplayRegion('-'.$code, 'en') ?: $code] as $name) {
                    self::$names[self::key($name)] ??= $code;
                }
            }
        }

        return self::$names;
    }

    private static function key(string $raw): string
    {
        $plain = (string) preg_replace('/\p{Mn}/u', '', Normalizer::normalize($raw, Normalizer::FORM_D) ?: $raw);

        return trim((string) preg_replace('/[^a-z]+/', ' ', mb_strtolower($plain)));
    }
}
