<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Console;

use App\Domain\Messaging\Coexistence\BusinessAppMessages;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\MetaPageSubscription;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Console\KeepGoing;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Las páginas de Messenger que ya estaban conectadas se suscriben a lo que envía la página (0.77.0, `message_echoes`), sin que
 * el dueño haga nada: el token que ya tenemos alcanza (`pages_messaging` y `pages_manage_metadata`). Corre cada hora, mira
 * cada página una vez y, si Meta no quiso, vuelve a intentarlo al día siguiente. Instagram no lo necesita: sus avisos llegan
 * con los mensajes. Al conectar una página ya queda suscrita (`MetaPageSubscription::FIELDS`).
 */
final class SubscribePageEchoesCommand extends Command
{
    protected $signature = 'igr:messenger:echoes';

    protected $description = 'Suscribe las páginas de Messenger conectadas a las respuestas del equipo desde Messenger y Meta Business Suite';

    public function handle(CurrentWorkspace $current): int
    {
        $ok = $failed = 0;
        ChannelAccount::withoutWorkspaceScope()->where('provider', 'meta_messenger')->where('status', '!=', 'disconnected')->orderBy('id')
            ->each(fn (ChannelAccount $account): bool => KeepGoing::run('messenger.echoes', function () use ($account, $current, &$ok, &$failed): void {
                $state = is_array($account->config['echoes'] ?? null) ? $account->config['echoes'] : [];
                $tried = is_string($state['tried_at'] ?? null) ? CarbonImmutable::parse($state['tried_at']) : null;
                if (($state['subscribed'] ?? false) === true || ($tried !== null && $tried->greaterThan(now()->subDay()))) {
                    return;
                }
                $page = $account->credential('page_id');
                $token = $account->credential('page_access_token');
                $workspace = Workspace::query()->find($account->workspace_id);
                if ($page === null || $token === null || $workspace === null) {
                    return;
                }
                $result = MetaPageSubscription::ensure($page, $token);
                $done = $result['ok'] && array_diff(MetaPageSubscription::ECHO_FIELDS, $result['fields']) === [];
                $current->run($workspace, fn () => BusinessAppMessages::state($account, 'echoes', fn (): array => ['subscribed' => $done, 'tried_at' => now()->toIso8601String()]));
                if (! $done) {
                    Log::notice('igr.messaging.page_echoes_not_subscribed', ['account' => $account->id, 'error' => $result['error']]);
                }
                $done ? $ok++ : $failed++;
            }, ['workspace' => $account->workspace_id, 'channel' => $account->id]) || true);
        $this->line("Páginas suscritas: {$ok}; Meta no quiso: {$failed}");

        return self::SUCCESS;
    }
}
