<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Actions;

use App\Domain\Contacts\Support\ContactFieldValues;
use App\Domain\Inbox\Actions\UpdateConversation;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Realtime\InboxUpdated;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Messaging\Models\Conversation;

/**
 * Aplica lo que el agente pidió ordenar en el turno (0.24.0, `Tools\OrganizeTools`): las etiquetas (sin pasar de las 10
 * del chat), los campos del contacto (`ContactFieldValues::writeByAi`, que no pisa lo que no es suyo), la nota interna y,
 * solo si la respuesta salió y nadie más atiende, cerrar el chat. Cada cosa deja su evento con actor `ai` en la historia
 * del chat. En «Pruébalo» no toca nada: devuelve lo que habría hecho, con los valores, para mostrarlo.
 *
 * Devuelve el resumen para `validation.organize` del turno; en un chat real sin valores ni el texto de la nota (el
 * turno no va cifrado): las etiquetas, las claves de los campos, si dejó nota y si cerró (o por qué no).
 */
final class ApplyChatOrganizing
{
    public function __construct(private readonly UpdateConversation $update) {}

    /**
     * @param  bool  $replied  la respuesta salió al cliente (no pasó el chat, no espera revisión): solo así cierra
     * @return list<array<string, mixed>>
     */
    public function handle(AgentRun $run, bool $replied): array
    {
        if ($run->organize === []) {
            return [];
        }
        if ($run->isTest || $run->conversation === null) {
            return array_map(fn (array $o) => $o['kind'] === 'close' && ! $replied ? $o + ['skipped' => 'not_replied'] : $o, $run->organize);
        }
        $conversation = Conversation::query()->find($run->conversation->id);
        if ($conversation === null) {
            return [];
        }
        $done = [];
        $wanted = array_values(array_column(array_filter($run->organize, fn (array $o) => $o['kind'] === 'label'), 'label'));
        if ($wanted !== []) {
            $current = array_values((array) $conversation->labels);
            $new = array_slice(array_values(array_diff($wanted, $current)), 0, max(0, 10 - count($current)));
            if ($new !== []) {
                $this->update->labels($conversation, [...$current, ...$new], 'ai');
            }
            $done[] = ['kind' => 'label', 'labels' => $new];
        }

        $saved = [];
        foreach (array_filter($run->organize, fn (array $o) => $o['kind'] === 'field') as $o) {
            if ($run->contact === null) {
                break;
            }
            $result = ContactFieldValues::writeByAi($run->contact, (string) $o['key'], $o['value'], $conversation->publicId());
            $done[] = ['kind' => 'field', 'key' => $o['key'], 'result' => $result];
            if ($result === 'saved') {
                $saved[(string) $o['key']] = (string) $o['label'];
            }
        }
        if ($saved !== []) {
            ConversationEvent::record($conversation->workspace_id, $conversation->id, 'contact_field', 'ai', ['keys' => array_keys($saved), 'labels' => array_values($saved)]);
            event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'contact', $conversation->assignee_id));
        }

        foreach (array_filter($run->organize, fn (array $o) => $o['kind'] === 'note') as $o) {
            ConversationNote::query()->create(['workspace_id' => $conversation->workspace_id, 'conversation_id' => $conversation->id, 'user_id' => null, 'body' => (string) $o['text']]);
            ConversationEvent::record($conversation->workspace_id, $conversation->id, 'note', 'ai');
            event(new InboxUpdated($conversation->workspace_id, $conversation->publicId(), 'note', $conversation->assignee_id));
            $done[] = ['kind' => 'note'];
        }

        foreach (array_filter($run->organize, fn (array $o) => $o['kind'] === 'close') as $o) {
            $skip = $this->closeBlocked($run, $conversation->refresh(), $replied);
            if ($skip === null) {
                $this->update->status($conversation, 'closed', 'ai', ['reason' => (string) $o['reason']]);
            }
            $done[] = ['kind' => 'close', 'reason' => (string) $o['reason']] + ($skip !== null ? ['skipped' => $skip] : []);
        }

        return $done;
    }

    /** Por qué no se cierra (o null si se puede): la respuesta no salió, el cliente tiene que tocar una opción o ya atiende alguien más. */
    private function closeBlocked(AgentRun $run, Conversation $conversation, bool $replied): ?string
    {
        return match (true) {
            ! $replied || $run->handoffReason !== null => 'not_replied',
            $run->interactive !== null => 'waiting_choice',
            $conversation->status === 'closed' => 'already_closed',
            $conversation->ai_mode !== 'auto' || $conversation->ai_hold !== null => 'not_ai',
            default => null,
        };
    }
}
