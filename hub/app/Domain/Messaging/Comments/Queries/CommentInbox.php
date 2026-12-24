<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Queries;

use App\Domain\Messaging\Comments\CommentAi;
use App\Domain\Messaging\Comments\CommentReplies;
use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Domain\Messaging\Comments\Support\CommentApi;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\User;
use App\Support\Ids\PrefixedId;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * La lista de «Comentarios» (0.53.0): los comentarios de Instagram, Facebook y la página de LinkedIn (0.66.0) de las
 * cuentas conectadas, los más nuevos
 * primero, por estado (`open` pendientes, `done` atendidos, `hidden` ocultos o `all`), red y cuenta, de a `PER_PAGE`
 * con el cursor del último (`commented_at` e ID). Cada fila trae lo público de la publicación, la respuesta pública y la
 * privada con quién las escribió, si todavía se le puede escribir por privado (`can_private`) y si la red deja ocultarlo
 * (`can_hide`; LinkedIn no). `meta` da las cuentas y los pendientes.
 *
 * La IA en los comentarios (0.65.0): cada fila trae `ai` (lo que hizo o propuso: `status`, `reason`, `intent`, el `topic` que
 * el negocio no trata en público —0.86.0— y los borradores para aprobar) y `by_ai` en la respuesta pública y la privada. El filtro `review` («Para revisar») son los
 * pendientes donde la IA dejó algo para aprobar o se lo pasó al equipo; `meta.review` los cuenta.
 */
final class CommentInbox
{
    public const PER_PAGE = 30;

    public const FILTERS = ['open', 'review', 'done', 'hidden', 'all'];

    /** Lo que la IA deja a una persona: propuestas para aprobar o un comentario que no quiso contestar. */
    public const REVIEW = ['review', 'team'];

    /** Tope del número del menú: el panel muestra «99+». */
    private const COUNT_CAP = 100;

    /**
     * Los «Pendientes» para el número del menú (0.78.0): los mismos de la página, contados hasta `COUNT_CAP` porque
     * `GET inbox/badge` se pide todo el tiempo.
     */
    public static function waiting(string $workspaceId): int
    {
        return DB::query()->fromSub(
            SocialComment::query()->where('workspace_id', $workspaceId)->where('status', SocialComment::OPEN)->where('hidden', false)->selectRaw('1 as n')->limit(self::COUNT_CAP)->toBase(), 'c',
        )->count();
    }

    /**
     * @param  array{status?: string|null, network?: string|null, account?: string|null, before?: string|null}  $filters
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function handle(string $workspaceId, array $filters): array
    {
        $accounts = ChannelAccount::query()->whereIn('provider', CommentAi::PROVIDERS)->orderBy('created_at')->get();
        $query = SocialComment::query()->where('workspace_id', $workspaceId);
        $status = in_array($filters['status'] ?? null, self::FILTERS, true) ? (string) $filters['status'] : 'open';
        match ($status) {
            'open' => $query->where('status', SocialComment::OPEN)->where('hidden', false),
            'review' => $query->where('status', SocialComment::OPEN)->whereIn('ai_status', self::REVIEW),
            'done' => $query->where('status', SocialComment::DONE),
            'hidden' => $query->where('hidden', true)->where('status', '!=', SocialComment::REMOVED),
            default => null,
        };
        if (in_array($filters['network'] ?? null, SocialComment::NETWORKS, true)) {
            $query->where('network', $filters['network']);
        }
        $account = is_string($filters['account'] ?? null) ? $accounts->first(fn (ChannelAccount $a) => $a->publicId() === $filters['account']) : null;
        if ($account !== null) {
            $query->where('channel_account_id', $account->id);
        }
        $this->before($query, $filters['before'] ?? null);
        $rows = $query->orderByDesc('commented_at')->orderByDesc('id')->limit(self::PER_PAGE + 1)->get();
        $more = $rows->count() > self::PER_PAGE;
        $rows = $rows->take(self::PER_PAGE)->values();
        $last = $rows->last();

        return [
            'data' => $this->present($rows, $accounts),
            'meta' => [
                'next' => $more && $last !== null ? $last->commented_at->getTimestamp().'.'.$last->publicId() : null,
                'status' => $status,
                'open' => SocialComment::query()->where('workspace_id', $workspaceId)->where('status', SocialComment::OPEN)->where('hidden', false)
                    ->selectRaw('network, COUNT(*) as n')->groupBy('network')->pluck('n', 'network')->map(fn ($n) => (int) $n)->all(),
                'review' => SocialComment::query()->where('workspace_id', $workspaceId)->where('status', SocialComment::OPEN)->whereIn('ai_status', self::REVIEW)->count(),
                'accounts' => $accounts->map(fn (ChannelAccount $a) => [
                    'id' => $a->publicId(), 'name' => $a->display_name, 'network' => CommentApi::network($a),
                    'active' => $a->isActive(), 'comments_since' => $a->config['comments']['subscribed_at'] ?? null,
                    'ai' => CommentAi::of($a)['enabled'],
                    // LinkedIn se consulta cada 5 minutos: la última falla de esa consulta, en palabras (0.66.0).
                    'error' => CommentApi::network($a) === 'linkedin' && $a->isActive() ? $a->last_error : null,
                ])->values()->all(),
                'private_days' => CommentReplies::REPLY_DAYS,
            ],
        ];
    }

    /**
     * Una fila (después de una acción).
     *
     * @return array<string, mixed>
     */
    public function one(SocialComment $comment): array
    {
        return $this->present(collect([$comment]), ChannelAccount::query()->whereKey($comment->channel_account_id)->get())[0];
    }

