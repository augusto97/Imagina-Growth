<?php

declare(strict_types=1);

namespace App\Domain\Messaging\WebChat\Verify;

use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Support\PersonalActions;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Support\WaRates;
use App\Domain\Notices\Support\PlatformMail;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\ExchangeRates;
use Carbon\CarbonImmutable;

/**
 * «Comprobar quién es» en la configuración del chat de la web (0.90.0, docs/diseno/conexiones-abiertas.md §6): por dónde puede salir el
 * código hoy, qué falta para el otro camino, cuánto cobra Meta por cada uno y qué acciones propias también lo esperan. Solo estados y
 * claves: los textos los pone la SPA. Corre con el espacio de trabajo activo.
 *
 * @phpstan-type WhatsAppState array{state: string, account: string|null, number: string|null, reason: string|null, cost: array{usd: float, local: float|null, currency: string, country: string}|null}
 */
final class CheckSetup
{
    public function __construct(private readonly ExchangeRates $fx, private readonly PersonalActions $personal) {}

    /** @return array{email: array{ready: bool, from: string|null}, whatsapp: WhatsAppState, actions: list<array{key: string, name: string, kind: string, always: bool}>, minutes: int, hours: int} */
    public function for(Workspace $workspace): array
    {
        return [
            'email' => self::email($workspace),
            'whatsapp' => $this->whatsapp($workspace),
            'actions' => $this->actions(),
            'minutes' => CheckRules::get('minutes', 10),
            'hours' => CheckRules::get('valid_hours', 24),
        ];
    }

    /**
     * El número oficial y cómo va su plantilla: `none` (no hay número), `missing`, `pending`, `rejected`, `paused` o `ready`. Con varios
     * números, el que ya la tiene aprobada; si ninguno, el principal.
     *
     * @return WhatsAppState
     */
    public function whatsapp(Workspace $workspace): array
    {
        $account = CheckTemplate::ready($workspace)['account'] ?? CheckTemplate::numbers($workspace)[0] ?? null;
        if ($account === null) {
            return ['state' => 'none', 'account' => null, 'number' => null, 'reason' => null, 'cost' => null];
        }
        ['state' => $state, 'template' => $template] = CheckTemplate::state($account);

        return [
            'state' => $state,
            'account' => $account->publicId(),
            'number' => $account->identity ?? $account->display_name,
            // Sin las recomendaciones de otras plantillas (quitar lo promocional…): el texto de esta lo escribe Meta.
            'reason' => $state === 'rejected' ? WhatsAppApproval::reason((string) $template?->rejected_reason) : null,
            'cost' => $this->cost($workspace),
        ];
    }

    /** @return array{ready: bool, from: string|null} */
    private static function email(Workspace $workspace): array
    {
        if (! CheckChannels::email($workspace)) {
            return ['ready' => false, 'from' => null];
        }
        $own = ChannelAccount::defaultFor(Channel::Email);

        return ['ready' => true, 'from' => $own !== null ? (string) ($own->identity ?? $own->display_name) : PlatformMail::fromName($workspace).' <'.config('mail.from.address').'>'];
    }

    /**
     * Lo que cobra Meta por cada código a un número del país del negocio.
     *
     * @return array{usd: float, local: float|null, currency: string, country: string}|null
     */
    private function cost(Workspace $workspace): ?array
    {
        $country = (string) ($workspace->country ?: 'CO');
        $usd = WaRates::rate($country, MessageKind::Authentication);
        if ($usd === null) {
            return null;
        }
        $currency = (string) ($workspace->currency ?: 'USD');
        $rate = $this->fx->perUsd($currency, CarbonImmutable::now());

        return ['usd' => $usd, 'local' => $rate !== null ? round($usd * $rate, 2) : null, 'currency' => $currency, 'country' => $country];
    }

    /**
     * Las acciones propias que el negocio puede marcar, por nombre; las que esperan el código sin marcarlas llevan `always`.
     *
     * @return list<array{key: string, name: string, kind: string, always: bool}>
     */
    private function actions(): array
    {
        return array_values(AgentAction::query()->whereIn('status', ['active', 'paused'])->orderBy('name')->limit(200)->get()
            ->map(fn (AgentAction $a): array => ['key' => $a->key, 'name' => $a->name, 'kind' => $a->kind, 'always' => $this->personal->always($a)])->all());
    }
}
