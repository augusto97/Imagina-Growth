<?php

declare(strict_types=1);

namespace App\Domain\AgentApps\Support;

use App\Domain\AgentApps\Jobs\CheckAgentApp;
use App\Domain\AgentApps\Mcp\AppClient;
use App\Domain\AgentApps\Mcp\AppError;
use App\Domain\AgentApps\Mcp\Deadline;
use App\Domain\AgentApps\Mcp\ToolList;
use App\Domain\AgentApps\Models\AgentApp;
use Illuminate\Support\Facades\Cache;

/**
 * Leer qué sabe hacer una app conectada (0.90.0, docs/diseno/conexiones-abiertas.md §4.1): al conectarla, una vez al día, cuando algo falla y con
 * «Revisar ahora». Nunca en cada respuesta del agente. Lo que se encontró lo anota `AppState`.
 */
final class AppCheck
{
    /** Después de una falla se revisa una vez en estos segundos, aunque fallen muchos chats juntos. */
    private const SOON_SECONDS = 60;

    /** Contestó que no con esos datos: puede ser que la herramienta cambió. No hace falta mirarlo cada vez. */
    private const DOUBT_SECONDS = 600;

    public function __construct(private readonly AppState $state) {}

    /** Ya. Devuelve si contestó. Si otro la está revisando en este momento, no se le pregunta dos veces. */
    public function now(AgentApp $app, ?Deadline $deadline = null, bool $sure = false, ?string $userId = null): bool
    {
        $lock = Cache::lock('igr-apps:check:'.$app->id, 60);
        if (! $lock->get()) {
            return $app->status === 'on';
        }
        try {
            $fresh = AgentApp::query()->where('workspace_id', $app->workspace_id)->find($app->id);
            if ($fresh === null) {
                return false; // la desconectaron
            }
            $app->setRawAttributes($fresh->getAttributes(), true);
            $deadline ??= Deadline::in(AppClient::seconds());
            try {
                /** @var array{ToolList, string|null} $answer */
                $answer = AppConnection::use($app, $deadline, fn (AppClient $client): array => [$client->tools(), $client->protocol()]);
            } catch (AppError $e) {
                $answer = $e;
            }
            $now = AgentApp::query()->where('workspace_id', $app->workspace_id)->find($app->id);
            if ($now === null || $now->secrets !== $app->secrets) {
                return $now?->status === 'on'; // la desconectaron, volvieron a entrar o le cambiaron la clave mientras tanto: esto era con lo de antes
            }
            if ($answer instanceof AppError) {
                $this->state->failed($app, $answer, $sure);

                return false;
            }
            $this->state->listed($app, $answer[0], $answer[1], $userId);

            return true;
        } finally {
            $lock->release();
        }
    }

    /** Acaba de fallar al usarla: se revisa en la cola, sin hacer esperar al chat. */
    public function soon(AgentApp $app, bool $sure = true): void
    {
        if (Cache::add('igr-apps:soon:'.$app->id, true, $sure ? self::SOON_SECONDS : self::DOUBT_SECONDS)) {
            CheckAgentApp::dispatch($app->workspace_id, $app->id, $sure);
        }
    }
}
