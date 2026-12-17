<?php

declare(strict_types=1);

namespace App\Domain\Connections\Queries;

use App\Domain\Connections\Actions\AttachWhatsAppNumber;
use App\Domain\Connections\Models\OAuthConnection;
use App\Domain\Connections\Support\ConnectionError;
use App\Domain\Connections\Support\ConnectionTokens;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\WabaSubscription;
use App\Support\Tenancy\CurrentWorkspace;

/**
 * Todos los números de una cuenta de WhatsApp (WABA) conectada con un clic, también los que la ventana de Meta no
 * muestra (un número ya activo con otra app no aparece en ella), con lo que se puede hacer con cada uno (0.69.0):
 *
 * - `connected`: ya es un canal de este espacio de trabajo (`account_status` dice si funciona).
 * - `elsewhere`: ya está en otro espacio de trabajo de Imagina Growth (no se dice cuál).
 * - `in_app`: sigue en la app de WhatsApp Business (se conecta en coexistencia, sin registrarlo).
 * - `on_api`: ya funciona en la Cloud API, probablemente con otra app (se usa sin volver a registrarlo).
 * - `new`: hay que activarlo en la API (se registra con un PIN nuevo).
 *
 * `other_apps` son las otras apps de Meta suscritas a los avisos de la cuenta (null si Meta no respondió): si alguna
 * también contesta, el cliente recibe dos respuestas.
 */
final class WhatsAppPhoneList
{
    public const ADDABLE = ['in_app', 'on_api', 'new'];

    public function __construct(private readonly ConnectionTokens $tokens, private readonly AttachWhatsAppNumber $attach, private readonly CurrentWorkspace $current) {}

    /**
     * @return array{waba_id: string, phones: list<array{id: string, display_phone_number: string|null, verified_name: string|null, quality_rating: string|null, state: string, account_status: string|null}>, other_apps: list<array{id: string, name: string|null}>|null}
     *
     * @throws ConnectionError
     */
    public function handle(OAuthConnection $connection): array
    {
        $token = $this->tokens->accessToken($connection);
        $waba = (string) ($connection->asset('whatsapp')['waba_id'] ?? '');
        $phones = $this->attach->phones($waba, $token);

        $accounts = ChannelAccount::withoutWorkspaceScope()->where('provider', 'meta_cloud')->where('status', '!=', 'disconnected')
            ->whereIn('external_id', array_column($phones, 'id'))->get(['workspace_id', 'external_id', 'status']);
        $out = [];
        foreach ($phones as $phone) {
            $mine = $accounts->first(fn (ChannelAccount $a) => $a->external_id === $phone['id'] && $a->workspace_id === $this->current->id());
            $state = match (true) {
                $mine !== null => 'connected',
                $accounts->contains('external_id', $phone['id']) => 'elsewhere',
                $phone['is_on_biz_app'] => 'in_app',
                $phone['on_api'] => 'on_api',
                default => 'new',
            };
            $out[] = [
                'id' => $phone['id'],
                'display_phone_number' => $phone['display_phone_number'],
                'verified_name' => $phone['verified_name'],
                'quality_rating' => $phone['quality_rating'],
                'state' => $state,
                'account_status' => $mine !== null ? (string) $mine->status : null,
            ];
        }
        $order = array_flip(['new', 'on_api', 'in_app', 'connected', 'elsewhere']);
        usort($out, fn (array $a, array $b) => $order[$a['state']] <=> $order[$b['state']]);

        return ['waba_id' => $waba, 'phones' => $out, 'other_apps' => WabaSubscription::otherApps($waba, $token)];
    }
}
