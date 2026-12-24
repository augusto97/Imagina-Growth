<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Premium;

use App\Domain\Inbox\Support\ChatAccess;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Ids\PrefixedId;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * **La** puerta de un chat (0.19.0): `ws.useInbox` y la regla de `Support\ChatAccess`. Lo de otro espacio de trabajo o fuera de su vista
 * es 404. Desde la 0.88.0 son dos:
 *
 * - `find`: quien **lleva** el chat. Es la de siempre y la que usa todo endpoint nuevo, salvo que se decida lo contrario. A quien solo
 *   nombraron en él le responde 403 y le dice qué sí puede hacer.
 * - `open`: además, a quien nombraron con «@» en una nota hace menos de 30 días. Solo para leer el chat, dejar notas y responder.
 */
final class InboxAccess
{
    public function find(Request $request, string $publicId): Conversation
    {
        $c = $this->open($request, $publicId);
        abort_unless(ChatAccess::carries($c, self::userId($request), self::seesAll()), 403, self::onlyNamed());

        return $c;
    }

    public function open(Request $request, string $publicId): Conversation
    {
        Gate::authorize('ws.useInbox');
        $id = PrefixedId::decode(Conversation::ID_PREFIX, $publicId);
        $c = $id !== null ? ChatAccess::scope(Conversation::query(), self::userId($request), self::seesAll())->find($id) : null;
        abort_if($c === null, 404);

        return $c;
    }

    /** ¿Todavía le aparece este chat a quien lo pide? Pudo pasárselo a otra persona con lo que acaba de hacer (0.88.0). */
    public function sees(Request $request, Conversation $c): bool
    {
        return ChatAccess::scope(Conversation::query(), self::userId($request), self::seesAll())->whereKey($c->id)->exists();
    }

    /** Lo que se le dice a quien solo nombraron, cuando intenta algo más. */
    public static function onlyNamed(): string
    {
        return (string) __('Te nombraron en este chat: puedes leerlo, dejar notas y responder. Para lo demás, pide que te lo asignen.');
    }

    public static function userId(Request $request): string
    {
        return (string) $request->user()?->getAuthIdentifier();
    }

    public static function seesAll(): bool
    {
        return Gate::allows('ws.viewAllContacts');
    }
}
