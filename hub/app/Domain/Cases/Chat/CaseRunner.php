<?php

declare(strict_types=1);

namespace App\Domain\Cases\Chat;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Exceptions\CaseRefused;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Support\CaseDeadline;
use App\Domain\Cases\Support\CaseInput;
use App\Domain\Cases\Support\CaseLink;
use App\Domain\Cases\Support\CaseRecord;
use App\Domain\Cases\Support\CaseSettings;
use App\Domain\Cases\Support\CaseTexts;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Intelligence\Ai\Agent\Data\ActionCall;
use App\Domain\Intelligence\Ai\Agent\Data\ActionOutcome;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Runners\Own\OwnRunner;
use App\Domain\Intelligence\Ai\Agent\Runners\ShowsRequest;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use App\Domain\Messaging\Support\WhatsAppInteractive;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Str;

/**
 * Abrir el caso que preparó el agente (0.93.0, docs/diseno/casos-pqr-ayuda.md §3), cuando la persona dice que sí, cuando lo autoriza el equipo o en
 * el momento, según su permiso. Lo que se guarda al pedirlo se basta solo (`data`): se abre **eso**, con las fotos que haya en el chat en ese momento.
 *
 * - `key` es el `client_id` del caso: tocar «Sí» dos veces, o autorizarlo dos veces, es el mismo caso.
 * - Si mientras tanto alguien abrió uno por lo mismo, no se abre otro: a la persona se le dice cuál es, y el equipo ve por qué no.
 * - El pedido y la cita se buscan otra vez y solo se enlazan si son de esa persona.
 */
final class CaseRunner extends OwnRunner implements ShowsRequest
{
    public const WHAT_MAX = 500;

    public const SUBJECT_MAX = 80;

    /** Lo que puede escribir quien lo autoriza: el cliente no lo lee. */
    private const TEAM_MAX = 2000;

    public function __construct(private readonly CaseDesk $desk) {}

    public function type(): string
    {
        return OwnThings::type(OwnThings::OPEN_CASE);
    }

    /**
     * @param  array{kind: string, subject: string, what: string}  $said
     * @param  array{order: Order|null, appointment: Appointment|null, number: string|null, label: string|null}  $about
     * @param  array{files: int, photos: bool}  $files
     * @param  bool  $known  sabemos que es esa persona
     * @param  bool  $different  ya tiene uno parecido y dijo que esto es otra cosa
     * @return array<string, mixed>
     */
    public static function data(string $key, array $said, array $about, array $files, ?string $parent, bool $known, bool $different): array
    {
        return ['key' => $key] + $said + ['order' => $about['order']?->publicId(), 'number' => $about['number'], 'appointment' => $about['appointment']?->publicId(), 'appointment_label' => $about['label'],
            'parent' => $parent, 'known' => $known, 'different' => $different] + $files;
    }

    /** Con lo que cambió quien lo autoriza: el tipo, por su nombre; el asunto y qué pasó. */
    public function values(AgentAction $action, array $input): array
    {
        $ws = self::workspace();
        $kind = self::kindOf($input['kind'] ?? null);
        $text = fn (string $key, int $max): string => mb_substr(trim((string) (is_scalar($input[$key] ?? null) ? $input[$key] : '')), 0, $max);
        $values = ['kind' => $kind ?? (string) ($input['kind'] ?? ''), 'subject' => $text('subject', self::SUBJECT_MAX), 'what' => $text('what', self::TEAM_MAX)] + $input;

        return [$values, match (true) {
            $kind === null || ! in_array($kind, CaseSettings::kinds($ws), true) => ['field' => 'kind', 'message' => (string) __('Elige de qué es el caso.'), 'missing' => $kind === null],
            $values['what'] === '' => ['field' => 'what', 'message' => (string) __('Escribe qué pasó.'), 'missing' => true],
            default => null,
        }];
    }

    public function system(AgentAction $action): string
    {
        return (string) __('tus casos');
    }

    /** «Ana quiere abrir un caso: Reclamo · Llegó con el vaso roto»: el aviso del equipo. */
    public function requestTitle(ActionCall $call): string
    {
        $subject = self::str($call, 'subject');

        return (string) __(':name quiere abrir un caso: :what', ['name' => ':name', 'what' => CaseRecord::kind(self::str($call, 'kind')).($subject !== '' ? ' · '.$subject : '')]);
    }

