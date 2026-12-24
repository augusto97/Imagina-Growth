<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Erase;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactMerge;
use App\Domain\Contacts\Support\ContactFieldValues;
use App\Domain\Inbox\Actions\RecordPaymentReceipt;
use App\Domain\Inbox\Models\ConversationEvent;
use App\Domain\Inbox\Models\ConversationNote;
use App\Domain\Inbox\Understanding\MediaUnderstanding;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Models\AgentLesson;
use App\Domain\Intelligence\Ai\Agent\Models\AgentQuestion;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestCase;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTestResult;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTraining;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTrainingMessage;
use App\Domain\Intelligence\Ai\Agent\Models\AgentTurn;
use App\Domain\Intelligence\Ai\Agent\Models\ContactMemory;
use App\Domain\Intelligence\Ai\Agent\Models\ConversationScore;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\Notices\Models\Notice;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Models\LeadActivity;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * Quita lo que la IA copió de un archivo que se borró (0.88.0, docs/diseno/equipo-en-orden.md §8.2): la memoria del cliente, sus campos y
 * la ficha del lead, los turnos del agente, sus correcciones y casos de prueba, los resúmenes, las notas que escribió la IA, los avisos y
 * lo que hay en la caché. Busca desde que llegó el archivo y solo lo que lo repite (`FileWords`).
 *
 * No toca lo que escribió una persona del equipo, lo que ya se le envió al cliente ni lo que el negocio guardó a propósito (un pedido,
 * una cita, un formulario): eso ya no es una copia del archivo. Corre dentro de la transacción de `EraseClientFile`, con el espacio de
 * trabajo activo.
 *
 * Una tabla nueva donde la IA guarde lo que dijo el cliente se agrega aquí.
 */
final class FileTraces
{
    /** Los que no pueden quedar vacíos: si no queda nada que leer, dicen `•••`. */
    private const REQUIRED = ['question', 'text', 'title', 'name'];

    private const CACHE_DAYS = 7;

    public function forget(Workspace $workspace, Conversation $chat, Message $message, FileWords $words): void
    {
        $receipt = MediaUnderstanding::state($message, MediaUnderstanding::VISION)['receipt'] ?? null;
        $this->receipt($workspace, $chat, $message, is_array($receipt) ? $receipt : []);
        $this->caches($chat, $message);
        if ($words->isEmpty()) {
            return;
        }
        $since = $message->created_at ?? now()->subYears(5);
        $this->chat($chat, $words, $since);
        $this->agent($chat, $words, $since);
        if ($chat->contact_id !== null && ($contact = Contact::query()->find($chat->contact_id)) !== null) {
            $this->person($contact, $chat, $words, $since);
        }
    }

    /**
     * La nota y el evento que nacieron del comprobante: decían el monto, el banco y la referencia.
     *
     * @param  array<string, mixed>  $receipt  lo que se leyó (`payload.vision.receipt`)
     */
    private function receipt(Workspace $workspace, Conversation $chat, Message $message, array $receipt): void
    {
        foreach (ConversationEvent::query()->where('conversation_id', $chat->id)->where('kind', 'payment_receipt')->where('message_id', $message->publicId())->get() as $event) {
            $event->forceFill(['data' => array_diff_key((array) $event->data, array_flip(['amount', 'currency']))])->save();
        }
        if ($receipt === []) {
            return;
        }
        $body = RecordPaymentReceipt::noteBody($receipt, RecordPaymentReceipt::amountLabel($receipt, $workspace));
        $this->rows(ConversationNote::query()->where('conversation_id', $chat->id)->whereNull('user_id'), $message->created_at, function (ConversationNote $note) use ($body): void {
            if ($note->body === $body) {
                $note->delete();
            }
        });
    }

