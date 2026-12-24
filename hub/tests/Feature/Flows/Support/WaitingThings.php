<?php

namespace Tests\Feature\Flows\Support;

use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Inbox\Models\InboxTeam;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Services\Leads\Models\Lead;
use App\Domain\Services\Leads\Support\LeadDefaults;
use App\Domain\Services\Leads\Support\Pipelines;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Un negocio con una cosa de cada clase que ya espera (0.93.0), para el miércoles 18 de noviembre de 2026 a las 10. Con el espacio de trabajo puesto. */
final class WaitingThings
{
    /** @return array{things: array<string, string>, channel: string, team: string, service: string, stage: string} `things`: por el momento que las ve */
    public static function in(Workspace $ws, Site $site): array
    {
        $new = fn (): string => strtoupper((string) Str::ulid());
        $contact = Contact::query()->create(['workspace_id' => $ws->id, 'first_name' => 'Ana']);
        $account = ChannelAccount::query()->create(['workspace_id' => $ws->id, 'channel' => 'whatsapp', 'provider' => 'meta_cloud', 'display_name' => 'WhatsApp', 'status' => 'active']);
        $team = InboxTeam::query()->create(['workspace_id' => $ws->id, 'name' => 'Ventas', 'member_ids' => []]);
        $service = BookingService::query()->create(['workspace_id' => $ws->id, 'name' => 'Valoración', 'slug' => 'valoracion', 'duration_min' => 60, 'price' => '80000', 'location' => 'onsite', 'active' => true]);
        // De otra persona cada uno: en un canal, cada quien tiene un solo chat.
        $chat = fn (array $attrs): string => Conversation::query()->create($attrs + ['workspace_id' => $ws->id, 'contact_id' => Contact::query()->create(['workspace_id' => $ws->id])->id, 'channel_account_id' => $account->id, 'status' => 'open',
            'last_inbound_at' => now()->subHours(4), 'last_message_at' => now()->subHour()])->id;
        $start = now()->addHours(20)->startOfMinute();
        $appointment = Appointment::query()->create(['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'service_id' => $service->id, 'starts_at' => $start, 'ends_at' => $start->copy()->addHour(), 'status' => 'booked']);
        Appointment::query()->whereKey($appointment->id)->update(['created_at' => now()->subDays(5)]);
        $pipeline = tap(Pipelines::default($ws->id))->update(['stages' => LeadDefaults::STAGES]);
        $lead = Lead::query()->create(['workspace_id' => $ws->id, 'pipeline_id' => $pipeline->id, 'contact_id' => $contact->id, 'stage' => 'new', 'stage_changed_at' => now()->subDays(5), 'origin' => 'form', 'last_activity_at' => now()]);
        $row = ['workspace_id' => $ws->id, 'contact_id' => $contact->id, 'created_at' => now()->subDays(3), 'updated_at' => now()->subDays(3)];
        DB::table('payment_links')->insert(['id' => $link = $new(), 'provider' => 'wompi', 'kind' => 'payment', 'concept' => 'Logo', 'amount' => '150000.00', 'currency' => 'COP', 'status' => 'pending', 'external_id' => 'x1',
            'url' => 'https://checkout.wompi.co/l/x1', 'expires_at' => now()->addDays(10)] + $row);
        DB::table('sales_quotes')->insert(['id' => $quote = $new(), 'created_via' => 'panel', 'status' => 'sent', 'currency' => 'COP', 'total' => '900000.00', 'sent_at' => now()->subDays(3), 'waiting_since' => now()->subDays(3),
            'expires_at' => now()->addDays(10)] + $row);
        DB::table('support_cases')->insert(['id' => $case = $new(), 'number' => 1000, 'kind' => 'claim', 'created_via' => 'team', 'days' => 15, 'due_at' => now()->addDay()->endOfDay(), 'first_due_at' => now()->addDay()->endOfDay()] + $row);
        DB::table('orders')->insert(['id' => $order = $new(), 'site_id' => $site->id, 'external_id' => '1001', 'status' => 'processing', 'is_paid' => true, 'currency' => 'COP', 'total' => '90000.00', 'needs_shipping' => true,
            'paid_at' => now()->subDays(3)] + $row);
        DB::table('store_subscriptions')->insert(['id' => $subscription = $new(), 'site_id' => $site->id, 'external_id' => '700', 'status' => 'active', 'next_payment_at' => now()->addDays(3), 'dated_at' => now()->subDays(20),
            'total' => '89000.00', 'currency' => 'COP', 'as_of' => now()->subDays(20)] + $row);

        return ['channel' => $account->publicId(), 'team' => $team->publicId(), 'service' => $service->publicId(), 'stage' => $pipeline->publicId().':new', 'things' => [
            'chat_unanswered' => $chat(['awaiting_since' => now()->subHour()]),
            'customer_silent' => $chat(['answered_at' => now()->subHours(3), 'last_outbound_at' => now()->subHours(3)]),
            'chat_pending' => $chat(['status' => 'pending', 'pending_since' => now()->subHours(3)]),
            'appointment_unconfirmed' => $appointment->id, 'lead_in_stage' => $lead->id, 'payment_link_unpaid' => $link, 'quote_unanswered' => $quote, 'case_due_soon' => $case,
            'order_not_shipped' => $order, 'subscription_renews' => $subscription,
        ]];
    }
}