    /** Lo que la persona lee antes de decir que sí. */
    public function summary(ActionCall $call): string
    {
        $subject = self::str($call, 'subject');
        $rows = [CaseRecord::kind(self::str($call, 'kind')).($subject !== '' ? ': '.$subject : ''), __('Qué pasó: :what', ['what' => self::str($call, 'what')])];
        if (($number = self::str($call, 'number')) !== '') {
            $rows[] = __('Pedido :number', ['number' => $number]);
        }
        if (($appointment = self::str($call, 'appointment_label')) !== '') {
            $rows[] = __('Cita: :what', ['what' => $appointment]);
        }
        if (($files = self::files($call)) !== null) {
            $rows[] = $files;
        }

        return implode("\n", [(string) __('Esto es lo que voy a registrar:'), ...array_map(fn (string $row): string => '• '.$row, $rows), self::due($call), (string) __('¿Abro el caso?')]);
    }

    public function fields(ActionCall $call): array
    {
        $kinds = array_map(CaseRecord::kind(...), CaseSettings::kinds(self::workspace()));
        $out = [
            ['options' => $kinds] + self::field('kind', (string) __('Tipo'), CaseRecord::kind(self::str($call, 'kind')), 'enum'),
            ['required' => false] + self::field('subject', (string) __('Asunto'), self::str($call, 'subject'), 'text'),
            self::field('what', (string) __('Qué pasó'), self::str($call, 'what'), 'text'),
        ];
        foreach (['number' => __('Pedido'), 'appointment_label' => __('Cita')] as $key => $label) {
            if (($text = self::str($call, $key)) !== '') {
                $out[] = self::field($key, (string) $label, $text);
            }
        }
        if (($files = self::files($call)) !== null) {
            $out[] = self::field('files', (string) __('Lo que mandó'), $files);
        }

        return $out;
    }

    /** Con los datos basta. */
    public function requestCard(ActionCall $call): array
    {
        return [];
    }

    public function cannot(ActionCall $call): ?string
    {
        $kind = self::str($call, 'kind');
        $open = $call->contact !== null ? $this->already($call) : null;

        return match (true) {
            ! in_array($kind, CaseSettings::kinds(self::workspace()), true) => (string) __('Ya no recibes casos de este tipo: elige otro.'),
            $open !== null => (string) __('Ya tiene abierto el caso :number por lo mismo. Ábrelo para seguirlo.', ['number' => $open->number]),
            default => null,
        };
    }

    public function run(ActionCall $call): ActionOutcome
    {
        $started = hrtime(true);
        $ms = fn (): int => intdiv(hrtime(true) - $started, 1_000_000);
        if ($call->contact === null || $call->conversation === null) {
            return ActionOutcome::failed('refused', $ms());
        }
        $ws = self::workspace();
        $run = $call->runId !== null ? AgentActionRun::query()->whereKey($call->runId)->first() : null;
        $key = self::str($call, 'key');
        $made = SupportCase::query()->where('client_id', $key)->first();
        if ($made === null && ($open = $this->already($call)) !== null) {
            return new ActionOutcome(true, null, $ms(), self::told($ws, $open), left: ['link' => CaseLink::url($ws, $open),
                'say' => (string) __('Esto mismo ya lo tienes en tu caso :number. :due Aquí ves en qué va y puedes agregar algo:', ['number' => $open->number, 'due' => self::by($ws, $open)])]);
        }
        try {
            $case = $made ?? $this->desk->open($this->input($call, $call->contact, $run), 'agent', $run?->decided_by, $key);
        } catch (CaseRefused $e) {
            return ActionOutcome::failed('refused', $ms(), why: $e->getMessage());
        }
        $opened = OpenedCase::of($ws, $case);

        return new ActionOutcome(true, null, $ms(), self::told($ws, $case), left: $opened !== null ? ['say' => $opened->text, 'case' => $opened->eventId] : []);
    }