    /** El resumen del chat y los datos que ofrece guardar viven 7 días por mensaje: se quitan los de este archivo en adelante. */
    private function caches(Conversation $chat, Message $message): void
    {
        $ids = Message::query()->where('conversation_id', $chat->id)->where('created_at', '>=', $message->created_at ?? now())
            ->where('created_at', '>=', now()->subDays(self::CACHE_DAYS + 1))->orderByDesc('id')->limit(1000)->pluck('id')->push($message->id);
        // Aunque el archivo sea viejo, el último mensaje del chat sigue siendo la llave del resumen que se ve hoy.
        $last = Message::query()->where('conversation_id', $chat->id)->orderByDesc('created_at')->orderByDesc('id')->limit(20)->pluck('id');
        foreach ($ids->concat($last)->unique() as $id) {
            foreach (['inbox:recap:', 'inbox:fields:'] as $name) {
                Cache::forget(RedisKey::for($chat->workspace_id, $name.$chat->id.':'.$id));
            }
        }
    }

    private function chat(Conversation $chat, FileWords $words, CarbonInterface $since): void
    {
        $this->strike(Conversation::query()->whereKey($chat->id), null, $words, ['handoff_summary', 'ai_transfer']);
        $chat->setRawAttributes((Conversation::query()->find($chat->id) ?? $chat)->getAttributes(), true);
        // Las notas de la IA y de los avisos automáticos; las de una persona son suyas.
        $this->rows(ConversationNote::query()->where('conversation_id', $chat->id)->whereNull('user_id'), $since, function (ConversationNote $note) use ($words): void {
            $body = $words->strike($note->body);
            if ($body === '') {
                $note->delete();
            } elseif ($body !== $note->body) {
                self::save($note, ['body' => $body]);
            }
        });
        $this->strike(ConversationEvent::query()->where('conversation_id', $chat->id)->whereIn('kind', ['agent_transferred', 'lead_stage']), $since, $words, ['data']);
        $this->strike(ConversationScore::query()->where('conversation_id', $chat->id), null, $words, ['reason']);
        $this->strike(Notice::query()->where('subject_type', 'conversation')->where('subject_id', $chat->id), $since, $words, ['title', 'body']);
    }

