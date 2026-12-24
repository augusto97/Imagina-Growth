<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Actions;

use App\Domain\Messaging\Channels\DriverRegistry;
use App\Domain\Messaging\Channels\Drivers\MetaSocialDriver;
use App\Domain\Messaging\Comments\CommentAi;
use App\Domain\Messaging\Comments\CommentReplies;
use App\Domain\Messaging\Comments\Support\CommentApi;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Guarda qué hace la IA en los comentarios de una cuenta (`CommentAi`, 0.65.0): la usan la página «La IA en los comentarios»
 * (0.86.0) y la ruta de antes, por cuenta. Al encenderla en una página de Facebook la suscribe a `feed` (los comentarios); si
 * Meta no deja, se guarda igual y se dice por qué. La auditoría lleva los modos y cuántos casos y palabras, nunca los textos.
 *
 * @phpstan-import-type Settings from CommentAi
 */
final class SaveCommentAi
{
    public function __construct(private readonly DriverRegistry $drivers, private readonly RecordAuditLog $audit) {}

    /** @return array<string, list<mixed>> lo que se acepta de cada cuenta */
    public static function rules(): array
    {
        return [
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
        ];
    }

    /**
     * Los ajustes limpios. Encenderla sin nada que hacer no se guarda como apagada: se pide elegir.
     *
     * @param  array<mixed>  $input
     * @param  string  $field  dónde se dice lo que falta
     * @return Settings
     *
     * @throws ValidationException
     */
    public function settings(ChannelAccount $account, array $input, string $field = 'public'): array
    {
        $network = CommentApi::network($account);
        $settings = CommentAi::normalize($input, $network);
        if (($input['enabled'] ?? false) === true && ! $settings['enabled']) {
            throw ValidationException::withMessages([$field => $network === 'linkedin'
                ? __('Elige cómo responde la IA en público: sola o para que una persona apruebe.')
                : __('Elige qué hace la IA: responder en público, escribir por privado (y a quién) u ocultar el spam.')]);
        }

        return $settings;
    }

    /**
     * @param  Settings  $settings
     * @return string|null por qué Meta no dejó recibir los comentarios de la página
     */
    public function handle(ChannelAccount $account, array $settings): ?string
    {
        $error = null;
        $driver = $this->drivers->for($account->provider);
        if ($settings['enabled'] && $account->provider === 'meta_messenger' && $driver instanceof MetaSocialDriver) {
            $pageId = $account->credential('page_id');
            $token = $account->credential('page_access_token');
            $error = $pageId === null || $token === null ? (string) __('Falta la página o el token en la cuenta.') : $driver->subscribePage($pageId, $token, ['feed']);
            if ($error === null && ! isset($account->config['comments']['subscribed_at'])) {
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

        return $error;
    }
}
