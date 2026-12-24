<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Http;

use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Messaging\Comments\Actions\SaveCommentAi;
use App\Domain\Messaging\Comments\CommentAi;
use App\Domain\Messaging\Comments\CommentReplies;
use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Domain\Messaging\Comments\Support\CommentApi;
use App\Domain\Messaging\Models\ChannelAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Los ajustes de la IA en los comentarios por cuenta (0.65.0): la ruta de antes de la 0.86.0, para un panel que siga abierto. La
 * página «La IA en los comentarios» usa `CommentStyleController`, que guarda la voz y todas las cuentas juntas; las dos pasan por
 * `SaveCommentAi`. Ver y cambiar con `ws.manageWorkspace`, como el resto del canal.
 */
final class CommentAiController
{
    public function __construct(private readonly AiAvailability $availability) {}

    /** GET channels/{cha}/comment-ai */
    public function show(string $channel): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');

        return response()->json(['data' => $this->present($this->find($channel))]);
    }

    /** PUT channels/{cha}/comment-ai */
    public function update(Request $request, string $channel, SaveCommentAi $save): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $account = $this->find($channel);
        $error = $save->handle($account, $save->settings($account, $request->validate(SaveCommentAi::rules())));

        return response()->json(['data' => $this->present($account->refresh()) + ['subscription_error' => $error]]);
    }

    /** @return array<string, mixed> */
    private function present(ChannelAccount $account): array
    {
        $since = now()->subDays(30);
        $network = CommentApi::network($account);
        $rows = SocialComment::query()->where('channel_account_id', $account->id)->where('ai_at', '>=', $since)->whereNotNull('ai_status');
        $byStatus = (clone $rows)->selectRaw('ai_status, COUNT(*) as n')->groupBy('ai_status')->pluck('n', 'ai_status')->map(fn ($n) => (int) $n);

        return [
            'network' => $network,
            'settings' => CommentAi::of($account),
            'supports' => ['private' => CommentApi::canReplyPrivately($network), 'hide' => CommentApi::canHide($network)],
            'ai_unavailable' => $this->availability->reason($account->workspace_id),
            'stats' => [
                'days' => 30,
                'public' => (clone $rows)->where('reply_by_ai', true)->count(),
                'private' => (clone $rows)->where('private_by_ai', true)->count(),
                'review' => SocialComment::query()->where('channel_account_id', $account->id)->where('ai_status', 'review')
                    ->where('status', '!=', SocialComment::REMOVED)->count(),
                'team' => (int) ($byStatus['team'] ?? 0),
                'hidden' => (int) ($byStatus['hidden'] ?? 0),
            ],
            'limits' => [
                'keywords' => CommentAi::KEYWORDS_MAX, 'keyword' => CommentReplies::KEYWORD_MAX, 'instructions' => CommentAi::INSTRUCTIONS_MAX,
                'per_hour' => CommentAi::MAX_PER_HOUR, 'reply_days' => CommentReplies::REPLY_DAYS,
            ],
            'intents' => CommentAi::INTEREST,
        ];
    }

    private function find(string $publicId): ChannelAccount
    {
        $account = ChannelAccount::findByPublicId($publicId) ?? abort(404);
        if (! in_array($account->provider, CommentAi::PROVIDERS, true) || $account->status === 'disconnected') {
            throw ValidationException::withMessages(['account' => __('Solo una página de Facebook o de LinkedIn o una cuenta de Instagram conectada responde comentarios.')]);
        }

        return $account;
    }
}
