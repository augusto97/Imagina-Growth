<?php

declare(strict_types=1);

namespace App\Domain\Cases\Chat;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Cases\CaseDesk;
use App\Domain\Cases\Exceptions\CaseRefused;
use App\Domain\Cases\Http\Public\CasePage;
use App\Domain\Cases\Jobs\SendLostCaseLink;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Models\SupportCaseEvent;
use App\Domain\Cases\Support\CaseDeadline;
use App\Domain\Cases\Support\CaseLimits;
use App\Domain\Cases\Support\CaseLink;
use App\Domain\Cases\Support\CaseSettings;
use App\Domain\Cases\Support\CaseTexts;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Actions\ChangeContactAddress;
use App\Domain\Intelligence\Ai\Agent\Models\AgentAction;
use App\Domain\Intelligence\Ai\Agent\Models\AgentActionRun;
use App\Domain\Intelligence\Ai\Agent\Models\TeamQuestion;
use App\Domain\Intelligence\Ai\Agent\Support\AgentRun;
use App\Domain\Intelligence\Ai\Agent\Support\OwnThings;
use App\Domain\Intelligence\Ai\Agent\Tools\ActionTools;
use App\Domain\Intelligence\Ai\Data\AiTool;
use App\Domain\Intelligence\Ai\Support\NumberValidator;
use App\Domain\Intelligence\Ai\Support\UntrustedText;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * El agente y los casos (0.93.0, docs/diseno/casos-pqr-ayuda.md §3), si el negocio prendió «Abrir un caso» (`OwnThings::OPEN_CASE`):
 *
 * - `open_case`: abre uno con lo que contó la persona. Lleva su permiso: de fábrica, ella lee el resumen y dice que sí. Uno por lo mismo no se abre
 *   dos veces (`PersonCases`), y al tercero del día sigue una persona.
 * - `my_cases`: en qué va el suyo, con lo que tiene `visible`. Nunca las notas del equipo, quién lo lleva ni lo que el equipo escribió en «Qué pasó».
 * - `add_to_case`: le suma lo que mandó (una foto, la guía) o lo vuelve a abrir si dice que no quedó resuelto. Lo mismo que puede hacer en su página.
 *
 * El número, la fecha y el enlace salen siempre del caso (`OpenedCase`); lo que la IA diga sin eso no sale (`CaseClaims`). En el chat de la web, si no
 * ha comprobado quién es, solo ve los que nacieron ahí (`IdentityGate`).
 *
 * Con el permiso apagado no hay herramientas, reglas ni una consulta de más.
 *
 * @phpstan-type Found array{order: Order|null, appointment: Appointment|null, number: string|null, label: string|null}
 */
final class CaseAgentTools
{
    public const OPEN = 'open_case';

    public const MINE = 'my_cases';

    public const ADD = 'add_to_case';

    public const NAMES = [self::OPEN, self::MINE, self::ADD];

    /** Los que caben en una respuesta. */
    private const MAX_MINE = 5;

    /** Los que abre la IA para una persona en un día: después sigue alguien del equipo. */
    private const PER_DAY = 3;

    private const ADDS_PER_DAY = 20;

    private const LINKS_PER_DAY = 5;

    private const KINDS = [
        'claim' => 'algo de lo que compró o pagó salió mal: llegó dañado, incompleto o tarde, el servicio quedó mal o le cobraron de más',
        'complaint' => 'está inconforme con la atención o con cómo lo trataron',
        'return' => 'quiere devolver lo que compró o cambiarlo por otro',
        'warranty' => 'algo que ya usaba se dañó o dejó de funcionar',
        'request' => 'pide un trámite, un documento o que le averigüen algo',
        'suggestion' => 'propone una mejora y no espera una solución',
    ];

    private const NOT_OPEN = 'Todavía no está abierto: no digas que ya quedó abierto, registrado o radicado, ni un número de caso.';

    public function __construct(private readonly ActionTools $actions, private readonly CaseDesk $desk, private readonly NumberValidator $numbers) {}

    /** @return list<AiTool> */
    public function for(AgentRun $run): array
    {
        $mode = OwnThings::mode($run->settings, OwnThings::OPEN_CASE);
        if ($mode === OwnThings::OFF) {
            return [];
        }
        // Cuando atiende sola y hay de quién es el caso. En una sugerencia lo abre la persona del equipo, desde el chat.
        $kinds = $run->organizing && ($run->isTest || ($run->conversation !== null && $run->contact !== null)) ? CaseSettings::kinds($run->workspace) : [];

        return [...($kinds !== [] ? [$this->openTool($run, $mode, $kinds), $this->addTool($run)] : []), $this->mineTool($run)];
    }

