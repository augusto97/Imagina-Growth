<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\SalesQuotes\Events\QuoteMoved;
use App\Domain\SalesQuotes\Exceptions\QuoteRefused;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Models\SalesQuoteEvent;
use App\Domain\SalesQuotes\Models\SalesQuoteItem;
use App\Domain\SalesQuotes\Support\QuoteContent;
use App\Domain\SalesQuotes\Support\QuoteEvents;
use App\Domain\SalesQuotes\Support\QuoteInput;
use App\Domain\SalesQuotes\Support\QuoteLines;
use App\Domain\SalesQuotes\Support\QuoteMoney;
use App\Domain\SalesQuotes\Support\QuoteSettings;
use App\Domain\SalesQuotes\Totals\QuoteTotals;
use App\Domain\Services\Leads\Brief\UpdateLeadBrief;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * **La única que cambia una cotización** (0.92.0, docs/diseno/venta-en-el-chat.md §2): la hace, la cambia, la manda, la abre, la acepta, la
 * rechaza, la renueva, la retira y la vence. Cada paso se guarda con la fila bloqueada, junto a su historia (`sales_quote_events`), y
 * avisa después (`QuoteMoved` para la app, `QuoteEvents` para el contrato). Nadie más escribe el estado, la versión ni los totales.
 *
 * - **El número** se pone al mandarla por primera vez: los borradores no dejan huecos.
 * - **Cambiar lo que se ofrece** después de mandarla hace otra versión; cambiar solo la fecha la renueva. Las dos vuelven a abrir una
 *   que venció o a la que dijeron que no. Aceptada o retirada, no se toca: se hace otra.
 * - **El cliente acepta la versión que está viendo.** Si ya es otra, `QuoteRefused` trae qué cambió. Pagar también es aceptar.
 * - **Repetir un paso** (dos toques, un aviso que llega dos veces) no hace nada la segunda vez.
 *
 * Corre con el espacio de trabajo activo y devuelve la cotización como quedó, con sus renglones. Lo que no se puede, `QuoteRefused`.
 */
final class QuoteDesk
{
    /** Volver a abrirla antes de esto es la misma visita. */
    public const SAME_VISIT_MINUTES = 30;

    /** No se avisa que está por vencer una que se mandó hace menos de esto. */
    public const WARN_AFTER_HOURS = 20;

    /** A qué hora del negocio se avisa que mañana se vence. */
    public const WARN_AT = 9;

    /** Lo que el negocio hace para que conteste: desde ahí se cuenta cuánto lleva sin respuesta (0.93.0, `sales_quotes.waiting_since`). */
    private const WAITS = ['sent', 'changed', 'renewed', 'reminded'];

    public function __construct(private readonly CurrentWorkspace $current, private readonly RecordAuditLog $audit) {}

    /**
     * Un borrador nuevo, o una plantilla. Va con el lead abierto de la persona si no se dice otro. Con `$clientId`, que lo manda el panel,
     * repetirlo devuelve el mismo borrador.
     *
     * @param  'inbox'|'lead'|'contact'|'ai'|'api'  $via
     */
    public function create(QuoteInput $input, ?Contact $contact, ?Conversation $chat = null, ?Lead $lead = null, string $via = 'contact', ?string $userId = null, ?string $clientId = null, bool $template = false): SalesQuote
    {
        return $this->once($clientId, function () use ($input, $contact, $chat, $lead, $via, $userId, $clientId, $template): SalesQuote {
            $quote = $this->blank($contact, $chat, $lead, $via, $userId, $clientId, $template);
            $this->write($quote, $input);
            $quote->save();
            $this->log($quote, 'created', $userId, ['via' => $via]);

            return $quote;
        });
    }

