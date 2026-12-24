<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Push;

/** Doble para las pruebas: guarda cada notificación. */
final class FakePushNotifier implements PushNotifier
{
    /** @var list<array{workspace: string, user: string, title: string, body: string|null, url: string, tag: string|null, ring: bool, actions: list<array{action: string, title: string}>, only: string|null}> */
    public array $sent = [];

    public static function install(): self
    {
        $fake = new self;
        app()->instance(PushNotifier::class, $fake);

        return $fake;
    }

    public function notify(string $workspaceId, string $userId, PushMessage $message, ?string $only = null): int
    {
        $this->sent[] = ['workspace' => $workspaceId, 'user' => $userId, 'title' => $message->title, 'body' => $message->body, 'url' => $message->url,
            'tag' => $message->tag, 'ring' => $message->ring, 'actions' => $message->actions, 'only' => $only];

        return 1;
    }
}
