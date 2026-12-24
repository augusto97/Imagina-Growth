<?php

declare(strict_types=1);

namespace App\Domain\Cases;

use App\Domain\Cases\Events\CaseMoved;
use App\Domain\Cases\Exceptions\CaseRefused;
use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Models\SupportCaseEvent;
use App\Domain\Cases\Support\CaseDeadline;
use App\Domain\Cases\Support\CaseEvents;
use App\Domain\Cases\Support\CaseFiles;
use App\Domain\Cases\Support\CaseInput;
use App\Domain\Cases\Support\CaseSettings;
use App\Domain\Inbox\Actions\AssignConversation;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Inbox\Models\MessageAttachment;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * **La única que cambia un caso** (0.91.0, docs/diseno/casos-pqr-ayuda.md §2): lo abre, lo asigna, escribe, lo pone a esperar, le da más tiempo,
 * lo resuelve, lo reabre y lo anula. Cada paso se guarda con la fila bloqueada, junto a su historia (`support_case_events`). Después de
 * guardarlo le escribe al cliente si toca (`CaseMessenger`) y avisa a la app (`CaseMoved`) y al contrato (`CaseEvents`).
 *
 * - **El número** se pone al abrirlo, uno detrás de otro, y no cambia. Tampoco la fecha en que entró.
 * - **Lo que ve el cliente** es lo que tiene `visible`. Una nota va siempre en su propio paso: nunca comparte uno con algo que él ve.
 * - **«Esperando» no detiene el plazo.** Solo lo cambian darle más tiempo, contándoselo al cliente, y volver a abrirlo.
 * - **Repetir un paso** (dos toques, una red que falla) con el mismo `clientId` no hace nada la segunda vez.
 * - **Dos personas en el mismo caso** no se pisan: con `since`, el paso solo se da si nadie más lo cambió desde lo que leyó quien lo pide.
 *
 * Corre con el espacio de trabajo activo y devuelve el caso como quedó. Lo que no se puede, `CaseRefused`.
 */
final class CaseDesk
{
    /** El primero de cada negocio: un número que se dice fácil por teléfono. */
    public const FIRST_NUMBER = 1001;

    /** Los días que hay para decir que no quedó resuelto. Después se abre otro que dice de cuál viene. */
    public const REOPEN_DAYS = 7;

    /** Lo más lejos que se puede mover la fecha, o dejarlo para volver a mirarlo. */
    public const MAX_MONTHS = 6;

    /** Lo más largo que se guarda de un texto. */
    public const MAX_TEXT = 10000;

    public const MAX_SUBJECT = 160;

    /** Quién hizo algo según por dónde entró el caso. */
    private const ACTORS = ['chat' => 'team', 'team' => 'team', 'form' => 'customer', 'agent' => 'agent', 'api' => 'app'];

    /** Lo que hay que leer antes de escribirle al cliente: lo que se le dijo, lo que agregó y lo que el equipo cambió o anotó. */
    private const MATTERS = ['edited', 'assigned', 'waiting', 'note', 'told', 'added', 'step', 'extended', 'resolved', 'reopened', 'cancelled'];

    /** El último paso de la historia que leyó quien lo cambia, y quién es (`since`). */
    private ?string $read = null;

