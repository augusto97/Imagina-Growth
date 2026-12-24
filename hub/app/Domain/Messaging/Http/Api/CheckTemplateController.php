<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Api;

use App\Domain\Messaging\Channels\Drivers\MetaCloudDriver;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\WebChat\Verify\CheckSetup;
use App\Domain\Messaging\WebChat\Verify\CheckTemplate;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Support\Tenancy\CurrentWorkspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * POST wa-templates/check-code {account?} (0.90.0, docs/diseno/conexiones-abiertas.md §6): crea en Meta el mensaje con el que sale el
 * código para comprobar quién es en el chat de la web. El texto lo pone Meta y cada código cuesta: solo con el clic de quien administra lo
 * que se envía. Si ya está en revisión o aprobado no se repite; si Meta lo rechazó, se manda otra vez.
 */
final class CheckTemplateController
{
    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    public function __invoke(Request $request, MetaCloudDriver $meta, CheckSetup $setup): JsonResponse
    {
        Gate::authorize('ws.manageMarketing');
        $data = $request->validate(['account' => ['nullable', 'string', 'max:40']]);
        $workspace = $this->current->get();
        $account = isset($data['account']) ? (ChannelAccount::findByPublicId((string) $data['account']) ?? abort(404)) : (CheckTemplate::numbers($workspace)[0] ?? null);
        abort_unless($account !== null && $account->provider === 'meta_cloud' && $account->isConnected(), 422, __('Para mandar códigos por WhatsApp conecta primero un número oficial.'));
        $before = CheckTemplate::state($account);
        try {
            $template = CheckTemplate::create($account, $meta);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['template' => __('Meta no recibió el mensaje: :msg', ['msg' => $e->getMessage()])]);
        }
        if ($template->wasRecentlyCreated || in_array($before['state'], ['rejected', 'paused'], true)) {
            $this->audit->handle('wa_template.submitted', $template, ['name' => $template->name, 'category' => $template->category], $template->workspace_id);
        }

        return response()->json(['data' => $setup->whatsapp($workspace)], $template->wasRecentlyCreated ? 201 : 200);
    }
}
