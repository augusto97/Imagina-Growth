<?php

declare(strict_types=1);

namespace App\Domain\Consent\Http;

use App\Domain\Consent\Actions\UpdateSendingRules;
use App\Domain\Consent\Queries\SendingRules;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Reglas de envío a la vista y ajustables (0.34.0, revisión de módulos M10; cumplimiento.md §4). */
final class SendingRulesController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly SendingRules $rules) {}

    /** GET /api/w/{workspace}/consent/sending-rules */
    public function show(): JsonResponse
    {
        Gate::authorize('ws.viewWorkspace');

        return response()->json($this->rules->handle($this->current->get()));
    }

    /** PUT /api/w/{workspace}/consent/sending-rules {marketing_per_week, one_channel_per_week, skip_complaints, pause_active_chat} */
    public function update(Request $request, UpdateSendingRules $update): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $data = $request->validate([
            'marketing_per_week' => ['sometimes', 'integer', 'min:1', 'max:'.SendingRules::MAX_PER_WEEK],
            'one_channel_per_week' => ['sometimes', 'boolean'],
            'skip_complaints' => ['sometimes', 'boolean'],
            'pause_active_chat' => ['sometimes', 'boolean'],
        ], [
            'marketing_per_week.max' => __('Más de :max por semana no se puede: la ley permite uno al día por persona y nunca los domingos.', ['max' => SendingRules::MAX_PER_WEEK]),
            'marketing_per_week.min' => __('Al menos uno por semana: para no escribir nada, apaga las campañas y automatizaciones.'),
        ]);
        $workspace = $this->current->get();
        $update->handle($workspace, $data, $request->user()?->getAuthIdentifier());

        return response()->json($this->rules->handle($workspace->refresh()));
    }
}