    /**
     * Otra igual, para la misma persona, para otra o como plantilla: los mismos renglones, precios y condiciones, sin número ni fecha. Cada
     * renglón recuerda cuánto valía en el catálogo cuando se le puso el precio, para señalar el que ya cambió.
     *
     * @param  'inbox'|'lead'|'contact'|'ai'|'api'  $via
     */
    public function duplicate(SalesQuote $quote, ?Contact $contact, ?Conversation $chat = null, ?Lead $lead = null, string $via = 'contact', ?string $userId = null, ?string $clientId = null, bool $template = false): SalesQuote
    {
        return $this->once($clientId, function () use ($quote, $contact, $chat, $lead, $via, $userId, $clientId, $template): SalesQuote {
            $copy = $this->blank($contact, $chat, $lead, $via, $userId, $clientId, $template);
            // Si el negocio cambió de moneda, los precios de antes no sirven: quedan por escribir.
            $same = $copy->currency === $quote->currency;
            $copy->fill($quote->only(['title', 'taxes', 'tax_rate', 'terms', 'verify']) + ['valid_days' => $quote->valid_days ?? QuoteSettings::VALID_DAYS]
                + ($same || $quote->deposit_type === 'percent' ? $quote->only(['deposit_type', 'deposit_value']) : []))->save();
            foreach ($quote->items as $item) {
                $item->replicate()->fill(['quote_id' => $copy->id] + ($same ? [] : ['price' => null, 'source_price' => null, 'discount' => null]))->save();
            }
            $copy->load('items');
            $this->total($copy);
            $copy->save();
            $this->log($copy, 'created', $userId, ['via' => $via, 'from' => $quote->publicId()]);

            return $copy;
        });
    }

    /**
     * La edita el equipo. Un borrador cambia sin dejar historia; una que el cliente ya tiene sigue teniendo que estar completa, y solo hace
     * otra versión si cambió algo de lo que ve.
     *
     * @param  int  $revision  la que se abrió para editar: si ya es otra, alguien la cambió mientras tanto
     */
    public function change(SalesQuote $quote, QuoteInput $input, int $revision, ?string $userId = null): SalesQuote
    {
        return $this->locked($quote, function (SalesQuote $q) use ($input, $revision, $userId): void {
            if ($q->locked()) {
                throw QuoteRefused::because($q->status === 'cancelled' ? 'cancelled' : 'locked');
            }
            if ($q->revision !== $revision) {
                throw QuoteRefused::because('conflict');
            }
            $before = $q->sent_at !== null ? QuoteContent::of($q) : null;
            $closed = ! $q->waiting();
            $this->write($q, $input);
            $q->revision++;
            if ($before === null) {
                $q->save();

                return;
            }
            $this->ready($q);
            $other = QuoteContent::offer($before) !== QuoteContent::offer(QuoteContent::of($q));
            $moved = $before['valid_until'] !== $q->valid_until?->toDateString();
            $q->version += $other ? 1 : 0;
            if ($other || ($moved && $closed)) {
                $this->reopen($q);
            }
            $q->save();
            if ($other || $moved) {
                $this->log($q, $other ? 'changed' : 'renewed', $userId, ['until' => $q->valid_until?->toDateString()], QuoteContent::of($q));
                if ($other) {
                    $this->audit->handle('sales_quote.changed', $q, self::facts($q), $q->workspace_id, null, $userId);
                } else {
                    $this->audit->handle('sales_quote.renewed', $q, self::facts($q), $q->workspace_id, null, $userId);
                }
            }
        });
    }

