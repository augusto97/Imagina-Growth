<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Comments;

use App\Domain\Messaging\Comments\Actions\CommentActions;
use App\Domain\Messaging\Comments\Models\SocialComment;

/**
 * Un comentario por responder (0.86.0, docs/diseno/comentarios-ia.md §5): lo que dijo la persona, la publicación, cómo
 * responde el negocio en redes (`CommentStyle`), qué hace la IA en esa cuenta (`CommentAi`) y qué se puede todavía. Lo arman
 * `AnswerComment` con un comentario de verdad y «Pruébala» con uno escrito ahí y los ajustes sin guardar: `DecideComment`
 * decide igual para los dos.
 *
 * @phpstan-import-type Style from CommentStyle
 * @phpstan-import-type Settings from CommentAi
 */
final class CommentCase
{
    /**
     * @param  string  $post  el texto de la publicación (vacío si no lo tiene)
     * @param  Style  $style
     * @param  Settings  $settings
     * @param  bool  $publicOpen  a esa persona todavía no le respondió la IA en público en esa publicación
     * @param  bool  $privateOpen  todavía se le puede escribir por privado
     * @param  bool  $privateSent  ya se le escribió por privado (la palabra clave)
     */
    public function __construct(
        public readonly string $workspaceId,
        public readonly string $network,
        public readonly string $comment,
        public readonly string $post,
        public readonly array $style,
        public readonly array $settings,
        public readonly bool $publicOpen = true,
        public readonly bool $privateOpen = true,
        public readonly bool $privateSent = false,
    ) {}

    /**
     * @param  Style  $style
     * @param  Settings  $settings
     */
    public static function of(SocialComment $comment, array $style, array $settings, bool $publicOpen, bool $privateOpen): self
    {
        $post = $comment->post['text'] ?? null;

        return new self($comment->workspace_id, $comment->network, trim((string) $comment->body), is_string($post) ? trim($post) : '', $style, $settings,
            $publicOpen, $privateOpen, $comment->private_replied_at !== null);
    }

    /** ¿La IA responde en público este comentario? */
    public function answersPublic(): bool
    {
        return $this->settings['public'] !== 'off' && $this->publicOpen;
    }

    /** @return list<string> a qué intenciones se les escribiría por privado (vacío: a ninguna) */
    public function privateIntents(): array
    {
        return $this->privateOpen ? CommentAi::privateIntents($this->settings, $this->comment) : [];
    }

    public function wantsPrivate(string $intent): bool
    {
        return $this->privateOpen && CommentAi::wantsPrivate($this->settings, $intent, $this->comment);
    }

    /** ¿Hay algo que hacer con él? Si no, ni se llama a la IA. */
    public function hasWork(): bool
    {
        return $this->answersPublic() || $this->privateIntents() !== [] || $this->settings['hide_spam'];
    }

    /**
     * Qué hacer en público (`CommentStyle::ACTIONS`): lo que eligió el negocio para esa clase de comentario. Uno de los temas
     * que no trata en público va al equipo o, si así lo eligió, invita en lugar de dar el dato.
     */
    public function action(string $intent, ?string $topic = null): string
    {
        $action = CommentStyle::actionFor($this->style, $intent);
        if ($topic === null || $intent === 'spam') {
            return $action;
        }

        return $this->style['topic_action'] === 'team' ? 'team' : ($action === 'answer' ? 'invite' : $action);
    }

    /** Hasta cuántas letras puede escribir la IA en público: el largo elegido y lo que cabe en la red con la firma. */
    public function publicMax(): int
    {
        $signature = $this->style['signature'] === '' ? 0 : mb_strlen($this->style['signature']) + 1;

        return min(CommentStyle::LENGTHS[$this->style['length']] ?? CommentStyle::LENGTHS['short'], CommentActions::REPLY_MAX - $signature);
    }
}