    /**
     * Para el registro del turno: qué usó y con qué resultado, sin lo que pasó ni lo que escribió el equipo, que van cifrados en el caso.
     *
     * @param  array<string, mixed>  $in
     * @param  array<string, mixed>|null  $out
     * @return array{0: array<string, mixed>, 1: array<string, mixed>|null}
     */
    public static function withoutWords(array $in, ?array $out): array
    {
        if ($out !== null) {
            $out = array_diff_key($out, ['summary' => true] + (($out['denied'] ?? false) === true ? ['note' => true] : []));
            if (is_array($out['cases'] ?? null)) {
                $out['cases'] = array_map(fn (mixed $c): array => array_diff_key((array) $c, ['last_message' => true, 'answer' => true, 'steps' => true]), $out['cases']);
            }
        }

        return [array_diff_key($in, ['subject' => true, 'what' => true, 'text' => true, 'email_or_phone' => true]), $out];
    }

    /**
     * ¿Alguna de estas herramientas devolvió un caso de verdad?
     *
     * @param  array<string, mixed>  $out
     */
    public static function gaveOne(string $tool, array $out): bool
    {
        return match ($tool) {
            self::OPEN => (($out['ok'] ?? false) === true || ($out['already_open'] ?? false) === true) && isset($out['number']),
            self::ADD => ($out['ok'] ?? false) === true && isset($out['number']),
            self::MINE => ($out['cases'] ?? []) !== [],
            default => false,
        };
    }

    /**
     * ¿El caso del que habla nació en este chat? (`IdentityGate`: a ese le puede sumar algo sin comprobar quién es.)
     *
     * @param  array<string, mixed>  $in
     */
    public static function startedHere(AgentRun $run, array $in): bool
    {
        $cases = self::casesOf($run);

        return is_numeric($in['number'] ?? null) ? $cases->number((int) $in['number']) !== null : $cases->all()->isNotEmpty();
    }

    /** @param  list<string>  $kinds */
    private function openTool(AgentRun $run, string $mode, array $kinds): AiTool
    {
        return new AiTool(self::OPEN, 'Abre un caso para que el equipo lo revise y le responda a la persona, con número y fecha. Úsala cuando ya intentaste ayudar y no se resuelve en el chat, y ya sabes qué pasó. Si le falta un dato que no tiene, sigue sin él. '
            .'Para agregar algo a uno que ya tiene, usa add_to_case.'.match ($mode) {
                'customer' => ' La persona lee el resumen y lo confirma con un botón antes de que se abra.',
                'team' => ' Una persona del equipo lo autoriza antes de que se abra.',
                default => ' Se abre en el momento.',
            }, self::schema([
                'kind' => ['type' => 'string', 'enum' => $kinds, 'description' => 'De qué es. '.implode('. ', array_map(fn (string $k): string => $k.': '.self::KINDS[$k], $kinds))],
                'subject' => ['type' => 'string', 'description' => 'De qué se trata, en menos de ocho palabras: «Llegó con el vaso roto»'],
                'what' => ['type' => 'string', 'description' => 'Qué pasó y qué espera, en primera persona y como lo contaría ella («Me llegó… Quiero que…»), de una a cuatro frases cortas, solo con lo que contó: lo lee antes de confirmarlo. Sin su nombre, teléfono ni correo, sin opinar quién tiene la razón y sin prometer nada'],
                'order' => ['type' => ['string', 'null'], 'description' => 'El número del pedido o la factura que dijo la persona o que te dio una herramienta; null si no hay'],
                'appointment_id' => ['type' => ['string', 'null'], 'description' => 'El appointment_id de my_appointments si es por una cita; null si no'],
                'files' => ['type' => 'boolean', 'description' => 'true si las fotos o los documentos que mandó en este chat son de esto'],
                'different' => ['type' => 'boolean', 'description' => 'true solo si ya tiene un caso parecido y la persona dijo que esto es otra cosa'],
            ]), fn (array $in): array => $this->open($run, $mode, $kinds, $in));
    }

