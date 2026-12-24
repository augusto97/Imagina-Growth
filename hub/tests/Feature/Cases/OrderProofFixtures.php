<?php

use App\Domain\Commerce\Models\Order;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Contacts\Models\ContactIdentity;
use App\Domain\Identity\SiteToken;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;

/*
 * Ayudas de «Tengo un problema con este pedido» (0.91.0): una persona con cuenta en la tienda y lo que firma el plugin. Llevan el prefijo `opr`.
 */

/** Una persona con cuenta en la tienda y un pedido. */
function oprBuyer(Workspace $ws, Site $site, int $user, string $orderId, array $order = [], bool $identity = true): object
{
    return app(CurrentWorkspace::class)->run($ws, function () use ($ws, $site, $user, $orderId, $order, $identity): object {
        $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => "Persona {$user}", 'country' => 'CO']);
        if ($identity) {
            ContactIdentity::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'type' => 'customer_ref', 'value' => "{$site->id}:wc:{$user}", 'first_seen_at' => now(), 'last_seen_at' => now()]);
        }
        $row = (new Order)->forceFill($order + ['workspace_id' => $ws->id, 'site_id' => $site->id, 'external_id' => $orderId, 'number' => "T-{$orderId}", 'contact_id' => $contact->id, 'customer_ref' => "wc:{$user}",
            'status' => 'completed', 'currency' => 'COP', 'total' => '90000.00', 'created_at' => now(), 'updated_at' => now()]);
        $row->save();

        return (object) ['contact' => $contact, 'order' => $row];
    });
}

/** Lo que firma el plugin 0.1.32. Con `$changes`, lo que alguien cambiaría. */
function oprToken(Site $site, string $order, string $customer, array $changes = [], ?string $secret = null): string
{
    return SiteToken::sign($secret ?? $site->secret, $changes + ['typ' => 'order_help', 'site' => $site->publicId(), 'order_ref' => $order, 'customer_ref' => $customer, 'exp' => time() + 86400]);
}
