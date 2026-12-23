<?php

declare(strict_types=1);

namespace App\Domain\Sites\Addresses;

use App\Analytics\Ch;
use App\Domain\Sites\Actions\SendSiteCommand;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Models\SiteAddress;
use App\Domain\Sites\Support\DemoSite;
use App\Domain\Sites\Support\SiteCommandRejected;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Net\SafeHttp;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * ¿Es seguro decir que la tienda se mudó sin esperar la respuesta del dueño? (0.84.0, docs/api-connector.md §4.3)
 *
 * Una tienda que cambió de dirección no puede quedar con sus automatizaciones detenidas hasta que alguien vea la pregunta. Solo
 * se puede si la otra dirección es de verdad (`StoreAddress::looksLikeTest` dice que no, tampoco según WordPress), es la única
 * que envía y desde la de siempre no llega ninguna petición firmada. Cuánto silencio hace falta depende de lo que se sepa:
 *
 * - `redirect`: la portada de la dirección de siempre lleva a la otra. Enseguida.
 * - `visits`: tenía visitas todos los días y ya se cortaron (el navegador solo se acepta desde la dirección de siempre). Dos
 *   horas, para que la de siempre alcance a mandar su señal de cada hora.
 * - `silent`: sin ningún dato de antes, un día entero, también sin visitas.
 *
 * Y antes de decidir se le pregunta a la de siempre (`answers`): un plugin vivo que solo estaba callado contesta. Si más tarde
 * vuelve a enviar, el cambio se deshace (`DecideSiteAddress::returned`).
 */
final class MoveEvidence
{
    public const REDIRECT = 'redirect';

    public const VISITS = 'visits';

    public const SILENT = 'silent';

    public const SILENT_HOURS = 24;

    public const EVIDENCE_HOURS = 2;

    /** La otra dirección tiene que estar enviando hoy. */
    public const ALIVE_HOURS = 6;

    /** Visitas: diez de los últimos catorce días con ellas y dos días enteros sin una. */
    private const VISIT_DAYS = 10;

    private const VISIT_WINDOW = 14;

    private const QUIET_HOURS = 48;

    private const HOPS = 5;

    public function __construct(private readonly SendSiteCommand $command) {}

    /** @param  bool  $settling  el hub viene de una caída: el silencio no dice nada (`HubOutage`) */
    public function reason(Workspace $workspace, Site $site, SiteAddress $address, bool $settling = false): ?string
    {
        $reason = $this->evidence($workspace, $site, $address, $settling);

        return $reason !== null && ! $this->answers($site) ? $reason : null;
    }

    private function evidence(Workspace $workspace, Site $site, SiteAddress $address, bool $settling): ?string
    {
        $to = $this->candidate($site, $address);
        if ($to === null) {
            return null;
        }
        $now = CarbonImmutable::now();
        $heard = CarbonImmutable::instance($site->address_seen_at ?? $site->connected_at ?? $now);
        $first = CarbonImmutable::instance($address->first_seen_at);
        // La de siempre no ha dicho nada desde que apareció la otra.
        $never = $heard->lessThan($first);
        $known = $first->lessThanOrEqualTo($now->subHours(self::EVIDENCE_HOURS));
        if (($never || $heard->lessThanOrEqualTo($now->subHours(self::EVIDENCE_HOURS))) && $this->redirects($site, $address, $to)) {
            return self::REDIRECT;
        }
        $day = $now->subHours(self::SILENT_HOURS);
        $silent = ! $settling && $heard->lessThanOrEqualTo($day) && $first->lessThanOrEqualTo($day);
        if (! $silent && ! ($never && $known)) {
            return null;
        }
        // Las visitas llegan del navegador con el dominio de la tienda. En el mismo dominio no dicen de cuál de las dos son.
        $other = $to->host !== StoreAddress::parse($site->url)?->host;
        if ($silent && $this->visited($workspace, $site, $day) === false) {
            return self::SILENT;
        }

        return $other && $never && $known && $this->visitsStopped($workspace, $site, $now) ? self::VISITS : null;
    }

    /** ¿Podría cambiarse sola? Con eso se le cuenta al dueño qué pasa si no responde. */
    public static function eligible(SiteAddress $address): bool
    {
        return $address->status === SiteAddress::PENDING && ! $address->no_auto && $address->former_at === null && self::real($address);
    }

    private static function real(SiteAddress $address): bool
    {
        $seen = StoreAddress::parse($address->url, $address->environment);

        return $seen !== null && ! $seen->looksLikeTest();
    }

    private function candidate(Site $site, SiteAddress $address): ?StoreAddress
    {
        if (! $site->isActive() || DemoSite::is($site) || ! self::eligible($address) || ! ($address->last_seen_at?->greaterThan(now()->subHours(self::ALIVE_HOURS)) ?? false)) {
            return null;
        }
        // Con dos direcciones de verdad a la vez no se sabe cuál es: decide el dueño.
        $rivals = SiteAddress::query()->where('site_id', $site->id)->whereKeyNot($address->id)->where('status', SiteAddress::PENDING)
            ->where('last_seen_at', '>', now()->subHours(self::SILENT_HOURS))->get()->filter(fn (SiteAddress $a): bool => self::real($a));

        return $rivals->isEmpty() ? StoreAddress::parse($address->url) : null;
    }