    /**
     * La van a mandar, o copiaron su enlace. La primera vez le pone número y fecha, y guarda lo que ve el cliente. Se llama antes de encolar
     * el mensaje y en la misma transacción, para que nunca salga un enlace que no abre. Repetirlo, por otro canal, solo queda en la historia.
     *
     * @param  string  $channel  por dónde: el canal del chat, `email` o `link`
     */
    public function sent(SalesQuote $quote, string $channel, ?string $userId = null): SalesQuote
    {
        return $this->locked($quote, function (SalesQuote $q) use ($channel, $userId): void {
            if (in_array($q->state(), ['cancelled', 'expired'], true)) {
                throw QuoteRefused::because($q->state() === 'cancelled' ? 'cancelled' : 'expired');
            }
            if ($q->sent_at !== null) {
                $this->log($q, 'sent', $userId, ['channel' => $channel], tell: false);

                return;
            }
            $this->ready($q);
            $this->until($q, $q->valid_until?->toDateString() ?? $this->today()->addDays($q->valid_days ?? QuoteSettings::VALID_DAYS)->toDateString());
            $q->number = $this->number();
            $q->forceFill(['status' => 'sent', 'sent_at' => now(), 'owner_id' => $q->owner_id ?? $userId ?? $q->created_by])->save();
            $this->log($q, 'sent', $userId, ['channel' => $channel], QuoteContent::of($q));
            $this->audit->handle('sales_quote.sent', $q, self::facts($q), $q->workspace_id, null, $userId);
            QuoteEvents::sent($this->current->get(), $q);
        });
    }

    /**
     * La persona la abrió. Lo llama solo su página y solo cuando quien abre es una persona: ni la vista previa que arma un chat, ni un robot,
     * ni alguien del equipo (docs/diseno/venta-en-el-chat.md §2.4).
     */
    public function opened(SalesQuote $quote): SalesQuote
    {
        return $this->locked($quote, function (SalesQuote $q): void {
            if ($q->sent_at === null || $q->status === 'cancelled') {
                return;
            }
            [$open, $new, $last] = [$q->waiting(), $q->waiting() && $q->status === 'sent', $q->last_viewed_at];
            $q->last_viewed_at = now();
            if (! $new && $last !== null && $last->gt(now()->subMinutes(self::SAME_VISIT_MINUTES))) {
                $q->save();

                return;
            }
            $first = $q->first_viewed_at === null;
            $q->first_viewed_at ??= now();
            $q->views++;
            if ($new) {
                $q->status = 'viewed';
            }
            $q->save();
            $this->log($q, 'viewed', tell: $open && ($new || $last === null || ! $this->local($last)->isSameDay($this->local(now()))));
            if ($open) {
                QuoteEvents::viewed($this->current->get(), $q, $first);
            }
        });
    }

    /**
     * La aceptaron. Queda la copia de lo que aceptó, con lo que marcó de los opcionales, su nombre, su firma y la huella de todo. Una que
     * venció la puede aceptar el equipo o un pago, no el cliente. También la que había dicho que no.
     */
    public function accept(SalesQuote $quote, QuoteAcceptance $by): SalesQuote
    {
        return $this->locked($quote, function (SalesQuote $q) use ($by): void {
            if ($q->status === 'accepted') {
                return;
            }
            $state = $q->state();
            if ($by->by === 'contact' && $q->lapsed() && $q->sent_at !== null && $state !== 'cancelled') {
                $state = 'expired'; // la que rechazó tampoco se acepta después de su día
            }
            if ($state === 'draft' || $state === 'cancelled' || ($state === 'expired' && $by->by === 'contact')) {
                throw QuoteRefused::because($state);
            }
            if ($by->version !== null && $by->version !== $q->version) {
                $seen = QuoteContent::atVersion($q, $by->version);
                throw QuoteRefused::because('changed', $seen !== null ? QuoteContent::changes($seen, QuoteContent::of($q)) : []);
            }
            if (($chosen = $by->chosen) !== null) {
                $q->items->where('optional', true)->each(fn (SalesQuoteItem $i): bool => $i->fill(['chosen' => in_array($i->publicId(), $chosen, true)])->save() || true);
            }
            if (! $q->items->contains(fn (SalesQuoteItem $i): bool => $i->line()->counts())) {
                throw QuoteRefused::because('empty');
            }
            // De último: el código se le pide cuando lo demás ya está bien.
            if ($by->by === 'contact' && $q->verify && $by->verified === null) {
                throw QuoteRefused::because('no_code');
            }
            $this->total($q);
            $at = now()->startOfSecond();
            $content = QuoteContent::of($q) + ['accepted_at' => $at->toIso8601ZuluString(), 'accepted_by' => $by->by, 'accepted_name' => $by->name,
                'signature' => $by->signature !== null ? hash('sha256', $by->signature) : null];
            $q->forceFill([
                'status' => 'accepted', 'accepted_at' => $at, 'accepted_by' => $by->by, 'accepted_version' => $q->version, 'accepted_name' => $by->name,
                'signature_kind' => $by->signatureKind, 'signature' => $by->signature, 'accepted_hash' => QuoteContent::hash($content),
                'declined_at' => null, 'decline_reason' => null, 'decline_note' => null, 'revision' => $q->revision + 1,
            ])->save();
            $this->log($q, 'accepted', $by->userId, array_filter(['by' => $by->by, 'signature' => $by->signatureKind, 'verified' => $by->verified]), $content);
            QuoteEvents::accepted($this->current->get(), $q);
            if ($by->by === 'staff') {
                $this->audit->handle('sales_quote.accepted_by_team', $q, self::facts($q), $q->workspace_id, null, $by->userId);
            }
        });
    }

