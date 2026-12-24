<?php

use App\Domain\Commerce\Models\Product;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Messaging\Models\Message;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Enums\WorkspaceRole;
use App\Domain\Workspaces\Models\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/QuoteFixtures.php';

/*
 * Ayudas de las pruebas de las cotizaciones en el panel (0.92.0, parte A). Todas llevan el prefijo `sqp`.
 */

/** Una petición del panel a `/sales-quotes…` (o a otra ruta del negocio, si empieza por `/`). */
function sqpCall($test, string $method, string $path = '', array $data = [], ?User $as = null): TestResponse
{
    $path = str_starts_with($path, '/') ? $path : '/sales-quotes'.($path === '' || str_starts_with($path, '?') ? '' : '/').$path;

    return $test->actingAs($as ?? $test->owner)->json($method, "/api/w/{$test->ws->publicId()}".$path, $data);
}

/** Lo que manda el editor al guardar. */
function sqpForm(array $more = []): array
{
    return $more + sqtData() + ['taxes' => 'none', 'tax_rate' => null, 'valid_days' => 15, 'verify' => false];
}

/** Un borrador hecho desde el panel, para esa persona. */
function sqpMade($test, array $more = [], ?Contact $contact = null, ?User $as = null): array
{
    return sqpCall($test, 'POST', '', ['contact' => ($contact ?? $test->ana)->publicId(), 'client_id' => (string) Str::uuid()] + sqpForm($more), $as)->assertCreated()->json('quote');
}

/** Alguien que atiende chats y solo ve a sus personas. */
function sqpAgent($test): User
{
    return $test->addMember($test->ws, WorkspaceRole::Agent, true);
}

/** Un producto del catálogo. */
function sqpProduct($test, string $name, ?string $price = '85000', array $more = []): Product
{
    return bookingIn($test->ws, fn () => Product::query()->create($more + ['workspace_id' => $test->ws->id, 'site_id' => Site::query()->sole()->id, 'external_id' => (string) random_int(1000, 9999999),
        'type' => 'simple', 'name' => $name, 'price' => $price ?? '0', 'currency' => 'COP', 'stock_status' => 'instock', 'status' => 'publish', 'content_hash' => Str::random(12)]));
}

/** @param callable(): mixed $do */
function sqpIn($test, callable $do): mixed
{
    return bookingIn($test->ws, $do);
}

function sqpAssign($test, Conversation $chat, User $user): void
{
    sqpIn($test, fn () => $chat->forceFill(['assignee_id' => $user->id])->save());
}

/** El lead abierto de esa persona, si tiene. */
function sqpLead($test, ?Contact $contact = null): ?Lead
{
    return sqpIn($test, fn () => Lead::query()->where('contact_id', ($contact ?? $test->ana)->id)->latest('created_at')->first());
}

function sqpQuote($test, string $publicId): SalesQuote
{
    return sqpIn($test, fn () => SalesQuote::query()->with('items')->findOrFail(substr($publicId, 4)));
}

/** Un mensaje en ese chat: del cliente (`in`) o del negocio (`out`). */
function sqpSays($test, Conversation $chat, string $direction, string $text, array $payload = []): Message
{
    return sqpIn($test, function () use ($test, $chat, $direction, $text, $payload): Message {
        $chat->forceFill(['last_message_at' => now()] + ($direction === 'in' ? ['last_inbound_at' => now(), 'window_expires_at' => now()->addDay()] : []))->save();

        return Message::query()->create(['workspace_id' => $test->ws->id, 'channel_account_id' => $chat->channel_account_id, 'conversation_id' => $chat->id, 'contact_id' => $chat->contact_id, 'channel' => 'whatsapp', 'direction' => $direction,
            'kind' => 'service', 'source_type' => 'inbox', 'status' => $direction === 'in' ? 'received' : 'sent', 'queued_at' => now(), 'payload' => ['type' => 'text', 'text' => $text] + $payload]);
    });
}

/** Lo que devuelve la IA al leer el chat. */
function sqpAsked(string $title, array ...$items): array
{
    return ['titulo' => $title, 'pide' => array_map(fn (array $i): array => $i + ['nombre' => '', 'buscar' => $i['nombre'] ?? '', 'cantidad' => 1, 'unidad' => '', 'detalle' => ''], $items)];
}
