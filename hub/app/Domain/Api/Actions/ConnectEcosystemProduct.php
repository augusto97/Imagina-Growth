<?php

declare(strict_types=1);

namespace App\Domain\Api\Actions;

use App\Domain\Api\Models\ApiClient;
use App\Domain\Api\Support\EcosystemPresets;
use App\Domain\Webhooks\Actions\SaveWebhookSubscription;
use App\Domain\Webhooks\Models\WebhookSubscription;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Conecta un producto de Imagina (M19, docs/api-publica.md §8): el token con los alcances del producto y, si tiene
 * eventos y llegó la URL, el webhook con su secreto. Lo usan «Conectar a mano» del panel (`via = manual`) y el canje del
 * código de la autorización (`via = authorization`, §8.1). Corre dentro del espacio de trabajo actual.
 *
 * `disconnect()` revoca los tokens del producto y borra sus webhooks.
 */
final class ConnectEcosystemProduct
{
    public const VIA_MANUAL = 'manual';

    public const VIA_AUTHORIZATION = 'authorization';

    public function __construct(
        private readonly IssueApiToken $issue,
        private readonly SaveWebhookSubscription $webhooks,
        private readonly RecordAuditLog $audit,
    ) {}

    /**
     * Con `lenientWebhook`, una URL de webhook que no sirve no detiene la conexión: el token sale igual y el motivo va
     * en `webhook_error` (el canje no puede devolver el código para que lo intenten otra vez).
     *
     * @return array{client: ApiClient, token: string, webhook: WebhookSubscription|null, secret: string|null, webhook_error: string|null}
     */
    public function handle(string $workspaceId, string $preset, ?string $userId, ?string $webhookUrl, string $via, bool $lenientWebhook = false): array
    {
        $config = EcosystemPresets::ALL[$preset] ?? throw new InvalidArgumentException('preset');

        // Una sola transacción: si el webhook no sirve (a mano), tampoco queda el token.
        return DB::transaction(function () use ($workspaceId, $preset, $config, $userId, $webhookUrl, $via, $lenientWebhook): array {
            [$client, $plain] = $this->issue->handle($workspaceId, $config['name'], 'token', $config['scopes'], $userId, $preset);
            $webhook = null;
            $secret = null;
            $problem = null;
            if ($config['events'] !== [] && $webhookUrl !== null && $webhookUrl !== '') {
                try {
                    [$webhook, $secret] = $this->webhooks->handle($workspaceId, null, [
                        'name' => $config['name'], 'url' => $webhookUrl, 'events' => $config['events'],
                        'include_pii' => $config['include_pii'], 'preset' => $preset,
                    ], $userId, 'user');
                } catch (ValidationException $e) {
                    if (! $lenientWebhook) {
                        throw $e;
                    }
                    $problem = (string) (collect($e->errors())->flatten()->first() ?? __('La URL del webhook no sirve.'));
                }
            }
            $this->audit->handle('integration.ecosystem_connected', $client, ['preset' => $preset, 'via' => $via, 'webhook' => $webhook !== null], $workspaceId);

            return ['client' => $client, 'token' => $plain, 'webhook' => $webhook, 'secret' => $secret, 'webhook_error' => $problem];
        });
    }

    /** Revoca los tokens activos del producto y borra sus webhooks. Devuelve cuántos tokens revocó. */
    public function disconnect(string $workspaceId, string $preset): int
    {
        $clients = ApiClient::query()->whereNull('revoked_at')->where('preset', $preset)->get();
        foreach ($clients as $client) {
            $this->issue->revoke($client);
        }
        $hooks = WebhookSubscription::query()->where('preset', $preset)->get();
        foreach ($hooks as $hook) {
            $this->webhooks->delete($hook, 'user');
        }
        if ($clients->isNotEmpty() || $hooks->isNotEmpty()) {
            $this->audit->handle('integration.ecosystem_disconnected', $clients->first() ?? $hooks->first(), ['preset' => $preset, 'count' => $clients->count()], $workspaceId);
        }

        return $clients->count();
    }
}