    /**
     * @param  Collection<int, SocialComment>  $rows
     * @param  Collection<int, ChannelAccount>  $accounts
     * @return list<array<string, mixed>>
     */
    private function present(Collection $rows, Collection $accounts): array
    {
        $users = User::query()->whereIn('id', $rows->flatMap(fn (SocialComment $c) => [$c->replied_by, $c->private_replied_by])->filter()->unique()->values())
            ->pluck('name', 'id');
        $chats = Conversation::query()->whereIn('id', $rows->pluck('conversation_id')->filter()->unique()->values())->get()->keyBy('id');
        $byId = $accounts->keyBy('id');

        return array_values($rows->map(function (SocialComment $c) use ($users, $chats, $byId): array {
            $account = $byId->get($c->channel_account_id);
            $chat = $c->conversation_id !== null ? $chats->get($c->conversation_id) : null;

            return [
                'id' => $c->publicId(),
                'network' => $c->network,
                'account' => $account !== null ? ['id' => $account->publicId(), 'name' => $account->display_name] : null,
                'author' => $c->author_name,
                'body' => $c->body,
                'status' => $c->status,
                'hidden' => $c->hidden,
                'is_reply' => $c->parent_external_id !== null,
                'commented_at' => $c->commented_at->toIso8601String(),
                'post' => is_array($c->post) ? ['url' => $c->post['url'] ?? null, 'text' => $c->post['text'] ?? null, 'image' => $c->post['image'] ?? null] : null,
                'reply' => $c->replied_at !== null ? [
                    'body' => $c->reply_body, 'at' => $c->replied_at->toIso8601String(),
                    'by' => $c->replied_by !== null ? ($users[$c->replied_by] ?? null) : null,
                    'by_ai' => $c->reply_by_ai, 'from_network' => $c->replied_by === null && ! $c->reply_by_ai,
                ] : null,
                'private' => $c->private_replied_at !== null ? [
                    'at' => $c->private_replied_at->toIso8601String(), 'keyword' => $c->keyword,
                    'by' => $c->private_replied_by !== null ? ($users[$c->private_replied_by] ?? null) : null,
                    'conversation_id' => $chat?->publicId(), 'by_ai' => $c->private_by_ai,
                ] : null,
                'can_private' => $c->canReplyPrivately(),
                'can_hide' => CommentApi::canHide($c->network),
                'ai' => $c->ai_status !== null && $c->ai_status !== 'working' ? [
                    'status' => $c->ai_status, 'reason' => $c->ai_reason, 'intent' => $c->ai_intent, 'topic' => $c->ai_topic,
                    'public_draft' => $c->ai_public_draft, 'private_draft' => $c->ai_private_draft,
                    'at' => $c->ai_at?->toIso8601String(),
                ] : null,
            ];
        })->all());
    }

    /** @param Builder<SocialComment> $query */
    private function before(Builder $query, mixed $cursor): void
    {
        if (! is_string($cursor) || preg_match('/^(\d{1,12})\.(smc_[0-9A-Z]{26})$/', $cursor, $m) !== 1) {
            return;
        }
        $id = (string) PrefixedId::decode(SocialComment::ID_PREFIX, $m[2]);
        $at = Carbon::createFromTimestamp((int) $m[1], (string) config('app.timezone'))->format('Y-m-d H:i:s');
        $query->where(fn (Builder $q) => $q->where('commented_at', '<', $at)->orWhere(fn (Builder $q) => $q->where('commented_at', $at)->where('id', '<', $id)));
    }
}
