<?php

namespace Tests\Support;

use App\Analytics\Ch;
use App\Domain\Bookings\Models\Appointment;
use App\Domain\Bookings\Models\BookingService;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Citas y lo que las trajo (0.94.0): chats, formularios, visitas y gasto de los anuncios. Las horas van en UTC. */
trait AdVisitsFixtures
{
    /** @param array<string, mixed> $attributes */
    protected function visitContact(Workspace $ws, string $name, array $attributes = []): Contact
    {
        return app(CurrentWorkspace::class)->run($ws, fn () => Contact::query()->create($attributes + ['workspace_id' => $ws->id, 'first_name' => $name]));
    }

    protected function visitService(Workspace $ws, string $name = 'Valoración'): BookingService
    {
        return app(CurrentWorkspace::class)->run($ws, fn () => BookingService::query()->where('name', $name)->first()
            ?? BookingService::query()->create(['workspace_id' => $ws->id, 'name' => $name, 'slug' => Str::slug($name), 'duration_min' => 30]));
    }

    /**
     * Una cita que se agendó en `$booked` para `$starts` (de fábrica, dos días después).
     *
     * @param  array<string, mixed>  $over
     */
    protected function visit(Contact $contact, string $booked, array $over = [], ?string $starts = null): Appointment
    {
        $ws = Workspace::query()->findOrFail($contact->workspace_id);
        $start = $starts !== null ? CarbonImmutable::parse($starts, 'UTC') : CarbonImmutable::parse($booked, 'UTC')->addDays(2);
        $id = strtoupper((string) Str::ulid());
        DB::table('appointments')->insert($over + ['id' => $id, 'workspace_id' => $ws->id, 'contact_id' => $contact->id, 'service_id' => $this->visitService($ws)->id,
            'starts_at' => $start, 'ends_at' => $start->addMinutes(30), 'status' => 'booked', 'channel' => 'page', 'reminders' => '[]', 'created_at' => $booked, 'updated_at' => now()]);

        return app(CurrentWorkspace::class)->run($ws, fn () => Appointment::query()->findOrFail($over['id'] ?? $id));
    }

    /** «No asistió» dicho por una persona en el panel: queda en el registro de actividad. */
    protected function saidMissed(Appointment $a, string $at = '2026-12-14 12:00:00', string $action = 'appointment.no-show'): void
    {
        DB::table('audit_logs')->insert(['workspace_id' => $a->workspace_id, 'action' => $action, 'subject_type' => 'Appointment', 'subject_id' => $a->id, 'created_at' => $at]);
    }

    protected function adChat(Contact $contact, ?string $ad, string $at): void
    {
        DB::table('ad_chat_arrivals')->insert(['workspace_id' => $contact->workspace_id, 'contact_id' => $contact->id, 'conversation_id' => 'CV'.substr($contact->id, -10),
            'message_id' => strtoupper((string) Str::ulid()), 'channel' => 'whatsapp', 'platform' => 'meta', 'source_type' => 'ad', 'ad_id' => $ad,
            'has_click_id' => true, 'arrived_at' => $at]);
    }

    /** @param array<string, mixed> $over */
    protected function adForm(Contact $contact, string $platform, ?string $campaign, ?string $ad, string $at, array $over = []): void
    {
        DB::table('lead_ad_leads')->insert($over + ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $contact->workspace_id, 'source_id' => 'SRC', 'platform' => $platform,
            'external_id' => (string) random_int(1, 999_999_999), 'campaign_id' => $campaign, 'ad_id' => $ad, 'is_test' => false, 'status' => 'processed',
            'contact_id' => $contact->id, 'received_at' => $at, 'created_at' => $at, 'updated_at' => $at]);
    }

    /** Una visita a la web que ya terminó (la tabla `sessions`), sin saber todavía de quién es. */
    protected function adVisit(Workspace $ws, string $anonymous, string $channel, string $campaign, string $at, string $contactId = ''): void
    {
        $start = CarbonImmutable::parse($at, 'UTC');
        app(Ch::class)->insert('sessions', [[
            'workspace_id' => $ws->ch_id, 'site_id' => 1, 'session_id' => (string) Str::uuid(), 'anonymous_id' => $anonymous, 'contact_id' => $contactId,
            'started_at' => $start->format('Y-m-d H:i:s.v'), 'ended_at' => $start->addMinutes(4)->format('Y-m-d H:i:s.v'), 'pageviews' => 3,
            'channel' => $channel, 'utm_campaign' => $campaign, 'purchased' => 0, 'revenue' => '0',
        ]]);
    }

    protected function knownAs(Workspace $ws, string $anonymous, Contact $contact, string $at): void
    {
        app(Ch::class)->insert('identity_map', [['workspace_id' => $ws->ch_id, 'anonymous_id' => $anonymous, 'contact_id' => $contact->id,
            'linked_at' => CarbonImmutable::parse($at, 'UTC')->format('Y-m-d H:i:s.v')]]);
    }

    /** @param array<string, mixed> $over */
    protected function adSpend(Workspace $ws, string $date, string $campaign, string $name, ?string $ad, string|int $spend, array $over = []): void
    {
        DB::table('ad_spend_daily')->insert($over + ['workspace_id' => $ws->id, 'platform' => 'meta', 'date' => $date, 'campaign_id' => $campaign, 'campaign_name' => $name,
            'adset_id' => $ad !== null ? 'S' : '', 'ad_id' => $ad ?? '', 'ad_name' => $ad !== null ? 'Anuncio '.$ad : null, 'spend' => $spend, 'currency' => 'COP',
            'impressions' => 1, 'clicks' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }
}
