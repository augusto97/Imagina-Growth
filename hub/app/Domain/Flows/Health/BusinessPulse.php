<?php

declare(strict_types=1);

namespace App\Domain\Flows\Health;

use App\Analytics\Ch;
use App\Domain\Bookings\Models\BookingAvailability;
use App\Domain\Sites\Health\SiteHealth;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Holidays\Holidays;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Cómo va el negocio mientras se revisa una automatización (0.89.0): si de verdad es ella la que paró o es todo el negocio. Se arma una vez
 * por revisión y cada cosa se consulta solo si hace falta.
 */
final class BusinessPulse
{
    /** Algo que hizo una persona: una sola de estas cosas y el negocio sigue moviéndose. Las visitas no cuentan: siguen con la tienda cerrada. */
    private const SIGNS = [
        'order.created', 'order.paid', 'cart.item_added', 'cart.abandoned', 'checkout.started', 'form.submitted', 'widget.submitted', 'lead.created', 'quote.requested',
        'appointment.booked', 'whatsapp.inbound', 'social.inbound', 'email.inbound', 'message.replied', 'customer.registered', 'payment_link.paid', 'survey.answered', 'review.collected',
    ];

    /** Menos que esto sin nada no es un negocio quieto. */
    private const QUIET_HOURS = 72;

    private const LOOK_BACK_DAYS = 90;

    /** Las causas de `SiteHealth` con las que no llega nada del sitio; las `line_*`, de una web sin el plugin (0.95.0). */
    private const NO_DATA = ['disconnected', 'pending', 'never_received', 'server_silent', 'address_instead', ...SiteHealth::LINE_CAUSES];

    private const NO_VISITS = ['browser_missing', 'browser_late'];

    private ?CarbonImmutable $lastSign = null;

    private bool $looked = false;

    /** @var Collection<int, Site>|null */
    private ?Collection $sites = null;

    /** @var array<string, array{state: string, causes: list<array{key: string, severity: string, params: array<string, int|string>}>, checked_at: string}>|null */
    private ?array $siteHealth = null;

    /** @var array<string, true>|null */
    private ?array $agendaClosed = null;

    public function __construct(public readonly Workspace $workspace, public readonly CarbonImmutable $now) {}

    public function timezone(): string
    {
        return (string) ($this->workspace->timezone ?: 'America/Bogota');
    }

    /**
     * Desde cuándo no pasa nada en todo el negocio: ni pedidos, ni formularios, ni mensajes, ni citas. Null si hay movimiento.
     *
     * @throws \Throwable si ClickHouse no responde: sin saberlo no se dice nada
     */
    public function quietSince(): ?CarbonImmutable
    {
        if (! $this->looked) {
            $last = Ch::forWorkspace($this->workspace)->value(
                "SELECT toString(max(occurred_at)) FROM events WHERE workspace_id = {workspace_id:UInt32} AND event IN {signs:Array(String)}
                   AND occurred_at BETWEEN {from:DateTime64(3)} AND {to:DateTime64(3)} AND source_type != 'import'",
                ['signs' => "['".implode("','", self::SIGNS)."']", 'from' => $this->now->subDays(self::LOOK_BACK_DAYS)->utc()->format('Y-m-d H:i:s.v'), 'to' => $this->now->utc()->format('Y-m-d H:i:s.v')],
            );
            // Sin filas, max() da el comienzo de los tiempos.
            $at = is_string($last) ? CarbonImmutable::parse($last, 'UTC') : null;
            $this->lastSign = $at !== null && $at->year > 2000 ? $at : $this->now->subDays(self::LOOK_BACK_DAYS);
            $this->looked = true;
        }

        return $this->lastSign !== null && $this->lastSign->diffInHours($this->now) >= self::QUIET_HOURS ? $this->lastSign : null;
    }

    /**
     * Los días que el negocio no abrió desde esa fecha: los festivos de su país y los que marcó como cerrados en la agenda.
     *
     * @param  bool  $season  también fin de año y Semana Santa, cuando casi todo cierra
     * @return array<string, true>
     */
    public function closedSince(CarbonImmutable $from, bool $season = false): array
    {
        $country = (string) ($this->workspace->country ?: 'CO');
        $out = [];
        $end = $this->now->setTimezone($this->timezone())->startOfDay();
        for ($day = $from->setTimezone($this->timezone())->startOfDay(); $day->lte($end); $day = $day->addDay()) {
            if (isset($this->agendaClosed()[$day->toDateString()]) || Holidays::isHoliday($country, $day) || ($season && self::isSeason($day))) {
                $out[$day->toDateString()] = true;
            }
        }

        return $out;
    }

