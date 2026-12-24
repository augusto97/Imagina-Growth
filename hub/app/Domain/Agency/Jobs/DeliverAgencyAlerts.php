<?php

declare(strict_types=1);

namespace App\Domain\Agency\Jobs;

use App\Domain\Agency\Alerts\AgencyPeople;
use App\Domain\Agency\Alerts\AgencyPerson;
use App\Domain\Agency\Alerts\AlertWords;
use App\Domain\Agency\Mail\AgencyAlertMail;
use App\Domain\Agency\Models\AgencyAlert;
use App\Domain\Inbox\Models\PushSubscription;
use App\Domain\Inbox\Push\PushMessage;
use App\Domain\Inbox\Push\PushNotifier;
use App\Domain\Notices\Models\Notice;
use App\Domain\Notices\Realtime\NoticeCreated;
use App\Domain\Notices\Support\PlatformMail;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Data\BrandingData;
use App\Domain\Workspaces\Models\Account;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use App\Support\Tenancy\WorkspaceLocale;
use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Le cuenta a cada persona de una agencia qué se les cayó a sus clientes y qué volvió (0.87.0, `AlertWatch`), por la campana, el correo de la
 * plataforma y el celular, según «Clientes de tu agencia» de «Mis avisos». Lo que se cayó y lo que volvió van en avisos aparte.
 *
 * Quién es de la agencia y de quién es cada cliente se mira aquí, al entregar: quien salió hace un minuto ya no recibe nada. Si algo falla se
 * repite solo lo que faltó. Lleva solo identificadores.
 *
 * @phpstan-import-type Client from AlertWords
 */