    /**
     * Dijo que no. Repetirlo solo completa el motivo que faltaba.
     *
     * @param  'contact'|'staff'  $by
     * @param  string|null  $reason  la clave de un motivo de la lista del negocio
     */
    public function decline(SalesQuote $quote, string $by, ?string $reason = null, ?string $note = null, ?string $userId = null): SalesQuote
    {
        $reason = $reason !== null && preg_match('/^[a-z0-9_]{1,40}$/', $reason) === 1 ? $reason : null;
        $note = $note !== null && trim($note) !== '' ? mb_substr(trim($note), 0, 500) : null;

        return $this->locked($quote, function (SalesQuote $q) use ($by, $reason, $note, $userId): void {
            if ($q->status === 'declined') {
                $q->forceFill(['decline_reason' => $q->decline_reason ?? $reason, 'decline_note' => $q->decline_note ?? $note])->save();

                return;
            }
            if (in_array($q->status, ['draft', 'accepted', 'cancelled'], true)) {
                throw QuoteRefused::because(match ($q->status) {
                    'draft' => 'draft', 'accepted' => 'locked', default => 'cancelled'
                });
            }
            $q->forceFill(['status' => 'declined', 'declined_at' => now(), 'decline_reason' => $reason, 'decline_note' => $note])->save();
            $this->log($q, 'declined', $userId, array_filter(['by' => $by, 'reason' => $reason]));
            if ($by === 'staff') {
                $this->audit->handle('sales_quote.declined_by_team', $q, self::facts($q), $q->workspace_id, null, $userId);
            }
            QuoteEvents::declined($this->current->get(), $q, $by);
        });
    }

    /** Vale hasta otro día, con lo mismo adentro. La que venció o a la que dijeron que no queda abierta otra vez. */
    public function renew(SalesQuote $quote, string $until, ?string $userId = null): SalesQuote
    {
        return $this->locked($quote, function (SalesQuote $q) use ($until, $userId): void {
            if ($q->sent_at === null || $q->locked()) {
                throw QuoteRefused::because($q->sent_at === null ? 'draft' : ($q->status === 'cancelled' ? 'cancelled' : 'locked'));
            }
            $closed = ! $q->waiting();
            if (! $closed && $q->valid_until?->toDateString() === $until) {
                return;
            }
            $this->until($q, $until);
            if ($closed) {
                $this->reopen($q);
            }
            $q->revision++;
            $q->save();
            $this->log($q, 'renewed', $userId, ['until' => $until], QuoteContent::of($q));
            $this->audit->handle('sales_quote.renewed', $q, self::facts($q), $q->workspace_id, null, $userId);
        });
    }

