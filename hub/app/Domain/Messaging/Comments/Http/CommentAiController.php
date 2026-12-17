<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Http;

use App\Domain\Intelligence\Ai\Support\AiAvailability;
use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\Drivers\MetaSocialDriver;
use App\Domain\Messaging\Comments\CommentAi;
use App\Domain\Messaging\Comments\CommentReplies;
use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Domain\Messaging\Comments\Support\CommentApi;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * La IA responde los comentarios (0.65.0, modulos.md M11): los ajustes de una página de Facebook, una cuenta de
 * Instagram o una página de LinkedIn (0.66.0; solo en público) (`CommentAi`). Ver y cambiar con `ws.manageWorkspace`, como el resto del canal. Al encenderla en Messenger se
 * suscribe la página a `feed` (los comentarios); si Meta no deja, se guarda igual y se dice por qué. La auditoría lleva
 * los modos y cuántos casos y palabras, nunca las indicaciones ni las palabras.
 */
final class CommentAiController
{
    public function __construct(private readonly DriverRegistry $drivers, private readonly RecordAuditLog $audit, private readonly AiAvailability $availability) {}

    /** GET channels/{cha}/comment-ai */
    public function show(string $channel): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');

        return response()->json(['data' => $this->present($this->find($channel))]);
    }

    /** PUT channels/{cha}/comment-ai */
    public function update(Request $request, string $channel): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $account = $this->find($channel);
        $input = $request->validate([
            'enabled' => ['required', 'boolean'],
            'public' => ['required', Rule::in(CommentAi::MODES)],
            'private' => ['required', Rule::in(CommentAi::MODES)],
            'private_scope' => ['required', Rule::in(CommentAi::SCOPES)],
            'private_intents' => ['present', 'array', 'max:'.count(CommentAi::INTEREST)],
            'private_intents.*' => ['string', Rule::in(CommentAi::INTEREST)],
            'private_keywords' => ['present', 'array', 'max:'.CommentAi::KEYWORDS_MAX],
            'private_keywords.*' => ['nullable', 'string', 'max:'.CommentReplies::KEYWORD_MAX],
            'hide_spam' => ['required', 'boolean'],
            'instructions' => ['nullable', 'string', 'max:'.CommentAi::INSTRUCTIONS_MAX],
        ]);
        $network = CommentApi::network($account);
        $settings = CommentAi::normalize($input, $network);
        if ($input['enabled'] === true && ! $settings['enabled']) {
            throw ValidationException::withMessages(['public' => $network === 'linkedin'
                ? __('Elige cómo responde la IA en público: sola o para que una persona apruebe.')
                : __('Elige qué hace la IA: responder en público, escribir por privado (y a quién) u ocultar el spam.')]);
        }
        $subscription = null;
        $driver = $this->drivers->for($account->provider);
        if ($settings['enabled'] && $account->provider === 'meta_messenger' && $driver instanceof MetaSocialDriver) {
            $pageId = $account->credential('page_id');
            $token = $account->credential('page_access_token');
            $subscription = $pageId === null || $token === null ? __('Falta la página o el token en la cuenta.') : $driver->subscribePage($pageId, $token, ['feed']);
            if ($subscription === null && ! isset($account->config['comments']['subscribed_at'])) {
                $account->mergeConfig(['comments' => ['subscribed_at' => now()->toIso8601String()]]);
            }
        }
        $account->mergeConfig(['comment_ai' => $settings]);
        $account->save();
        $this->audit->handle('channel.comment_ai_saved', $account, [
            'enabled' => $settings['enabled'], 'public' => $settings['public'], 'private' => $settings['private'],
            'private_scope' => $settings['private_scope'], 'intents' => count($settings['private_intents']),
            'keywords' => count($settings['private_keywords']), 'hide_spam' => $settings['hide_spam'], 'instructions' => $settings['instructions'] !== '',
        ], $account->workspace_id);

        return response()->json(['data' => $this->present($account->refresh()) + ['subscription_error' => $subscription]]);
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
