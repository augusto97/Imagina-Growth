<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Jobs;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactName;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsClient;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsContactNames;
use App\Domain\Messaging\Channels\ImaginaWhats\ImaginaWhatsError;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * El nombre con el que el negocio guardó a cada persona en sus contactos de WhatsApp (Imagina Whats, 0.36.4; regla en
 * `ImaginaWhatsContactNames`). Con `contactIds` busca a esas personas (después de un entrante); sin ellos, a quienes
 * escribieron a ese número sin nombre o con el del perfil (cada hora, `igr:imagina-whats:names`). Una búsqueda por
 * persona (`GET /contacts/lookup`), hasta `MAX_LOOKUPS` por vuelta y una cada `PACE_MS` para no gastar el límite de 60
 * por minuto de la clave, que también usa el envío. Nunca crea contactos ni pisa un nombre de verdad.
 *
 * Sin el permiso `contacts.view` marca la cuenta y no sigue; con un límite o una falla de Imagina Whats, lo que faltó
 * queda para la próxima vuelta.
 */
final class FillImaginaWhatsContactNames implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Búsquedas como máximo por vuelta. */
    public const MAX_LOOKUPS = 30;

    /** Personas que se revisan en la vuelta de cada hora (las ya buscadas se saltan). */
    public const SCAN = 500;

    /** Milisegundos entre una búsqueda y la siguiente. */
    public const PACE_MS = 1500;

    public int $tries = 1;

    public int $timeout = 120;

    /** @param list<string>|null $contactIds null = la vuelta de cada hora */
    public function __construct(public string $workspaceIdValue, public string $accountId, public ?array $contactIds = null)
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
        if ($account === null || $account->provider !== ChannelAccount::IMAGINA_WHATS || ! $account->receives() || ImaginaWhatsContactNames::denied($account)) {
            return;
        }
        $client = ImaginaWhatsClient::for($account);
        if ($client === null) {
            return;
        }
        $contacts = $this->contactIds !== null
            ? Contact::query()->whereIn('id', $this->contactIds)->whereNull('merged_into_id')->get()->all()
            : ImaginaWhatsContactNames::candidates($account, self::SCAN);
        $looked = 0;
        $answered = 0;
        $filled = 0;
        foreach ($contacts as $contact) {
            if ($looked >= self::MAX_LOOKUPS) {
                break;
            }
            $phone = $contact->phone;
            if ($phone === null || $phone === '' || ContactName::rank($contact) >= 3 || ImaginaWhatsContactNames::looked($account, $contact)) {
                continue;
            }
            if ($looked > 0) {
                Sleep::for(self::PACE_MS)->milliseconds();
            }
            $looked++;
            try {
                $row = $client->lookupContact($phone);
            } catch (ImaginaWhatsError $e) {
                if (in_array($e->errorCode, ['missing_ability', 'feature_not_in_plan'], true)) {
                    ImaginaWhatsContactNames::markDenied($account, $e->errorCode === 'feature_not_in_plan' ? 'plan' : 'permission');
                    Log::info('igr.messaging.iw_contact_names_denied', ['account' => $account->id, 'code' => $e->errorCode]);

                    return;
                }
                if ($e->retryable() || $e->errorCode === 'unauthenticated') {
                    Log::info('igr.messaging.iw_contact_names_skipped', ['account' => $account->id, 'code' => $e->errorCode]);
                    break;
                }
                // Otro rechazo para esa persona (p. ej. un teléfono que Imagina Whats no acepta): no se repite.
                ImaginaWhatsContactNames::remember($account, $contact);

                continue;
            }
            $answered++;
            ImaginaWhatsContactNames::remember($account, $contact);
            $name = is_string($row['name'] ?? null) ? $row['name'] : null;
            if ($name !== null && ContactName::fromContactBook($contact, $name)) {
                $filled++;
            }
        }
        if ($answered > 0) {
            ImaginaWhatsContactNames::markReadable($account);
        }
        if ($looked > 0) {
            Log::info('igr.messaging.iw_contact_names', ['account' => $account->id, 'looked' => $looked, 'filled' => $filled]);
        }
    }
}