    /** La retira el negocio: su enlace dice que ya no está. Una aceptada, solo si nadie ha pagado nada. */
    public function cancel(SalesQuote $quote, ?string $userId = null): SalesQuote
    {
        return $this->locked($quote, function (SalesQuote $q) use ($userId): void {
            if ($q->status === 'cancelled') {
                return;
            }
            if ($q->sent_at === null) {
                throw QuoteRefused::because('draft');
            }
            if (BigDecimal::of(QuoteMoney::paid($q))->isPositive()) {
                throw QuoteRefused::because('paid');
            }
            $q->forceFill(['status' => 'cancelled', 'revision' => $q->revision + 1])->save();
            $this->log($q, 'cancelled', $userId);
            $this->audit->handle('sales_quote.cancelled', $q, self::facts($q), $q->workspace_id, null, $userId);
        });
    }

    /** Borra un borrador o una plantilla. Una que se mandó se retira, no se borra. */
    public function delete(SalesQuote $quote, ?string $userId = null): void
    {
        $this->locked($quote, function (SalesQuote $q) use ($userId): void {
            if ($q->sent_at !== null) {
                throw QuoteRefused::because('locked');
            }
            SalesQuoteEvent::query()->where('quote_id', $q->id)->delete();
            $q->items()->delete();
            $q->delete();
            if ($q->is_template) {
                $this->audit->handle('sales_quote.template_deleted', $q, ['title' => $q->title], $q->workspace_id, null, $userId);
            }
        });
    }

    /** El equipo se la recordó. */
    public function reminded(SalesQuote $quote, string $channel, ?string $userId = null): SalesQuote
    {
        return $this->locked($quote, function (SalesQuote $q) use ($channel, $userId): void {
            if (! $q->waiting()) {
                throw QuoteRefused::because($q->state() === 'expired' ? 'expired' : 'locked');
            }
            $q->forceFill(['reminded_at' => now()])->save();
            $this->log($q, 'reminded', $userId, ['channel' => $channel], tell: false);
        });
    }

    /**
     * El cliente tocó algo de su página que el equipo tiene que saber.
     *
     * @param  'question'|'renew'  $what  tiene una pregunta, o quiere que se la actualicen
     */
    public function asked(SalesQuote $quote, string $what): SalesQuote
    {
        return $this->locked($quote, function (SalesQuote $q) use ($what): void {
            if ($q->sent_at === null || $q->status === 'cancelled') {
                throw QuoteRefused::because($q->sent_at === null ? 'draft' : 'cancelled');
            }
            // Tocarlo varias veces el mismo día es la misma pregunta.
            $again = SalesQuoteEvent::query()->where('quote_id', $q->id)->where('kind', 'asked')->where('version', $q->version)->where('data->what', $what)
                ->where('created_at', '>=', $this->local(now())->startOfDay()->utc())->exists();
            if (! $again) {
                $this->log($q, 'asked', data: ['what' => $what]);
            }
        });
    }

    /** Pasó su día sin respuesta. Lo llama `igr:sales-quotes:tick`; si alguien la contestó o la renovó mientras tanto, no hace nada. */
    public function expire(SalesQuote $quote): SalesQuote
    {
        return $this->locked($quote, function (SalesQuote $q): void {
            if (in_array($q->status, SalesQuote::WAITING, true) && $q->lapsed()) {
                $q->forceFill(['status' => 'expired'])->save();
                $this->log($q, 'expired');
            }
        });
    }

    /** El día antes de vencerse, a las 9 de la mañana del negocio, si no ha contestado. Una vez por fecha. */
    public function warn(SalesQuote $quote): SalesQuote
    {
        return $this->locked($quote, function (SalesQuote $q): void {
            if ($this->warnable($q)) {
                $q->forceFill(['warned_at' => now()])->save();
                $this->move($q, 'expiring');
            }
        });
    }

