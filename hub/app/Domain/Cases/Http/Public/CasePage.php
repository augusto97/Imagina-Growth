<?php

declare(strict_types=1);

namespace App\Domain\Cases\Http\Public;

use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Models\SupportCaseEvent;
use App\Domain\Cases\Models\SupportCaseFile;
use App\Domain\Cases\Support\CaseClaim;
use App\Domain\Cases\Support\CaseDeadline;
use App\Domain\Cases\Support\CaseFiles;
use App\Domain\Cases\Support\CaseForm;
use App\Domain\Cases\Support\CaseLink;
use App\Domain\Cases\Support\CaseSettings;
use App\Domain\Cases\Support\CaseTexts;
use App\Domain\Commerce\Models\Order;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Workspaces\Models\Workspace;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * Lo que muestra la página de un caso (0.91.0, docs/diseno/casos-pqr-ayuda.md §4), ya en palabras: en qué va, para cuándo se responde, la
 * respuesta y lo que ha pasado. Solo lo que tiene `visible`.
 *
 * - **Quien tiene el enlace la ve**, así que no sale el nombre, el correo ni el teléfono de la persona, ni quién la atiende.
 * - Lo que pasó sale solo si lo escribió la persona (en el formulario) o lo leyó y dijo que sí hablando con el agente (`theirs`). Lo que
 *   escribió el equipo, o el agente por su cuenta, es para el equipo.
 *
 * Corre con el espacio de trabajo activo.
 */
final class CasePage
{
    /** @return array<string, mixed> */
    public function of(Workspace $ws, SupportCase $case): array
    {
        $events = $case->events()->where('visible', true)->get();
        $files = $case->files()->where('visible', true)->get();

        return $this->build($ws, $case, $events, $files);
    }

    /**
     * Uno de mentira, para que el dueño vea lo que verá su cliente. No se guarda nada.
     *
     * @return array<string, mixed>
     */
    public function sample(Workspace $ws): array
    {
        $kind = CaseForm::usable($ws, 'claim') ?? 'claim';
        $received = CarbonImmutable::now()->subDays(4)->setTime(20, 15);
        $days = CaseSettings::for($ws)['kinds'][$kind]['days'];
        $case = (new SupportCase)->forceFill(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'number' => 1042, 'kind' => $kind, 'status' => 'reviewing', 'what' => __('Lo que compré llegó con una pieza rota.'),
            'created_via' => 'form', 'received_at' => $received, 'days' => $days, 'due_at' => CaseDeadline::due($ws, $received, $days), 'reference' => '1234']);
        $event = fn (string $kind, string $actor, int $hours, ?string $body = null): SupportCaseEvent => (new SupportCaseEvent)->forceFill(['id' => (string) Str::ulid(), 'workspace_id' => $ws->id, 'case_id' => $case->id,
            'kind' => $kind, 'actor' => $actor, 'visible' => true, 'body' => $body, 'created_at' => $received->addHours($hours)]);

