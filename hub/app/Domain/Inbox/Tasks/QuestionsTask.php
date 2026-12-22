<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Tasks;

use App\Domain\Bookings\Chat\ChatBookingIds;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactField;
use App\Domain\Contacts\Support\ContactFieldValues;
use App\Domain\Inbox\Models\ChatQuestionSet;
use App\Domain\Inbox\Models\ChatTask;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Messaging\Support\WhatsAppInteractive;
use App\Domain\Services\Leads\Brief\LeadBrief;
use App\Domain\Services\Leads\Qualification\Qualification;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;

/**
 * Los pasos de «Pedir datos» (0.79.0, docs/diseno/acciones-chat-citas-pago.md §4.3, §5.1 y §8.6): una pregunta por mensaje,
 * cada respuesta se guarda al llegar (en la acción y, si la pregunta lo dice, en un campo del contacto) y al final queda el
 * resumen. Al empezar copia las preguntas: cambiarlas en Ajustes no altera una acción que ya corre.
 *
 * @phpstan-type Question array{id: string, text: string, type: string, options: list<string>, optional: bool, field: string|null, label: string}
 */
final class QuestionsTask
{
    private const SKIP = 'skip';

    private const LABEL_MAX = 60;

    private const NUMBERS = ['cero' => 0, 'un' => 1, 'uno' => 1, 'una' => 1, 'dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5, 'seis' => 6, 'siete' => 7, 'ocho' => 8,
        'nueve' => 9, 'diez' => 10, 'once' => 11, 'doce' => 12, 'quince' => 15, 'veinte' => 20];

    public function __construct(private readonly TaskReplyReader $reader) {}

    /**
     * El primer mensaje: el de entrada con la primera pregunta. Null si no queda ninguna por hacer.
     *
     * @param  list<string>  $skip  las que apagó el asesor
     * @param  bool  $buttons  si el canal muestra botones
     */
    public function open(string $taskId, ChatQuestionSet $set, array $skip, bool $buttons): ?TaskTurn
    {
        $labels = ContactField::query()->whereIn('key', array_filter(array_column($set->questions, 'field')))->pluck('label', 'key');
        $questions = [];
        foreach ($set->questions as $q) {
            if (! in_array($q['id'], $skip, true)) {
                $label = $q['field'] !== null ? (string) ($labels[$q['field']] ?? '') : '';
                $questions[] = $q + ['label' => $label !== '' ? $label : mb_substr(trim($q['text'], " \t\n¿?¡!:."), 0, self::LABEL_MAX)];
            }
        }
        if ($questions === []) {
            return null;
        }
        $data = ['name' => $set->name, 'outro' => $set->outro, 'questions' => $questions, 'answers' => []];

        return self::ask($taskId, $data, $questions[0], $buttons, null, $set->intro);
    }

    /** @param array<string, mixed> $data */
    public function answer(Workspace $workspace, Contact $contact, ChatTask $task, array $data, TaskReply $reply, bool $buttons, ?string $conversation): TaskTurn
    {
        $questions = self::questions($data);
        $at = array_search($task->step, array_column($questions, 'id'), true);
        if ($at === false) {
            return TaskTurn::end('answered', $data);
        }
        $question = $questions[$at];
        if ($reply->tap !== null && $reply->tap['step'] !== $question['id']) {
            return self::corrected($contact, $data, $questions, $reply->tap, $conversation);
        }
        if ($reply->tap !== null ? $reply->tap['option'] === self::SKIP : ($question['optional'] && in_array(LeadBrief::normalize($reply->text), ['saltar', 'saltarla', 'omitir'], true))) {
            return self::next($task->id, $data, $questions, $at, $buttons);
        }
        $value = $reply->tap !== null ? self::option($question, $reply->tap['option']) : null;
        if ($value === null && $reply->tap === null) {
            [$value, $end] = $this->read($workspace, $question, $reply);
            if ($end !== null) {
                return TaskTurn::end($end, $data);
            }
        }
        if ($value === null) {
            return self::ask($task->id, $data, $question, $buttons, $reply->unheard ? __('¿Me lo escribes, por favor?') : self::hint($question), unclear: true);
        }
        $data = self::save($contact, $data, $question, $value, $conversation);

        return self::next($task->id, $data, $questions, $at, $buttons);
    }

