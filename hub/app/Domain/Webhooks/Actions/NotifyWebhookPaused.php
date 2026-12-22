<?php

declare(strict_types=1);

namespace App\Domain\Webhooks\Actions;

use App\Domain\Flows\Support\TemplateRef;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Templates\Library\TemplateLibrary;
use App\Domain\Webhooks\Models\WebhookSubscription;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Throwable;

/** Avisa por correo a los dueños que un webhook no responde y estamos guardando todo (`waiting`, 0.80.0) o que se pausó (`paused`). */
final class NotifyWebhookPaused
{
    public function __construct(private readonly MessageDispatcher $dispatcher, private readonly CurrentWorkspace $current) {}

    /** Lleva un rato sin responder: se guarda todo y sale cuando vuelva. No hay nada que reenviar a mano. */
    public function waiting(WebhookSubscription $sub, string $lastError): void
    {
        $this->send($sub, $lastError, 'webhook_waiting', __('Un sistema conectado no responde'),
            __('El webhook «:name» a :host no responde desde hace un rato. No se pierde nada: guardamos los avisos y los enviamos apenas vuelva. Revisa el sistema que los recibe.', self::names($sub)));
    }

    /** Lleva días sin responder: quedó en pausa. */
    public function paused(WebhookSubscription $sub, string $lastError): void
    {
        $this->send($sub, $lastError, 'webhook_paused', __('Pausamos un webhook que no responde'),
            __('El webhook «:name» a :host lleva :n horas sin responder y quedó en pausa: ya no guarda avisos nuevos. Revisa el sistema que los recibe y actívalo de nuevo desde API e integraciones; al activarlo sale lo que quedó guardado.',
                self::names($sub) + ['n' => max(1, (int) config('igr.webhooks.pause_after_hours', 72))]));
    }

    /** @return array{name: string, host: string} */
    private static function names(WebhookSubscription $sub): array
    {
        $host = (string) parse_url($sub->url, PHP_URL_HOST);

        return ['name' => $sub->name ?? $host, 'host' => $host];
    }

    private function send(WebhookSubscription $sub, string $lastError, string $key, string $title, string $summary): void
    {
        $workspace = Workspace::query()->find($sub->workspace_id);
        if ($workspace === null) {
            return;
        }
        $this->current->run($workspace, function () use ($workspace, $sub, $lastError, $key, $title, $summary): void {
            TemplateLibrary::install($workspace, TemplateRef::TEAM_ALERT);
            $templateId = TemplateRef::resolve($workspace->id, 'email', null, TemplateRef::TEAM_ALERT);
            if ($templateId === null) {
                return;
            }
            $url = rtrim((string) config('app.url'), '/').'/w/'.$workspace->publicId().'/integraciones';
            $owners = $workspace->users()->wherePivot('role', WorkspaceRole::Owner->value)->pluck('email')->map(fn ($e) => (string) $e)->all();
            foreach (array_slice($owners, 0, 10) as $i => $to) {
                try {
                    $this->dispatcher->dispatch(new OutboundMessage(
                        workspaceId: $workspace->id,
                        contactId: null,
                        channel: Channel::Email,
                        kind: MessageKind::Utility,
                        sourceType: 'system',
                        sourceId: $sub->id,
                        templateId: $templateId,
                        context: ['aviso' => ['titulo' => $title, 'resumen' => $summary, 'detalle' => __('Último error: :error', ['error' => $lastError]), 'texto' => $summary, 'url' => $url]],
                        idempotencyKey: $key.':'.$sub->id.':'.now()->format('YmdHi').':'.$i,
                        to: $to,
                    ));
                } catch (Throwable $e) {
                    report($e);
                }
            }
        });
    }
}
