<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Support;

use App\Domain\Measurement\Enums\Platform;
use App\Support\Phone\Phone;
use Normalizer;

/**
 * Normalización y SHA-256 de los datos coincidentes (eventos.md §7). Lo que
 * cambia según la plataforma está explícito:
 *  - Teléfono: Meta y LinkedIn piden solo dígitos con el indicativo (sin «+»);
 *    Google y TikTok, E.164 con «+» [verificar TikTok].
 *  - Nombres: Meta acepta UTF-8 (conserva tildes en minúsculas); Google y
 *    TikTok, sin tildes [verificar].
 */
final class UserDataHasher
{
    public static function hash(?string $normalized): ?string
    {
        return $normalized === null || $normalized === '' ? null : hash('sha256', $normalized);
    }

    public static function email(?string $email): ?string
    {
        if ($email === null) {
            return null;
        }
        $email = mb_strtolower(trim($email));

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    /**
     * El correo como lo pide Google (0.69.8): en gmail.com y googlemail.com sin los puntos antes de la arroba y, en
     * Data Manager (conversiones y Customer Match), sin lo que va desde un «+». GA4 solo quita los puntos.
     * https://developers.google.com/data-manager/api/devguides/concepts/formatting
     */
    public static function googleEmail(?string $email, bool $dropPlus = true): ?string
    {
        $email = self::email($email);
        if ($email === null) {
            return null;
        }
        [$local, $domain] = explode('@', $email, 2);
        if (! in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
            return $email;
        }
        if ($dropPlus && str_contains($local, '+')) {
            $local = substr($local, 0, (int) strpos($local, '+'));
        }
        $local = str_replace('.', '', $local);

        return $local === '' ? null : $local.'@'.$domain;
    }

    public static function phone(?string $phone, string $defaultCountry, Platform $platform): ?string
    {
        $e164 = Phone::toE164($phone, $defaultCountry);
        if ($e164 === null) {
            return null;
        }

        // Meta y LinkedIn (SHA256_PHONE, desde 202611): solo dígitos, sin el «+».
        return in_array($platform, [Platform::Meta, Platform::LinkedIn], true) ? ltrim($e164, '+') : $e164;
    }

    public static function name(?string $name, Platform $platform): ?string
    {
        if ($name === null || trim($name) === '') {
            return null;
        }
        $name = mb_strtolower(trim($name));
        if ($platform !== Platform::Meta) {
            $name = self::stripAccents($name);
        }

        return (string) preg_replace('/[\p{P}\s]+/u', '', $name) ?: null;
    }

    public static function city(?string $city): ?string
    {
        if ($city === null || trim($city) === '') {
            return null;
        }

        return (string) preg_replace('/[^a-z0-9]/', '', self::stripAccents(mb_strtolower($city))) ?: null;
    }

    /** Ciudad o departamento para GA4 (0.69.8): sin cifras ni signos, en minúsculas y con los espacios de adentro. */
    public static function ga4Place(?string $place): ?string
    {
        if ($place === null || trim($place) === '') {
            return null;
        }
        $place = (string) preg_replace('/[^\p{L}\s]+/u', '', mb_strtolower($place));

        return trim((string) preg_replace('/\s+/u', ' ', $place)) ?: null;
    }

    /** Departamento o estado: la parte del código ISO 3166-2 después del guion, en minúsculas («CO-CAL» → «cal»). */
    public static function state(?string $state): ?string
    {
        if ($state === null || trim($state) === '') {
            return null;
        }
        $state = trim($state);
        if (str_contains($state, '-')) {
            $state = substr($state, (int) strpos($state, '-') + 1);
        }

        return (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($state)) ?: null;
    }

    public static function zip(?string $zip): ?string
    {
        if ($zip === null) {
            return null;
        }

        return (string) preg_replace('/\s+/', '', mb_strtolower(trim($zip))) ?: null;
    }

    public static function country(?string $country): ?string
    {
        return $country !== null && preg_match('/^[A-Za-z]{2}$/', trim($country)) ? strtolower(trim($country)) : null;
    }

    public static function stripAccents(string $value): string
    {
        $decomposed = Normalizer::normalize($value, Normalizer::FORM_D);

        return (string) preg_replace('/\p{Mn}/u', '', $decomposed === false ? $value : $decomposed);
    }
}