    private function agent(Conversation $chat, FileWords $words, CarbonInterface $since): void
    {
        $turns = [];
        $this->rows(AgentTurn::query()->where('conversation_id', $chat->id), $since, function (AgentTurn $turn) use ($words, &$turns): void {
            $turns[] = $turn->id;
            $validation = $words->strikeIn($turn->validation);
            // Lo que le preguntaría al equipo va cifrado dentro de la revisión (`TeamQuestionCards::pack`).
            if (is_array($validation) && is_string($validation['ask_team'] ?? null)) {
                $plain = rescue(fn (): string => Crypt::decryptString($validation['ask_team']), null, false);
                $struck = $plain !== null ? $words->strikeIn($plain) : null;
                $validation['ask_team'] = $struck === $plain ? $validation['ask_team'] : Crypt::encryptString((string) $struck);
            }
            $changes = ['tool_calls' => $words->strikeIn($turn->tool_calls), 'basis' => $words->strikeIn($turn->basis), 'validation' => $validation];
            // Una respuesta que todavía no sale no se ofrece a medias: se retira.
            if (is_string($turn->suggestion) && $words->in($turn->suggestion)) {
                $changes['suggestion'] = $turn->reply_message_id === null ? null : ($words->strike($turn->suggestion) ?: null);
            }
            self::save($turn, $changes);
        });
        // Lo que esperaba el permiso del equipo con ese dato tampoco se hace.
        $this->rows(TeamQuestion::query()->where('conversation_id', $chat->id), $since, function (TeamQuestion $q) use ($words): void {
            $proposal = $words->strikeIn($q->proposal);
            // La respuesta de una petición la escribe la app con esos mismos datos; la de una pregunta es de quien la contestó.
            self::save($q, self::struck($q, $words, ['question', 'context', 'options', ...($q->isApproval() ? ['answer'] : [])]) + ['proposal' => $proposal]
                + ($q->isApproval() && $q->status === 'pending' && $proposal !== $q->proposal ? ['status' => 'canceled'] : []));
        });
        // Un cambio que esperaba el «sí» del cliente con ese dato ya no se hace: habría que volver a pedírselo.
        $this->rows(AgentActionRun::query()->where('conversation_id', $chat->id), $since, function (AgentActionRun $run) use ($words): void {
            $input = $words->strikeIn($run->input);
            self::save($run, ['input' => $input, 'output' => $words->strikeIn($run->output)]
                + ($run->status === 'awaiting_confirmation' && $input !== $run->input ? ['status' => 'expired'] : []));
        });
        // Lo que se enseñó con ese chat: el ejemplo pierde lo del archivo y la regla sigue.
        $this->strike(AgentLesson::query()->where('conversation_id', $chat->id), $since, $words, ['example']);
        $trainings = AgentTraining::query()->where('conversation_id', $chat->id)->pluck('id')->all();
        $this->strike(AgentTraining::query()->whereKey($trainings), null, $words, ['context']);
        $this->rows(AgentTrainingMessage::query()->whereIn('training_id', $trainings), null, function (AgentTrainingMessage $m) use ($words): void {
            $undo = $m->undo;
            if (is_array($undo) && isset($undo['turn'])) {
                $undo['turn'] = $words->strikeIn($undo['turn']);
            }
            $changes = $words->strikeIn($m->changes);
            self::save($m, ['undo' => $undo, 'changes' => $changes] + ($m->role === 'agent' ? ['text' => $words->strike($m->text) ?: FileWords::MARK] : [])
                + ($m->change_status === 'pending' && $changes !== $m->changes ? ['change_status' => 'dismissed'] : []));
        });
        $this->rows(AgentTestCase::query()->where('source_conversation_id', $chat->id), $since, function (AgentTestCase $case) use ($words): void {
            $said = array_values(array_filter((array) $words->strikeIn($case->messages), fn ($m): bool => is_string($m) && $m !== ''));
            if ($said === []) {
                AgentTestResult::query()->where('case_id', $case->id)->delete();
                $case->delete();

                return;
            }
            self::save($case, ['messages' => $said, 'criteria' => $words->strikeIn($case->criteria), 'name' => $words->strike($case->name) ?: FileWords::MARK]);
            $this->strike(AgentTestResult::query()->where('case_id', $case->id), null, $words, ['transcript', 'verdicts', 'summary']);
        });
        // Las preguntas para el dueño que salieron de este chat guardan cómo lo preguntó el cliente y lo que se le respondió.
        $mine = array_flip($turns);
        $this->rows(AgentQuestion::query()->whereNotNull('refs')->where('updated_at', '>=', $since), null, function (AgentQuestion $q) use ($words, $mine): void {
            if (array_intersect_key($mine, array_flip(array_filter((array) ($q->refs['turns'] ?? []), 'is_string'))) !== []) {
                self::save($q, self::struck($q, $words, ['question', 'proposed_answer', 'context']));
            }
        });
    }

