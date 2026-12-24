<?php

declare(strict_types=1);

namespace App\Domain\Cases\Chat;

use App\Domain\Cases\Models\SupportCase;
use App\Domain\Cases\Support\CaseDeadline;
use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Privacy\Actions\ExportContactData;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Los casos de quien escribe (0.92.0, docs/diseno/casos-pqr-ayuda.md §3), y si alguno ya es por lo mismo. Si no sabemos quién es (el chat de la web
 * sin comprobarlo), solo los que nacieron en ese chat.
 *
 * **Lo mismo** es, si los dos dicen de qué pedido, cita o factura son, que sea la misma, sea del tipo que sea: abrió un reclamo y ahora pide la
 * devolución. Si a alguno le falta ese dato: del mismo tipo en ese chat, o cualquiera de los dos en el mismo día.
 *
 * @phpstan-type About array{order: string|null, appointment: string|null, number: string|null}
 */
final class PersonCases
{
    /** Los últimos: nadie tiene más a la vez. */
    private const LAST = 30;

    private const SAME_DAY_HOURS = 24;

    /** @var Collection<int, SupportCase>|null */
    private ?Collection $all = null;

    /** @var array<string, string>|null el número de los pedidos de esos casos */
    private ?array $numbers = null;

    public function __construct(private readonly Workspace $workspace, private readonly ?Contact $contact, private readonly ?Conversation $chat, private readonly bool $known) {}

    /** @return Collection<int, SupportCase> los últimos primero */
    public function all(): Collection
    {
        if ($this->all !== null) {
            return $this->all;
        }
        $query = SupportCase::query()->orderByDesc('number')->limit(self::LAST);
        if ($this->known && $this->contact !== null) {
            return $this->all = $query->whereIn('contact_id', ExportContactData::contactIds($this->contact))->get();
        }

        return $this->all = $this->chat === null ? new Collection : $query->where('conversation_id', $this->chat->id)->get();
    }

    /** @return Collection<int, SupportCase> los abiertos */
    public function open(): Collection
    {
        return $this->all()->filter(fn (SupportCase $c): bool => $c->isOpen())->values();
    }

    public function number(int $number): ?SupportCase
    {
        return $this->all()->first(fn (SupportCase $c): bool => $c->number === $number);
    }

    /** @param  About  $about */
    public function sameOpen(string $kind, array $about): ?SupportCase
    {
        return $this->all()->first(fn (SupportCase $c): bool => $c->isOpen() && $this->same($c, $kind, $about));
    }

    /**
     * El que ya se respondió por lo mismo y todavía se puede volver a abrir.
     *
     * @param  About  $about
     */
    public function sameAnswered(string $kind, array $about): ?SupportCase
    {
        return $this->all()->first(fn (SupportCase $c): bool => $this->reopens($c) && $this->same($c, $kind, $about));
    }

    /**
     * El último ya respondido de ese pedido, esa cita o esa factura: el nuevo lo menciona.
     *
     * @param  About  $about
     */
    public function before(array $about): ?SupportCase
    {
        return $this->all()->first(fn (SupportCase $c): bool => $c->status === 'resolved' && array_intersect($this->marks($c), self::marksOf($about)) !== []);
    }

    public function reopens(SupportCase $case): bool
    {
        return $case->status === 'resolved' && CaseDeadline::reopenUntil($this->workspace, $case)?->isFuture() === true;
    }

    /** Los que abrió la IA para esta persona en las últimas 24 horas. */
    public function openedToday(): int
    {
        return $this->all()->filter(fn (SupportCase $c): bool => $c->created_via === 'agent' && $c->created_at?->gt(now()->subDay()) === true)->count();
    }

    /** @param  About  $about */
    private function same(SupportCase $case, string $kind, array $about): bool
    {
        [$theirs, $mine] = [$this->marks($case), self::marksOf($about)];
        if ($theirs !== [] && $mine !== []) {
            return array_intersect($theirs, $mine) !== [];
        }
        $here = $this->chat !== null && $case->conversation_id === $this->chat->id;
        $today = ($case->resolved_at ?? $case->created_at)?->gt(now()->subHours(self::SAME_DAY_HOURS)) === true;

        return $case->kind === $kind ? $here || $today : $here && $today;
    }

    /** @return list<string> de qué habla el caso */
    private function marks(SupportCase $case): array
    {
        $this->numbers ??= ($ids = $this->all()->pluck('order_id')->filter()->unique()->all()) === [] ? [] : Order::query()->whereIn('id', $ids)->pluck('number', 'id')->map(strval(...))->all();

        return self::marksOf(['order' => $case->order_id, 'appointment' => $case->appointment_id, 'number' => $case->reference ?? $this->numbers[$case->order_id ?? ''] ?? null]);
    }

    /**
     * @param  About  $about
     * @return list<string>
     */
    private static function marksOf(array $about): array
    {
        $number = $about['number'] !== null ? (string) preg_replace('/[^a-z0-9]+/', '', Str::lower(Str::ascii($about['number']))) : '';

        return array_values(array_filter([$about['order'] !== null ? 'o:'.$about['order'] : null, $about['appointment'] !== null ? 'a:'.$about['appointment'] : null, $number !== '' ? 'n:'.$number : null]));
    }
}
