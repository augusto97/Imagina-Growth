<?php

declare(strict_types=1);

namespace App\Domain\Contacts\Support;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactRelationshipType;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Qué es cada contacto para el negocio (lote 0.4.2, modulos.md M03) y qué significa. **El único lugar que decide**:
 *
 * - Sin definir (null) o cliente (`customer`): todo como siempre.
 * - Familia o amigos (`personal`), equipo (`team`) o proveedor (`supplier`): no cuentan como negocio, no reciben
 *   marketing (SendPolicy `not_customer`; lo transaccional sí), la IA no les responde ni sugiere y no se asignan solos
 *   ni avisan al equipo.
 * - **Tipos propios** del espacio de trabajo (0.11.0, `ContactRelationshipType`, `key` = `c_…`): cada uno decide sus
 *   cuatro opciones (`FLAGS`): `business` (leads desde los chats, métricas, la bandeja normal en vez de «No son
 *   clientes»), `marketing`, `ai` (la IA responde, sugiere y retoma) y `alerts` (asignación automática y avisos).
 *
 * Lo que la persona hace a propósito (llenar un formulario, pedir una cotización, agendar una cita, un lead de anuncio)
 * sigue creando su lead aunque no sea del negocio: lo pidió ella. Solo los leads que el sistema deduce de un chat
 * respetan la relación. Los tipos propios se leen del espacio de trabajo actual (caché de 10 minutos, renovada al
 * guardarlos); una clave que ya no existe cuenta como sin definir.
 */
final class ContactRelationship
{
    public const CUSTOMER = 'customer';

    public const PERSONAL = 'personal';

    public const TEAM = 'team';

    public const SUPPLIER = 'supplier';

    /** Los de fábrica, en el orden del menú. */
    public const VALUES = [self::CUSTOMER, self::PERSONAL, self::TEAM, self::SUPPLIER];

    /** Los de fábrica que no son clientes: familia y amigos, equipo y proveedores. */
    public const NON_BUSINESS = [self::PERSONAL, self::TEAM, self::SUPPLIER];

    /** Lo que decide cada tipo. */
    public const FLAGS = ['business', 'marketing', 'ai', 'alerts'];

    /** El prefijo de la clave de un tipo propio. */
    public const CUSTOM_PREFIX = 'c_';

    private const ALL_ON = ['business' => true, 'marketing' => true, 'ai' => true, 'alerts' => true];

    private const ALL_OFF = ['business' => false, 'marketing' => false, 'ai' => false, 'alerts' => false];

    /**
     * Las cuatro opciones de una relación (de fábrica o propia del espacio de trabajo actual).
     *
     * @return array{business: bool, marketing: bool, ai: bool, alerts: bool}
     */
    public static function flags(?string $relationship): array
    {
        if ($relationship === null || $relationship === self::CUSTOMER) {
            return self::ALL_ON;
        }
        if (in_array($relationship, self::NON_BUSINESS, true)) {
            return self::ALL_OFF;
        }

        return self::custom()[$relationship]['flags'] ?? self::ALL_ON;
    }

    public static function isBusiness(?string $relationship): bool
    {
        return self::flags($relationship)['business'];
    }

    public static function allowsMarketing(?string $relationship): bool
    {
        return self::flags($relationship)['marketing'];
    }

    public static function aiReplies(?string $relationship): bool
    {
        return self::flags($relationship)['ai'];
    }

    public static function alerts(?string $relationship): bool
    {
        return self::flags($relationship)['alerts'];
    }

    public static function contactIsBusiness(?Contact $contact): bool
    {
        return self::isBusiness(self::of($contact));
    }

    public static function contactAllowsMarketing(?Contact $contact): bool
    {
        return self::allowsMarketing(self::of($contact));
    }

    public static function contactAiReplies(?Contact $contact): bool
    {
        return self::aiReplies(self::of($contact));
    }

    /** @return array{business: bool, marketing: bool, ai: bool, alerts: bool} */
    public static function contactFlags(?Contact $contact): array
    {
        return self::flags(self::of($contact));
    }

    /** ¿Es un valor que se puede guardar en este espacio de trabajo (de fábrica o un tipo propio que existe)? */
    public static function valid(string $relationship): bool
    {
        return in_array($relationship, self::VALUES, true) || isset(self::custom()[$relationship]);
    }

