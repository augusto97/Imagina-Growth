<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Api;

use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\OtherAssistant\OtherAssistant;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * «No avisarme más» de otro asistente en un número (0.87.0, `OtherAssistant`): hay negocios que reparten los chats a propósito.
 * Apaga el correo, el aviso y lo que sale en Inicio y Conexiones; la tarjeta del número y el chat lo siguen diciendo.
 */
final class OtherAssistantController
{
    public function __construct(private readonly RecordAuditLog $audit) {}

    /** POST /api/w/{ws}/channels/{id}/other-assistant {quiet} */
    public function __invoke(Request $request, string $channel): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $account = ChannelAccount::findByPublicId($channel) ?? abort(404);
        $quiet = $request->validate(['quiet' => ['required', 'boolean']])['quiet'];
        abort_if(OtherAssistant::present($account) === null, 422, __('Los chats de este número ya llegan aquí.'));
        $account->forceFill(['other_assistant' => ['quiet' => (bool) $quiet] + ($account->other_assistant ?? [])])->save();
        $this->audit->handle('channel.other_assistant_alerts', $account, ['quiet' => (bool) $quiet], $account->workspace_id);

        return response()->json(['data' => ChannelAccountPresenter::present($account)]);
    }
}
