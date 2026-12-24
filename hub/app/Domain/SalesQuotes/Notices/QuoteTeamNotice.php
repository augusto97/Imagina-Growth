<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Notices;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Support\ContactRelationship;
use App\Domain\Inbox\Support\ChatPreview;
use App\Domain\Inbox\Support\InboxAlerts;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Payments\Exceptions\LinkNotCreated;
use App\Domain\Payments\Models\PaymentAccount;
use App\Domain\Payments\Models\PaymentLink;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Models\SalesQuoteEvent;
use App\Domain\SalesQuotes\Page\QuoteTexts;
use App\Domain\SalesQuotes\QuoteDesk;
use App\Domain\SalesQuotes\Support\DeclineReasons;
use App\Domain\SalesQuotes\Support\QuoteMoney;
use App\Domain\SalesQuotes\Support\QuotePath;
use App\Domain\Workspaces\Models\User;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\TeamMembership;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Lo que se le avisa al equipo de una cotización (0.92.0, docs/diseno/venta-en-el-chat.md §2.4): la abrió, la aceptó, dijo que no, pide que la
 * actualicen, se vence mañana, o pagó una que ya no estaba en pie. El pago lo avisa `SettlePaymentLink`.
 *
 * **A quién:** a quien la mandó y a quien hoy atiende ese chat, si es otra persona; si ninguno sigue en el equipo, a quien vería un chat sin
 * dueño. Por donde cada uno recibe los avisos de sus chats. **A dónde lleva:** al chat, si lo puede abrir; si no, o si no salió de un chat, a
 * la cotización.
 */
final class QuoteTeamNotice
{
    /** @param string|null $userId quien lo hizo desde el panel: no se le avisa lo que acaba de hacer */
    public static function moved(Workspace $ws, SalesQuote $q, string $kind, ?string $userId = null): void
    {
        $tz = QuoteDesk::timezoneOf($ws);
        $what = self::what($q);
        $by = $userId !== null ? User::query()->whereKey($userId)->value('name') : null;
        $noted = is_string($by) ? (string) __('Lo anotó :name.', ['name' => $by]) : null;
        $day = CarbonImmutable::now($tz)->toDateString();
        match ($kind) {
            'viewed' => self::send($ws, $q, 'quote.viewed', $q->views > 1 ? __(':name volvió a abrir tu cotización') : __(':name abrió tu cotización'), $q->views > 1 ? __(':name volvió a abrir la :quote') : __(':name abrió la :quote'),
                $what.' '.__('Es buen momento para escribirle.'), 'viewed:'.$q->version.':'.$day, $userId),
            'accepted' => $q->accepted_by === 'payment' ? null // el aviso del pago ya lo dice
                : self::send($ws, $q, 'quote.accepted', __(':name aceptó tu cotización'), __(':name aceptó la :quote'), implode(' ', array_filter([$noted, $what, self::next($q)])), 'accepted', $userId),
            'declined' => self::send($ws, $q, 'quote.declined', __(':name dijo que no por ahora'), __(':name dijo que no a la :quote'),
                implode(' ', array_filter([$noted, self::why($q), $what])), 'declined:'.$q->version, $userId),
            'expiring' => self::send($ws, $q, 'quote.expiring', __('Mañana se vence tu cotización para :name'), __('Mañana se vence la :quote, de :name'),
                $what.' '.($q->first_viewed_at !== null ? __('La abrió y todavía no contesta.') : __('Todavía no la ha abierto.')), 'expiring:'.$q->expires_at?->toDateString(), $userId),
            'renew' => self::send($ws, $q, 'quote.renew', __(':name pide que actualices tu cotización'), __(':name pide que actualicen la :quote'),
                $what.' '.($q->expires_at !== null ? __('Se venció el :day. Ponle otra fecha: el enlace que ya tiene le sigue sirviendo.', ['day' => QuoteTexts::day($q->expires_at, $tz)]) : ''), 'renew:'.$q->version.':'.$day, $userId),
            'paid_anyway' => self::send($ws, $q, 'quote.paid_anyway', $paid = __(':name pagó y tu cotización no quedó aceptada'), $paid,
                self::paidAnyway($q), 'paid_anyway:'.QuoteMoney::paid($q), $userId),
            default => null,
        };
    }

    /**
     * La persona tocó «Pagar» y la pasarela no abrió. A quien puede arreglar la cuenta, por qué; a quien vende, que esa persona quería pagar.
     */
    public static function linkFailed(Workspace $ws, SalesQuote $q, Throwable $e): void
    {
        [$reason, $provider, $detail] = $e instanceof LinkNotCreated ? [$e->reason, $e->provider, $e->detail] : ['other', '', ''];
        $why = match ($reason) {
            'invalid_keys' => __(':provider ya no acepta las llaves de tu cuenta. Vuelve a conectarla en Conexiones → Cobros.', ['provider' => $provider]),
            'unreachable' => __(':provider no respondió. Inténtalo en unos minutos; si sigue igual, revisa tu cuenta en Conexiones → Cobros.', ['provider' => $provider]),
            'other' => $e->getMessage(),
            default => __(':provider no aceptó el cobro (respondió «:detail»). Revisa el valor de la cotización y tu cuenta en Conexiones → Cobros.', ['provider' => $provider, 'detail' => $detail]),
        };
        DeliverTeamNotice::for($ws, new TeamNotice(kind: 'connection.alert', group: 'connections', title: __('Un cliente quiso pagar su cotización y no se pudo'), body: $why, path: 'conexiones',
            dedupe: 'quote-link:'.($reason === 'rejected' ? $q->id : $ws->id).':'.$reason));
        self::send($ws, $q, 'quote.pay_failed', __(':name quiso pagar tu cotización y no pudo'), __(':name quiso pagar la :quote y no pudo'),
            __('La pasarela no abrió el pago. Escríbele y acuerden otra forma mientras se arregla.'), 'pay_failed:'.CarbonImmutable::now()->toDateString());
    }