        return $this->build($ws, $case, new Collection([$event('opened', 'customer', 0), $event('reviewing', 'team', 18), $event('told', 'team', 19, (string) __('Ya lo estamos revisando. Mañana te contamos qué encontramos.'))]), new Collection);
    }

    /**
     * @param  Collection<int, SupportCaseEvent>  $events
     * @param  Collection<int, SupportCaseFile>  $files
     * @return array<string, mixed>
     */
    private function build(Workspace $ws, SupportCase $case, Collection $events, Collection $files): array
    {
        $until = CaseDeadline::reopenUntil($ws, $case);
        $reopen = $until !== null && $until->isFuture();
        $of = fn (?SupportCaseEvent $event): array => $event === null ? [] : array_values($files->where('event_id', $event->id)->map(fn (SupportCaseFile $f): array => self::file($f))->all());
        $answered = $case->status === 'resolved' ? $events->where('kind', 'resolved')->last() : null;
        $onCustomer = $case->status === 'waiting' && $case->waiting_on === 'customer';
        // Lo que se le pidió, junto a donde lo contesta.
        $asked = $onCustomer ? $events->whereIn('kind', ['told', 'extended'])->whereNotNull('body')->last() : null;
        $due = CaseTexts::day($ws, $case->due_at);

        return [
            'number' => $case->number, 'kind' => CaseForm::label($ws, $case->kind), 'status' => $case->status, 'open' => $case->isOpen(),
            'badge' => self::badge($case), 'headline' => self::headline($case, $due),
            'received' => CaseTexts::moment($ws, $case->received_at), 'due' => $case->isOpen() ? $due : null, 'late' => $case->late(), 'onCustomer' => $onCustomer,
            'asked' => $asked !== null ? ['text' => $asked->body, 'when' => CaseTexts::moment($ws, $asked->created_at ?? $case->received_at)] : null,
            'order' => self::order($case), 'parent' => $case->parent_id !== null ? SupportCase::query()->whereKey($case->parent_id)->value('number') : null, 'url' => CaseLink::url($ws, $case),
            'steps' => $case->status === 'cancelled' ? [] : self::steps($ws, $case, $events, $due),
            'list' => array_map(fn (array $s): array => ['label' => $s['label'], 'when' => $s['done_at'] !== null ? CaseTexts::day($ws, CarbonImmutable::parse($s['done_at'])) : null], $case->steps ?? []),
            'listTitle' => (string) ($case->kind === 'warranty' ? __('Los pasos de la garantía') : __('Los pasos de la devolución')),
            'answer' => $answered !== null ? ['text' => $case->answer, 'when' => CaseTexts::moment($ws, $case->resolved_at ?? $answered->created_at ?? now()), 'files' => $of($answered)] : null,
            'cancelled' => $case->status === 'cancelled' ? $case->cancel_reason : null,
            'talk' => array_reverse($this->talk($ws, $case, $events, $of, $answered)),
            'rating' => $case->rating, 'until' => $reopen ? CaseTexts::day($ws, $until) : null,
            'can' => ['add' => $case->isOpen(), 'reopen' => $reopen, 'rate' => $case->status === 'resolved', 'again' => ! $case->isOpen() && ! $reopen && CaseForm::usable($ws, $case->kind) !== null],
            'mailed' => $events->where('kind', 'opened')->first()?->sent_by === 'email',
            'wa' => $case->isOpen() && ! self::onWhatsApp($case) ? CaseClaim::url($ws, $case) : null,
            'limits' => CaseFiles::limits(), 'maxText' => CasePageController::MAX_TEXT, 'texts' => CaseFilesField::texts(),
            'authority' => CaseForm::authority($ws), 'dataUrl' => url('legal/datos/'.$ws->publicId()),
        ];
    }

    /** @return array{label: string, tone: 'ok'|'wait'|'done'|'off'} */
    public static function badge(SupportCase $case): array
    {
        return match ($case->status) {
            'received' => ['label' => (string) __('Recibido'), 'tone' => 'ok'],
            'reviewing' => ['label' => (string) __('En revisión'), 'tone' => 'ok'],
            'waiting' => ['label' => $case->waiting_on === 'customer' ? (string) __('Falta algo tuyo') : (string) __('En espera'), 'tone' => 'wait'],
            'resolved' => ['label' => (string) __('Resuelto'), 'tone' => 'done'],
            default => ['label' => (string) __('Anulado'), 'tone' => 'off'],
        };
    }

    private static function headline(SupportCase $case, string $due): string
    {
        $when = $case->late() ? (string) __('Te íbamos a responder a más tardar el :day y todavía estamos en eso.', ['day' => $due]) : (string) __('Te respondemos a más tardar el :day.', ['day' => $due]);

        return match (true) {
            $case->status === 'received' && ! $case->late() => (string) __('Ya lo recibimos.').' '.$when,
            $case->status === 'reviewing' && ! $case->late() => (string) __('Lo estamos revisando.').' '.$when,
            $case->status === 'waiting' && $case->waiting_on === 'customer' => (string) __('Para seguir nos falta algo tuyo: agrégalo aquí abajo.'),
            $case->status === 'waiting' && ! $case->late() => (string) __('Esperamos a alguien más para poder responderte.').' '.$when,
            $case->isOpen() => $when,
            $case->status === 'resolved' => (string) __('Ya tiene respuesta.'),
            default => (string) __('Este caso se anuló.'),
        };
    }

    /**
     * En qué va: recibido, en revisión, en espera y resuelto. «En espera» se queda por fuera si el caso se resolvió sin esperar a nadie.
     *
     * @param  Collection<int, SupportCaseEvent>  $events
     * @return list<array{label: string, state: 'done'|'now'|'next', when: string|null, note: string|null}>
     */
    private static function steps(Workspace $ws, SupportCase $case, Collection $events, string $due): array
    {
        // De la última vez que se abrió para acá: al reabrirlo empieza otra vuelta.
        $turn = $events->where('kind', 'reopened')->last();
        $since = $turn !== null ? $events->where('id', '>', $turn->id) : $events;
        $when = fn (?CarbonInterface $at): ?string => $at !== null ? CaseTexts::day($ws, $at) : null;
        $review = $turn ?? $since->firstWhere('kind', 'reviewing');
        $wait = $since->where('kind', 'waiting')->last();
        $at = array_search($case->status, ['received', 'reviewing', 'waiting', 'resolved'], true);
        $state = fn (int $i): string => $case->status === 'resolved' || $i < $at ? 'done' : ($i === $at ? 'now' : 'next');
        $steps = [
            ['label' => (string) __('Recibido'), 'state' => $state(0), 'when' => CaseTexts::moment($ws, $case->received_at), 'note' => null],
            ['label' => (string) __('En revisión'), 'state' => $state(1), 'when' => $case->status !== 'received' ? $when($review?->created_at) : null, 'note' => $turn !== null ? (string) __('Lo volvimos a abrir.') : null],
            ['label' => (string) __('En espera'), 'state' => $wait !== null && $case->status === 'reviewing' ? 'done' : $state(2), 'when' => $when($wait?->created_at), 'note' => match (true) {
                $wait === null => (string) __('Si nos hace falta algo.'),
                ($wait->data['on'] ?? null) === 'customer' => (string) __('Faltaba algo tuyo.'),
                default => (string) __('Esperamos a alguien más.'),
            }],
            ['label' => (string) __('Resuelto'), 'state' => $state(3), 'when' => $when($case->resolved_at), 'note' => $case->isOpen() ? (string) __('A más tardar el :day.', ['day' => $due]) : null],
        ];
        if ($case->status === 'waiting') {
            $steps[2]['note'] = $case->waiting_on === 'customer' ? (string) __('Nos falta algo tuyo.') : (string) __('Esperamos a alguien más.');
        }
        if ($case->status === 'resolved' && $wait === null) {
            unset($steps[2]);
        }

        return array_values($steps);
    }

    /**
     * Lo que ha pasado, en orden.
     *
     * @param  Collection<int, SupportCaseEvent>  $events
     * @param  callable(SupportCaseEvent|null): list<array<string, mixed>>  $files
     * @return list<array{who: 'you'|'us'|'app', title: string, text: string|null, when: string, files: list<array<string, mixed>>}>
     */
    private function talk(Workspace $ws, SupportCase $case, Collection $events, callable $files, ?SupportCaseEvent $answered): array
    {
        $out = [];
        $reviewed = false;
        foreach ($events as $event) {
            $you = in_array($event->actor, ['customer', 'agent'], true);
            $data = $event->data ?? [];
            [$who, $title, $text] = match ($event->kind) {
                'opened' => self::theirs($case, $event) ? ['you', __('Nos contaste'), $case->what] : ['us', __('Abrimos tu caso'), null],
                'reviewing' => ['app', $reviewed ? __('Volvimos a revisarlo') : __('Empezamos a revisarlo'), null],
                'waiting' => ['app', ($data['on'] ?? null) === 'customer' ? __('Quedó en espera de algo tuyo') : __('Quedó en espera de alguien más'), null],
                'told' => ['us', __('Te escribimos'), $event->body],
                'added' => ['you', $event->actor === 'agent' ? __('Agregaste algo en el chat') : __('Agregaste algo'), $event->body],
                'step' => ['app', (string) $event->body, null],
                'extended' => ['us', __('Necesitamos más tiempo: hasta el :day', ['day' => self::until($ws, $data['until'] ?? null, $case)]), $event->body],
                'resolved' => ['us', __('Te respondimos'), $event->id === $answered?->id ? null : $event->body],
                'reopened' => $you ? ['you', __('Dijiste que no quedó resuelto'), $event->body] : ['us', __('Lo volvimos a abrir'), $event->body],
                'cancelled' => ['us', __('Anulamos este caso'), $event->body],
                'rated' => ['you', __('Lo calificaste con :rating de 5', ['rating' => (int) ($data['rating'] ?? 0)]), null],
                default => ['us', __('Novedad'), $event->body],
            };
            $reviewed = $reviewed || $event->kind === 'reviewing';
            $out[] = ['who' => $who, 'title' => (string) $title, 'text' => $text, 'when' => CaseTexts::moment($ws, $event->created_at ?? $case->received_at), 'files' => $event->id === $answered?->id ? [] : $files($event)];
        }

        return $out;
    }

    /**
     * ¿Lo que cuenta el caso son sus palabras? Lo escribió en la página pública o lo leyó en el resumen del agente y dijo que sí (0.93.0). Si el
     * agente lo abrió por su cuenta o lo aprobó el equipo, no lo ha leído.
     */
    public static function theirs(SupportCase $case, ?SupportCaseEvent $opened): bool
    {
        return $case->created_via === 'form' || ($case->created_via === 'agent' && ($opened?->data['confirmed'] ?? false) === true);
    }

    private static function until(Workspace $ws, mixed $day, SupportCase $case): string
    {
        return CaseTexts::day($ws, (is_string($day) ? CaseDeadline::endOf($ws, $day) : null) ?? $case->due_at);
    }

    /** @return array{id: string, name: string, size: string, image: bool} */
    private static function file(SupportCaseFile $file): array
    {
        return ['id' => $file->publicId(), 'name' => $file->name, 'size' => CaseFilesField::size($file->size), 'image' => $file->isImage()];
    }

    /** El número del pedido, escrito igual se haya encontrado o no: la página no dice si ese pedido existe. */
    private static function order(SupportCase $case): ?string
    {
        $number = $case->reference ?? ($case->order_id !== null ? Order::query()->whereKey($case->order_id)->value('number') : null);
        $clean = ltrim(trim((string) $number), '# ');

        return $clean !== '' ? $clean : null;
    }

    private static function onWhatsApp(SupportCase $case): bool
    {
        return $case->conversation_id !== null
            && ChannelAccount::query()->where('channel', Channel::WhatsApp->value)->whereIn('id', Conversation::query()->whereKey($case->conversation_id)->select('channel_account_id'))->exists();
    }
}