    /** Del 24 de diciembre al 2 de enero y la Semana Santa, de domingo a domingo. */
    private static function isSeason(CarbonImmutable $day): bool
    {
        $easter = Holidays::easter($day->year);

        return ($day->month === 12 && $day->day >= 24) || ($day->month === 1 && $day->day <= 2)
            || ($day->toDateString() >= $easter->subDays(7)->toDateString() && $day->toDateString() <= $easter->toDateString());
    }

    /** @return array<string, true> */
    private function agendaClosed(): array
    {
        if ($this->agendaClosed === null) {
            $this->agendaClosed = [];
            foreach (BookingAvailability::query()->whereNull('staff_id')->whereNotNull('exceptions')->pluck('exceptions') as $exceptions) {
                foreach ((array) $exceptions as $exception) {
                    if (is_array($exception) && ($exception['closed'] ?? false) === true && is_string($exception['date'] ?? null)) {
                        $this->agendaClosed[$exception['date']] = true;
                    }
                }
            }
        }

        return $this->agendaClosed;
    }

    /**
     * Si la web que manda ese evento no está mandando, qué le pasa. `site` null: no hay ninguna.
     *
     * @param  string|null  $origin  de qué sitio venían los últimos en entrar; '' si no fue de un sitio, null si nadie ha entrado. Sin saberlo,
     *                               solo se dice si les pasa a todos los sitios
     * @param  bool  $visits  también si lo que falla es la medición de las visitas
     * @return array{site: Site|null, key: string, since: CarbonImmutable|null, params: array<string, int|string>}|null
     */
    public function siteTrouble(string $event, ?string $origin, bool $visits = true): ?array
    {
        // Un formulario también puede venir de una página de aterrizaje, que no necesita una web conectada.
        if (! TriggerKind::fromSite($event) || $origin === '' || ($origin === null && TriggerKind::of($event) === TriggerKind::FORMS)) {
            return null;
        }
        $sites = $this->sites();
        if ($sites->isEmpty()) {
            return ['site' => null, 'key' => 'none', 'since' => null, 'params' => []];
        }
        $mine = $origin !== null ? $sites->where('id', $origin) : collect();
        $found = null;
        foreach ($mine->isEmpty() ? $sites : $mine as $site) {
            $trouble = $this->troubleOf($site, $visits && TriggerKind::fromBrowser($event));
            if ($trouble === null) {
                return null;
            }
            $found ??= $trouble;
        }

        return $found;
    }

    /** ¿Vale la pena preguntar por la web? Con todas mandando no hace falta saber de cuál venía cada una. */
    public function someSiteIsDown(string $event): bool
    {
        return TriggerKind::fromSite($event) && ($this->sites()->isEmpty() || $this->sites()->contains(fn (Site $site): bool => $this->troubleOf($site, false) !== null));
    }

    /** @return array{site: Site, key: string, since: CarbonImmutable|null, params: array<string, int|string>}|null */
    private function troubleOf(Site $site, bool $browser): ?array
    {
        $this->siteHealth ??= app(SiteHealth::class)->forSites($this->workspace, $this->sites(), $this->now);
        foreach ($this->siteHealth[$site->id]['causes'] ?? [] as $cause) {
            if (in_array($cause['key'], $browser ? [...self::NO_DATA, ...self::NO_VISITS] : self::NO_DATA, true)) {
                return ['site' => $site, 'key' => $cause['key'], 'since' => match ($cause['key']) {
                    'server_silent' => self::lastContact($site),
                    'browser_late' => $this->now->subHours((int) ($cause['params']['hours'] ?? 0)),
                    default => null,
                }, 'params' => array_intersect_key($cause['params'], ['address' => 1])];
            }
        }

        return null;
    }

    /** La última vez que se supo de ese sitio. */
    private static function lastContact(Site $site): ?CarbonImmutable
    {
        $heartbeat = ($site->health ?? [])['heartbeat_at'] ?? null;
        $times = array_filter([$site->last_event_at, $site->last_seen_at, is_string($heartbeat) && $heartbeat !== '' ? CarbonImmutable::parse($heartbeat, 'UTC') : null]);
        $last = null;
        foreach ($times as $at) {
            $last = $last === null || $at->gt($last) ? CarbonImmutable::instance($at) : $last;
        }

        return $last;
    }

    /** A dónde ir a revisar la web: la única que tiene, la lista si son varias, o null si no hay ninguna. */
    public function web(): ?string
    {
        $first = $this->sites()->first();

        return $first !== null && $this->sites()->count() === 1 ? 'sitios/'.$first->publicId() : ($first !== null ? 'sitios' : null);
    }

    /** @return Collection<int, Site> */
    public function sites(): Collection
    {
        return $this->sites ??= Site::query()->listed()->orderBy('created_at')->get()->toBase();
    }
}
