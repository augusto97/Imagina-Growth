<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Jobs;

use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Models\InboxStatus;
use App\Domain\Inbox\Push\PushMessage;
use App\Domain\Inbox\Push\PushNotifier;
use App\Domain\Inbox\Realtime\InboxPeopleChanged;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Inbox\Support\TeamStatus;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\RedisKey;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * «¿Ya volviste?» (0.88.0, docs/diseno/equipo-en-orden.md §6): `SetInboxStatus` lo deja programado para la hora en que la persona
 * dijo que volvía. Si a esa hora sigue en **el mismo** estado (la misma `version`), la app abierta le pregunta (la franja
 * `StatusStrip`) y le llega al celular, con «Sí, disponible» y «15 minutos más». **Nunca la pone disponible sola**: llegarían chats a
 * quien sigue en la reunión. Si ya cambió de estado o pidió más tiempo, no hace nada.
 */
final class AskIfBack implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** La etiqueta del aviso: el siguiente reemplaza al anterior. */
    public const TAG = 'igr-estado';

    public int $tries = 2;

    public int $timeout = 30;

    public function __construct(public string $workspaceIdValue, public string $userId, public string $version)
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

    public function handle(PushNotifier $push): void
    {
        $workspace = Workspace::query()->find($this->workspaceIdValue);
        $row = InboxStatus::query()->where('user_id', $this->userId)->first();
        if ($workspace === null || $row === null || TeamStatus::version($row) !== $this->version || ! in_array($this->userId, AssignConversation::agents($workspace->id), true)) {
            return;
        }
        // Una cola que no sabe esperar (la de desarrollo) lo corre enseguida: todavía no es la hora.
        if ($row->back_at === null || $row->back_at->greaterThan(now()->addSeconds(30))) {
            return;
        }
        event(new InboxPeopleChanged($workspace->id, $this->userId));
        // El aviso sale aparte y no por el centro de avisos: es una pregunta de ahora, no algo para leer después ni para el correo.
        if (InboxAlerts::wants($workspace, $this->userId, 'push') && Cache::add(RedisKey::for($workspace->id, 'inbox:asked-back:'.$this->userId.':'.$this->version), 1, 3600)) {
            $push->notify($workspace->id, $this->userId, new PushMessage(
                title: (string) __('¿Ya volviste?'),
                url: '/w/'.$workspace->publicId().'/bandeja',
                body: (string) __('Estás en «:status». Mientras tanto no te llegan chats nuevos ni llamadas.', ['status' => TeamStatus::label($row->status)]),
                tag: self::TAG,
                // Los hace la app al abrirse, con la sesión de la persona (`StatusStrip`, `?accion=volver` y `?accion=mas`).
                actions: [['action' => 'back', 'title' => (string) __('Sí, disponible')], ['action' => 'more', 'title' => (string) __('15 minutos más')]],
            ));
        }
    }
}
