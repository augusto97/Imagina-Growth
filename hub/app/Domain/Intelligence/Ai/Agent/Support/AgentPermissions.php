<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Billing\Contracts\Entitlements;
use App\Domain\Bookings\Models\BookingPackage;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Bookings\Packages\PackageCatalog;
use App\Domain\Cases\Support\CaseSettings;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Intelligence\Ai\Agent\Models\AgentProfile;
use App\Domain\Intelligence\Ai\Agent\Models\AgentSettings;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;

/**
 * Lo que el agente ya sabía hacer, en Agente → Acciones (0.90.0, `OwnThings`): qué hace hoy cada una, con qué, quién la hace si hay
 * varios agentes, qué le falta y cómo queda al publicar. Solo salen las que aplican a ese negocio. Aquí solo se lee: lo cambia
 * `Actions\SetAgentPermission`.
 */
final class AgentPermissions
{
    /** Cuántos cobros de la lista se nombran; los demás se cuentan. */
    private const NAMED = 3;

    public function __construct(private readonly Entitlements $entitlements, private readonly PackageCatalog $packages) {}

    /** @return list<array<string, mixed>> */
    public function rows(Workspace $ws): array
    {
        [$now, $next] = [AgentConfig::published($ws->id), AgentConfig::draft($ws->id)];
        $packages = array_map(fn (BookingPackage $p): string => $p->name, $this->packages->offered($ws, 'chat'));
        $rows = [];
        foreach (array_keys(OwnThings::BORN) as $key) {
            if ($this->applies($ws, $key)) {
                $rows[] = self::row($ws, $key, self::state($now, $key, $packages !== []), self::state($next, $key, $packages !== []), $now, $next, $packages);
            }
        }

        return $rows;
    }

    /** ¿Ese negocio la usa? El cupón, si tiene tienda; las citas, si agenda. El cobro, cotizar y abrir un caso, siempre: es donde se entera de que se puede. */
    public function applies(Workspace $ws, string $key): bool
    {
        return match ($key) {
            OwnThings::COUPON => Site::query()->where('workspace_id', $ws->id)->mainSite()->first()?->platform === 'woocommerce',
            OwnThings::CANCEL, OwnThings::MOVE => $this->entitlements->allows($ws, 'bookings') && BookingService::query()->where('workspace_id', $ws->id)->where('active', true)->exists(),
            default => true, // el cobro, cotizar y abrir un caso
        };
    }

    /**
     * Los agentes que atienden en esa vista, con sus ajustes: el principal y los que están activos.
     *
     * @return list<array{key: string, name: string, settings: AgentSettings}>
     */
    public static function agents(AgentConfigView $view): array
    {
        $out = [['key' => AgentProfile::MAIN, 'name' => (string) __('agents.main'), 'settings' => $view->settings]];
        foreach ($view->agents as $agent) {
            if ($agent->isActive()) {
                $out[] = ['key' => $agent->key, 'name' => $agent->name, 'settings' => AgentConfig::forAgent($view, $agent->key)->settings];
            }
        }

        return $out;
    }

    /** ¿Tiene con qué hacerla? El cupón y cómo lo ofrece, o algo que cobrar: apagada, se puede prender con lo que ya está escrito. */
    public static function ready(AgentSettings $settings, string $key, bool $packages): bool
    {
        $discount = (array) ($settings->discount_rules ?? []);

        return match ($key) {
            OwnThings::COUPON => trim((string) ($discount['coupon_code'] ?? '')) !== '' && trim((string) ($discount['description'] ?? '')) !== '',
            OwnThings::CHARGE => $packages || $settings->chargeRules()['items'] !== [],
            default => true,
        };
    }

    /**
     * Cómo está en esa vista: si algún agente tiene la habilidad, si tiene con qué, lo que hace y quiénes la hacen (vacío si son todos).
     *
     * @return array{skilled: bool, ready: bool, mode: string, by: list<string>}
     */
    private static function state(AgentConfigView $view, string $key, bool $packages): array
    {
        $agents = self::agents($view);
        $skilled = array_values(array_filter($agents, fn (array $a): bool => OwnThings::skilled($a['settings'], $key)));
        $with = array_values(array_filter($skilled, fn (array $a): bool => OwnThings::mode($a['settings'], $key) !== OwnThings::OFF));

        return [
            'skilled' => $skilled !== [],
            'ready' => array_filter($skilled, fn (array $a): bool => self::ready($a['settings'], $key, $packages)) !== [],
            'mode' => $with !== [] ? OwnThings::permission($view->settings, $key) : OwnThings::OFF,
            'by' => $with !== [] && count($with) < count($agents) ? array_column($with, 'name') : [],
        ];
    }

