<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Support;

use App\Domain\Inbox\Http\InboxController;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;

/**
 * Lo que responde el panel a un envío del chat: salió, no por ahora (con el motivo, desde cuándo y esa hora para programarlo) o no,
 * con el motivo en palabras. Lo mismo si salió al hacer clic o unos segundos después (0.88.0, `HeldSends`).
 */
final class SentAnswer
{
    /**
     * @param  array{status: string, until: string|null, reason: string|null, ...}  $result
     * @return array{0: array<string, mixed>, 1: int} el cuerpo y el código de la respuesta
     */
    public static function of(Workspace $workspace, Conversation $c, array $result): array
    {
        return match ($result['status']) {
            DispatchResult::QUEUED => [$result, 201],
            DispatchResult::DUPLICATE => [$result, 200],
            DispatchResult::DEFERRED => [$result + ['message' => NotYet::message($workspace, $result['reason'], $result['until']), 'until_local' => NotYet::at($workspace, $result['until'])], 409],
            default => [$result + ['message' => InboxController::denied((string) $result['reason'], ChannelAccount::query()->find($c->channel_account_id)?->channel)], 422],
        };
    }
}
