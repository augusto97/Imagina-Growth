<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Jobs;

use App\Domain\Messaging\Actions\RecoverMissedInbound;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsClient;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsError;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsSetup;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\ChannelFault;
use App\Domain\Messaging\Support\ChannelHealth;
use App\Support\Tenancy\RedisKey;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * ¿El número de Imagina Whats sigue vinculado? (0.77.0) Imagina Whats no avisa cuando el celular se desvincula, así que se le
 * pregunta cada cinco minutos (`igr:imagina-whats:check`): sin esto nadie se entera hasta que falla un envío, y lo que
 * escriben los clientes no llega. Si se cayó queda con problemas y se avisa (`ChannelHealth`); si volvió, se limpia, se enciende
 * el aviso de entrantes si estaba apagado y se trae lo que faltó (`RecoverMissedInbound`). Son tres consultas por vuelta.
 */
final class CheckImaginaWhatsNumber implements ShouldBeUnique, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** `disconnected` puede ser un corte de internet del celular: cuenta a la segunda vuelta seguida. */
    private const DISCONNECTED_CHECKS = 2;

    /** Lo que se arregla con el número conectado: lo demás (créditos, permisos) lo dice el próximo envío. */
    private const SOLVED_BY_CONNECTING = [ChannelFault::PHONE, ChannelFault::BANNED, ChannelFault::OFF, ChannelFault::AUTH];

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 600;

    public function __construct(public string $workspaceIdValue, public string $accountId)
    {
        $this->onQueue('default');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    public function uniqueId(): string
    {
        return RedisKey::for($this->workspaceIdValue, 'iwcheck:'.$this->accountId);
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(ChannelHealth $health, ImaginaWhatsSetup $setup, RecoverMissedInbound $recover): void
    {
        $account = ChannelAccount::query()->find($this->accountId);
        $number = $account?->credential('wa_account_id');
        $client = $account !== null ? ImaginaWhatsClient::for($account) : null;
        if ($account === null || $client === null || $account->provider !== ChannelAccount::IMAGINA_WHATS || ! $account->receives() || $number === null || ! ctype_digit($number)) {
            return;
        }
        try {
            $info = $client->waAccount((int) $number);
        } catch (ImaginaWhatsError $e) {
            $fault = $e->status === 404 ? ChannelFault::PHONE : ChannelFault::fromCode($account->provider, $e->errorCode);
            if ($fault !== null && ChannelFault::certain($fault)) {
                $health->report($account, $fault);
            }

            return; // sin respuesta o con límite: la próxima vuelta
        }
        if (! self::note($account, self::fault($account, $info))) {
            return;
        }
        try {
            $setup->keepWebhookOn($account, $client);
            $recover->handle($account, $client);
        } catch (ImaginaWhatsError $e) {
            Log::info('igr.imagina_whats.check_skipped', ['account' => $account->id, 'code' => $e->errorCode]);
        }
    }

    /**
     * Anota lo que dijo Imagina Whats del número (`fault`) y devuelve si está bien. `$asked`: lo pidió una persona con
     * «Comprobar conexión», así que lo que no depende del número (los créditos) también se vuelve a intentar.
     */
    public static function note(ChannelAccount $account, ?string $fault, bool $asked = false): bool
    {
        $health = app(ChannelHealth::class);
        if ($fault !== null) {
            if ($fault !== '') {
                $health->report($account, $fault);
            }

            return false;
        }
        if (in_array($account->problem, self::SOLVED_BY_CONNECTING, true)) {
            RecoverMissedInbound::cameBack($account);
            $health->recovered($account);
        } elseif ($asked) {
            $health->retry($account);
        }

        return true;
    }

    /**
     * Qué le pasa al número, '' si todavía no se sabe, o null si está bien.
     *
     * @param  array<string, mixed>  $info
     */
    public static function fault(ChannelAccount $account, array $info): ?string
    {
        $key = RedisKey::for($account->workspace_id, 'iw:disconnected:'.$account->id);
        $status = is_string($info['status'] ?? null) ? $info['status'] : '';
        if ($status === 'connected') {
            Cache::forget($key);

            return ($info['is_enabled'] ?? true) === false ? ChannelFault::OFF : null;
        }

        return match ($status) {
            'banned' => ChannelFault::BANNED,
            'logged_out', 'deleted' => ChannelFault::PHONE,
            'disconnected', 'pending_pair', 'registering' => Cache::add($key, 1, now()->addHour()) || (int) Cache::increment($key) < self::DISCONNECTED_CHECKS ? '' : ChannelFault::PHONE,
            default => '',
        };
    }
}
