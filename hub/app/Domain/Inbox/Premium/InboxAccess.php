<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Premium;

use App\Domain\Inbox\Queries\InboxQuery;
use App\Domain\Messaging\Models\Conversation;
use App\Support\Ids\PrefixedId;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * La misma puerta de un chat que `InboxController::find` (0.19.0): `ws.useInbox` y, sin `ws.viewAllContacts`, solo
 * los chats asignados a quien pregunta. Lo de otro espacio de trabajo o fuera de su vista es 404.
 */
final class InboxAccess
{
    public function __construct(private readonly InboxQuery $query) {}

    public function find(Request $request, string $publicId): Conversation
    {
        Gate::authorize('ws.useInbox');
        $id = PrefixedId::decode(Conversation::ID_PREFIX, $publicId);
        $c = $id !== null ? $this->query->visible(Conversation::query(), self::userId($request), self::seesAll())->find($id) : null;
        abort_if($c === null, 404);

        return $c;
    }

    /** ¿Todavía le aparece este chat a quien lo pide? Pudo pasárselo a otra persona con lo que acaba de hacer (0.88.0). */
    public function sees(Request $request, Conversation $c): bool
    {
        return $this->query->visible(Conversation::query(), self::userId($request), self::seesAll())->whereKey($c->id)->exists();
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
