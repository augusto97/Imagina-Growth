<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Push;

use App\Domain\Inbox\Models\PushSubscription;
use Illuminate\Support\Facades\Log;

/** Registra que hubo una notificación (nunca qué decía ni de quién) y marca las suscripciones usadas. */
final class LogPushNotifier implements PushNotifier
{
    public function notify(string $workspaceId, string $userId, PushMessage $message, ?string $only = null): int
    {
        $subs = PushSubscription::query()->where('workspace_id', $workspaceId)->where('user_id', $userId)
            ->when($only !== null, fn ($q) => $q->where('endpoint_hash', $only))->get();
        if ($subs->isEmpty()) {
            return 0;
        }
        PushSubscription::query()->whereIn('id', $subs->pluck('id'))->update(['last_used_at' => now()]);
        Log::info('igr.inbox.push', ['user' => $userId, 'subscriptions' => $subs->count(), 'url' => $message->url]);

        return $subs->count();
    }
}
