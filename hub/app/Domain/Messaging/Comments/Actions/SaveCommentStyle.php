<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments\Actions;

use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Messaging\Comments\CommentReplies;
use App\Domain\Messaging\Comments\CommentStyle;
use App\Domain\Messaging\Comments\Models\CommentAiStyle;
use App\Domain\Messaging\Comments\Models\SocialComment;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Guarda cómo responde la IA en los comentarios (`CommentStyle`, 0.86.0): lo que se elige en la página y los ejemplos que salen
 * de una respuesta del equipo. La auditoría dice qué partes cambiaron, nunca lo que dicen.
 *
 * @phpstan-import-type Style from CommentStyle
 */
final class SaveCommentStyle
{
    /** Las partes de la página (`audit.field_names`) y lo que hay en cada una. */
    private const PARTS = [
        'comment_voice' => ['tone', 'linkedin_formal', 'address', 'length', 'emojis', 'signature'],
        'comment_actions' => ['actions'],
        'comment_topics' => ['topics', 'topic_action'],
        'comment_banned' => ['banned'],
        'comment_examples' => ['examples'],
        'comment_knowledge' => ['use_knowledge'],
    ];

    public function __construct(private readonly RecordAuditLog $audit) {}

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        $actions = [];
        foreach (CommentStyle::ACTIONS as $intent => $allowed) {
            $actions["actions.{$intent}"] = ['required', Rule::in($allowed)];
        }

        return [
            'tone' => ['required', Rule::in(CommentStyle::TONES)],
            'linkedin_formal' => ['required', 'boolean'],
            'address' => ['required', Rule::in(CommentStyle::ADDRESS)],
            'length' => ['required', Rule::in(array_keys(CommentStyle::LENGTHS))],
            'emojis' => ['required', Rule::in(CommentStyle::EMOJIS)],
            'signature' => ['nullable', 'string', 'max:'.CommentStyle::SIGNATURE_MAX],
            'actions' => ['required', 'array'],
            ...$actions,
            'topics' => ['present', 'array', 'max:'.CommentStyle::TOPICS_MAX],
            'topics.*' => ['nullable', 'string', 'max:'.CommentStyle::TOPIC_MAX],
            'topic_action' => ['required', Rule::in(CommentStyle::TOPIC_ACTIONS)],
            'banned' => ['present', 'array', 'max:'.CommentStyle::BANNED_MAX],
            'banned.*' => ['nullable', 'string', 'max:'.CommentStyle::BANNED_WORD_MAX],
            'examples' => ['present', 'array', 'max:'.CommentStyle::EXAMPLES_MAX],
            'examples.*.id' => ['nullable', 'string', 'max:16'],
            'examples.*.comment' => ['required', 'string', 'max:'.CommentStyle::EXAMPLE_COMMENT_MAX],
            'examples.*.reply' => ['required', 'string', 'max:'.CommentStyle::EXAMPLE_REPLY_MAX],
            'use_knowledge' => ['required', 'boolean'],
        ];
    }

    /**
     * @param  array<mixed>  $input
     * @return bool si cambió algo
     */
    public function handle(string $workspaceId, array $input, ?string $userId): bool
    {
        $was = CommentStyle::of($workspaceId);
        $style = CommentStyle::normalize($input);
        $changed = array_keys(array_filter(self::PARTS, function (array $keys) use ($style, $was): bool {
            $part = array_flip($keys);

            return array_intersect_key($style, $part) !== array_intersect_key($was, $part);
        }));
        if ($changed === []) {
            return false;
        }
        $this->audit->handle('comments.style_saved', $this->store($workspaceId, $style, $userId), ['fields' => $changed], $workspaceId);

        return true;
    }

    /**
     * Suma como ejemplo lo que una persona del equipo le respondió en público a alguien, sin correos, teléfonos, el nombre de
     * quien comentó ni la firma.
     *
     * @return array{added: bool, total: int} `added` falso si ya estaba
     *
     * @throws ValidationException
     */
    public function example(SocialComment $comment, ?string $userId): array
    {
        $style = CommentStyle::of($comment->workspace_id);
        $said = self::clean((string) $comment->body, $comment->author_name);
        $reply = self::clean(CommentStyle::unsigned($style, (string) $comment->reply_body), $comment->author_name);
        if ($comment->replied_at === null || $comment->reply_by_ai || $said === '' || $reply === '') {
            throw ValidationException::withMessages(['comment' => __('Solo sirve de ejemplo un comentario con texto que ya respondió en público una persona de tu equipo.')]);
        }
        $key = fn (array $e): string => CommentReplies::text($e['comment'].' '.$e['reply']);
        $example = ['comment' => trim(mb_substr($said, 0, CommentStyle::EXAMPLE_COMMENT_MAX)), 'reply' => trim(mb_substr($reply, 0, CommentStyle::EXAMPLE_REPLY_MAX))];
        if (in_array($key($example), array_map($key, $style['examples']), true)) {
            return ['added' => false, 'total' => count($style['examples'])];
        }
        if (count($style['examples']) >= CommentStyle::EXAMPLES_MAX) {
            throw ValidationException::withMessages(['comment' => __('Ya tienes :max ejemplos, que son los que caben. Quita uno en «La IA en los comentarios» y vuelve a intentarlo.', ['max' => CommentStyle::EXAMPLES_MAX])]);
        }
        $style = CommentStyle::normalize(['examples' => [...$style['examples'], $example]] + $style);
        $this->audit->handle('comments.example_added', $this->store($comment->workspace_id, $style, $userId), ['network' => $comment->network], $comment->workspace_id);

        return ['added' => true, 'total' => count($style['examples'])];
    }

    /** @param Style $style */
    private function store(string $workspaceId, array $style, ?string $userId): CommentAiStyle
    {
        return CommentAiStyle::query()->updateOrCreate(['workspace_id' => $workspaceId], ['settings' => $style, 'updated_by' => $userId]);
    }

    /** Sin correos ni teléfonos ni el nombre de quien comentó («¡Hola, Luisa!» → «¡Hola!»). */
    private static function clean(string $text, ?string $author): string
    {
        $text = (string) PiiScrubber::scrub(trim($text));
        $names = array_filter([(string) $author, explode(' ', trim((string) $author))[0]], fn (string $n) => mb_strlen($n) >= 3);
        foreach ($names as $name) {
            // Con su mayúscula, para no quitar una palabra cualquiera («rosa»).
            $text = (string) preg_replace('/(?:\s*,)?\s*@?(?<![\p{L}\d])'.preg_quote($name, '/').'(?![\p{L}\d])/u', '', $text);
        }

        return trim((string) preg_replace('/^[\s,;:]+/u', '', $text));
    }
}
