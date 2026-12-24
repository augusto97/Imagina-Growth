<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Actions;

use App\Domain\AgentApps\Login\LoginClient;
use App\Domain\AgentApps\Mcp\AppAccess;
use App\Domain\AgentApps\Mcp\AppClient;
use App\Domain\AgentApps\Mcp\AppError;
use App\Domain\AgentApps\Mcp\Deadline;
use App\Domain\AgentApps\Models\AgentApp;
use App\Domain\Workspaces\Models\Workspace;
use SensitiveParameter;

/** La persona volvió de entrar a su app (0.90.0): se cambia el código por el permiso, se lee lo que sabe hacer y queda conectada. */
final class FinishLogin
{
    public function __construct(private readonly ConnectApp $connect) {}

    /**
     * @param  array<string, mixed>  $payload  lo que guardó `StartLogin`
     *
     * @throws AppError
     */
    public function handle(Workspace $workspace, string $userId, #[SensitiveParameter] array $payload, #[SensitiveParameter] string $code): AgentApp
    {
        $login = (array) ($payload['login'] ?? []);
        $url = (string) ($payload['url'] ?? '');
        $deadline = Deadline::in(AppClient::seconds());
        try {
            $tokens = LoginClient::exchange($login, $code, (string) ($payload['code_verifier'] ?? ''), $deadline);
        } catch (AppError $e) {
            throw $e->reason === 'auth' ? new AppError('login_failed', $e->status) : $e;
        }
        $client = new AppClient(new AppAccess($url, ['Authorization' => 'Bearer '.$tokens['access_token']]), null, Deadline::in(AppClient::seconds()));
        try {
            $list = $client->tools();
        } finally {
            $client->close();
        }
        // Si mientras tanto la desconectaron, queda como una nueva.
        $app = is_string($payload['app'] ?? null) ? AgentApp::query()->where('workspace_id', $workspace->id)->find($payload['app']) : null;

        return $this->connect->keep($workspace, $app, [
            'service' => (string) ($payload['service'] ?? 'other'), 'host' => AppAccess::host($url), 'auth' => 'login',
            'secrets' => ['url' => $url, 'access_token' => $tokens['access_token'], 'refresh_token' => $tokens['refresh_token']] + $login,
            'expires_at' => $tokens['expires_in'] !== null ? now()->addSeconds($tokens['expires_in']) : null,
        ], $list, $client, $userId);
    }
}
