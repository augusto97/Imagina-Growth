<?php

declare(strict_types=1);

namespace App\Domain\Onsite\Queries;

use App\Analytics\Ch;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Onsite\Actions\ConfirmDoubleOptIn;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Support\PublicWidgetConfig;
use App\Domain\Onsite\Support\WidgetCoupons;
use App\Domain\Onsite\Support\WidgetSchema;
use App\Domain\Segments\Models\Segment;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Ids\PrefixedId;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * `visitor.json` (api-connector.md §8.3): lo que el navegador necesita para evaluar la
 * segmentación de los widgets que dependen de la persona, sin datos personales:
 * conocido, recurrente, suscrito por canal, país (de la petición, sin guardarlo) y
 * los segmentos que usa algún widget activo. Debe correr dentro del contexto del
 * espacio de trabajo.
 */
final class VisitorProfile
{
    /**
     * La ciudad (0.55.0, regla por ciudad) solo va si algún widget activo usa ciudades: la del contacto conocido o, si no,
     * la de la petición (`CF-IPCity`), en minúsculas y sin tildes como la compara el navegador; nunca se guarda.
     *
     * @param  Collection<int, OnsiteWidget>  $live  widgets activos del sitio
     *                                               Si la persona ya compró (0.78.0) solo va si algún widget activo da un cupón de primera compra.
     * @return array{known: bool, returning: bool, subscribed: array{email: bool, whatsapp: bool}, country: string|null, segments: list<string>, buyer?: bool, city?: string|null}
     */
    public function for(Workspace $workspace, ?string $anonymousId, ?string $requestCountry, Collection $live, ?string $requestCity = null): array
    {
        $contact = self::contact($anonymousId);
        $left = $contact === null && $anonymousId !== null && $anonymousId !== '' ? self::left($workspace->id, $anonymousId) : null;
        $subscribed = ['email' => $left['email'] ?? false, 'whatsapp' => $left['whatsapp'] ?? false];
        $segments = [];
        if ($contact !== null) {
            $granted = DB::table('contact_consents')->where('workspace_id', $workspace->id)->where('contact_id', $contact->id)
                ->where('purpose', 'marketing')->where('status', 'granted')->pluck('channel')->all();
            $subscribed = ['email' => in_array('email', $granted, true), 'whatsapp' => in_array('whatsapp', $granted, true)];

            $used = $live->flatMap(fn (OnsiteWidget $w) => (array) ($w->targeting['segments'] ?? []))->unique()
                ->map(fn ($id) => PrefixedId::decode(Segment::ID_PREFIX, is_string($id) ? $id : null))->filter()->values()->all();
            if ($used !== []) {
                $segments = DB::table('segment_memberships')->where('workspace_id', $workspace->id)->where('contact_id', $contact->id)
                    ->whereIn('segment_id', $used)->pluck('segment_id')->map(fn ($id) => PrefixedId::encode(Segment::ID_PREFIX, (string) $id))->all();
                $segments = array_values($segments);
            }
        }

        $out = [
            'known' => $contact !== null || $left !== null,
            'returning' => ($left !== null && $left['at'] < now()->subMinutes(30)->getTimestamp()) || $this->returning($workspace, $contact, $anonymousId),
            'subscribed' => $subscribed,
            'country' => $requestCountry ?? (is_string($contact?->getAttribute('country')) ? $contact->getAttribute('country') : null),
            'segments' => $segments,
        ];
        if ($live->contains(fn (OnsiteWidget $w) => PublicWidgetConfig::hidesFromBuyers($w))) {
            $out['buyer'] = $contact !== null && WidgetCoupons::hasBought($contact);
        }
        if ($live->contains(fn (OnsiteWidget $w) => (array) ($w->targeting['cities'] ?? []) !== [])) {
            $known = $contact?->getAttribute('city');
            $city = is_string($known) && trim($known) !== '' ? $known : $requestCity;
            $out['city'] = $city !== null && trim($city) !== '' ? WidgetSchema::city($city) : null;
        }

        return $out;
    }

    /**
     * La persona a la que ese navegador ya estaba unido: **la** regla de quién está reconocido en el sitio. La usa también
     * `SubmitWidget` antes de decir algo de ella (0.78.0): escribir el correo de otro en un formulario no reconoce a nadie.
     */
    public static function contact(?string $anonymousId): ?Contact
    {
        if ($anonymousId === null || $anonymousId === '') {
            return null;
        }
        $id = ContactIdentity::query()->where('type', 'anonymous_id')->where('value', $anonymousId)->value('contact_id');

        return is_string($id) ? ConfirmDoubleOptIn::canonical($id) : null;
    }

    /**
     * Un navegador sin dueño que escribió los datos de alguien que ya era contacto no queda unido a esa persona. Se recuerda
     * lo que él mismo marcó para responderle como a alguien nuevo (0.78.0): si `known` siguiera en `false`, `visitor.json`
     * delataría que ese correo o ese WhatsApp ya estaba en la tienda.
     */
    public static function remember(string $workspaceId, string $anonymousId, bool $email, bool $whatsapp): void
    {
        $before = self::left($workspaceId, $anonymousId);
        Cache::put(self::leftKey($workspaceId, $anonymousId), [
            'at' => $before['at'] ?? now()->getTimestamp(),
            'email' => $email || ($before['email'] ?? false),
            'whatsapp' => $whatsapp || ($before['whatsapp'] ?? false),
        ], now()->addDays(90));
    }

    /** @return array{at: int, email: bool, whatsapp: bool}|null */
    private static function left(string $workspaceId, string $anonymousId): ?array
    {
        $left = Cache::get(self::leftKey($workspaceId, $anonymousId));

        return is_array($left) ? ['at' => (int) ($left['at'] ?? 0), 'email' => (bool) ($left['email'] ?? false), 'whatsapp' => (bool) ($left['whatsapp'] ?? false)] : null;
    }

    private static function leftKey(string $workspaceId, string $anonymousId): string
    {
        return 'igr-onsite:left:'.$workspaceId.':'.sha1($anonymousId);
    }

    /** Recurrente: ya tenía una sesión anterior (más de 30 min) o ya compró. */
    private function returning(Workspace $workspace, ?Contact $contact, ?string $anonymousId): bool
    {
        if ($contact !== null && ((int) $contact->getAttribute('orders_count') > 0
            || ($contact->first_seen_at !== null && $contact->first_seen_at->lessThan(now()->subMinutes(30))))) {
            return true;
        }
        if ($anonymousId === null || $anonymousId === '') {
            return false;
        }

        return (bool) Cache::remember('igr-onsite:returning:'.$workspace->id.':'.sha1($anonymousId), 600, function () use ($workspace, $anonymousId): bool {
            try {
                return (int) Ch::forWorkspace($workspace)->value(
                    'SELECT count() FROM sessions WHERE workspace_id = {workspace_id:UInt32} AND anonymous_id = {aid:String}
                       AND started_at > now() - INTERVAL 180 DAY AND started_at < now() - INTERVAL 30 MINUTE',
                    ['aid' => $anonymousId],
                ) > 0;
            } catch (Throwable) {
                return false;
            }
        });
    }
}