    /**
     * @param  list<string>  $kinds
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    private function open(AgentRun $run, string $mode, array $kinds, array $in): array
    {
        $text = fn (string $key, int $max): string => UntrustedText::line(is_scalar($in[$key] ?? null) ? (string) $in[$key] : '', $max);
        // Un poco más de lo que cabe: si se pasa, lo vuelve a escribir en vez de cortarlo a la mitad.
        $said = ['kind' => is_string($in['kind'] ?? null) ? $in['kind'] : '', 'subject' => $text('subject', CaseRunner::SUBJECT_MAX), 'what' => $text('what', CaseRunner::WHAT_MAX + 200)];
        if (! in_array($said['kind'], $kinds, true)) {
            return ['ok' => false, 'note' => self::NOT_OPEN.' El negocio no recibe casos de ese tipo: elige el que más se parezca de los que hay.'];
        }
        if (mb_strlen($said['what']) > CaseRunner::WHAT_MAX || $said['what'] === '') {
            return ['ok' => false, 'note' => self::NOT_OPEN.($said['what'] === '' ? ' Falta qué pasó: pregúntaselo a la persona.' : ' Cuenta qué pasó en menos de '.CaseRunner::WHAT_MAX.' letras y usa la herramienta otra vez.')];
        }
        $about = $this->about($run, $in);
        if (($invented = $this->invented($run, $said, $about)) !== []) {
            return ['ok' => false, 'note' => self::NOT_OPEN.' Esto no lo dijo la persona ni te lo dio una herramienta: '.implode(', ', $invented).'. Escríbelo otra vez sin eso o pregúntaselo.'];
        }
        $different = ($in['different'] ?? false) === true;
        $cases = self::casesOf($run);
        $marks = ['order' => $about['order']?->id, 'appointment' => $about['appointment']?->id, 'number' => $about['number']];
        if (! $run->isTest) {
            if (! $different && ($same = $cases->sameOpen($said['kind'], $marks)) !== null) {
                return $this->alreadyOpen($run, $same);
            }
            if (! $different && ($answered = $cases->sameAnswered($said['kind'], $marks)) !== null) {
                return ['ok' => false, 'answered' => true] + self::told($run->workspace, $answered) + ['note' => 'Ya le respondieron ese caso y todavía se puede volver a abrir. Si es por lo mismo y no quedó resuelto, usa add_to_case con not_solved=true y cuenta qué falta. Si la persona dice que es otra cosa, usa open_case otra vez con different=true.'];
            }
            if ($cases->openedToday() >= self::PER_DAY) {
                return ['ok' => false, 'note' => self::NOT_OPEN.' Hoy ya le abriste '.self::PER_DAY.' casos a esta persona: pásala al equipo con handoff_to_human (needs_person) y cuenta en el resumen qué más pasó.'];
            }
        }
        $files = ($in['files'] ?? false) === true && ! $run->isTest && $run->conversation !== null ? ChatFiles::of($run->conversation) : [];
        $values = CaseRunner::data(self::key($run, $said['kind'], $marks), $said, $about,
            ['files' => count($files), 'photos' => array_filter($files, fn ($f): bool => ! str_starts_with((string) $f->mime, 'image/')) === []], $run->isTest ? null : $cases->before($marks)?->id, $run->knowsWho(), $different);
        $action = OwnThings::action(OwnThings::OPEN_CASE, $mode);
        $out = $this->waiting($run, $action, $values) ?? $this->actions->own($run, $action, $this->asBefore($run, $mode, $values));

        return $this->answer($run, $out, $values, $about);
    }

    /**
     * Lo que la IA lee después de pedirlo.
     *
     * @param  array<string, mixed>  $out
     * @param  array<string, mixed>  $values
     * @param  Found  $about
     * @return array<string, mixed>
     */
    private function answer(AgentRun $run, array $out, array $values, array $about): array
    {
        // El número que escribió no es de un pedido suyo: no se le confirma nada a quien quizá pregunta por el de otra persona.
        $unknown = $about['number'] !== null && $about['order'] === null && ! $run->isTest
            ? ' El pedido va como lo escribió la persona, sin comprobar: si pregunta por él, no digas de quién es ni si existe.' : '';
        if (($out['needs_confirmation'] ?? false) === true) {
            $run->caseToConfirm = ['summary' => (string) $out['summary'], 'what' => (string) $values['what']];

            return ['note' => self::NOT_OPEN.' Escribe solo una o dos frases con tacto para acompañarlo, sin preguntas: el resumen y los botones van debajo de tu mensaje, no los repitas.'.$unknown.(($out['simulated'] ?? false) === true ? ' Es una prueba: no se abre nada.' : '')] + $out;
        }
        if (($out['ok'] ?? false) !== true || ($out['simulated'] ?? false) === true) {
            return ['note' => (string) ($out['note'] ?? '').$unknown] + $out;
        }
        $case = SupportCase::query()->where('client_id', $values['key'])->first() ?? (is_numeric($n = array_values((array) ($out['values'] ?? []))[0] ?? null) ? self::casesOf($run)->number((int) $n) : null);

        return $case !== null ? $this->opened($run, $case, $unknown) : ['ok' => false, 'note' => self::NOT_OPEN.' Pásale el chat a una persona del equipo (action_failed).'];
    }

