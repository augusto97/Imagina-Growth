<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactField;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Services\Leads\Brief\LeadBrief;
use App\Domain\Services\Leads\Qualification\Qualification;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * **La** regla de los valores de los campos propios del contacto (0.24.0): qué acepta cada tipo, cómo se guarda (texto,
 * número, fecha `Y-m-d`, sí/no y una opción de la lista tal cual está escrita) y cuándo lo puede escribir el agente con IA.
 *
 * El agente solo guarda lo que escribió el cliente: pasa sus palabras (`quote`) y tienen que estar en sus mensajes; un
 * texto además tiene que salir de ellas y un número estar en ellas (como la calificación de leads). Nunca correos ni
 * teléfonos. Nunca pisa un valor que no puso él: `contacts.ai_attributes[clave]` guarda lo último que escribió
 * ({v, at, c}) y solo si el valor de hoy sigue siendo ese (o está vacío) lo puede cambiar. Así una persona, una
 * importación o un flujo que cambian el valor no necesitan avisar a nadie.
 */
final class ContactFieldValues
{
    public const TEXT_MAX = 120;

    /**
     * Lo que escribió una persona en el panel, con el tipo del campo.
     *
     * @return array{ok: true, value: string|int|float|bool|null}|array{ok: false, error: string}
     */
    public static function normalize(ContactField $field, mixed $value): array
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return ['ok' => true, 'value' => null];
        }
        $text = is_scalar($value) ? trim((string) $value) : '';

        return match ($field->type) {
            'number' => is_numeric(str_replace(',', '.', $text)) ? ['ok' => true, 'value' => self::number((float) str_replace(',', '.', $text))]
                : ['ok' => false, 'error' => __('Escribe un número.')],
            'date' => ($date = self::date($text)) !== null ? ['ok' => true, 'value' => $date] : ['ok' => false, 'error' => __('Escribe una fecha válida.')],
            'bool' => ($bool = self::bool($value)) !== null ? ['ok' => true, 'value' => $bool] : ['ok' => false, 'error' => __('Elige sí o no.')],
            'enum' => ($option = self::option($field, $text)) !== null ? ['ok' => true, 'value' => $option] : ['ok' => false, 'error' => __('Elige una de las opciones.')],
            default => ['ok' => true, 'value' => mb_substr($text, 0, self::TEXT_MAX)],
        };
    }

    /**
     * Lo que quiere guardar el agente: el valor y las palabras del cliente que lo respaldan. El error va para el modelo.
     *
     * @param  list<string>  $customerTexts  lo que escribió el cliente en el chat
     * @return array{ok: true, value: string|int|float|bool}|array{ok: false, error: string}
     */
    public static function fromCustomer(ContactField $field, string $value, string $quote, array $customerTexts): array
    {
        $value = trim($value);
        $quote = mb_substr(trim($quote), 0, LeadBrief::QUOTE_MAX);
        if ($value === '') {
            return ['ok' => false, 'error' => 'Falta el valor.'];
        }
        // Nunca correos ni teléfonos: en un texto, lo que el limpiador reconoce; en un número, uno de 10 cifras o más (un
        // celular); una fecha, una opción o sí/no ya tienen su formato.
        $pii = match ($field->type) {
            'text' => PiiScrubber::scrub($value) !== $value,
            'number' => strlen((string) preg_replace('/\D/', '', $value)) >= 10,
            default => false,
        };
        if ($pii) {
            return ['ok' => false, 'error' => 'No guardes correos ni teléfonos en los campos.'];
        }
        if ($quote === '' || ! self::said($quote, $customerTexts)) {
            return ['ok' => false, 'error' => 'Esas palabras no están en lo que escribió el cliente: copia sus palabras exactas en quote.'];
        }
        switch ($field->type) {
            case 'number':
                $n = Qualification::numbersIn($value)[0] ?? null;
                if ($n === null) {
                    return ['ok' => false, 'error' => 'Este campo es un número.'];
                }
                if (! in_array(true, array_map(fn (float $q) => abs($q - $n) < 0.0001, Qualification::numbersIn($quote)), true)) {
                    return ['ok' => false, 'error' => 'Ese número no está en lo que escribió el cliente: guarda solo lo que dijo.'];
                }

                return ['ok' => true, 'value' => self::number($n)];
            case 'date':
                $date = self::date($value);

                return $date !== null ? ['ok' => true, 'value' => $date] : ['ok' => false, 'error' => 'La fecha va como AAAA-MM-DD.'];
            case 'bool':
                $bool = self::bool($value);

                return $bool !== null ? ['ok' => true, 'value' => $bool] : ['ok' => false, 'error' => 'Este campo es sí o no: usa «sí» o «no».'];
            case 'enum':
                $option = self::option($field, $value);

                return $option !== null ? ['ok' => true, 'value' => $option]
                    : ['ok' => false, 'error' => 'Ese valor no es una de las opciones: '.implode(', ', $field->optionList()).'.'];
            default:
                $text = mb_substr($value, 0, self::TEXT_MAX);
                if (LeadBrief::ground($text, $quote, $customerTexts) === null) {
                    return ['ok' => false, 'error' => 'Ese valor no está en lo que escribió el cliente: guarda sus palabras, sin deducir.'];
                }

                return ['ok' => true, 'value' => $text];
        }
    }

    /** ¿El agente puede escribir este campo? Si está vacío o si lo que hay es lo último que guardó él. */
    public static function aiMayWrite(Contact $contact, string $key): bool
    {
        $current = ((array) ($contact->custom_attributes ?? []))[$key] ?? null;
        if ($current === null || $current === '') {
            return true;
        }
        $mine = ((array) ($contact->ai_attributes ?? []))[$key] ?? null;

        return is_array($mine) && array_key_exists('v', $mine) && self::same($mine['v'], $current);
    }

    /**
     * Guarda lo que llenó el agente (con el contacto bloqueado). Devuelve `saved`, `same` (ya tenía ese valor) o `kept`
     * (hay un valor que no es suyo: no lo toca).
     */
    public static function writeByAi(Contact $contact, string $key, string|int|float|bool $value, ?string $conversation): string
    {
        return DB::transaction(function () use ($contact, $key, $value, $conversation): string {
            $fresh = Contact::query()->whereKey($contact->id)->lockForUpdate()->first();
            if ($fresh === null) {
                return 'kept';
            }
            $attributes = (array) ($fresh->custom_attributes ?? []);
            if (array_key_exists($key, $attributes) && self::same($attributes[$key], $value)) {
                return 'same';
            }
            if (! self::aiMayWrite($fresh, $key)) {
                return 'kept';
            }
            $attributes[$key] = $value;
            $mine = (array) ($fresh->ai_attributes ?? []);
            $mine[$key] = array_filter(['v' => $value, 'at' => CarbonImmutable::now()->toIso8601String(), 'c' => $conversation], fn ($v) => $v !== null);
            $fresh->forceFill(['custom_attributes' => $attributes, 'ai_attributes' => $mine])->save();
            $contact->setRawAttributes($fresh->getAttributes(), true);

            return 'saved';
        });
    }

    /**
     * Los campos cuyo valor de hoy es el que guardó el agente (el perfil los marca «Lo llenó la IA»).
     *
     * @return array<string, array{at: string|null, conversation: string|null}>
     */
    public static function aiFilled(Contact $contact): array
    {
        $attributes = (array) ($contact->custom_attributes ?? []);
        $out = [];
        foreach ((array) ($contact->ai_attributes ?? []) as $key => $mine) {
            // Las claves de los campos empiezan por letra (`ContactField::KEY`): una clave numérica no es de un campo.
            if (is_string($key) && is_array($mine) && array_key_exists('v', $mine) && array_key_exists($key, $attributes) && self::same($mine['v'], $attributes[$key])) {
                $out[$key] = ['at' => is_string($mine['at'] ?? null) ? $mine['at'] : null, 'conversation' => is_string($mine['c'] ?? null) ? $mine['c'] : null];
            }
        }

        return $out;
    }

    /** El valor como texto para leerlo (perfil, agente): sí/no, fecha y número tal cual. */
    public static function display(mixed $value): string
    {
        return match (true) {
            $value === true => (string) __('Sí'),
            $value === false => (string) __('No'),
            is_scalar($value) => (string) $value,
            default => '',
        };
    }

    /** @param list<string> $customerTexts */
    private static function said(string $quote, array $customerTexts): bool
    {
        foreach ($customerTexts as $text) {
            if (LeadBrief::containsWords($text, $quote)) {
                return true;
            }
        }

        return false;
    }

    private static function same(mixed $a, mixed $b): bool
    {
        return is_scalar($a) && is_scalar($b) && mb_strtolower(trim((string) $a)) === mb_strtolower(trim((string) $b));
    }

    private static function number(float $n): int|float
    {
        return abs($n - round($n)) < 0.0000001 && abs($n) < PHP_INT_MAX ? (int) round($n) : round($n, 4);
    }

    private static function date(string $text): ?string
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', trim($text));
        if ($date === false || $date->format('Y-m-d') !== trim($text)) {
            return null;
        }
        $year = (int) $date->format('Y');

        return $year >= 1900 && $year <= (int) date('Y') + 10 ? $date->format('Y-m-d') : null;
    }

    private static function bool(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        $v = LeadBrief::normalize(is_scalar($value) ? (string) $value : '');

        return match ($v) {
            'si', 'yes', 'true', '1', 'verdadero' => true,
            'no', 'false', '0', 'falso' => false,
            default => null,
        };
    }

    private static function option(ContactField $field, string $value): ?string
    {
        $norm = LeadBrief::normalize($value);
        foreach ($field->optionList() as $option) {
            if (LeadBrief::normalize($option) === $norm) {
                return $option;
            }
        }

        return null;
    }
}
