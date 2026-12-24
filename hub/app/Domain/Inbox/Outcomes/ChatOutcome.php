<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Outcomes;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Support\ChatActor;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Cómo terminó un chat (0.88.0, docs/diseno/equipo-en-orden.md §4): lo que se escribe en él al cerrarlo (`outcome`, `outcome_at`,
 * `outcome_by`) y lo que devuelve «Deshacer». Lo llama la única puerta de los estados, `UpdateConversation::status`; quien la llama solo
 * le dice con qué resultado.
 *
 * Bloquear a alguien no es terminar de atenderlo, y con la familia, el equipo o un proveedor no hay nada que contar: esos cierres no
 * preguntan, no cuentan en las cifras y dejan el resultado anterior como estaba.
 */
final class ChatOutcome
{
    /** Lo que va en el evento cuando el cambio es un «Deshacer»: volver a cerrado conserva lo que ya decía el chat. */
    public const UNDO = 'undo';

    /** ¿Se le pregunta cómo terminó? */
    public static function asks(Conversation $c): bool
    {
        return ContactRelationship::contactIsBusiness($c->contact_id !== null ? Contact::query()->find($c->contact_id) : null);
    }

    /**
     * Lo que mandó una persona al cerrar, revisado contra la lista del negocio.
     *
     * @throws ValidationException con el error en `outcome`
     */
    public static function chosen(Conversation $c, ?string $key): ?string
    {
        return self::asks($c) ? CloseOutcomes::pick(app(CurrentWorkspace::class)->get(), $key) : null;
    }

    /**
     * Lo mismo al cerrar varios a la vez (`Actions\BulkChats`): uno para todos. Si el negocio lo pide, hace falta cuando alguno de los que se
     * van a cerrar cuenta.
     *
     * @param  list<string>  $ids  los ULID de los elegidos
     *
     * @throws ValidationException con el error en `outcome`
     */
    public static function chosenForMany(array $ids, ?string $key): ?string
    {
        if (($key ?? '') === '' && ! ContactRelationship::onlyBusiness(Conversation::query()->whereIn('id', $ids)->where('status', '!=', 'closed'))->exists()) {
            return null;
        }

        return CloseOutcomes::pick(app(CurrentWorkspace::class)->get(), $key);
    }

    /**
     * Se está cerrando: deja en el chat cómo terminó, cuándo y quién lo cerró (lo guarda quien llama) y devuelve lo que va en el evento,
     * con lo que decía antes para poder deshacerlo. Uno que no está en la lista del negocio queda sin resultado.
     *
     * @param  array<string, string>  $extra  lo que ya lleva el evento
     * @return array<string, mixed>
     */
    public static function close(Conversation $c, ?string $outcome, string $actor, array $extra): array
    {
        if (isset($extra[self::UNDO]) || ($extra['reason'] ?? '') === 'blocked' || ! self::asks($c)) {
            return [];
        }
        $before = ['outcome' => $c->outcome, 'at' => $c->outcome_at?->toIso8601String(), 'by' => $c->outcome_by];
        $map = CloseOutcomes::map(app(CurrentWorkspace::class)->get());
        $outcome = $outcome !== null && isset($map[$outcome]) ? $outcome : null;
        $c->forceFill(['outcome' => $outcome, 'outcome_at' => now(), 'outcome_by' => ChatActor::stored($actor)]);

        return self::named($outcome) + ['outcome_before' => $before];
    }

    /**
     * Deshacer un cierre: el chat vuelve a decir lo de antes (lo guarda quien llama). Un cierre que no contaba no trae `outcome_before`.
     *
     * @param  array<string, mixed>  $close  los datos del evento del cierre
     */
    public static function restore(Conversation $c, array $close): void
    {
        $before = $close['outcome_before'] ?? null;
        if (! is_array($before)) {
            return;
        }
        $c->forceFill([
            'outcome' => is_string($before['outcome'] ?? null) ? $before['outcome'] : null,
            'outcome_at' => is_string($before['at'] ?? null) ? CarbonImmutable::parse($before['at']) : null,
            'outcome_by' => is_string($before['by'] ?? null) ? $before['by'] : null,
        ]);
    }

    /**
     * Para un evento: la clave y el nombre que tenía ese día (si el negocio lo borra o le cambia el nombre, la historia sigue diciendo algo).
     *
     * @return array{outcome?: string, outcome_name?: string}
     */
    public static function named(?string $outcome): array
    {
        return $outcome === null ? [] : ['outcome' => $outcome, 'outcome_name' => CloseOutcomes::map(app(CurrentWorkspace::class)->get())[$outcome]['name'] ?? $outcome];
    }
}