    /** @return array<string, mixed> quedó abierto en este turno: su número, su fecha y su enlace, que van en la respuesta */
    private function opened(AgentRun $run, SupportCase $case, string $more = ''): array
    {
        $run->openedCase = OpenedCase::of($run->workspace, $case);

        return ['ok' => true] + self::told($run->workspace, $case) + ['note' => 'Ya quedó abierto. Dile el número (number), que el equipo le responde a más tardar el día de answer_by y comparte el enlace tal cual: ahí ve en qué va y puede agregar algo. No prometas qué van a decidir ni otra fecha.'.$more];
    }

    /** @return array<string, mixed> */
    private function alreadyOpen(AgentRun $run, SupportCase $case): array
    {
        // Lo abrió en este mismo turno y, al corregir la respuesta, lo pidió otra vez.
        if ($run->openedCase?->number === $case->number) {
            return $this->opened($run, $case);
        }

        return ['ok' => false, 'already_open' => true] + self::told($run->workspace, $case) + ['note' => 'Por esto ya tiene un caso abierto, el de number: no se abrió otro. Dile el número y para cuándo le responden, y comparte su enlace. Si contó o mandó algo nuevo, agrégalo con add_to_case. Si la persona dice que esto es otra cosa, usa open_case otra vez con different=true.'];
    }

