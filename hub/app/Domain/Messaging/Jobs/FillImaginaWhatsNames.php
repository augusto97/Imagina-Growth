<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Jobs;

use App\Domain\Contacts\Support\ContactName;
use App\Domain\Contacts\Support\PhoneContact;
use App\Domain\Messaging\Channels\Drivers\ImaginaWhatsDriver;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsClient;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsError;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * El nombre de WhatsApp de quienes ya escribieron por un número de Imagina Whats (0.36.3). Desde la 0.36.3 cada
 * mensaje que llega trae el nombre del perfil (`sender`) y `InboundHandler` lo guarda; este job llena a los contactos
 * de antes sin esperar a su próximo mensaje: recorre los entrantes de los últimos días (`GET /messages`, permiso
 * `wa.read`, que el hub ya pide) y, con el más reciente de cada teléfono, llena el nombre de la persona que ya existe
 * (`ContactName::fromWhatsApp`: nunca crea contactos ni pisa un nombre de verdad). Al terminar deja
 * `channel_accounts.config.names_filled_at`; si Imagina Whats falla o limita, queda pendiente para la próxima vuelta.
 *
 * Lo despacha `igr:imagina-whats:names` (cada hora con `--pending`: solo los números que aún no lo hicieron).
 */
final class FillImaginaWhatsNames implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Días hacia atrás que se revisan por defecto. */
    public const DAYS = 90;

    /** Páginas de 100 mensajes como máximo por vuelta (para no pasar el límite de 60 por minuto de la clave). */
    public const MAX_PAGES = 30;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public string $workspaceIdValue, public string $accountId, public int $days = self::DAYS)
    {
        $this->onQueue('default');
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    public function handle(): void
    {
        $account = ChannelAccount::query()->find($this->accountId);
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($account === null || $workspace === null || $account->provider !== ChannelAccount::IMAGINA_WHATS || ! $account->receives()) {
            return;
        }
        $client = ImaginaWhatsClient::for($account);
        if ($client === null) {
            return;
        }
        $names = [];
        $cursor = null;
        $since = CarbonImmutable::now()->subDays(max(1, $this->days))->toIso8601String();
        try {
            for ($page = 0; $page < self::MAX_PAGES; $page++) {
                $result = $client->messagesPage(['direction' => 'in', 'since' => $since, 'limit' => 100], $cursor);
                foreach ($result['rows'] as $row) {
                    $phone = ImaginaWhatsDriver::phone($row['from'] ?? null);
                    $name = ImaginaWhatsDriver::senderName($row);
                    // Del más nuevo al más viejo: el primero de cada teléfono es su nombre de hoy.
                    if ($phone !== null && $name !== null && ! isset($names[$phone])) {
                        $names[$phone] = $name;
                    }
                }
                $cursor = $result['next'];
                if ($cursor === null || $result['rows'] === []) {
                    break;
                }
            }
        } catch (ImaginaWhatsError $e) {
            // Sin conexión, sin permiso o con límite: queda pendiente para la próxima vuelta.
            Log::info('igr.messaging.iw_names_skipped', ['account' => $account->id, 'code' => $e->errorCode]);

            return;
        }
        $filled = 0;
        foreach ($names as $phone => $name) {
            $contact = PhoneContact::find($workspace, $phone);
            if ($contact !== null && ContactName::fromWhatsApp($contact, $name)) {
                $filled++;
            }
        }
        DB::transaction(function () use ($account, $filled): void {
            $fresh = ChannelAccount::query()->whereKey($account->id)->lockForUpdate()->first();
            if ($fresh !== null) {
                $config = $fresh->config ?? [];
                $config['names_filled_at'] = now()->toIso8601String();
                $fresh->forceFill(['config' => $config])->save();
            }
            Log::info('igr.messaging.iw_names_filled', ['account' => $account->id, 'filled' => $filled]);
        });
    }
}