    private function warnable(SalesQuote $q): bool
    {
        return $q->waiting() && $q->warned_at === null && $q->expires_at !== null && $q->sent_at?->lte(now()->subHours(self::WARN_AFTER_HOURS)) === true
            && $this->local($q->expires_at)->subDay()->setTime(self::WARN_AT, 0)->lte(now());
    }

    private function blank(?Contact $contact, ?Conversation $chat, ?Lead $lead, string $via, ?string $userId, ?string $clientId, bool $template): SalesQuote
    {
        $ws = $this->current->get();
        if ($template) {
            [$contact, $chat, $lead] = [null, null, null];
        }

        return new SalesQuote(['workspace_id' => $ws->id, 'is_template' => $template, 'contact_id' => $contact?->id, 'conversation_id' => $chat?->id,
            'lead_id' => ($lead ?? ($contact !== null ? UpdateLeadBrief::openLead($contact->id) : null))?->id, 'created_by' => $userId, 'created_via' => $via,
            'currency' => strtoupper($ws->currency ?: 'COP'), 'client_id' => $clientId !== '' ? $clientId : null]);
    }

    /** Pone lo que se escribió y suma. No guarda la cabecera otra vez: lo hace quien llama. */
    private function write(SalesQuote $q, QuoteInput $input): void
    {
        $q->fill(['title' => $input->title, 'taxes' => $input->taxes, 'tax_rate' => $input->taxRate, 'deposit_type' => $input->depositType, 'deposit_value' => $input->deposit,
            'terms' => $input->terms, 'verify' => $input->verify]);
        if ($q->sent_at === null) {
            $q->fill(['valid_until' => $input->validUntil, 'valid_days' => $input->validUntil === null ? ($input->validDays ?? QuoteSettings::VALID_DAYS) : null]);
        } elseif ($input->validUntil !== null || $input->validDays !== null) {
            $until = $input->validUntil ?? $this->today()->addDays((int) $input->validDays)->toDateString();
            if ($until !== $q->valid_until?->toDateString()) {
                $this->until($q, $until);
            }
        }
        $q->save();
        QuoteLines::save($q, $input->lines);
        $this->total($q);
    }

    /** La copia de los totales: siempre de `QuoteTotals`. */
    private function total(SalesQuote $q): void
    {
        $t = QuoteContent::totals($q);
        foreach ([$t->subtotal, $t->saved, $t->total] as $value) {
            if (BigDecimal::of($value)->isGreaterThan(QuoteTotals::MAX_TOTAL)) {
                throw QuoteRefused::because('too_big');
            }
        }
        $q->forceFill(['subtotal' => $t->subtotal, 'saved' => $t->saved, 'tax' => $t->tax, 'total' => $t->total, 'deposit' => $t->deposit]);
    }

    /** Lista para que la vea el cliente: para alguien, con renglones, todos con precio, y con una fecha que no ha pasado. */
    private function ready(SalesQuote $q): void
    {
        $reason = match (true) {
            $q->is_template, $q->contact_id === null => 'nobody',
            $q->items->isEmpty() => 'empty',
            QuoteContent::totals($q)->missing > 0 => 'missing_price',
            $q->sent_at !== null && $q->lapsed() => 'date',
            default => null,
        };
        if ($reason !== null) {
            throw QuoteRefused::because($reason);
        }
    }