    /**
     * ¿El plugin sigue vivo en la dirección de siempre? Se le pide que lea sus ajustes: esa petición firmada trae la dirección
     * desde la que sale, y `SiteAddresses` la anota. Si contesta ahí pero dice que vive en la otra, es el mismo WordPress con
     * los dos dominios, y se mudó.
     */
    private function answers(Site $site): bool
    {
        $before = $site->address_seen_at;
        try {
            $this->command->handle($site, 'config.refresh', timeout: 15);
        } catch (SiteCommandRejected $e) {
            if ($e->errorCode === null) {
                return false;
            }
            // Contestó el plugin, aunque no conozca la orden (antes de la 0.1.25): sigue ahí.
            Site::query()->whereKey($site->id)->update(['address_seen_at' => now()]);

            return true;
        } catch (Throwable) {
            return false; // No abre, lleva a otra parte o ahí ya no hay un WordPress.
        }
        $now = $site->fresh()?->address_seen_at;

        return $now !== null && ($before === null || $now->greaterThan($before));
    }

    /** ¿La portada de siempre lleva a la otra dirección? Se mira al aparecer y después cada seis horas. */
    private function redirects(Site $site, SiteAddress $address, StoreAddress $to): bool
    {
        $home = StoreAddress::parse($site->url);
        if ($home === null || ! Cache::add('igr:site-address:'.$address->id.':redirect', 1, self::ALIVE_HOURS * 3600)) {
            return false;
        }
        $url = SendSiteCommand::secureUrl($home->url).'/';
        try {
            for ($hop = 0; $hop < self::HOPS; $hop++) {
                $response = SafeHttp::for($url, httpsOnly: false, maxBytes: 262144)->connectTimeout(4)->timeout(6)
                    ->withHeaders(['User-Agent' => 'ImaginaGrowth-Address/1.0', 'Accept-Language' => 'es'])->get($url);
                if (! $response->redirect()) {
                    return false;
                }
                $next = self::absolute($url, $response->header('Location'));
                $seen = StoreAddress::parse($next);
                if ($next === null || $seen === null) {
                    return false;
                }
                if (! $seen->same($home) && ($seen->same($to) || ($seen->host === $to->host && $seen->host !== $home->host && $seen->port === $to->port && str_starts_with($seen->path.'/', $to->path.'/')))) {
                    return true;
                }
                $url = $next;
            }
        } catch (Throwable) {
            // No abre o no contesta: no dice nada. Queda la regla del día entero.
        }

        return false;
    }

    private static function absolute(string $from, string $location): ?string
    {
        if (preg_match('~^https?://~i', $location) === 1) {
            return $location;
        }
        $base = parse_url($from);
        if (! is_array($base) || $location === '' || preg_match('~^[a-z][a-z0-9+.\-]*:~i', $location) === 1) {
            return null;
        }
        $origin = ($base['scheme'] ?? 'https').'://'.($base['host'] ?? '').(isset($base['port']) ? ':'.$base['port'] : '');

        return str_starts_with($location, '//') ? ($base['scheme'] ?? 'https').':'.$location : $origin.'/'.ltrim($location, '/');
    }

    /** ¿Hubo visitas en la dirección de siempre desde ese momento? Null si no se puede saber ahora. */
    private function visited(Workspace $workspace, Site $site, CarbonImmutable $since): ?bool
    {
        try {
            $rows = Ch::forWorkspace($workspace)->select(
                "SELECT count() AS n FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'page.viewed' AND source_type = 'browser' AND site_id = {site:UInt32}
                   AND occurred_at >= {window:DateTime} AND received_at >= {since:DateTime}",
                ['site' => (int) $site->ch_id, 'window' => $since->subDays(2)->utc()->format('Y-m-d H:i:s'), 'since' => $since->utc()->format('Y-m-d H:i:s')],
            );
        } catch (Throwable) {
            return null;
        }

        return (int) ($rows[0]['n'] ?? 0) > 0;
    }

    /** Tenía visitas casi todos los días y hace dos que no llega ninguna. */
    private function visitsStopped(Workspace $workspace, Site $site, CarbonImmutable $now): bool
    {
        if ($this->visited($workspace, $site, $now->subHours(self::QUIET_HOURS)) !== false) {
            return false;
        }
        $days = Cache::remember('ws:'.$workspace->id.':site:'.$site->id.':visit-days', 3600, function () use ($workspace, $site, $now): ?array {
            try {
                return array_column(Ch::forWorkspace($workspace)->select(
                    "SELECT DISTINCT toString(toDate(received_at)) AS day FROM events WHERE workspace_id = {workspace_id:UInt32} AND event = 'page.viewed' AND source_type = 'browser'
                       AND site_id = {site:UInt32} AND occurred_at >= {since:DateTime} ORDER BY day DESC LIMIT 30",
                    ['site' => (int) $site->ch_id, 'since' => $now->subDays(400)->utc()->format('Y-m-d H:i:s')],
                ), 'day');
            } catch (Throwable) {
                return null;
            }
        });
        if (! is_array($days) || $days === []) {
            return false;
        }
        $from = CarbonImmutable::parse((string) $days[0], 'UTC')->subDays(self::VISIT_WINDOW)->toDateString();

        return count(array_filter($days, fn (mixed $day): bool => (string) $day > $from)) >= self::VISIT_DAYS;
    }
}
