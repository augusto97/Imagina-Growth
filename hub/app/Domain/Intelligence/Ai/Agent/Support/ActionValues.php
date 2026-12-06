<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Messaging\Models\Conversation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Los valores de una acción propia (0.22.0): revisa y convierte lo que manda el modelo (o la prueba del estudio) al tipo
 * de cada campo, arma las variables del contacto y la conversación (`contacto.nombre`, `contacto.telefono`,
 * `contacto.correo`, `conversacion.id`: siempre del contacto verificado del chat, nunca de lo que escriba alguien) y
 * revisa que un dato marcado «lo dice el cliente» (`from_customer`) esté en lo que escribió.
 */
final class ActionValues
{
    private const STRING_MAX = 500;

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: array<string, mixed>, 1: array{field: string, message: string, missing: bool}|null}
     */
    public static function coerce(AgentAction $action, array $input): array
    {
        $out = [];
        foreach ($action->fieldList() as $f) {
            $key = $f['key'];
            $raw = $input[$key] ?? null;
            if ($raw === null || (is_string($raw) && trim($raw) === '')) {
                if ($f['required']) {
                    return [$out, ['field' => $key, 'message' => __('Falta «:label».', ['label' => $f['label']]), 'missing' => true]];
                }
                $out[$key] = null;

                continue;
            }
            $value = self::typed($f['type'], $raw, $f['options']);
            if ($value === null) {
                return [$out, ['field' => $key, 'message' => __('«:label» no tiene un valor válido.', ['label' => $f['label']]), 'missing' => false]];
            }
            $out[$key] = $value;
        }

        return [$out, null];
    }

    /**
     * El primer campo «lo dice el cliente» cuyo valor no aparece en lo que escribió (sin tildes, signos ni espacios), o null.
     *
     * @param  array<string, mixed>  $values
     * @param  list<string>  $customerTexts
     */
    public static function notFromCustomer(AgentAction $action, array $values, array $customerTexts): ?string
    {
        $said = self::squash(implode(' ', $customerTexts));
        foreach ($action->fieldList() as $f) {
            if (! $f['from_customer'] || ($values[$f['key']] ?? null) === null) {
                continue;
            }
            $value = self::squash(ActionTemplate::scalar($values[$f['key']]));
            if ($value === '' || ! str_contains($said, $value)) {
                return $f['key'];
            }
        }

        return null;
    }

    /**
     * Los valores con las variables del contacto y la conversación del chat.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function context(array $values, ?Contact $contact, ?Conversation $conversation): array
    {
        $name = $contact !== null ? trim(((string) $contact->first_name).' '.((string) $contact->last_name)) : '';

        return $values + [
            'contacto.nombre' => $name,
            'contacto.telefono' => (string) ($contact->phone ?? ''),
            'contacto.correo' => (string) ($contact->email ?? ''),
            'conversacion.id' => $conversation?->publicId() ?? '',
        ];
    }

    /**
     * Para la prueba del estudio y «Pruébalo»: variables de ejemplo en lugar de las de un cliente.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function sampleContext(array $values): array
    {
        return $values + [
            'contacto.nombre' => __('Cliente de prueba'),
            'contacto.telefono' => '+573000000000',
            'contacto.correo' => 'cliente@ejemplo.com',
            'conversacion.id' => 'cnv_prueba',
        ];
    }

    /** @param  list<string>  $options */
    private static function typed(string $type, mixed $raw, array $options): mixed
    {
        return match ($type) {
            'integer' => is_int($raw) ? $raw : (is_string($raw) && preg_match('/^-?\d{1,15}$/', trim($raw)) === 1 ? (int) trim($raw)
                : (is_float($raw) && floor($raw) === $raw ? (int) $raw : null)),
            'number' => is_int($raw) || is_float($raw) ? $raw : (is_string($raw) && is_numeric(trim($raw)) ? (float) trim($raw) : null),
            'boolean' => is_bool($raw) ? $raw : (in_array($raw, ['true', '1', 1, 'si', 'sí'], true) ? true : (in_array($raw, ['false', '0', 0, 'no'], true) ? false : null)),
            'date' => self::date($raw),
            'enum' => is_scalar($raw) && in_array((string) $raw, $options, true) ? (string) $raw : null,
            default => is_scalar($raw) ? mb_substr(trim((string) $raw), 0, self::STRING_MAX) : null,
        };
    }

    private static function date(mixed $raw): ?string
    {
        if (! is_string($raw) || preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($raw)) !== 1) {
            return null;
        }
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', trim($raw));
        } catch (Throwable) {
            return null;
        }

        return $date !== null && $date->format('Y-m-d') === trim($raw) ? trim($raw) : null;
    }

    private static function squash(string $text): string
    {
        return (string) preg_replace('/[^a-z0-9]+/', '', strtolower(Str::ascii($text)));
    }
}