    /** La persona firmó y el código que le pide el negocio no salió por ningún lado: la venta está a un paso. */
    public static function noCode(Workspace $ws, SalesQuote $q): void
    {
        self::send($ws, $q, 'quote.no_code', __(':name quiso aceptar tu cotización y no pudo'), __(':name quiso aceptar la :quote y no pudo'),
            __('No salió el código que le pides para aceptar. Escríbele y, si está de acuerdo, anota tú que la aceptó.'), 'no_code:'.CarbonImmutable::now()->toDateString());
    }

    /**
     * Quien la mandó y quien atiende hoy el chat.
     *
     * @return list<string>
     */
    public static function people(Workspace $ws, SalesQuote $q, ?Conversation $chat): array
    {
        $people = array_values(array_unique(array_filter([$q->owner_id ?? $q->created_by, $chat?->assignee_id], fn (?string $id): bool => $id !== null && TeamMembership::has($ws->id, $id))));

        return $people !== [] ? $people : InboxAlerts::targets($ws, null, $chat?->team_id);
    }

    /** @param string $title para quien la mandó; `$others`, para quien atiende el chat y no fue quien la mandó */
    private static function send(Workspace $ws, SalesQuote $q, string $kind, string $title, string $others, string $body, string $dedupe, ?string $actor = null): void
    {
        $contact = $q->contact_id !== null ? Contact::query()->find($q->contact_id) : null;
        if ($contact !== null && ! ContactRelationship::alerts($contact->relationship)) {
            return;
        }
        $chat = $q->conversation_id !== null ? Conversation::query()->find($q->conversation_id) : null;
        $name = $chat !== null && $chat->contact_id === $q->contact_id ? ChatPreview::name($chat) : ($contact?->displayName() ?: (string) __('Tu cliente'));
        $vars = ['name' => $name, 'quote' => mb_strtolower(QuoteTexts::numbered($q))];
        foreach (self::people($ws, $q, $chat) as $person) {
            $opens = $chat !== null && InboxAlerts::canSee($ws, $chat, $person);
            DeliverTeamNotice::for($ws, new TeamNotice(
                kind: $kind, group: 'conversations', title: strtr($person === $q->owner_id ? $title : $others, [':name' => $vars['name'], ':quote' => $vars['quote']]), body: trim($body) !== '' ? trim($body) : null,
                path: $opens ? 'bandeja/'.$chat->publicId() : QuotePath::panel($q), dedupe: 'sqt:'.$q->id.':'.$dedupe,
                // Lo último de la misma cotización reemplaza lo anterior en el celular.
                subjectType: 'sales_quote', subjectId: $q->id, userIds: [$person], excludeUserId: $actor, contactId: $q->contact_id,
                pushActions: $opens ? [['action' => 'reply', 'title' => (string) __('Escribirle')]] : [],
            ));
        }
    }

    /** «Pintar la casa, $1.200.000.» */
    private static function what(SalesQuote $q): string
    {
        return QuoteTexts::name($q).', '.QuoteTexts::money($q->total, $q->currency).'.';
    }

    private static function why(SalesQuote $q): ?string
    {
        $label = DeclineReasons::forClient()[(string) $q->decline_reason] ?? null;

        return $label !== null ? '«'.$label.'».' : null;
    }

    /** Aceptada y sin pagar: qué sigue. */
    private static function next(SalesQuote $q): string
    {
        $money = QuoteMoney::of($q);
        $online = PaymentAccount::preferred() !== null;

        return (string) match (true) {
            $money->kind === null => __('Escríbele para acordar lo que sigue.'),
            ! $online => __('Escríbele para acordar cómo paga.'),
            $money->kind === 'deposit' => __('Ya puede pagar el anticipo de :amount en la misma página; te avisamos cuando entre.', ['amount' => QuoteTexts::money($money->next, $q->currency)]),
            default => __('Ya la puede pagar en la misma página; te avisamos cuando entre.'),
        };
    }

    private static function paidAnyway(SalesQuote $q): string
    {
        $link = PaymentLink::query()->where('sales_quote_id', $q->id)->where('status', 'paid')->whereNotNull('counts_in')->orderByDesc('paid_at')->orderByDesc('id')->first();
        $paid = $link !== null ? (string) __('Entraron :amount por la :quote.', ['amount' => QuoteTexts::money((string) $link->paid_amount, $link->currency), 'quote' => mb_strtolower(QuoteTexts::numbered($q))]).' ' : '';

        return $paid.match (true) {
            $q->status === 'cancelled' => __('La habías retirado: escríbele y dile si sigue en pie o le devuelves el pago.'),
            $q->waiting() => __('La cambiaste mientras pagaba: escríbele para que mire cómo quedó y la acepte.'),
            default => __('Escríbele y acuerden cómo sigue.'),
        };
    }

    /** Lo último que pidió el cliente desde la página: `question` o `renew`. */
    public static function asked(SalesQuote $q): ?string
    {
        $last = SalesQuoteEvent::query()->where('quote_id', $q->id)->where('kind', 'asked')->orderByDesc('id')->first();

        return is_string($last?->data['what'] ?? null) ? $last->data['what'] : null;
    }
}
