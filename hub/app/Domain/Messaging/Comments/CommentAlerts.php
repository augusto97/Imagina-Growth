<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments;

use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Messaging\Comments\Jobs\NotifyWaitingComments;
use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Domain\Messaging\Comments\Queries\CommentInbox;
use App\Domain\Messaging\Comments\Support\CommentApi;
use App\Domain\Notices\Actions\NotifyTeam;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\RedisKey;
use Illuminate\Support\Facades\Cache;

/**
 * Aviso al equipo de los comentarios que esperan a una persona (0.78.0, modulos.md M11): una queja o lo que la IA dejó
 * «Para revisar». Van juntos: el primero avisa al minuto y los que lleguen después esperan al siguiente aviso, que no sale
 * antes de `GAP_MINUTES`, así una publicación con muchos comentarios no llena el celular. Se entera quien se entera de un
 * chat sin dueño (`InboxAlerts::targets`), con sus preferencias de avisos de conversaciones.
 */
final class CommentAlerts
{
    public const GAP_MINUTES = 30;

    /** Lo que se espera desde el primero, por si llegan varios seguidos. */
    public const SETTLE_SECONDS = 60;

    public function __construct(private readonly NotifyTeam $notify) {}

    /** Un comentario quedó esperando a una persona: programa el aviso si no hay uno en camino. */
    public static function queue(string $workspaceId): void
    {
        if (! Cache::add(self::key($workspaceId, 'queued'), 1, now()->addHours(2))) {
            return;
        }
        $last = Cache::get(self::key($workspaceId, 'last'));
        $next = is_int($last) ? $last + self::GAP_MINUTES * 60 - now()->getTimestamp() : 0;
        NotifyWaitingComments::dispatch($workspaceId)->delay(now()->addSeconds(max(self::SETTLE_SECONDS, $next)));
    }

    /** @return int personas avisadas */
    public function send(Workspace $workspace): int
    {
        // Primero se suelta: uno que llegue mientras tanto programa su propio aviso.
        Cache::forget(self::key($workspace->id, 'queued'));
        $last = Cache::get(self::key($workspace->id, 'last'));
        $now = now()->getTimestamp();
        // Los que ya alguien atendió, ocultó o borró no avisan.
        $waiting = SocialComment::query()->where('workspace_id', $workspace->id)->where('status', SocialComment::OPEN)->where('hidden', false)
            ->whereIn('ai_status', CommentInbox::REVIEW)->where('ai_at', '>=', is_int($last) ? now()->setTimestamp($last) : now()->subHours(3))
            ->orderByDesc('ai_at')->orderByDesc('id')->limit(100)->get();
        $latest = $waiting->first(fn (SocialComment $c) => $c->ai_intent === 'complaint') ?? $waiting->first();
        if ($latest === null) {
            return 0;
        }
        Cache::put(self::key($workspace->id, 'last'), $now, now()->addDay());
        $complaints = $waiting->where('ai_intent', 'complaint')->count();
        $network = CommentApi::networkName($latest->network);
        $who = trim((string) $latest->author_name);
        $quote = mb_strimwidth(trim((string) preg_replace('/\s+/u', ' ', (string) $latest->body)), 0, 180, '…');

        return $this->notify->handle($workspace, new TeamNotice(
            kind: 'comment.waiting', group: 'conversations',
            title: match (true) {
                $waiting->count() > 1 && $complaints > 0 => trans_choice('{1} :total comentarios esperan a tu equipo, uno es una queja|[2,*] :total comentarios esperan a tu equipo, :count son quejas', $complaints, ['total' => $waiting->count()]),
                $waiting->count() > 1 => __(':total comentarios esperan a tu equipo', ['total' => $waiting->count()]),
                $complaints > 0 => __('Una queja en los comentarios de :network', ['network' => $network]),
                default => __('Un comentario de :network espera a tu equipo', ['network' => $network]),
            },
            body: $who !== '' ? $who.': '.$quote : $quote,
            path: 'comentarios?estado=review', dedupe: 'comments:'.$latest->id.':'.$now,
            userIds: InboxAlerts::targets($workspace, null), privateBody: true,
        ));
    }

    private static function key(string $workspaceId, string $name): string
    {
        return RedisKey::for($workspaceId, 'comment-alerts:'.$name);
    }
}
