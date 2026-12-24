<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Panel;

use App\Domain\Contacts\Http\ContactAccess;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Support\ChatAccess;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Support\Ids\PrefixedId;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * **Quién ve una cotización en el panel** (0.92.0, docs/diseno/venta-en-el-chat.md §11). La única regla: la usan la lista, la cotización y sus
 * pasos. Hace falta `ws.useLeads`. Quien ve todos los contactos las ve todas; quien no, las de las personas que puede ver, las de los chats que
 * lleva y las que hizo o mandó (a esa persona le siguen llegando sus avisos aunque el chat ya sea de otra).
 *
 * Las plantillas son de todo el equipo para usarlas; cambiarlas o borrarlas, de quien las hizo y de quien ve todos los contactos.
 */
final class QuoteAccess
{
    public static function userId(): string
    {
        return (string) Auth::id();
    }

    public static function seesAll(): bool
    {
        return Gate::allows('ws.viewAllContacts');
    }

    /**
     * Las que puede ver, sin las plantillas.
     *
     * @return Builder<SalesQuote>
     */
    public static function visible(): Builder
    {
        return self::scope(SalesQuote::query()->where('is_template', false));
    }

    public static function find(string $publicId): SalesQuote
    {
        Gate::authorize('ws.useLeads');
        $id = PrefixedId::decode(SalesQuote::ID_PREFIX, $publicId);
        $query = SalesQuote::query()->with('items');
        if (! self::seesAll()) {
            $query->where(fn (Builder $w) => $w->where('is_template', true)->orWhere(fn (Builder $x) => self::scope($x)));
        }

        return ($id !== null ? $query->find($id) : null) ?? abort(404);
    }

    /** La misma, para cambiarla. */
    public static function change(string $publicId): SalesQuote
    {
        $quote = self::find($publicId);
        abort_unless(self::owns($quote), 403, (string) __('Esta plantilla la hizo otra persona de tu equipo: úsala en una cotización o guarda la tuya.'));

        return $quote;
    }

    public static function owns(SalesQuote $quote): bool
    {
        return ! $quote->is_template || self::seesAll() || $quote->created_by === self::userId();
    }

    /**
     * @param  Builder<SalesQuote>  $query
     * @return Builder<SalesQuote>
     */
    private static function scope(Builder $query): Builder
    {
        if (self::seesAll()) {
            return $query;
        }
        $user = self::userId();
        $people = Contact::query()->select('id');
        ContactAccess::scope($people);

        return $query->where(fn (Builder $w) => $w->where('owner_id', $user)->orWhere('created_by', $user)->orWhereIn('contact_id', $people)
            ->orWhereIn('conversation_id', ChatAccess::own(Conversation::query(), $user, false)->select('id')));
    }
}
