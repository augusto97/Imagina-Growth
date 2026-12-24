<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Jobs;

use App\Domain\Agency\Alerts\AgencyPeople;
use App\Domain\Agency\Alerts\AgencyPerson;
use App\Domain\Approvals\Mail\RequesterMail;
use App\Domain\Inbox\Models\PushSubscription;
use App\Domain\Inbox\Push\PushMessage;
use App\Domain\Inbox\Push\PushNotifier;
use App\Domain\Notices\Actions\NotifyTeam;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Models\Notice;
use App\Domain\Notices\Realtime\NoticeCreated;
use App\Domain\Notices\Support\PlatformMail;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\TeamMembership;
use App\Domain\Workspaces\Support\WorkspaceOwners;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use App\Support\Tenancy\WorkspaceLocale;
use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Le cuenta a quien pidió una aprobación qué pasó con ella (0.94.0). Si es del equipo del negocio, por «Mis avisos». Si entra por su agencia,
 * a la campana de su propio negocio, su correo y su celular, como lo de «Clientes de tu agencia». Si ya no está, a quienes mandan en el
 * negocio: una campaña que no salió no se puede quedar sin que nadie lo sepa.
 *
 * A quién le toca se mira aquí, al entregar. Cada canal sale una vez aunque el trabajo se repita.
 */
final class TellRequester implements ShouldBeEncrypted, ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    /** @param array<string, mixed> $notice `TeamNotice` */
    public function __construct(public string $workspaceIdValue, public ?string $userId, public array $notice)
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

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120];
    }

    public function handle(NotifyTeam $notify, CurrentWorkspace $current, Branding $branding, PushNotifier $push): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        if ($workspace === null) {
            return;
        }
        if ($this->userId !== null && ! TeamMembership::has($workspace->id, $this->userId)) {
            $person = array_values(array_filter(AgencyPeople::of((string) $workspace->account_id), fn (AgencyPerson $p): bool => $p->id === $this->userId))[0] ?? null;
            $home = $person !== null ? Workspace::query()->find($person->homeId) : null;
            if ($person !== null && $home !== null) {
                $current->run($home, fn () => WorkspaceLocale::run($home, fn () => $this->agency($workspace, $home, $person, $branding, $push)));

                return;
            }
        }
        $to = TeamMembership::has($workspace->id, $this->userId) ? [(string) $this->userId] : array_values(WorkspaceOwners::users($workspace)->map(fn (User $u): string => (string) $u->id)->all());
        $notify->handle($workspace, TeamNotice::fromArray(['userIds' => $to] + $this->notice));
    }

    private function agency(Workspace $client, Workspace $home, AgencyPerson $person, Branding $branding, PushNotifier $push): void
    {
        $notice = TeamNotice::fromArray($this->notice);
        $url = '/w/'.$client->publicId().'/'.ltrim((string) $notice->path, '/');
        $title = $notice->title.' · '.$client->name;
        $this->once($home, 'in_app', function () use ($home, $person, $notice, $title, $url): void {
            $row = Notice::query()->create(['workspace_id' => $home->id, 'user_id' => $person->id, 'kind' => $notice->kind, 'title' => mb_substr($title, 0, 190), 'body' => $notice->body, 'url' => $url]);
            event(new NoticeCreated($home->id, $person->id, $row->publicId()));
        });
        if ($person->wants('email') && PlatformMail::available() && filter_var($person->email, FILTER_VALIDATE_EMAIL) !== false) {
            $this->once($home, 'email', function () use ($home, $client, $person, $branding, $notice, $title, $url): void {
                $brand = $branding->for($home);
                Mail::to($person->email)->send((new RequesterMail($title, (string) $notice->body, (string) $client->name, rtrim((string) ($brand->panelUrl ?: config('app.url')), '/').$url, $brand))->locale(app()->getLocale()));
            });
        }
        if ($person->wants('push')) {
            $this->once($home, 'push', fn () => $this->push($push, $person, new PushMessage(title: $title, url: $url, body: $notice->body, tag: 'aprobacion-'.substr(sha1($notice->dedupe), 0, 24))));
        }
    }

    /** Al celular donde esa persona activó las notificaciones: el de su negocio primero. */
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

    private function once(Workspace $home, string $channel, Closure $send): void
    {
        $key = RedisKey::for($home->id, 'approval_notice:'.sha1((string) $this->notice['dedupe']).':'.$this->userId.':'.$channel);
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
}