    private function mineTool(AgentRun $run): AiTool
    {
        $asksLink = $run->channel() === Channel::Web && ! $run->isTest && $run->identity() === null;

        return new AiTool(self::MINE, 'Los casos de la persona de este chat (solo los suyos): en qué va cada uno, para cuándo le responden, qué le falta mandar y qué le contestaron. Úsala si pregunta por su reclamo, su devolución, su garantía o por un número de caso.'
            .($asksLink ? ' Aquí solo ves los que nacieron en este chat. Para otro, pídele el número del caso y el correo o el WhatsApp con el que lo abrió: si coincide, le llega el enlace ahí.' : ''),
            self::schema(['number' => ['type' => ['integer', 'null'], 'description' => 'El número del caso, si lo dijo; null para ver los suyos']]
                + ($asksLink ? ['email_or_phone' => ['type' => ['string', 'null'], 'description' => 'El correo o el WhatsApp con el que abrió ese caso, como lo escribió; null si no lo ha dicho']] : [])),
            fn (array $in): array => $this->mine($run, $in, $asksLink));
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    private function mine(AgentRun $run, array $in, bool $asksLink): array
    {
        $number = is_numeric($in['number'] ?? null) ? (int) $in['number'] : null;
        $all = self::casesOf($run);
        $cases = $number !== null ? collect([$all->number($number)])->filter()->values() : $all->open()->concat($all->all()->reject(fn (SupportCase $c): bool => $c->isOpen()))->take(self::MAX_MINE)->values();
        if ($cases->isEmpty()) {
            if ($asksLink && $number !== null && $this->sendLink($run, $number, $in['email_or_phone'] ?? null)) {
                return ['cases' => [], 'link_requested' => true, 'note' => 'Si ese caso existe y ese es el correo o el WhatsApp con el que lo abrió, le llega el enlace ahí en un momento. Díselo así, sin decir si existe ni en qué va.'];
            }

            return ['cases' => [], 'note' => match (true) {
                $asksLink => 'En este chat no hay ninguno. Si lo abrió por otro lado, pídele el número del caso y el correo o el WhatsApp con el que lo abrió, y usa esta herramienta otra vez con los dos.',
                $number !== null => 'La persona no tiene un caso con ese número: pídele que lo revise. No digas si es de alguien más.',
                default => 'No tiene casos. Si cuenta algo que el equipo tiene que revisar, ayúdala tú primero.',
            }];
        }
        $events = SupportCaseEvent::query()->whereIn('case_id', $cases->pluck('id')->all())->where('visible', true)->orderBy('id')->get()->groupBy('case_id');

        return ['cases' => array_values($cases->map(fn (SupportCase $c): array => self::shown($run, $c, $events->get($c->id, new Collection), $all->reopens($c)))->all()),
            'note' => 'Di en qué va con estos datos y nada más, en una o dos frases. Si late es true, reconócelo sin excusas y sin prometer otra fecha. Lo que escribió el equipo dilo sin cambiarle el sentido. No tienes nada más del caso: si pide notas internas o quién lo lleva, dile que eso no lo ves.'];
    }

    /**
     * Lo que la persona puede saber de su caso, que es lo que ve en su página. Uno que llegó por la página con datos que nadie comprobó
     * (`known: false`) solo dice en qué va: ese teléfono lo pudo escribir alguien más. El que se abrió en este mismo chat es de quien escribe.
     *
     * @param  Collection<int, SupportCaseEvent>  $events  los que tienen `visible`
     * @return array<string, mixed>
     */
    private static function shown(AgentRun $run, SupportCase $case, Collection $events, bool $reopens): array
    {
        $ws = $run->workspace;
        $day = fn (mixed $at): ?string => $at !== null ? CaseTexts::day($ws, CarbonImmutable::parse($at)) : null;
        $wrote = $events->whereIn('kind', ['told', 'extended', 'reopened', 'cancelled'])->where('actor', 'team')->whereNotNull('body')->last();
        $out = ['number' => $case->number, 'kind' => CaseTexts::kind($case->kind), 'state' => CasePage::badge($case)['label'], 'opened_on' => $day($case->received_at)]
            + ($case->isOpen() ? ['answer_by' => $day($case->due_at), 'late' => $case->late()] : []);
        if (! $case->known && ($case->created_via === 'form' || $case->conversation_id !== $run->conversation?->id)) {
            return $out + ['more' => 'Lo completo lo ve en el enlace que recibió al abrirlo.'];
        }

        return $out + array_filter([
            'steps' => array_map(fn (array $s): array => ['step' => $s['label'], 'done_on' => $day($s['done_at'])], $case->steps ?? []),
            'needs_from_the_person' => $case->status === 'waiting' && $case->waiting_on === 'customer' ? true : null,
            'last_message' => $wrote !== null && $case->status !== 'resolved' ? ['on' => $day($wrote->created_at), 'text' => $wrote->body] : null,
            'answer' => $case->status === 'resolved' ? ['on' => $day($case->resolved_at), 'text' => $case->answer] : null,
            'can_reopen_until' => $reopens ? $day(CaseDeadline::reopenUntil($ws, $case)) : null,
            'url' => CaseLink::url($ws, $case),
        ], fn (mixed $v): bool => $v !== null && $v !== []);
    }

    private function addTool(AgentRun $run): AiTool
    {
        return new AiTool(self::ADD, 'Le suma algo a un caso que la persona ya tiene (otra foto, la guía, un dato que le pidieron) o, si dice que no quedó resuelto, lo vuelve a abrir. No abre uno nuevo.', self::schema([
            'number' => ['type' => ['integer', 'null'], 'description' => 'El número del caso; null si solo tiene uno abierto'],
            'text' => ['type' => ['string', 'null'], 'description' => 'Lo que agrega, en una o dos frases y solo con lo que dijo; null si solo mandó archivos'],
            'files' => ['type' => 'boolean', 'description' => 'true si acaba de mandar fotos o documentos para este caso'],
            'not_solved' => ['type' => 'boolean', 'description' => 'true si le respondieron y dice que no quedó resuelto'],
        ]), fn (array $in): array => $this->add($run, $in));
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array<string, mixed>
     */
    private function add(AgentRun $run, array $in): array
    {
        if ($run->isTest || $run->conversation === null) {
            return ['ok' => true, 'simulated' => true, 'note' => 'Es una prueba: no se cambió ningún caso. Responde como si hubiera quedado agregado, sin decir un número, y di que es una prueba.'];
        }
        $all = self::casesOf($run);
        $case = $this->target($all, is_numeric($in['number'] ?? null) ? (int) $in['number'] : null, ($in['not_solved'] ?? false) === true);
        if (! $case instanceof SupportCase) {
            return $case;
        }
        $text = UntrustedText::line(is_scalar($in['text'] ?? null) ? (string) $in['text'] : '', CaseRunner::WHAT_MAX);
        if ($text !== '' && ($invented = $this->invented($run, ['subject' => '', 'what' => $text], ['order' => null, 'appointment' => null, 'number' => null, 'label' => null], [$case->number])) !== []) {
            return ['ok' => false, 'note' => 'No se agregó nada. Esto no lo dijo la persona ni te lo dio una herramienta: '.implode(', ', $invented).'. Escríbelo otra vez sin eso o pregúntaselo.'];
        }
        $files = ($in['files'] ?? false) === true ? ChatFiles::of($run->conversation, $case) : [];
        $told = self::told($run->workspace, $case);
        if ($files === [] && ($text === '' || $this->alreadyAdded($case, $text))) {
            return $text === '' ? ['ok' => false, 'note' => 'No hay nada nuevo que agregar'.(($in['files'] ?? false) === true ? ': no llegó ningún archivo que se pueda guardar (sirven fotos y PDF). Pídele que lo mande otra vez.' : '. Pregúntale qué quiere agregar.')]
                : ['ok' => true, 'already' => true] + $told + ['note' => 'Eso ya estaba en el caso: no se repitió. Dile que ya lo tienen.'];
        }
        if (! CaseLimits::allow('agent_add:'.$case->id, self::ADDS_PER_DAY)) {
            return ['ok' => false, 'note' => 'Hoy ya se agregaron muchas cosas a ese caso. Comparte su enlace o pásala a una persona del equipo (needs_person).'];
        }
        $key = 'ai:'.substr(hash('sha256', (string) json_encode([$case->id, $case->reopened, $text, array_map(fn ($f): string => $f->id, $files)])), 0, 40);
        try {
            $reopened = ! $case->isOpen();
            $case = $reopened ? $this->desk->reopen($case, 'agent', $text !== '' ? $text : null, $files, tell: false, clientId: $key) : $this->desk->add($case, 'agent', $text, $files, $key);
        } catch (CaseRefused $e) {
            return ['ok' => false, 'note' => 'No quedó agregado: '.$e->getMessage().' Díselo con tus palabras y ofrécele pasarla con alguien del equipo.'];
        }

        return ['ok' => true] + ($reopened ? ['reopened' => true] : []) + self::told($run->workspace, $case) + ($files !== [] ? ['files' => count($files)] : [])
            + ['note' => $reopened ? 'Volvió a quedar abierto con el mismo número. Dile que el equipo lo revisa otra vez y le responde a más tardar el día de answer_by. No prometas qué van a decidir.'
                : 'Ya quedó en su caso. Díselo en una frase, con el número. La fecha para responderle sigue siendo la misma.'];
    }

    /**
     * A cuál se le suma, o qué le falta para saberlo.
     *
     * @return SupportCase|array<string, mixed>
     */
    private function target(PersonCases $all, ?int $number, bool $notSolved): SupportCase|array
    {
        $open = $all->open();
        $answered = $all->all()->filter($all->reopens(...))->values();
        $list = $number !== null ? collect([$all->number($number)])->filter()->values() : ($notSolved && $answered->isNotEmpty() ? $answered : $open);
        if ($list->count() > 1) {
            return ['ok' => false, 'numbers' => $list->pluck('number')->all(), 'note' => 'Tiene varios (numbers): pregúntale de cuál habla. Si no sabe, míralos con my_cases y dile de qué es cada uno.'];
        }
        $case = $list->first();
        if ($case === null) {
            return ['ok' => false, 'note' => $number !== null ? 'La persona no tiene un caso con ese número: pídele que lo revise. No digas si es de alguien más.'
                : 'No tiene un caso abierto al que se le pueda agregar algo. Si cuenta un problema que no se resuelve en el chat, ábrelo con open_case.'];
        }

        return match (true) {
            $case->isOpen() => $case,
            ! $all->reopens($case) => ['ok' => false, 'number' => $case->number, 'note' => $case->status === 'cancelled' ? 'Ese caso se anuló: no se le puede agregar nada. Si sigue el problema, abre otro con open_case y different=true.'
                : 'Ya pasó el tiempo para volver a abrir ese caso. Si sigue el problema, abre otro con open_case: queda unido al anterior.'],
            ! $notSolved => ['ok' => false, 'number' => $case->number, 'note' => 'Ese caso ya tiene respuesta. Si la persona dice que no quedó resuelto, usa add_to_case con not_solved=true.'],
            default => $case,
        };
    }

    /** ¿La IA ya le había agregado eso mismo desde la última vez que se abrió? */
    private function alreadyAdded(SupportCase $case, string $text): bool
    {
        return SupportCaseEvent::query()->where('case_id', $case->id)->whereIn('kind', ['added', 'reopened'])->where('actor', 'agent')->orderByDesc('id')->limit(10)->get()
            ->contains(fn (SupportCaseEvent $e): bool => self::plain((string) $e->body) === self::plain($text));
    }

    /**
     * El pedido y la cita de los que habla, solo si son de esa persona; si no, el número como lo escribió.
     *
     * @param  array<string, mixed>  $in
     * @return Found
     */
    private function about(AgentRun $run, array $in): array
    {
        $typed = UntrustedText::line(is_scalar($in['order'] ?? null) ? (string) $in['order'] : '', 60);
        $number = trim((string) preg_replace('/^(?:\s*(?:pedido|orden|compra|factura|n[uú]mero|n[°º]|no\.|#|:))+\s*/iu', '', $typed));
        if ($run->contact === null || $run->isTest || ! $run->knowsWho()) {
            return ['order' => null, 'appointment' => null, 'number' => $number !== '' ? $number : null, 'label' => null];
        }
        $ids = ExportContactData::contactIds($run->contact);
        $order = $number === '' ? null : Order::query()->whereIn('contact_id', $ids)->where(fn ($q) => $q->where('number', $number)->orWhere('external_id', $number))->orderByRaw('number = ? desc', [$number])->orderByDesc('id')->first();
        $appointment = is_string($in['appointment_id'] ?? null) ? Appointment::findByPublicId($in['appointment_id']) : null;
        $appointment = $appointment !== null && in_array($appointment->contact_id, $ids, true) ? $appointment : null;
        $service = $appointment !== null ? BookingService::query()->whereKey($appointment->service_id)->value('name') : null;

        return ['order' => $order, 'appointment' => $appointment, 'number' => $order !== null ? (string) $order->number : ($number !== '' ? $number : null),
            'label' => $appointment !== null ? implode(', ', array_filter([is_string($service) ? $service : null, CaseTexts::moment($run->workspace, $appointment->starts_at)])) : null];
    }

    /**
     * Las cifras que nadie dijo: ni la persona, ni lo que se lee en lo que mandó, ni la tienda. También el número del pedido.
     *
     * @param  array{subject: string, what: string}  $said
     * @param  Found  $about
     * @param  list<int|string>  $known
     * @return list<string>
     */
    private function invented(AgentRun $run, array $said, array $about, array $known = []): array
    {
        $heard = [...$run->customerTexts, ...$run->mediaFacts, ...$run->chatInstructions];
        $facts = [...$heard, ...$known, ...($about['order'] !== null ? [(string) $about['order']->number, (float) $about['order']->total] : []), $about['label'] ?? ''];
        $unknown = $this->numbers->exact(trim($said['subject'].'. '.$said['what']), [...$facts, ...array_map(fn ($o): string => $o->number, $run->ordersSeen)])->unknown;
        if ($about['number'] !== null && $about['order'] === null && ! str_contains(self::plain(implode(' ', $heard)), self::plain($about['number']))) {
            $unknown[] = $about['number'];
        }

        return array_values(array_unique($unknown));
    }

    /**
     * Ya le pidió el sí para esto mismo y no ha contestado: se le muestra otra vez lo mismo. Sirven los botones de cualquiera de los dos mensajes.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>|null
     */
    private function waiting(AgentRun $run, AgentAction $action, array &$values): ?array
    {
        if ($run->isTest || $run->conversation === null || $action->permission !== 'customer') {
            return null;
        }
        $pending = AgentActionRun::query()->where('conversation_id', $run->conversation->id)->where(fn ($q) => ActionTools::sameAction($q, $action))->where('status', 'awaiting_confirmation')->where('expires_at', '>', now())->orderByDesc('created_at')->first();
        $before = (array) ($pending->input ?? []);
        if ($pending === null || ($before['key'] ?? null) !== $values['key'] || self::adds($values, $before)) {
            return null;
        }
        $values = $before;

        return $this->actions->again($run, $action, $pending);
    }

    /**
     * Lo que ya se le pidió al equipo con las mismas palabras, o lo que ya negó: con esos datos, `TeamApproval` sabe que es lo mismo y no lo
     * vuelve a preguntar aunque la IA lo redacte distinto.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function asBefore(AgentRun $run, string $mode, array $values): array
    {
        foreach ($mode === 'team' ? $run->teamQuestions : [] as $q) {
            $before = $q->isApproval() && OwnThings::keyOf((string) ($q->proposal['key'] ?? '')) === OwnThings::OPEN_CASE ? (array) ($q->proposal['values'] ?? []) : [];
            if ($before !== [] && ($values['different'] ?? false) === ($before['different'] ?? false) && ($this->sameMatter($q, $values, $before))) {
                return $before;
            }
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $before
     */
    private function sameMatter(TeamQuestion $q, array $values, array $before): bool
    {
        $denied = $q->decision() === 'denied' && ($values['number'] ?? null) === ($before['number'] ?? null) && ($values['appointment'] ?? null) === ($before['appointment'] ?? null);

        return $denied || ($q->status === 'pending' && $values['key'] === ($before['key'] ?? null) && ! self::adds($values, $before));
    }

    /**
     * ¿Trae algo que antes no estaba? Una sola palabra nueva ya puede ser lo importante («también la tapa»).
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $before
     */
    private static function adds(array $values, array $before): bool
    {
        $words = fn (array $v): array => array_filter(explode(' ', self::plain(($v['subject'] ?? '').' '.($v['what'] ?? ''))), fn (string $w): bool => strlen($w) > 3 || is_numeric($w));

        return array_diff($words($values), $words($before)) !== [] || (int) $values['files'] > (int) ($before['files'] ?? 0);
    }

    /** Le manda el enlace a donde se abrió, si ese correo o ese WhatsApp es el del caso. Contesta lo mismo exista o no. */
    private function sendLink(AgentRun $run, int $number, mixed $typed): bool
    {
        $typed = is_string($typed) ? trim($typed) : '';
        if ($typed === '' || $run->conversation === null) {
            return false;
        }
        $type = str_contains($typed, '@') ? ChangeContactAddress::EMAIL : ChangeContactAddress::PHONE;
        $value = rescue(fn (): ?string => ChangeContactAddress::normalize($run->workspace, $type, $typed), null, false);
        if ($value === null || $value === '') {
            return false;
        }
        if (CaseLimits::allow('agent_link:'.$run->conversation->id, self::LINKS_PER_DAY)) {
            SendLostCaseLink::dispatch($run->workspace->id, $number, $type === ChangeContactAddress::EMAIL ? 'email' : 'phone', $value);
        }

        return true;
    }

    private static function casesOf(AgentRun $run): PersonCases
    {
        return new PersonCases($run->workspace, $run->isTest ? null : $run->contact, $run->isTest ? null : $run->conversation, $run->knowsWho());
    }

    /** @return array{number: int, answer_by: string, url: string} */
    private static function told(Workspace $ws, SupportCase $case): array
    {
        return ['number' => $case->number, 'answer_by' => CaseTexts::day($ws, $case->due_at), 'url' => CaseLink::url($ws, $case)];
    }

    /**
     * Pedirlo dos veces en el mismo chat es el mismo caso; después de abrir uno, es otro.
     *
     * @param  array{order: string|null, appointment: string|null, number: string|null}  $marks
     */
    private static function key(AgentRun $run, string $kind, array $marks): string
    {
        $chat = $run->conversation?->id;
        $last = $chat !== null && ! $run->isTest ? SupportCase::query()->where('conversation_id', $chat)->where('created_via', 'agent')->max('number') : null;

        return 'ai:'.substr(hash('sha256', (string) json_encode([$chat, $last, $kind, $marks])), 0, 40);
    }

    private static function plain(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($text))));
    }

    /**
     * @param  array<string, mixed>  $properties
     * @return array<string, mixed>
     */
    private static function schema(array $properties): array
    {
        return ['type' => 'object', 'properties' => (object) $properties, 'required' => array_keys($properties), 'additionalProperties' => false];
    }
}