    /**
     * Lo respondido, en una línea: «Sitio: mitienda.com · Necesita: no carga el pago». Vacío si no ha respondido nada.
     */
    public static function summary(ChatTask $task): string
    {
        $data = (array) $task->data;
        $answers = (array) ($data['answers'] ?? []);
        $lines = [];
        foreach (self::questions($data) as $q) {
            if (is_string($answers[$q['id']] ?? null) && $answers[$q['id']] !== '') {
                $lines[] = $q['label'].': '.$answers[$q['id']];
            }
        }

        return implode(' · ', $lines);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<Question>
     */
    private static function questions(array $data): array
    {
        /** @var list<Question> $questions */
        $questions = array_values((array) ($data['questions'] ?? []));

        return $questions;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<Question>  $questions
     */
    private static function next(string $taskId, array $data, array $questions, int $at, bool $buttons): TaskTurn
    {
        $next = $questions[$at + 1] ?? null;
        if ($next !== null) {
            return self::ask($taskId, $data, $next, $buttons);
        }
        $outro = is_string($data['outro'] ?? null) ? trim($data['outro']) : '';

        return TaskTurn::end('answered', $data, $outro !== '' ? $outro : null);
    }

    /**
     * Tocó una opción de una pregunta anterior: corrige esa respuesta y no se repite la que está esperando.
     *
     * @param  array<string, mixed>  $data
     * @param  list<Question>  $questions
     * @param  array{step: string, option: string}  $tap
     */
    private static function corrected(Contact $contact, array $data, array $questions, array $tap, ?string $conversation): TaskTurn
    {
        foreach ($questions as $q) {
            $value = $q['id'] === $tap['step'] ? self::option($q, $tap['option']) : null;
            if ($value !== null) {
                return TaskTurn::quiet(self::save($contact, $data, $q, $value, $conversation));
            }
        }

        return TaskTurn::quiet($data);
    }

    /**
     * El mensaje de una pregunta: con opciones para tocar, el botón «Saltar» si el canal muestra botones y, si no, la frase
     * para saltarla (un «1» a «¿cuántos productos tienes?» no puede leerse como la opción 1).
     *
     * @param  array<string, mixed>  $data
     * @param  Question  $question
     */
    private static function ask(string $taskId, array $data, array $question, bool $buttons, ?string $lead = null, ?string $intro = null, bool $unclear = false): TaskTurn
    {
        $rows = [];
        foreach (self::titles($question) as $i => $title) {
            $rows[] = ['id' => ChatBookingIds::task($taskId, $question['id'], $question['type'] === 'yes_no' ? ['yes', 'no'][$i] : 'o'.$i), 'title' => $title];
        }
        // Si no se entendió y no tiene opciones, basta con decir qué se necesita: la pregunta está justo arriba.
        $parts = [$intro, $lead, $lead !== null && $rows === [] ? null : $question['text']];
        $text = implode("\n\n", array_filter($parts, fn (?string $v) => $v !== null && trim($v) !== ''));
        if ($question['optional'] && $buttons && count($rows) < WhatsAppInteractive::LIST_MAX_ROWS) {
            $rows[] = ['id' => ChatBookingIds::task($taskId, $question['id'], self::SKIP), 'title' => __('Saltar')];
        } elseif ($question['optional']) {
            $text .= "\n".__('Si no lo tienes, escribe «saltar».');
        }
        $interactive = $rows !== [] ? self::interactive($text, $rows) : null;

        return $unclear ? TaskTurn::unclear($text, $interactive, $data) : TaskTurn::ask($text, $interactive, $question['id'], $data);
    }

    /**
     * Botones si caben; si no, una lista.
     *
     * @param  non-empty-list<array{id: string, title: string}>  $rows
     * @return array<string, mixed>
     */
    private static function interactive(string $body, array $rows): array
    {
        $titles = array_column($rows, 'title');
        if (count($rows) <= WhatsAppInteractive::BUTTONS_MAX && max(array_map('mb_strlen', $titles)) <= WhatsAppInteractive::BUTTON_TITLE && count(array_unique($titles)) === count($titles)) {
            return WhatsAppInteractive::buttons($body, $rows);
        }

        return WhatsAppInteractive::list($body, __('Ver opciones'), [['title' => __('Opciones'), 'rows' => array_map(
            fn (array $r) => $r + ['description' => mb_strlen($r['title']) > WhatsAppInteractive::ROW_TITLE ? $r['title'] : null], $rows)]]);
    }

    /**
     * @param  Question  $question
     * @return list<string>
     */
    private static function titles(array $question): array
    {
        return match ($question['type']) {
            'yes_no' => [__('Sí'), __('No')],
            'choice' => array_slice(array_values($question['options']), 0, WhatsAppInteractive::LIST_MAX_ROWS),
            default => [],
        };
    }

    /**
     * La opción que tocó, o null si esa pregunta no la tiene.
     *
     * @param  Question  $question
     */
    private static function option(array $question, string $option): string|bool|null
    {
        if ($question['type'] === 'yes_no') {
            return ['yes' => true, 'no' => false][$option] ?? null;
        }

        return $question['type'] === 'choice' && preg_match('/^o(\d{1,2})$/', $option, $m) === 1 ? ($question['options'][(int) $m[1]] ?? null) : null;
    }

    /**
     * Lo que escribió, según el tipo de la pregunta. Devuelve el valor o el motivo con el que termina la acción; los dos en
     * null: no se entendió.
     *
     * @param  Question  $question
     * @return array{0: string|int|float|bool|null, 1: string|null}
     */
    private function read(Workspace $workspace, array $question, TaskReply $reply): array
    {
        $free = $question['type'] === 'text';
        if ($reply->text === '') {
            return [$free ? $reply->shared : null, null]; // una foto vale como respuesta de una pregunta de texto
        }
        $text = self::clean($reply->text);
        $clear = TaskReplyReader::clear($text, whole: $free || $question['type'] === 'yes_no');
        if ($clear !== null) {
            return [null, $clear === 'person' ? 'asked_person' : 'not_now'];
        }
        $now = CarbonImmutable::now()->setTimezone(ChatTasks::timezone($workspace));
        $value = $free ? $text : self::parse($question, $text, $now);
        // En una pregunta de texto todo es una respuesta, salvo que él también pregunte algo.
        if ($value !== null && (! $free || preg_match('/[¿?]/u', $text) !== 1)) {
            return [$value, null];
        }
        $read = $this->reader->ai($workspace, $question['text'], self::titles($question), $text);
        $end = BookingTask::ending($read['intent'] ?? null);
        if ($end !== null || $free) {
            return [$end === null ? $value : null, $end];
        }

        return [$read !== null && $read['value'] !== null && self::said($question, $read['value'], $text) ? self::parse($question, $read['value'], $now) : null, null];
    }

    /** @param Question $question */
    private static function parse(array $question, string $text, CarbonImmutable $now): string|int|float|bool|null
    {
        $t = LeadBrief::normalize($text);

        return match ($question['type']) {
            'number' => self::number($text, $t),
            'date' => SpokenMoment::date($text, $now),
            'email' => preg_match('/[^\s<>,;:()«»"]+@[^\s<>,;:()«»"]+/u', $text, $m) === 1 && filter_var($email = mb_strtolower(rtrim($m[0], '.')), FILTER_VALIDATE_EMAIL) !== false ? $email : null,
            'yes_no' => match (true) {
                preg_match('/^(?:si+|claro|correcto|exacto|asi es|por supuesto|obvio|sip|afirmativo|ok|dale)\b/', $t) === 1 => true,
                preg_match('/^(?:no(?!\s+(?:se|estoy|lo se|recuerdo)\b)|nop|todavia no|aun no|por ahora no|ahora no|ninguno|negativo)\b/', $t) === 1 => false,
                default => null,
            },
            'choice' => self::choice($question['options'], $text, $t),
            default => null,
        };
    }

    private static function number(string $text, string $normalized): int|float|null
    {
        $found = array_values(array_unique(Qualification::numbersIn($text)));
        if ($found === []) {
            $words = array_values(array_intersect_key(self::NUMBERS, array_flip(explode(' ', $normalized))));
            $found = count($words) === 1 ? [(float) $words[0]] : [];
        }
        if (count($found) !== 1) {
            return null;
        }

        return fmod($found[0], 1.0) === 0.0 && abs($found[0]) < PHP_INT_MAX ? (int) $found[0] : $found[0];
    }

    /**
     * La única opción que nombró.
     *
     * @param  list<string>  $options
     */
    private static function choice(array $options, string $text, string $normalized): ?string
    {
        foreach ($options as $option) {
            if (LeadBrief::normalize($option) === $normalized) {
                return $option;
            }
        }
        $named = array_values(array_filter($options, fn (string $o) => LeadBrief::containsWords($text, $o)));
        if ($named === [] && mb_strlen($normalized) >= 3) {
            $named = array_values(array_filter($options, fn (string $o) => LeadBrief::containsWords($o, $text)));
        }

        return count($named) === 1 ? $named[0] : null;
    }

    /**
     * ¿El valor que entendió la IA sale de lo que escribió la persona? Un número tiene que estar en su texto; una fecha, una
     * opción o un sí se revisan al leerlos contra la pregunta.
     *
     * @param  Question  $question
     */
    private static function said(array $question, string $value, string $text): bool
    {
        return match ($question['type']) {
            'number' => array_intersect(array_map('strval', Qualification::numbersIn($value)), array_map('strval', Qualification::numbersIn($text))) !== [],
            'email' => str_contains(mb_strtolower($text), mb_strtolower($value)),
            default => true,
        };
    }

    /**
     * Guarda la respuesta en la acción y, si la pregunta lo dice, en el campo del contacto: ahí nunca pisa lo que escribió
     * una persona, y no entran correos ni teléfonos (quedan en el resumen, que va cifrado).
     *
     * @param  array<string, mixed>  $data
     * @param  Question  $question
     * @return array<string, mixed>
     */
    private static function save(Contact $contact, array $data, array $question, string|int|float|bool $value, ?string $conversation): array
    {
        $display = ContactFieldValues::display($value);
        if ($question['type'] === 'date') {
            $display = CarbonImmutable::parse((string) $value)->format('d/m/Y');
        }
        $data['answers'] = [$question['id'] => mb_substr($display, 0, 1000)] + (array) ($data['answers'] ?? []);
        $field = $question['field'] !== null ? ContactField::query()->where('key', $question['field'])->first() : null;
        if ($field === null || $field->is_sensitive || $question['type'] === 'email'
            || ($question['type'] === 'text' && PiiScrubber::scrub($display) !== $display)
            || ($question['type'] === 'number' && strlen((string) preg_replace('/\D/', '', $display)) >= 10)) {
            return $data;
        }
        $saved = ContactFieldValues::normalize($field, $value);
        if ($saved['ok'] && $saved['value'] !== null) {
            ContactFieldValues::writeByAi($contact, $field->key, $saved['value'], $conversation);
        }

        return $data;
    }

    /** El texto sin números de tarjeta: aunque los mande sin que se los pidan, no se guardan. */
    private static function clean(string $text): string
    {
        return trim((string) preg_replace_callback('/(?<!\d)\d(?:[ \-]?\d){12,18}(?!\d)/', function (array $m): string {
            $digits = (string) preg_replace('/\D/', '', $m[0]);
            $sum = 0;
            foreach (array_reverse(str_split($digits)) as $i => $d) {
                $n = (int) $d * ($i % 2 === 1 ? 2 : 1);
                $sum += $n > 9 ? $n - 9 : $n;
            }

            return $sum % 10 === 0 ? '•••• '.substr($digits, -4) : $m[0];
        }, $text));
    }

    /** @param Question $question */
    private static function hint(array $question): string
    {
        return match ($question['type']) {
            'number' => __('Necesito un número. ¿Me lo escribes otra vez?'),
            'date' => __('No reconocí la fecha. Escríbela como 15/01/2027.'),
            'choice' => __('Elige una de las opciones.'),
            'yes_no' => __('Respóndeme sí o no, por favor.'),
            'email' => __('No reconocí el correo. ¿Me lo escribes otra vez?'),
            default => __('No te entendí bien.'),
        };
    }
}