    /**
     * Todas las claves válidas en este espacio de trabajo (para validar).
     *
     * @return list<string>
     */
    public static function keys(): array
    {
        return [...self::VALUES, ...array_keys(self::custom())];
    }

    /**
     * Las claves que tienen apagada una opción (de fábrica y propias).
     *
     * @return list<string>
     */
    public static function keysWithout(string $flag): array
    {
        $keys = self::NON_BUSINESS;
        foreach (self::custom() as $key => $type) {
            if (! ($type['flags'][$flag] ?? true)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * Los IDs de los contactos que no son clientes (subconsulta con el alcance del espacio de trabajo actual).
     *
     * @return Builder<Contact>
     */
    public static function nonBusinessIds(): Builder
    {
        return self::idsWithout('business');
    }

    /**
     * Los IDs de los contactos con una opción apagada (p. ej. `ai`: a quienes la IA no les responde).
     *
     * @return Builder<Contact>
     */
    public static function idsWithout(string $flag): Builder
    {
        return Contact::query()->whereIn('relationship', self::keysWithout($flag))->select('id');
    }

    /**
     * Deja en la consulta solo lo de contactos comerciales (o sin contacto), por la columna `contact_id`.
     *
     * @template TQuery of Builder<*>|QueryBuilder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function onlyBusiness(Builder|QueryBuilder $query, string $column = 'contact_id'): Builder|QueryBuilder
    {
        $query->where(function ($q) use ($column): void {
            $q->whereNull($column)->orWhereNotIn($column, self::nonBusinessIds());
        });

        return $query;
    }

    /**
     * Filtra por «¿Quién es?» (0.32.0, K13: el filtro de Personas y el atributo `relationship` de los grupos). «Cliente»
     * es no tener tipo, `customer` o una clave que ya no existe (como `flags()`); los demás, su clave. Con `$not`, lo
     * contrario (sin perder a quien no tiene tipo). Usa los tipos propios del espacio de trabajo actual.
     *
     * @template TQuery of Builder<*>|QueryBuilder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function whereIs(Builder|QueryBuilder $query, string $column, string $key, bool $not = false): Builder|QueryBuilder
    {
        if ($key === self::CUSTOMER) {
            $others = array_values(array_diff(self::keys(), [self::CUSTOMER]));
            $not
                ? $query->whereIn($column, $others)
                : $query->where(fn ($q) => $q->whereNull($column)->orWhereNotIn($column, $others));

            return $query;
        }
        $not
            ? $query->where(fn ($q) => $q->whereNull($column)->orWhere($column, '<>', $key))
            : $query->where($column, $key);

        return $query;
    }

    /**
     * Los tipos propios del espacio de trabajo actual, por clave.
     *
     * @return array<string, array{name: string, icon: string, flags: array{business: bool, marketing: bool, ai: bool, alerts: bool}}>
     */
    public static function custom(): array
    {
        $workspaceId = self::workspaceId();
        if ($workspaceId === null) {
            return [];
        }

        return Cache::remember(self::cacheKey($workspaceId), 600, function (): array {
            $out = [];
            foreach (ContactRelationshipType::query()->orderBy('position')->orderBy('created_at')->get() as $type) {
                $out[$type->key] = ['name' => $type->name, 'icon' => $type->icon, 'flags' => [
                    'business' => $type->is_business, 'marketing' => $type->marketing, 'ai' => $type->ai_replies, 'alerts' => $type->alerts,
                ]];
            }

            return $out;
        });
    }

    /** Se olvida la caché al guardar o borrar un tipo propio. */
    public static function forget(string $workspaceId): void
    {
        Cache::forget(self::cacheKey($workspaceId));
    }

    private static function cacheKey(string $workspaceId): string
    {
        return 'ws:'.$workspaceId.':relationship-types';
    }

    private static function of(?Contact $contact): ?string
    {
        $relationship = $contact?->getAttribute('relationship');

        return is_string($relationship) ? $relationship : null;
    }

    private static function workspaceId(): ?string
    {
        try {
            $current = app(CurrentWorkspace::class);

            return $current->has() ? $current->id() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
