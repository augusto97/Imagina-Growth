<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Http\Api;

use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\Drivers\MetaSocialDriver;
use App\Domain\Messaging\Comments\CommentReplies;
use App\Domain\Messaging\Comments\ReplyToComment;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Message;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Comentarios de Instagram y Facebook al chat (0.32.0, revisión de módulos C12): las reglas de una cuenta de Messenger o
 * Instagram (`CommentReplies`). Ver y cambiar con `ws.manageWorkspace`, como el resto del canal. Al prender las de
 * Messenger se suscribe la página al campo `feed` (los comentarios); si Meta no deja, se guarda igual y se dice por qué.
 * La auditoría lleva cuántas reglas y palabras, nunca los textos.
 */
final class CommentRepliesController
{
    public function __construct(private readonly DriverRegistry $drivers, private readonly RecordAuditLog $audit) {}

    public function show(string $channel): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');

        return response()->json(['data' => $this->present($this->find($channel))]);
    }

    public function update(Request $request, string $channel): JsonResponse
    {
        Gate::authorize('ws.manageWorkspace');
        $account = $this->find($channel);
        $input = $request->validate([
            'enabled' => ['required', 'boolean'],
            'rules' => ['present', 'array', 'max:'.CommentReplies::MAX_RULES],
            'rules.*.keywords' => ['required', 'array', 'max:'.CommentReplies::MAX_KEYWORDS],
            'rules.*.keywords.*' => ['nullable', 'string', 'max:'.CommentReplies::KEYWORD_MAX],
            'rules.*.message' => ['required', 'string', 'max:'.CommentReplies::MESSAGE_MAX],
        ]);
        $settings = CommentReplies::normalize($input);
        if ($input['enabled'] === true && $settings['rules'] === []) {
            throw ValidationException::withMessages(['rules' => __('Agrega al menos una palabra con letras o números y el mensaje que recibe quien la comente.')]);
        }
        $subscription = null;
        $driver = $this->drivers->for($account->provider);
        if ($settings['enabled'] && $account->provider === 'meta_messenger' && $driver instanceof MetaSocialDriver) {
            $pageId = $account->credential('page_id');
            $token = $account->credential('page_access_token');
            $subscription = $pageId === null || $token === null ? __('Falta la página o el token en la cuenta.') : $driver->subscribePage($pageId, $token, ['feed']);
        }
        $account->mergeConfig(['comment_replies' => $settings + ['last_error' => null]]);
        $account->save();
        $this->audit->handle('channel.comment_replies_saved', $account, [
            'enabled' => $settings['enabled'], 'rules' => count($settings['rules']),
            'keywords' => array_sum(array_map(fn (array $r): int => count($r['keywords']), $settings['rules'])),
        ], $account->workspace_id);

        return response()->json(['data' => $this->present($account->refresh()) + ['subscription_error' => $subscription]]);
    }

    /** @return array<string, mixed> */
    private function present(ChannelAccount $account): array
    {
        $settings = CommentReplies::of($account);
        $since = now()->subDays(30);
        $sent = Message::query()->where('channel_account_id', $account->id)->where('source_type', ReplyToComment::SOURCE)->where('created_at', '>=', $since);
        $replied = (clone $sent)->whereExists(fn ($q) => $q->selectRaw('1')->from('messages as answer')
            ->whereColumn('answer.workspace_id', 'messages.workspace_id')->whereColumn('answer.channel_account_id', 'messages.channel_account_id')
            ->whereColumn('answer.contact_id', 'messages.contact_id')->where('answer.direction', 'in')->whereColumn('answer.created_at', '>=', 'messages.created_at'))
            ->distinct()->count('contact_id');

        return [
            'network' => $account->provider === 'meta_instagram' ? 'instagram' : 'facebook',
            'enabled' => $settings['enabled'],
            'rules' => $settings['rules'],
            'last_error' => $settings['last_error'],
            'stats' => ['days' => 30, 'sent' => $sent->count(), 'replied' => $replied],
            'limits' => ['rules' => CommentReplies::MAX_RULES, 'keywords' => CommentReplies::MAX_KEYWORDS, 'keyword' => CommentReplies::KEYWORD_MAX,
                'message' => CommentReplies::MESSAGE_MAX, 'reply_days' => CommentReplies::REPLY_DAYS, 'per_person_hours' => CommentReplies::PER_PERSON_HOURS],
        ];
    }

    private function find(string $publicId): ChannelAccount
    {
        $account = ChannelAccount::findByPublicId($publicId) ?? abort(404);
        if (! in_array($account->provider, CommentReplies::PROVIDERS, true) || $account->status === 'disconnected') {
            throw ValidationException::withMessages(['account' => __('Solo una página de Facebook o una cuenta de Instagram conectada responde comentarios.')]);
        }

        return $account;
    }
}
