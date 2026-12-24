<?php

use App\Domain\Agency\Queries\MoneyGenerated;
use App\Domain\Contacts\Queries\ProfileQuery;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Webhooks\Jobs\DeliverWebhook;
use App\Domain\Webhooks\Models\WebhookDelivery;
use App\Domain\Webhooks\Models\WebhookSubscription;
use App\Domain\Webhooks\Support\SubscriptionIndex;
use App\Domain\Webhooks\Support\WebhookEvents;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/QuoteFixtures.php';

/*
 * El dinero de una cotización (0.92.0): lo que ya pagaron cuenta como una sola venta aunque llegue en dos pagos, en el renglón que le toca
 * del reporte, y lo que pagan de más no suma en ninguna pantalla.
 */

beforeEach(fn () => sqtSetup($this));

/** @return array{count: int, platform: string, groups: array<string, array{count: int, value: string}>} */
function sqtSplit($test): array
{
    $split = bookingIn($test->ws, fn () => app(MoneyGenerated::class)->servicesSplit($test->ws, CarbonImmutable::now()->subMonth(), CarbonImmutable::now()->addDay()));

    return ['groups' => array_filter($split['groups'], fn (array $g) => $g['count'] > 0 || $g['value'] !== '0.00')] + $split;
}

it('lo que se paga desde su página va en «Cobros», no en «Formularios», y el anticipo y el resto son una sola venta', function () {
    $quote = sqtSent($this);
    paidPay($this, sqtCharge($this, $quote));
    paidPay($this, sqtCharge($this, $quote), '9002');

    expect(sqtSplit($this))->toBe(['groups' => ['charges' => ['count' => 1, 'value' => '1200000.00']], 'count' => 1, 'platform' => '1200000.00'])
        ->and(sqtMoney($this))->toBe(['total' => '1200000.00', 'sales' => 1]);
});

it('la que salió de un chat cuenta en ese chat', function () {
    $chat = bookingIn($this->ws, function () {
        $web = ChannelAccount::query()->create(['workspace_id' => $this->ws->id, 'channel' => 'web', 'provider' => 'web', 'display_name' => 'Web', 'status' => 'active', 'external_id' => 'web-1']);

        return Conversation::query()->create(['workspace_id' => $this->ws->id, 'contact_id' => $this->ana->id, 'channel_account_id' => $web->id, 'status' => 'open', 'opened_at' => now(), 'last_message_at' => now()]);
    });
    $quote = sqtSent($this, with: ['chat' => $chat, 'via' => 'inbox']);
    paidPay($this, sqtCharge($this, $quote));

    expect($quote->conversation_id)->toBe($chat->id)
        ->and(sqtSplit($this)['groups'])->toBe(['chats' => ['count' => 1, 'value' => '600000.00']]);
});

it('lo que pagó dos veces no suma en su perfil ni en el dinero del negocio', function () {
    $quote = sqtSent($this);
    [$one, $two] = [sqtStray($this, $quote, '1200000'), sqtStray($this, $quote, '1200000')];
    paidPay($this, $one);
    paidPay($this, $two, '9002');
    $profile = bookingIn($this->ws, fn () => app(ProfileQuery::class)->header($this->ws, $this->ana->refresh())['stats']);

    expect(sqtMoney($this))->toBe(['total' => '1200000.00', 'sales' => 1])->and([$profile['charges_count'], $profile['charges_total']])->toBe([1, '1200000.00']);
});

it('el aviso de un pago a otras aplicaciones dice de qué cotización es', function () {
    Queue::fake([DeliverWebhook::class]);
    bookingIn($this->ws, fn () => WebhookSubscription::query()->create(['workspace_id' => $this->ws->id, 'name' => 'n8n', 'url' => 'https://hooks.example.com/x', 'events' => ['payment_link.paid'],
        'include_pii' => false, 'secret' => 'whsec_prueba', 'status' => 'active', 'consecutive_failures' => 0]));
    SubscriptionIndex::forget($this->ws->id);
    $quote = sqtSent($this);
    paidPay($this, sqtCharge($this, $quote));
    $data = json_decode((string) WebhookDelivery::withoutWorkspaceScope()->where('event', 'payment_link.paid')->sole()->payload, true)['data'];

    expect($data)->toMatchArray(['quote_id' => $quote->publicId(), 'kind' => 'deposit', 'paid_amount' => '600000.00', 'conversation_id' => null, 'appointment_id' => null])
        ->and(WebhookEvents::isValidPattern('quote.accepted'))->toBeTrue()->and(WebhookEvents::isValidPattern('quote.*'))->toBeTrue();
});
