<?php

declare(strict_types=1);

namespace App\Domain\ImaginaProposals\Http\Public;

use App\Domain\ImaginaProposals\Actions\ApplyProposalEvent;
use App\Domain\ImaginaProposals\Models\ProposalConnection;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Http\WebhookGuard;
use App\Support\Ids\PrefixedId;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Los avisos de Imagina Proposals (`POST /webhooks/imagina-proposals/{prc_…}`, 0.80.0). Proposals firma el cuerpo crudo
 * (`X-Imp-Signature: sha256=HMAC-SHA256(secreto, cuerpo)`) y espera un 2xx en menos de 4 segundos; una firma mala, o una
 * conexión todavía sin secreto, responde 401. Cada aviso cuenta una vez: `event_id` va en el cuerpo firmado y es el mismo
 * en los reintentos.
 */
final class ProposalWebhookController
{
    public function __invoke(Request $request, string $connection, ApplyProposalEvent $apply): Response
    {
        $id = PrefixedId::decode(ProposalConnection::ID_PREFIX, $connection);
        $model = $id !== null ? ProposalConnection::withoutWorkspaceScope()->find($id) : null;
        if ($model === null) {
            return response('', 410);
        }
        $raw = $request->getContent();
        $signature = strtolower(trim((string) $request->header('X-Imp-Signature')));
        if (! $model->isReady() || ! hash_equals('sha256='.hash_hmac('sha256', $raw, (string) $model->secret), $signature)) {
            return WebhookGuard::reject($request, 'imagina_proposals', 401);
        }
        if (($limited = WebhookGuard::overAccount($request, 'imagina_proposals', (string) $model->id)) !== null) {
            return $limited;
        }
        $body = json_decode($raw, true);
        if (! is_array($body)) {
            return response('', 400);
        }
        $eventId = is_string($body['event_id'] ?? null) && $body['event_id'] !== '' ? $body['event_id'] : hash('sha256', $raw);
        $seen = RedisKey::for($model->workspace_id, 'proposals:wh:'.sha1($eventId));
        if (! Cache::add($seen, 1, now()->addDays(2))) {
            return response('', 200);
        }
        try {
            $event = (string) ($body['event'] ?? '');
            $workspace = Workspace::query()->find($model->workspace_id);
            $result = $event === 'webhook.test' ? 'test' : ($workspace !== null
                ? app(CurrentWorkspace::class)->run($workspace, fn (): ?string => $apply->handle($workspace, $model, $event, is_array($body['data'] ?? null) ? $body['data'] : []))
                : null);
            if ($result !== null) {
                $model->forceFill(['last_event_at' => now(), 'last_result' => $result])->save();
            }
        } catch (Throwable $e) {
            Cache::forget($seen);

            throw $e;
        }

        return response('', 200);
    }
}