    private ?string $reader = null;

    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit, private readonly CaseMessenger $messenger) {}

    /**
     * Para el panel, donde dos personas pueden tener abierto el mismo caso: el paso que sigue solo se da si nadie más lo cambió desde ese
     * (`support_case_events.id`, el último que se vio). Si alguien lo cambió, `CaseRefused` con `changed`: primero se lee lo nuevo. Una nota
     * siempre se puede dejar, y repetir un paso que ya quedó no es un choque.
     */
    public function since(?string $eventId, ?string $userId): self
    {
        $desk = clone $this;
        [$desk->read, $desk->reader] = [$eventId, $userId];

        return $desk;
    }

    /**
     * Uno nuevo. Con `$clientId`, repetirlo devuelve el mismo.
     *
     * @param  'chat'|'form'|'agent'|'team'|'api'  $via
     */
    public function open(CaseInput $input, string $via, ?string $userId = null, ?string $clientId = null): SupportCase
    {
        $clientId = self::key($clientId);
        if (($made = $this->made($clientId)) !== null) {
            return $made;
        }
        $ws = $this->current->get();
        $what = self::text($input->what);
        $received = CarbonImmutable::instance($input->receivedAt ?? now());
        $rule = CaseSettings::for($ws)['kinds'][$input->kind] ?? null;
        $refused = match (true) {
            $rule === null || ! $rule['on'] => 'kind',
            $what === null => 'empty',
            $received->gt(now()->addMinutes(5)) || $received->lt(now()->subYear()) => 'received',
            $input->chat !== null && $input->chat->contact_id !== $input->contact->id => 'chat',
            default => null,
        };
        if ($refused !== null) {
            throw CaseRefused::because($refused);
        }
        [$owner, $team] = $this->responsible($ws, $input, $userId);
        $actor = self::ACTORS[$via];
        $files = CaseFiles::take($ws->id, $input->files);
        try {
            return retry(3, fn (): SupportCase => DB::transaction(function () use ($ws, $input, $via, $userId, $clientId, $what, $received, $rule, $owner, $team, $actor, $files): SupportCase {
                $case = new SupportCase([
                    'workspace_id' => $ws->id, 'number' => $this->number(), 'kind' => $input->kind, 'subject' => self::text($input->subject, self::MAX_SUBJECT), 'what' => $what,
                    'contact_id' => $input->contact->id, 'known' => $input->known, 'sender' => $input->sender, 'conversation_id' => $input->chat?->id, 'order_id' => $input->orderId,
                    'appointment_id' => $input->appointmentId,
                    'reference' => self::text($input->reference, 60), 'parent_id' => $input->parentId !== null ? SupportCase::query()->find($input->parentId)?->id : null,
                    'created_via' => $via, 'created_by' => $userId, 'owner_id' => $owner, 'team_id' => $team, 'received_at' => $received, 'days' => $rule['days'],
                    'due_at' => CaseDeadline::due($ws, $received, $rule['days']), 'steps' => CaseSettings::steps($ws, $input->kind), 'client_id' => $clientId,
                ]);
                // Llegó solo (por la página, por el agente o desde otro sistema) y nadie del equipo lo ha visto.
                $case->forceFill(['news_at' => $actor !== 'team' ? now() : null])->save();
                $event = $this->log($case, 'opened', $actor, $userId, visible: true, data: ['via' => $via, 'days' => $rule['days']] + array_filter(['said' => $input->said, 'confirmed' => $input->confirmed]), tell: $input->tell,
                    later: $input->said);
                CaseFiles::keep($case, $event, $files, $actor === 'app' ? 'team' : $actor, $userId, visible: true);
                CaseEvents::opened($ws, $case);

                return $case;
            }, 3), 50, fn (Throwable $e): bool => $e instanceof UniqueConstraintViolationException && $this->made($clientId) === null);
        } catch (Throwable $e) {
            CaseFiles::drop($files);
            $made = $e instanceof UniqueConstraintViolationException ? $this->made($clientId) : null;

            return $made ?? throw $e; // dos toques al tiempo: el que llegó primero
        }
    }

    /**
     * Corrige de qué es, el asunto, qué pasó o de qué pedido o cita habla. Ni el número ni las fechas cambian. Lo que la persona escribió en
     * un formulario es suyo y se queda como llegó.
     *
     * @param  array{kind?: string, subject?: string|null, what?: string, order_id?: string|null, appointment_id?: string|null, reference?: string|null}  $values  solo lo que cambia
     */
    public function edit(SupportCase $case, array $values, ?string $userId = null, string $actor = 'team'): SupportCase
    {
        $ws = $this->current->get();

        return $this->locked($case, function (SupportCase $c) use ($ws, $values, $userId, $actor): void {
            $this->mustBeRead($c, ['edited']);
            $this->mustBeOpen($c);
            $new = array_intersect_key($values, array_flip(['kind', 'subject', 'what', 'order_id', 'appointment_id', 'reference']));
            foreach (['subject' => self::MAX_SUBJECT, 'what' => self::MAX_TEXT, 'reference' => 60] as $field => $max) {
                if (array_key_exists($field, $new)) {
                    $new[$field] = self::text($new[$field], $max);
                }
            }
            if (array_key_exists('what', $new) && $new['what'] !== $c->what) {
                match (true) {
                    $new['what'] === null => throw CaseRefused::because('empty'),
                    $c->created_via === 'form' => throw CaseRefused::because('theirs'),
                    default => null,
                };
            }
            if (isset($new['kind']) && $new['kind'] !== $c->kind && ! in_array($new['kind'], CaseSettings::kinds($ws), true)) {
                throw CaseRefused::because('kind');
            }
            $changed = array_keys(array_filter($new, fn ($value, string $field): bool => $value !== $c->getAttribute($field), ARRAY_FILTER_USE_BOTH));
            if ($changed === []) {
                return;
            }
            $from = $c->kind;
            $c->fill($new);
            // Con otro tipo llegan sus pasos, si no se había hecho ninguno de los que tenía.
            if ($c->kind !== $from && array_filter(array_column($c->steps ?? [], 'done_at')) === []) {
                $c->steps = CaseSettings::steps($ws, $c->kind);
            }
            $c->save();
            $event = $this->log($c, 'edited', $actor, $userId, data: ['fields' => $changed] + ($c->kind !== $from ? ['from' => $from, 'to' => $c->kind] : []));
            if ($c->kind !== $from) {
                CaseEvents::updated($ws, $c, $event);
            }
        });
    }

    /** Le toca a esa persona, a ese equipo o, sin ninguno, a nadie. Con los dos, es de la persona y se ve en la cola del equipo si la suelta. */
    public function assign(SupportCase $case, ?string $ownerId, ?string $teamId = null, ?string $userId = null): SupportCase
    {
        $ws = $this->current->get();
        if (($ownerId !== null && ! in_array($ownerId, AssignConversation::agents($ws->id), true)) || ($teamId !== null && ! InboxTeam::query()->whereKey($teamId)->exists())) {
            throw CaseRefused::because('owner');
        }

        return $this->locked($case, function (SupportCase $c) use ($ownerId, $teamId, $userId): void {
            $this->mustBeOpen($c);
            if ($c->owner_id === $ownerId && $c->team_id === $teamId) {
                return;
            }
            $this->mustBeRead($c, ['assigned']);
            $data = ['owner' => $ownerId, 'team' => $teamId, 'from_owner' => $c->owner_id, 'from_team' => $c->team_id];
            $c->forceFill(['owner_id' => $ownerId, 'team_id' => $teamId])->save();
            $this->log($c, 'assigned', 'team', $userId, data: $data);
        });
    }

    /** Alguien ya lo está mirando. */
    public function review(SupportCase $case, ?string $userId = null): SupportCase
    {
        return $this->locked($case, function (SupportCase $c) use ($userId): void {
            $this->mustBeOpen($c);
            $this->reviewing($c, 'team', $userId, force: true);
        });
    }

    /**
     * Falta algo del cliente o de otra empresa. El plazo sigue corriendo. Con un día, ese día vuelve a «en revisión» y le avisa a quien lo
     * tiene; si era del cliente, también vuelve apenas agrega algo.
     *
     * @param  'customer'|'other'  $on
     * @param  string|null  $checkOn  `Y-m-d`, en la fecha del negocio
     */
    public function wait(SupportCase $case, string $on, ?string $checkOn = null, ?string $userId = null): SupportCase
    {
        $ws = $this->current->get();
        if ($checkOn !== null) {
            $day = CaseDeadline::endOf($ws, $checkOn);
            if ($day === null || $day->lte(CaseDeadline::local($ws, now())->endOfDay()) || $day->gt(now()->addMonths(self::MAX_MONTHS))) {
                throw CaseRefused::because('check');
            }
        }

        return $this->locked($case, function (SupportCase $c) use ($ws, $on, $checkOn, $userId): void {
            $this->mustBeOpen($c);
            if ($c->status === 'waiting' && $c->waiting_on === $on && $c->check_on?->toDateString() === $checkOn) {
                return;
            }
            // Esperarlo cuando acaba de mandar lo que faltaba sería dejarlo quieto.
            $this->mustBeRead($c, ['waiting', 'added']);
            $c->forceFill(['status' => 'waiting', 'waiting_on' => $on, 'check_on' => $checkOn])->save();
            CaseEvents::updated($ws, $c, $this->log($c, 'waiting', 'team', $userId, visible: true, data: ['on' => $on, 'check_on' => $checkOn]));
        });
    }

    /**
     * Una nota del equipo: el cliente nunca la ve. También en uno que ya se cerró.
     *
     * @param  list<UploadedFile|MessageAttachment>  $files
     */
    public function note(SupportCase $case, string $body, array $files = [], ?string $userId = null, ?string $clientId = null): SupportCase
    {
        $text = self::text($body);
        if ($text === null && $files === []) {
            throw CaseRefused::because('empty');
        }

        return $this->locked($case, function (SupportCase $c, array $taken) use ($text, $userId, $clientId): void {
            $this->reviewing($c, 'team', $userId);
            $event = $this->log($c, 'note', 'team', $userId, body: $text, data: self::count($taken), clientId: $clientId);
            CaseFiles::keep($c, $event, $taken, 'team', $userId, visible: false);
        }, $clientId, $files);
    }

    /**
     * El equipo le escribe al cliente. También después de resolverlo («ya salió tu reembolso»). Los archivos los ve en su página.
     *
     * @param  list<UploadedFile|MessageAttachment>  $files
     */
    public function tell(SupportCase $case, string $body, array $files = [], ?string $userId = null, ?string $clientId = null): SupportCase
    {
        $text = self::text($body);
        if ($text === null && $files === []) {
            throw CaseRefused::because('empty');
        }

        return $this->locked($case, function (SupportCase $c, array $taken) use ($text, $userId, $clientId): void {
            $this->mustBeRead($c);
            if ($c->status === 'cancelled') {
                throw CaseRefused::because('cancelled');
            }
            $this->reviewing($c, 'team', $userId);
            $event = $this->log($c, 'told', 'team', $userId, visible: true, body: $text, data: self::count($taken), clientId: $clientId, tell: true);
            CaseFiles::keep($c, $event, $taken, 'team', $userId, visible: true);
        }, $clientId, $files);
    }

    /**
     * La persona agregó algo, en su página o hablando con el agente. Si se le estaba esperando, el caso vuelve a revisión.
     *
     * @param  'customer'|'agent'  $actor
     * @param  list<UploadedFile|MessageAttachment>  $files
     */
    public function add(SupportCase $case, string $actor, string $body, array $files = [], ?string $clientId = null): SupportCase
    {
        $text = self::text($body);
        if ($text === null && $files === []) {
            throw CaseRefused::because('empty');
        }
        $ws = $this->current->get();

        return $this->locked($case, function (SupportCase $c, array $taken) use ($ws, $actor, $text, $clientId): void {
            $this->mustBeOpen($c);
            // Desde lo primero que nadie ha visto: así se sabe qué es nuevo, y el equipo recibe un aviso y no uno por foto. Con cada cosa el caso
            // cambia (0.94.0): quien lo lee por la API pide lo que cambió desde una hora.
            $c->forceFill(['news_at' => $c->news_at ?? now(), 'updated_at' => now()])->save();
            $event = $this->log($c, 'added', $actor, null, visible: true, body: $text, data: self::count($taken), clientId: $clientId);
            CaseFiles::keep($c, $event, $taken, $actor, null, visible: true);
            CaseEvents::updated($ws, $c, $event);
            if ($c->status === 'waiting' && $c->waiting_on === 'customer') {
                $this->reviewing($c, 'app', null, force: true);
            }
        }, $clientId, $files);
    }

    /** Marca o desmarca un paso de la lista. El cliente ve en qué paso va; con `$tell`, además se le escribe. */
    public function step(SupportCase $case, string $key, bool $done, bool $tell = false, ?string $userId = null): SupportCase
    {
        $ws = $this->current->get();

        return $this->locked($case, function (SupportCase $c) use ($ws, $key, $done, $tell, $userId): void {
            $this->mustBeOpen($c);
            $steps = $c->steps ?? [];
            $at = array_search($key, array_column($steps, 'key'), true);
            if ($at === false) {
                throw CaseRefused::because('step');
            }
            if (($steps[$at]['done_at'] !== null) === $done) {
                return;
            }
            $steps[$at] = ['done_at' => $done ? now()->toIso8601ZuluString() : null, 'by' => $done ? $userId : null] + $steps[$at];
            $c->steps = $steps;
            $c->save();
            $this->reviewing($c, 'team', $userId);
            $event = $this->log($c, 'step', 'team', $userId, visible: $done, body: $steps[$at]['label'], data: ['key' => $key, 'done' => $done], tell: $tell && $done);
            if ($done) {
                CaseEvents::updated($ws, $c, $event);
            }
        });
    }

    /**
     * Más tiempo. Se le escribe siempre al cliente, con el motivo y la fecha nueva.
     *
     * @param  string  $until  `Y-m-d`, en la fecha del negocio: después de la que tiene
     */
    public function extend(SupportCase $case, string $until, string $reason, ?string $userId = null, ?string $clientId = null): SupportCase
    {
        $ws = $this->current->get();
        $why = self::text($reason) ?? throw CaseRefused::because('reason');

        return $this->locked($case, function (SupportCase $c) use ($ws, $until, $why, $userId, $clientId): void {
            $this->mustBeRead($c);
            $this->mustBeOpen($c);
            $due = CaseDeadline::endOf($ws, $until);
            if ($due === null || $due->lte($c->due_at) || $due->isPast() || $due->gt(now()->addMonths(self::MAX_MONTHS))) {
                throw CaseRefused::because('date');
            }
            $from = CaseDeadline::local($ws, $c->due_at)->toDateString();
            // Con otra fecha se vuelve a avisar antes de que se venza.
            $c->forceFill(['first_due_at' => $c->first_due_at ?? $c->due_at, 'due_at' => $due, 'warned' => null])->save();
            $this->reviewing($c, 'team', $userId);
            CaseEvents::updated($ws, $c, $this->log($c, 'extended', 'team', $userId, visible: true, body: $why, data: ['from' => $from, 'until' => $until], clientId: $clientId, tell: true));
        }, $clientId);
    }

    /**
     * Se contestó. La respuesta es lo que lee el cliente: qué se decidió y por qué.
     *
     * @param  list<UploadedFile|MessageAttachment>  $files
     * @param  bool  $tell  false: ya se lo dijeron en persona. Igual la ve en su página
     */
    public function resolve(SupportCase $case, string $answer, array $files = [], bool $tell = true, ?string $userId = null, ?string $clientId = null): SupportCase
    {
        $ws = $this->current->get();
        $text = self::text($answer) ?? throw CaseRefused::because('answer');

        return $this->locked($case, function (SupportCase $c, array $taken) use ($ws, $text, $tell, $userId, $clientId): void {
            $this->mustBeRead($c);
            $this->mustBeOpen($c);
            $c->forceFill(['status' => 'resolved', 'waiting_on' => null, 'check_on' => null, 'answer' => $text, 'resolved_at' => now()->startOfSecond(), 'resolved_by' => $userId, 'news_at' => null]);
            $c->forceFill(['took' => CaseDeadline::took($ws, $c)])->save();
            $event = $this->log($c, 'resolved', 'team', $userId, visible: true, body: $text, data: ['on_time' => $c->onTime(), 'days' => $c->took] + (self::count($taken) ?? []), clientId: $clientId, tell: $tell);
            CaseFiles::keep($c, $event, $taken, 'team', $userId, visible: true);
            CaseEvents::resolved($ws, $c, $event);
        }, $clientId, $files);
    }

    /**
     * No quedó resuelto. Conserva el número y empieza otro plazo. Lo puede pedir el cliente, el agente por él o el equipo, hasta siete días
     * después de la respuesta. La respuesta anterior queda en la historia.
     *
     * @param  'customer'|'agent'|'team'  $actor
     * @param  list<UploadedFile|MessageAttachment>  $files
     */
    public function reopen(SupportCase $case, string $actor, ?string $body = null, array $files = [], bool $tell = true, ?string $userId = null, ?string $clientId = null): SupportCase
    {
        $ws = $this->current->get();
        $text = self::text($body);

        return $this->locked($case, function (SupportCase $c, array $taken) use ($ws, $actor, $text, $tell, $userId, $clientId): void {
            if ($c->status !== 'resolved') {
                throw CaseRefused::because($c->status === 'cancelled' ? 'cancelled' : 'open');
            }
            if (CaseDeadline::reopenUntil($ws, $c)?->isPast() !== false) {
                throw CaseRefused::because('late');
            }
            $c->forceFill(['status' => 'reviewing', 'answer' => null, 'resolved_at' => null, 'resolved_by' => null, 'took' => null, 'rating' => null, 'rated_at' => null, 'reopened_at' => now(), 'reopened' => $c->reopened + 1,
                'due_at' => CaseDeadline::due($ws, now(), $c->days), 'first_due_at' => null, 'warned' => null, 'news_at' => $actor === 'team' ? null : now()])->save();
            $event = $this->log($c, 'reopened', $actor, $userId, visible: true, body: $text, data: self::count($taken), clientId: $clientId, tell: $tell);
            CaseFiles::keep($c, $event, $taken, $actor, $userId, visible: true);
            CaseEvents::updated($ws, $c, $event);
        }, $clientId, $files);
    }

    /** Se abrió por error: no cuenta en las cifras y el número queda usado. El motivo lo ve el cliente. Uno que se resolvió no se anula. */
    public function cancel(SupportCase $case, string $reason, bool $tell = true, ?string $userId = null): SupportCase
    {
        $ws = $this->current->get();
        $why = self::text($reason) ?? throw CaseRefused::because('reason');

        return $this->locked($case, function (SupportCase $c) use ($ws, $why, $tell, $userId): void {
            if ($c->status === 'cancelled') {
                return;
            }
            $this->mustBeRead($c);
            $this->mustBeOpen($c);
            $c->forceFill(['status' => 'cancelled', 'waiting_on' => null, 'check_on' => null, 'cancelled_at' => now(), 'cancel_reason' => $why, 'news_at' => null])->save();
            CaseEvents::updated($ws, $c, $this->log($c, 'cancelled', 'team', $userId, visible: true, body: $why, tell: $tell));
            $this->audit->handle('support_case.cancelled', $c, ['number' => $c->number, 'kind' => $c->kind], $c->workspace_id, null, $userId);
        });
    }

    /** Cómo le pareció al cliente, de 1 a 5. Puede cambiarla. */
    public function rate(SupportCase $case, int $rating): SupportCase
    {
        $ws = $this->current->get();
        if ($rating < 1 || $rating > 5) {
            throw CaseRefused::because('rating');
        }

        return $this->locked($case, function (SupportCase $c) use ($ws, $rating): void {
            if ($c->status !== 'resolved') {
                throw CaseRefused::because($c->status === 'cancelled' ? 'cancelled' : 'open');
            }
            if ($c->rating !== $rating) {
                $c->forceFill(['rating' => $rating, 'rated_at' => now()])->save();
                CaseEvents::updated($ws, $c, $this->log($c, 'rated', 'customer', null, visible: true, data: ['rating' => $rating]));
            }
        });
    }

    /** Alguien del equipo vio lo último que mandó el cliente. */
    public function seen(SupportCase $case, ?string $userId = null): SupportCase
    {
        return $case->news_at === null ? $case : $this->locked($case, function (SupportCase $c) use ($userId): void {
            if ($c->news_at !== null) {
                $c->forceFill(['news_at' => null])->save();
                $this->move($c, 'seen', 'team', $userId);
            }
        });
    }

    /**
     * Quien lo abrió en el formulario nos escribe por un chat: desde ahí se le puede contestar por ese chat. Si el chat es del mismo contacto,
     * queda comprobado que el teléfono es suyo. Si es de otro, hace falta `$proven`: escribió la clave que solo muestra la página del caso.
     */
    public function join(SupportCase $case, Conversation $chat, bool $proven = false): SupportCase
    {
        return $this->locked($case, function (SupportCase $c) use ($chat, $proven): void {
            $same = $chat->workspace_id === $c->workspace_id && $chat->contact_id === $c->contact_id;
            if ($chat->workspace_id !== $c->workspace_id || (! $same && ! $proven)) {
                throw CaseRefused::because('chat');
            }
            if ($c->conversation_id === $chat->id && ($c->known || ! $same)) {
                return;
            }
            $c->forceFill(['conversation_id' => $chat->id, 'known' => $c->known || $same])->save();
            $this->move($c, 'joined', 'customer');
        });
    }

    /**
     * El reloj (`igr:cases:tick`): avisa que se está venciendo o que ya se venció, una vez cada cosa, y si llegó el día de volver a mirar uno
     * que esperaba, lo pone otra vez en revisión. Devuelve de qué avisó.
     *
     * @return list<string>
     */
    public function tick(SupportCase $case): array
    {
        $ws = $this->current->get();
        $told = [];
        $this->locked($case, function (SupportCase $c) use ($ws, &$told): void {
            if (($stage = CaseDeadline::stage($ws, $c)) !== null) {
                $c->forceFill(['warned' => $stage])->save();
                $this->move($c, $stage, 'app');
                $told[] = $stage;
            }
            if (CaseDeadline::checkNow($ws, $c)) {
                $this->reviewing($c, 'app', null, force: true);
                $this->move($c, 'check', 'app');
                $told[] = 'check';
            }
        });

        return $told;
    }

    /** Sigue abierto, o dice por qué no se puede. */
    private function mustBeOpen(SupportCase $c): void
    {
        if (! $c->isOpen()) {
            throw CaseRefused::because($c->status === 'cancelled' ? 'cancelled' : 'closed');
        }
    }

    /**
     * Nadie más hizo eso desde que lo leyó quien pide el paso (`since`), o no se dijo desde cuándo.
     *
     * @param  list<string>  $kinds
     */
    private function mustBeRead(SupportCase $c, array $kinds = self::MATTERS): void
    {
        if ($this->read !== null && SupportCaseEvent::query()->where('case_id', $c->id)->where('id', '>', $this->read)->whereIn('kind', $kinds)
            ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', '!=', (string) $this->reader))->exists()) {
            throw CaseRefused::because('changed');
        }
    }

    /** Pasa a «en revisión»: lo que haga alguien del equipo en uno que nadie había tocado cuenta como empezar a mirarlo. */
    private function reviewing(SupportCase $c, string $actor, ?string $userId, bool $force = false): void
    {
        if ($c->status !== 'received' && ! ($force && $c->status === 'waiting')) {
            return;
        }
        $c->forceFill(['status' => 'reviewing', 'waiting_on' => null, 'check_on' => null])->save();
        CaseEvents::updated($this->current->get(), $c, $this->log($c, 'reviewing', $actor, $userId, visible: true));
    }

    /**
     * De quién es al abrirlo: a quien se eligió; si no, a quien dicen los ajustes; si no, a quien lo abre o, si nadie del equipo lo abrió, a
     * quien tiene ese chat. Uno que ya no atiende no cuenta.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function responsible(Workspace $ws, CaseInput $input, ?string $userId): array
    {
        if ($input->ownerId === null && $input->teamId === null) {
            return self::receives($ws, $input->chat, $userId);
        }
        if (self::here($ws, $input->ownerId, $input->teamId) !== [$input->ownerId, $input->teamId]) {
            throw CaseRefused::because('owner');
        }

        return [$input->ownerId, $input->teamId];
    }

    /**
     * A quién le queda si nadie lo elige (la ventana lo dice antes de abrirlo).
     *
     * @return array{0: string|null, 1: string|null}
     */
    public static function receives(Workspace $ws, ?Conversation $chat, ?string $userId): array
    {
        $settings = CaseSettings::for($ws);
        $default = self::here($ws, $settings['owner'], $settings['team']);

        return $default !== [null, null] ? $default : [self::here($ws, $userId)[0] ?? self::here($ws, $chat?->assignee_id)[0], null];
    }

    /**
     * Los que sí: una persona que hoy atiende y un equipo que existe. El otro queda en null.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private static function here(Workspace $ws, ?string $ownerId, ?string $teamId = null): array
    {
        return [
            $ownerId !== null && in_array($ownerId, AssignConversation::agents($ws->id), true) ? $ownerId : null,
            $teamId !== null && InboxTeam::query()->whereKey($teamId)->exists() ? $teamId : null,
        ];
    }

    /** El que sigue en el negocio. Con la fila bloqueada: si dos abren al tiempo, el segundo espera. */
    private function number(): int
    {
        return self::next(SupportCase::query()->lockForUpdate());
    }

    /**
     * El número que le tocaría a uno que se abra ahora: el que muestra la ventana antes de abrirlo.
     *
     * @param  Builder<SupportCase>|null  $query
     */
    public static function next(?Builder $query = null): int
    {
        return max(self::FIRST_NUMBER, (int) ($query ?? SupportCase::query())->orderByDesc('number')->value('number') + 1);
    }

    /**
     * Un paso de la historia. Con `$tell` le llega al cliente cuando ya quedó guardado; si el proceso se cae ahí, el reloj lo manda. Con `$later`
     * (0.93.0) se lo dice quien lo hizo en su propia respuesta (`Chat\OpenedCase`): el reloj solo lo manda si esa respuesta no salió.
     *
     * @param  array<string, mixed>|null  $data  sin datos personales
     */
    private function log(SupportCase $c, string $kind, string $actor, ?string $userId = null, bool $visible = false, ?string $body = null, ?array $data = null, ?string $clientId = null, bool $tell = false, bool $later = false): SupportCaseEvent
    {
        $event = SupportCaseEvent::query()->create(['workspace_id' => $c->workspace_id, 'case_id' => $c->id, 'kind' => $kind, 'actor' => $actor, 'user_id' => $userId, 'visible' => $visible,
            'body' => $body, 'data' => $data !== null && $data !== [] ? $data : null, 'sent_by' => $tell ? SupportCaseEvent::PENDING : null, 'client_id' => self::key($clientId)]);
        if ($tell && ! $later) {
            $ws = $this->current->get();
            DB::afterCommit(fn () => rescue(fn () => $this->messenger->send($ws, $c, $event, $actor === 'team' ? $userId : null)));
        }
        $this->move($c, $kind, $actor, $userId, $event->id);

        return $event;
    }

    /** Avisa a la app cuando ya quedó guardado: si un oyente falla, el caso sigue como quedó. */
    private function move(SupportCase $c, string $kind, string $actor, ?string $userId = null, ?string $eventId = null): void
    {
        [$workspace, $id] = [$c->workspace_id, $c->id];
        DB::afterCommit(fn () => rescue(fn () => CaseMoved::dispatch($workspace, $id, $kind, $actor, $userId, $eventId)));
    }

    /**
     * Cambia un caso con su fila bloqueada. Un paso repetido (`$clientId`) no se hace otra vez.
     *
     * @param  Closure(SupportCase, list<array{path: string, name: string, mime: string, size: int, theirs: bool}>): void  $do
     * @param  list<UploadedFile|MessageAttachment>  $files
     */
    private function locked(SupportCase $case, Closure $do, ?string $clientId = null, array $files = []): SupportCase
    {
        $clientId = self::key($clientId);
        $taken = CaseFiles::take($case->workspace_id, $files);
        $did = false;
        try {
            $row = DB::transaction(function () use ($case, $do, $clientId, $taken, &$did): SupportCase {
                $row = SupportCase::query()->lockForUpdate()->findOrFail($case->id);
                if ($clientId !== null && SupportCaseEvent::query()->where('client_id', $clientId)->exists()) {
                    return $row;
                }
                if ($row->contact_id === null) {
                    throw CaseRefused::because('erased');
                }
                $do($row, $taken);
                $did = true;

                return $row;
            }, 3);
        } catch (Throwable $e) {
            CaseFiles::drop($taken);
            throw $e;
        }
        if (! $did) {
            CaseFiles::drop($taken);
        }

        return $row;
    }

    /** @phpstan-impure lo pudo crear otra petición mientras tanto */
    private function made(?string $clientId): ?SupportCase
    {
        return $clientId !== null ? SupportCase::query()->where('client_id', $clientId)->first() : null;
    }

    private static function key(?string $clientId): ?string
    {
        return $clientId !== null && $clientId !== '' ? mb_substr($clientId, 0, 64) : null;
    }

    private static function text(mixed $value, int $max = self::MAX_TEXT): ?string
    {
        $text = is_string($value) ? trim($value) : '';

        return $text !== '' ? mb_substr($text, 0, $max) : null;
    }

    /**
     * @param  list<mixed>  $taken
     * @return array{files: int}|null
     */
    private static function count(array $taken): ?array
    {
        return $taken !== [] ? ['files' => count($taken)] : null;
    }
}
