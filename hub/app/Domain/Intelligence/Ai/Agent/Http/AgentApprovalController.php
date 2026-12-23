<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Http;

use App\Domain\Inbox\Http\InboxController;
use App\Domain\Inbox\Premium\InboxAccess;
use App\Domain\Inbox\Support\NotYet;
use App\Domain\Intelligence\Ai\Agent\Actions\ResolveAgentReview;
use App\Domain\Intelligence\Ai\Agent\Support\ReviewConflict;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * La tarjeta «La IA espera tu aprobación» del chat (0.22.0, docs/diseno/acciones-revisor.md §3.3 y §3.4): aprobar (con el
 * texto cambiado o no), descartar y «Preparar otra respuesta». Con los permisos del chat (`InboxAccess`: quien puede
 * responderlo puede aprobarlo). Lo que ya se resolvió (otra persona o el vencimiento) responde 409.
 */
final class AgentApprovalController
{
    public function __construct(private readonly InboxAccess $access) {}

    /** POST inbox/conversations/{id}/ai-review/approve {text?} */
    public function approve(Request $request, string $conversation, ResolveAgentReview $resolve): JsonResponse
    {
        $c = $this->access->find($request, $conversation);
        $data = $request->validate(['text' => ['sometimes', 'nullable', 'string']]); // cuánto cabe lo dice `SendInboxMessage` (0.85.0)
        try {
            $result = $resolve->approve($c, InboxAccess::userId($request), isset($data['text']) ? (string) $data['text'] : null);
        } catch (ReviewConflict) {
            return self::conflict();
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $rest = isset($result['rest']) ? ['rest' => $result['rest']] : []; // salió una parte: esto faltó (0.85.0)

        return match ($result['status']) {
            // No se envió: el cliente escribió después y la respuesta no cambió (la tarjeta ofrece «Preparar otra respuesta»).
            ResolveAgentReview::STALE => response()->json(['stale' => true]),
            DispatchResult::QUEUED, DispatchResult::DUPLICATE => response()->json(['ok' => true]),
            DispatchResult::DEFERRED => response()->json(['message' => NotYet::message(app(CurrentWorkspace::class)->get(), $result['reason'], $result['until']), 'until' => $result['until']] + $rest, 409),
            default => response()->json(['message' => InboxController::denied((string) $result['reason'], ChannelAccount::query()->find($c->channel_account_id)?->channel), 'reason' => $result['reason']] + $rest, 422),
        };
    }

    /** POST inbox/conversations/{id}/ai-review/discard */
    public function discard(Request $request, string $conversation, ResolveAgentReview $resolve): JsonResponse
    {
        $c = $this->access->find($request, $conversation);
        try {
            $resolve->discard($c, InboxAccess::userId($request));
        } catch (ReviewConflict) {
            return self::conflict();
        }

        return response()->json(['ok' => true]);
    }

    /** POST inbox/conversations/{id}/ai-review/regenerate: otra respuesta sobre el último mensaje del cliente. */
    public function regenerate(Request $request, string $conversation, ResolveAgentReview $resolve): JsonResponse
    {
        $c = $this->access->find($request, $conversation);
        try {
            $resolve->regenerate($c, InboxAccess::userId($request));
        } catch (ReviewConflict) {
            return self::conflict();
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // La revisión nueva (o el traspaso, si la IA decidió pasar el chat) la vuelve a pedir la SPA con el chat.
        return response()->json(['ok' => true]);
    }

    private static function conflict(): JsonResponse
    {
        return response()->json(['message' => __('Esta respuesta ya se resolvió: otra persona la atendió o venció.'), 'error' => 'resolved'], 409);
    }
}