final class DeliverAgencyAlerts implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    /** De noche (hora del negocio de la persona) el aviso del celular llega sin sonar. */
    private const RINGS_FROM = 7;

    private const RINGS_UNTIL = 21;

    /**
     * @param  list<string>  $down
     * @param  list<string>  $back
     */
    public function __construct(public string $accountId, public array $down, public array $back, public int $at)
    {
        $this->onQueue('default');
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(CurrentWorkspace $current, Branding $branding, PushNotifier $push): void
    {
        $people = AgencyPeople::of($this->accountId);
        $alerts = AgencyAlert::withoutWorkspaceScope()->where('account_id', $this->accountId)->whereKey([...$this->down, ...$this->back])->get()->keyBy('id');
        if ($people === [] || $alerts->isEmpty()) {
            return;
        }
        $agency = (string) Account::query()->whereKey($this->accountId)->value('name');
        $businesses = Workspace::query()->where('account_id', $this->accountId)->whereNull('closed_at')
            ->whereKey([...$alerts->pluck('workspace_id')->all(), ...array_map(fn (AgencyPerson $p): string => $p->homeId, $people)])->get()->keyBy('id');
        $failed = null;
        foreach ($people as $person) {
            $home = $businesses->get($person->homeId);
            if ($home === null) {
                continue; // el negocio cerró en este momento
            }
            foreach ([[true, $this->down], [false, $this->back]] as [$down, $ids]) {
                $clients = $this->clients($person, $ids, $alerts, $businesses);
                if ($clients === []) {
                    continue;
                }
                try {
                    $current->run($home, fn () => WorkspaceLocale::run($home, fn () => $this->tell($person, $home, $clients, $down, $agency, $branding->for($home), $push)));
                } catch (Throwable $e) {
                    report($e);
                    $failed = $e; // a los demás sí les llega
                }
            }
        }
        if ($failed !== null) {
            throw $failed;
        }
    }

    /**
     * Lo que le toca a esa persona, por cliente.
     *
     * @param  list<string>  $ids
     * @param  Collection<string, AgencyAlert>  $alerts
     * @param  Collection<string, Workspace>  $businesses
     * @return list<Client>
     */
    private function clients(AgencyPerson $person, array $ids, Collection $alerts, Collection $businesses): array
    {
        $out = [];
        foreach ($ids as $id) {
            $alert = $alerts->get($id);
            $business = $alert !== null ? $businesses->get($alert->workspace_id) : null;
            if ($alert === null || $business === null || ! $person->follows($business->id)) {
                continue;
            }
            $out[$business->id] ??= ['id' => $business->publicId(), 'name' => (string) $business->name, 'alerts' => []];
            $out[$business->id]['alerts'][] = $alert;
        }

        return array_values($out);
    }

    /** @param  non-empty-list<Client>  $clients */
    private function tell(AgencyPerson $person, Workspace $home, array $clients, bool $down, string $agency, BrandingData $brand, PushNotifier $push): void
    {
        $title = AlertWords::title($clients, $down);
        $body = AlertWords::body($clients, $down);
        [$url, $place] = self::route($home, $clients);
        if ($person->wants('in_app')) {
            $this->once($home, $person, $down, 'in_app', function () use ($person, $home, $down, $title, $body, $url): void {
                $row = Notice::query()->create(['workspace_id' => $home->id, 'user_id' => $person->id, 'kind' => $down ? 'agency.client_down' : 'agency.client_back',
                    'title' => $title, 'body' => $body, 'url' => $url]);
                event(new NoticeCreated($home->id, $person->id, $row->publicId()));
            });
        }
        if ($person->wants('email') && PlatformMail::available() && filter_var($person->email, FILTER_VALIDATE_EMAIL) !== false) {
            $this->once($home, $person, $down, 'email', function () use ($person, $clients, $down, $agency, $brand, $title, $url, $place): void {
                $base = rtrim((string) ($brand->panelUrl ?: config('app.url')), '/');
                Mail::to($person->email)->send((new AgencyAlertMail($down, $title, AlertWords::mail($clients, $down, $base), $base.$url, $place, $agency, $brand))->locale(app()->getLocale()));
            });
        }
        if ($person->wants('push')) {
            $hour = (int) now()->setTimezone((string) ($home->timezone ?: 'America/Bogota'))->format('G');
            $this->once($home, $person, $down, 'push', fn () => $this->push($push, $person, new PushMessage(title: $title, url: $url, body: $body, tag: 'agencia-'.($down ? 'caida-' : 'vuelta-').$this->at,
                ring: $down && $hour >= self::RINGS_FROM && $hour < self::RINGS_UNTIL)));
        }
    }

    /** Al celular o navegador donde la persona activó las notificaciones: el de su negocio primero. */
    private function push(PushNotifier $push, AgencyPerson $person, PushMessage $message): void
    {
        $mine = array_keys($person->roles);
        $active = $mine === [] ? [] : PushSubscription::withoutWorkspaceScope()->where('user_id', $person->id)->whereIn('workspace_id', $mine)->distinct()->pluck('workspace_id')->all();
        foreach (array_unique([...array_intersect([$person->homeId], $mine), ...$active]) as $workspaceId) {
            if ($push->notify((string) $workspaceId, $person->id, $message) > 0) {
                return;
            }
        }
    }

    /** Cada canal de cada persona sale una vez aunque el trabajo se repita; si falla, el próximo intento lo vuelve a mandar. */
    private function once(Workspace $home, AgencyPerson $person, bool $down, string $channel, Closure $send): void
    {
        $key = RedisKey::for($home->id, 'agency_alert:'.sha1(implode(',', $down ? $this->down : $this->back)).':'.$this->at.':'.(int) $down.':'.$person->id.':'.$channel);
        if (! Cache::add($key, 1, now()->addDay())) {
            return;
        }
        try {
            $send();
        } catch (Throwable $e) {
            Cache::forget($key);
            throw $e;
        }
    }

    /**
     * A dónde lleva y qué dice el botón: con un solo cliente, a lo que se cayó (o a sus conexiones, si son cosas de varias pantallas); con
     * varios, a la lista de clientes de la agencia (lo más urgente va primero).
     *
     * @param  non-empty-list<Client>  $clients
     * @return array{string, string}
     */
    private static function route(Workspace $home, array $clients): array
    {
        if (count($clients) > 1) {
            return ['/w/'.$home->publicId().'/agencia', (string) __('Abrir Agencia')];
        }
        $paths = array_values(array_unique(array_map(fn (AgencyAlert $a): string => $a->path, $clients[0]['alerts'])));
        $path = count($paths) === 1 ? $paths[0] : 'conexiones';

        return ['/w/'.$clients[0]['id'].'/'.$path, AlertWords::place($path)];
    }
}