    /** Vale hasta el final de ese día, en la hora del negocio. */
    private function until(SalesQuote $q, string $date): void
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, $this->timezone());
        if (! $day instanceof CarbonImmutable || $day->lt($this->today()) || $day->gt($this->today()->addDays(QuoteInput::MAX_VALID_DAYS))) {
            throw QuoteRefused::because('date');
        }
        // Con otra fecha se vuelve a avisar antes de que se venza.
        $q->forceFill(['valid_until' => $day->toDateString(), 'expires_at' => $day->endOfDay()->startOfSecond()->utc(), 'warned_at' => null]);
    }

    /** Otra vez a la espera de que conteste: al abrirla, el equipo se entera. */
    private function reopen(SalesQuote $q): void
    {
        $q->forceFill(['status' => 'sent', 'declined_at' => null, 'decline_reason' => null, 'decline_note' => null]);
    }

    /** El que sigue en el negocio. Con la fila bloqueada: si dos personas mandan al tiempo, la segunda espera. */
    private function number(): int
    {
        $last = SalesQuote::query()->whereNotNull('number')->orderByDesc('number')->lockForUpdate()->value('number');

        return max(QuoteSettings::for($this->current->get())['first_number'], (int) $last + 1);
    }

    /** @return array{number: int|null, total: string, currency: string} lo que dice la auditoría: cuál y de cuánto */
    private static function facts(SalesQuote $q): array
    {
        return ['number' => $q->number, 'total' => $q->total, 'currency' => $q->currency];
    }

    /**
     * @param  array<string, mixed>  $data  sin datos personales
     * @param  array<string, mixed>|null  $snapshot
     */
    private function log(SalesQuote $q, string $kind, ?string $userId = null, array $data = [], ?array $snapshot = null, bool $tell = true): void
    {
        if ($kind === 'asked' || in_array($kind, self::WAITS, true)) {
            $q->forceFill(['waiting_since' => $kind === 'asked' ? null : now()])->save();
        }
        SalesQuoteEvent::query()->create(['workspace_id' => $q->workspace_id, 'quote_id' => $q->id, 'kind' => $kind, 'version' => $q->version, 'user_id' => $userId,
            'data' => $data !== [] ? $data : null, 'snapshot' => $snapshot]);
        $this->move($q, $kind, $tell, $userId);
    }

    /** Avisa cuando ya quedó guardado: si un oyente falla, la cotización sigue como quedó. */
    private function move(SalesQuote $q, string $kind, bool $tell = true, ?string $userId = null): void
    {
        [$workspace, $id, $version] = [$q->workspace_id, $q->id, $q->version];
        DB::afterCommit(fn () => rescue(fn () => QuoteMoved::dispatch($workspace, $id, $kind, $version, $tell, $userId)));
    }

    /** @param Closure(): SalesQuote $make */
    private function once(?string $clientId, Closure $make): SalesQuote
    {
        try {
            return $this->made($clientId) ?? DB::transaction($make, 3);
        } catch (UniqueConstraintViolationException $e) {
            return $this->made($clientId) ?? throw $e; // dos toques al tiempo: el que llegó primero
        }
    }

    /** @phpstan-impure la pudo crear otra petición mientras tanto */
    private function made(?string $clientId): ?SalesQuote
    {
        return $clientId !== null && $clientId !== '' ? SalesQuote::query()->where('client_id', $clientId)->with('items')->first() : null;
    }

    /** @param Closure(SalesQuote): void $do */
    private function locked(SalesQuote $quote, Closure $do): SalesQuote
    {
        return retry(3, fn (): SalesQuote => DB::transaction(function () use ($quote, $do): SalesQuote {
            $row = SalesQuote::query()->with('items')->lockForUpdate()->findOrFail($quote->id);
            $do($row);

            return $row;
        }, 3), 50, fn (Throwable $e): bool => $e instanceof UniqueConstraintViolationException);
    }

    private function today(): CarbonImmutable
    {
        return $this->local(now())->startOfDay();
    }

    private function local(CarbonInterface $at): CarbonImmutable
    {
        return CarbonImmutable::instance($at)->setTimezone($this->timezone());
    }

    private function timezone(): string
    {
        return self::timezoneOf($this->current->get());
    }

    public static function timezoneOf(Workspace $ws): string
    {
        return $ws->timezone ?: 'America/Bogota';
    }
}