    /** Lo que se sabe de la persona: la memoria de la IA, los campos que llenó sola desde este chat y su ficha de posible cliente. */
    private function person(Contact $contact, Conversation $chat, FileWords $words, CarbonInterface $since): void
    {
        $people = ExportContactData::contactIds($contact);
        $this->rows(ContactMemory::query()->whereIn('contact_id', $people), null, fn (ContactMemory $m) => self::save($m, self::memory($m, $words)));
        // Al unir dos perfiles se guarda la memoria de cada uno, para poder separarlos.
        $this->rows(ContactMerge::query()->where(fn (Builder $q) => $q->whereIn('winner_id', $people)->orWhereIn('loser_id', $people)), null, function (ContactMerge $merge) use ($words): void {
            $snapshot = (array) $merge->snapshot;
            foreach (['winner', 'loser'] as $who) {
                if (is_array($snapshot['memory'][$who] ?? null)) {
                    $was = (new ContactMemory)->setRawAttributes($snapshot['memory'][$who]);
                    $clean = self::memory($was, $words);
                    if ($clean['facts'] !== $was->facts || $clean['pending'] !== $was->pending) {
                        $snapshot['memory'][$who] = $was->forceFill($clean)->getAttributes();
                    }
                }
            }
            self::save($merge, ['snapshot' => $snapshot]);
        });
        foreach (Contact::query()->whereKey($people)->get() as $c) {
            $values = (array) ($c->custom_attributes ?? []);
            $filled = array_filter(array_keys(ContactFieldValues::aiFilled($c)), fn (string $key): bool => (((array) $c->ai_attributes)[$key]['c'] ?? null) === $chat->publicId()
                && is_scalar($value = $values[$key] ?? null) && $words->in((string) $value));
            if ($filled !== []) {
                $gone = array_flip($filled);
                self::save($c, ['custom_attributes' => array_diff_key($values, $gone), 'ai_attributes' => array_diff_key((array) $c->ai_attributes, $gone)]);
            }
        }
        /** @var list<string> $leads */
        $leads = [];
        $this->rows(Lead::query()->whereIn('contact_id', $people), null, function (Lead $lead) use ($words, &$leads): void {
            $leads[] = $lead->id;
            $keep = fn (mixed $field): bool => ! is_array($field) || ($field['by'] ?? null) !== 'ai'
                || ! $words->in(implode(' · ', array_filter([$field['value'] ?? null, $field['quote'] ?? null, $field['reason'] ?? null], 'is_scalar')));
            $brief = is_array($lead->brief) ? array_filter($lead->brief, $keep) : $lead->brief;
            $qualification = $lead->qualification;
            if (is_array($qualification) && is_array($qualification['answers'] ?? null)) {
                $qualification['answers'] = array_filter($qualification['answers'], $keep);
            }
            self::save($lead, ['brief' => $brief, 'qualification' => $qualification]);
        });
        $this->strike(LeadActivity::query()->whereIn('lead_id', $leads)->whereIn('kind', ['score', 'stage']), $since, $words, ['data']);
    }

    /** @return array{facts: list<mixed>, pending: string|null} */
    private static function memory(ContactMemory $memory, FileWords $words): array
    {
        return [
            'facts' => array_values(array_filter((array) $memory->facts, fn ($f): bool => ! is_array($f)
                || (! $words->in((string) ($f['text'] ?? '')) && ! $words->in((string) ($f['quote'] ?? ''))))),
            'pending' => is_string($memory->pending) ? ($words->strike($memory->pending) ?: null) : null,
        ];
    }

    /**
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @param  list<string>  $columns
     */
    private function strike(Builder $query, ?CarbonInterface $since, FileWords $words, array $columns): void
    {
        $this->rows($query, $since, fn (Model $row) => self::save($row, self::struck($row, $words, $columns)));
    }

    /**
     * @param  list<string>  $columns
     * @return array<string, mixed>
     */
    private static function struck(Model $row, FileWords $words, array $columns): array
    {
        $out = [];
        foreach ($columns as $column) {
            $value = $words->strikeIn($row->getAttribute($column));
            $out[$column] = $value === '' ? (in_array($column, self::REQUIRED, true) ? FileWords::MARK : null) : $value;
        }

        return $out;
    }

    /**
     * Cada fila desde `$since`, por tandas.
     *
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @param  callable(T): mixed  $each
     */
    private function rows(Builder $query, ?CarbonInterface $since, callable $each): void
    {
        foreach ($query->when($since !== null, fn (Builder $q) => $q->where('created_at', '>=', $since))->lazyById(200) as $row) {
            $each($row);
        }
    }

    /**
     * Guarda solo lo que cambió, sin mover la fecha de la fila: no es algo que haya pasado hoy.
     *
     * @param  array<string, mixed>  $values
     */
    private static function save(Model $row, array $values): void
    {
        $changed = array_filter($values, fn (mixed $value, string $key): bool => $value !== $row->getAttribute($key), ARRAY_FILTER_USE_BOTH);
        if ($changed === []) {
            return;
        }
        $stamps = $row->timestamps;
        $row->timestamps = false;
        $row->forceFill($changed)->save();
        $row->timestamps = $stamps;
    }
}