    /**
     * El mensaje con el resumen debajo, que es lo que se confirma: si la IA no lo escribió, lo pone el sistema. El mensaje con botones tiene un largo
     * máximo; si no cabe todo, se recorta lo de la IA por frases, nunca el resumen.
     *
     * @param  array{summary: string, what: string}  $toConfirm
     */
    public static function withSummary(string $reply, array $toConfirm): string
    {
        $plain = fn (string $t): string => trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($t))));
        if (str_contains($plain($reply), $plain($toConfirm['what'])) && mb_strlen($reply) <= WhatsAppInteractive::BUTTONS_BODY) {
            return $reply;
        }
        $room = WhatsAppInteractive::BUTTONS_BODY - mb_strlen($toConfirm['summary']) - 2;
        $intro = '';
        foreach (preg_split('/(?<=[.!?…:])\s+/u', trim($reply)) ?: [] as $sentence) {
            if (mb_strlen($intro) + mb_strlen($sentence) + 1 > $room) {
                break;
            }
            $intro = trim($intro.' '.$sentence);
        }

        return trim($intro."\n\n".$toConfirm['summary']);
    }

    private function input(ActionCall $call, Contact $contact, ?AgentActionRun $run): CaseInput
    {
        $values = $call->values;
        $ids = ExportContactData::contactIds($contact);
        $order = is_string($values['order'] ?? null) ? Order::findByPublicId($values['order']) : null;
        $appointment = is_string($values['appointment'] ?? null) ? Appointment::findByPublicId($values['appointment']) : null;
        $order = $order !== null && in_array($order->contact_id, $ids, true) ? $order : null;

        return new CaseInput(
            kind: self::str($call, 'kind'), what: self::str($call, 'what'), contact: $contact, subject: self::str($call, 'subject') ?: null, chat: $call->conversation,
            orderId: $order?->id, appointmentId: $appointment !== null && in_array($appointment->contact_id, $ids, true) ? $appointment->id : null, reference: $order === null ? (self::str($call, 'number') ?: null) : null,
            parentId: self::str($call, 'parent') ?: null, known: ($values['known'] ?? false) === true, files: (int) ($values['files'] ?? 0) > 0 && $call->conversation !== null ? ChatFiles::of($call->conversation) : [],
            // El número se lo dice esta misma respuesta. Lo leyó y dijo que sí solo si la ejecución guarda el mensaje con el que confirmó.
            said: true, confirmed: $run !== null && $run->confirmation_message_id !== null,
        );
    }

    /** Uno por lo mismo que sigue abierto, salvo que la persona haya dicho que esto es otra cosa. */
    private function already(ActionCall $call): ?SupportCase
    {
        if (($call->values['different'] ?? false) === true) {
            return null;
        }
        $ids = fn (string $model, string $key): ?string => is_string($id = $call->values[$key] ?? null) ? $model::findByPublicId($id)?->id : null;

        return (new PersonCases(self::workspace(), $call->contact, $call->conversation, ($call->values['known'] ?? false) === true))
            ->sameOpen(self::str($call, 'kind'), ['order' => $ids(Order::class, 'order'), 'appointment' => $ids(Appointment::class, 'appointment'), 'number' => self::str($call, 'number') ?: null]);
    }

    /** @return array<string, string> lo que queda anotado: el número y la fecha, nada de lo que pasó */
    private static function told(Workspace $ws, SupportCase $case): array
    {
        return [(string) __('Caso') => (string) $case->number, (string) __('Respuesta a más tardar') => CaseTexts::day($ws, $case->due_at)];
    }

    private static function by(Workspace $ws, SupportCase $case): string
    {
        return $case->late() ? (string) __('El equipo todavía está en eso.') : (string) __('Te respondemos a más tardar el :day.', ['day' => CaseTexts::day($ws, $case->due_at)]);
    }

    /** Si se abre ahora. */
    private static function due(ActionCall $call): string
    {
        $ws = self::workspace();
        $days = CaseSettings::for($ws)['kinds'][self::str($call, 'kind')]['days'] ?? CaseSettings::DAYS;

        return (string) __('Te respondemos a más tardar el :day.', ['day' => CaseTexts::day($ws, CaseDeadline::due($ws, now(), $days))]);
    }

    /** «2 fotos» o, con un documento, «2 archivos». */
    private static function files(ActionCall $call): ?string
    {
        $n = (int) ($call->values['files'] ?? 0);

        return $n === 0 ? null : trans_choice(($call->values['photos'] ?? false) === true ? '{1} Una foto|[2,*] :count fotos' : '{1} Un archivo|[2,*] :count archivos', $n, ['count' => $n]);
    }

    /** «Reclamo», como lo elige quien lo autoriza, o `claim`. */
    private static function kindOf(mixed $value): ?string
    {
        foreach (SupportCase::KINDS as $kind) {
            if ($value === $kind || $value === CaseRecord::kind($kind)) {
                return $kind;
            }
        }

        return null;
    }
}