    /**
     * `mode`: lo que hace hoy. `next`: lo que hará al publicar, si es otra cosa. `needs`: lo que le falta para hacerla
     * (skill | setup | publish | account | currency | limit), o null.
     *
     * @param  array{skilled: bool, ready: bool, mode: string, by: list<string>}  $is
     * @param  array{skilled: bool, ready: bool, mode: string, by: list<string>}  $will
     * @param  list<string>  $packages
     * @return array<string, mixed>
     */
    private static function row(Workspace $ws, string $key, array $is, array $will, AgentConfigView $now, AgentConfigView $next, array $packages): array
    {
        $on = $is['mode'] !== OwnThings::OFF;

        return [
            'key' => $key,
            'name' => OwnThings::name($key),
            'permission' => OwnThings::permission($now->settings, $key),
            'mode' => $is['mode'],
            'next' => $will['mode'] !== $is['mode'] ? $will['mode'] : null,
            'needs' => match (true) {
                ! $is['skilled'] && ! $will['skilled'] => 'skill',
                ! $is['ready'] && ! $will['ready'] && $is['skilled'] => 'setup',
                ! $on && $will['mode'] !== OwnThings::OFF => 'publish',
                $key === OwnThings::CHARGE && $on => self::account($now->settings, $packages !== []),
                // Cotiza por su cuenta y no se sabe hasta cuánto (0.92.0): mientras tanto, todas las ve el equipo.
                $key === OwnThings::QUOTE && in_array($is['mode'], ['alone', 'customer'], true) && OwnThings::quoteLimit($now->settings, self::currency($ws)) === null => 'limit',
                default => null,
            },
            'given_by' => $on ? $is['by'] : [],
            // Si todavía no está publicada, con lo que se escribió en el borrador.
            'detail' => (object) self::detail($ws, $key, $is['ready'] || ! $will['ready'] ? $now : $next, $packages),
        ];
    }

    /** Prendido no basta para cobrar: hace falta una cuenta, y en la moneda en la que se escribieron los valores. */
    private static function account(AgentSettings $settings, bool $packages): ?string
    {
        $account = PaymentAccount::preferred();
        $rules = $settings->chargeRules();

        return match (true) {
            $account === null => 'account',
            $rules['items'] !== [] && ! $packages && $rules['currency'] !== $account->currency => 'currency',
            default => null,
        };
    }

    /** La moneda en la que cotiza el negocio. */
    public static function currency(Workspace $ws): string
    {
        return strtoupper($ws->currency ?: 'COP');
    }

    /**
     * Con qué la hace, en datos: las palabras las pone la pantalla.
     *
     * @param  list<string>  $packages
     * @return array<string, mixed>
     */
    private static function detail(Workspace $ws, string $key, AgentConfigView $view, array $packages): array
    {
        if ($key === OwnThings::QUOTE) {
            return ['limit' => OwnThings::quoteLimit($view->settings, self::currency($ws)), 'currency' => self::currency($ws)];
        }
        if ($key === OwnThings::OPEN_CASE) {
            return self::cases($ws, $view->settings);
        }
        if ($key === OwnThings::COUPON) {
            $offers = [];
            foreach (self::agents($view) as $agent) {
                $rules = (array) ($agent['settings']->discount_rules ?? []);
                $code = trim((string) ($rules['coupon_code'] ?? ''));
                if ($code !== '') {
                    $offers[$code] ??= ['coupon' => $code, 'offer' => trim((string) ($rules['description'] ?? '')) ?: null, 'min' => (float) ($rules['min_subtotal'] ?? 0) > 0 ? (string) $rules['min_subtotal'] : null];
                }
            }

            return ['offers' => array_values($offers)];
        }
        if ($key === OwnThings::CHARGE) {
            $rules = $view->settings->chargeRules();

            return ['items' => array_map(fn (array $i): array => ['concept' => $i['concept'], 'amount' => $i['amount'], 'kind' => $i['kind']], array_slice($rules['items'], 0, self::NAMED)),
                'more' => max(0, count($rules['items']) - self::NAMED), 'currency' => $rules['currency'], 'packages' => $packages];
        }

        return [];
    }

    /**
     * Abrir un caso (0.92.0): cuándo, qué recibe el negocio y a quién le llega (sin nadie, a quien tenga el chat). `complaints_pass`: hoy el chat de
     * quien se queja pasa a una persona antes de que el agente alcance a preguntarle, así que ahí no abre ninguno.
     *
     * @return array<string, mixed>
     */
    private static function cases(Workspace $ws, AgentSettings $settings): array
    {
        $cases = CaseSettings::for($ws);
        $team = $cases['team'] !== null ? InboxTeam::query()->whereKey($cases['team'])->value('name') : null;
        $owner = $cases['owner'] !== null ? User::query()->whereKey($cases['owner'])->value('name') : null;

        return [
            'when' => OwnThings::caseWhen($settings), 'default' => OwnThings::caseWhenDefault(), 'custom' => OwnThings::caseWhen($settings) !== OwnThings::caseWhenDefault(),
            'kinds' => array_keys(array_filter($cases['kinds'], fn (array $rule): bool => $rule['on'])),
            'to' => match (true) {
                is_string($owner) => ['type' => 'person', 'id' => PrefixedId::encode(User::ID_PREFIX, (string) $cases['owner']), 'name' => $owner],
                is_string($team) => ['type' => 'team', 'id' => PrefixedId::encode(InboxTeam::ID_PREFIX, (string) $cases['team']), 'name' => $team],
                default => null,
            },
            'complaints_pass' => in_array('complaint', (array) ($settings->handoffRules()['intents'] ?? []), true),
        ];
    }
}
