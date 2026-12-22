<?php

declare(strict_types=1);

namespace App\Domain\Measurement\Http\Controllers;

use App\Domain\Measurement\AdChats\ChatConversions;
use App\Domain\Measurement\Queries\ChatConversionsStatus;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Los avisos a Meta de los chats de anuncios de WhatsApp (0.75.0): su estado y su interruptor en Medición. */
final class ChatConversionsController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly ChatConversionsStatus $status) {}

    /** GET /api/w/{ws}/measurement/whatsapp-ads */
    public function show(): JsonResponse
    {
        Gate::authorize('ws.viewDashboards');

        return response()->json($this->status->handle($this->current->get()));
    }

    /** PUT /api/w/{ws}/measurement/whatsapp-ads {enabled} */
    public function update(Request $request, RecordAuditLog $audit): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $enabled = (bool) $request->validate(['enabled' => ['required', 'boolean']])['enabled'];
        $workspace = DB::transaction(function () use ($enabled): Workspace {
            $workspace = Workspace::query()->lockForUpdate()->findOrFail($this->current->id());
            $settings = (array) ($workspace->settings ?? []);
            data_set($settings, ChatConversions::SETTING, $enabled);
            $workspace->forceFill(['settings' => $settings])->save();

            return $workspace;
        });
        $audit->handle('measurement.whatsapp_ads_updated', $workspace, ['enabled' => $enabled], $workspace->id);

        return response()->json($this->status->handle($workspace));
    }
}
