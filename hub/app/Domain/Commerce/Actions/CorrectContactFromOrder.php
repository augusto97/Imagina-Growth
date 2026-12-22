<?php

declare(strict_types=1);

namespace App\Domain\Commerce\Actions;

use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Actions\ChangeContactAddress;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Phone\Phone;
use App\Support\Pii\BlindIndex;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * La tienda corrige en WooCommerce el teléfono o el correo de un pedido mal escrito (0.78.0): el dato de la persona también
 * se corrige, para que los avisos de ese pedido lleguen a donde es. Solo si ese dato salió de este pedido: es su único
 * pedido y nunca ha escrito por el chat. En cualquier otro caso el dato nuevo queda como una identidad más (el resolver) y
 * se cambia desde el perfil. Va antes de buscar a la persona: con el teléfono ya corregido la encuentra, en vez de crear otra.
 */
final class CorrectContactFromOrder
{
    public function __construct(private readonly ChangeContactAddress $change) {}

    /** @param  array<string, mixed>  $envelope */
    public function handle(Workspace $workspace, Site $site, array $envelope): void
    {
        $props = is_array($envelope['properties'] ?? null) ? $envelope['properties'] : [];
        $billing = $props['order']['billing'] ?? null;
        if (($envelope['event'] ?? '') !== 'order.updated' || ($props['reason'] ?? null) !== 'edited' || ! is_array($billing)) {
            return;
        }
        $order = Order::query()->where('site_id', $site->id)->where('external_id', (string) ($props['order']['order_id'] ?? ''))->first();
        $contact = $order?->contact_id !== null ? Contact::query()->find($order->contact_id) : null;
        $modified = $props['order']['modified_at'] ?? null;
        if ($order === null || $contact === null || (is_string($modified) && $order->updated_at !== null && $order->updated_at->gt(CarbonImmutable::parse($modified)))) {
            return;
        }
        $new = [];
        $country = is_string($billing['country'] ?? null) && $billing['country'] !== '' ? $billing['country'] : $workspace->setting('default_phone_country', $workspace->country);
        $phone = is_string($billing['phone'] ?? null) ? Phone::toE164($billing['phone'], $country) : null;
        if ($phone !== null && $contact->phone_bidx !== null && $contact->phone_bidx !== BlindIndex::phone($workspace->id, $phone)) {
            $new[ChangeContactAddress::PHONE] = $phone;
        }
        $email = is_string($billing['email'] ?? null) ? ChangeContactAddress::normalize($workspace, ChangeContactAddress::EMAIL, $billing['email']) : null;
        if ($email !== null && $contact->email_bidx !== null && $contact->email_bidx !== BlindIndex::email($workspace->id, $email)) {
            $new[ChangeContactAddress::EMAIL] = $email;
        }
        if ($new === [] || Order::query()->where('contact_id', $contact->id)->whereKeyNot($order->id)->exists()
            || DB::table('conversations')->where('workspace_id', $workspace->id)->where('contact_id', $contact->id)->whereNotNull('last_inbound_at')->exists()) {
            return;
        }
        foreach ($new as $field => $value) {
            if (ChangeContactAddress::owner($contact, $field, $value) === null) {
                $this->change->handle($workspace, $contact, $field, $value, null);
            }
        }
    }
}
