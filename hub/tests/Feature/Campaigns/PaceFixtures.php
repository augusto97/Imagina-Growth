<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Consent\Policy\LegalWindow;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Models\Message;
use App\Domain\Segments\Models\Segment;
use App\Support\Tenancy\RedisKey;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ayudas de las campañas por tandas (0.93.0): mucha gente de una vez, un despachador que deja el mensaje en la base (de ahí se cuentan las
 * tandas), chats que esperan y vueltas del minuto. Va con `CampaignFixtures`.
 */
trait PaceFixtures
{
    /** El despachador de la prueba: guarda el mensaje como el de verdad, sin renderizar ni mandar nada. */
    public object $pacer;

    public function fakePacer(): void
    {
        $this->pacer = new class implements MessageDispatcher
        {
            /** @var list<OutboundMessage> */
            public array $sent = [];

            /** Con qué responde en lugar de mandarlo: aplazado, negado o una excepción. */
            public ?Closure $answer = null;

            /** Cómo queda el mensaje: `delivered`, `failed`… */
            public string $status = 'delivered';

            public function dispatch(OutboundMessage $message): DispatchResult
            {
                $before = DB::table('messages')->where('workspace_id', $message->workspaceId)->where('idempotency_key', $message->idempotencyKey)->value('id');
                if ($before !== null) {
                    return DispatchResult::duplicate((string) $before);
                }
                $result = $this->answer !== null ? ($this->answer)($message) : null;
                if ($result instanceof DispatchResult) {
                    return $result;
                }
                // La hora legal del país de cada persona, como la política de verdad.
                $country = (string) (DB::table('contacts')->where('id', $message->contactId)->value('country') ?: 'CO');
                if (! LegalWindow::isOpen($country, now()->toImmutable())) {
                    return DispatchResult::deferred(LegalWindow::nextOpen($country, now()->toImmutable()), 'outside_hours');
                }
                $id = strtoupper((string) Str::ulid());
                DB::table('messages')->insert([
                    'id' => $id, 'workspace_id' => $message->workspaceId, 'contact_id' => $message->contactId, 'channel' => $message->channel->value, 'direction' => 'out',
                    'kind' => 'marketing', 'source_type' => 'campaign', 'source_id' => $message->campaignId, 'campaign_id' => $message->campaignId, 'template_id' => $message->templateId,
                    'idempotency_key' => $message->idempotencyKey, 'status' => $this->status, 'sent_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
                $this->sent[] = $message;

                return DispatchResult::queued($id);
            }
        };
        app()->instance(MessageDispatcher::class, $this->pacer);
    }

    /** Un grupo con tanta gente que aceptó WhatsApp, creada de una vez. */
    public function crowd(int $people, string $country = 'CO', string $name = 'Todos', string $channel = 'whatsapp'): Segment
    {
        return $this->inWs(function () use ($people, $country, $name, $channel) {
            $segment = Segment::query()->create(['workspace_id' => $this->ws->id, 'name' => $name, 'kind' => Segment::KIND_STATIC, 'is_system' => false, 'member_count' => $people]);
            $contacts = $consents = $members = [];
            [$phone, $email] = [Crypt::encryptString('+573105550000'), Crypt::encryptString('persona@ejemplo.com')];
            foreach (range(1, $people) as $i) {
                $id = strtoupper((string) Str::ulid());
                $contacts[] = ['id' => $id, 'workspace_id' => $this->ws->id, 'country' => $country, 'phone' => $phone, 'phone_bidx' => hash('sha256', 'p'.$id),
                    'email' => $email, 'email_bidx' => hash('sha256', 'e'.$id), 'created_at' => now(), 'updated_at' => now()];
                $consents[] = ['id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => $id, 'channel' => $channel, 'purpose' => 'marketing', 'status' => 'granted', 'source' => 'checkout', 'granted_at' => now(), 'created_at' => now(), 'updated_at' => now()];
                $members[] = ['segment_id' => $segment->id, 'contact_id' => $id, 'workspace_id' => $this->ws->id, 'entered_at' => now()];
            }
            foreach (['contacts' => $contacts, 'contact_consents' => $consents, 'segment_memberships' => $members] as $table => $rows) {
                foreach (array_chunk($rows, 500) as $chunk) {
                    DB::table($table)->insert($chunk);
                }
            }

            return $segment;
        });
    }

    /** Deja esperando respuesta a esa cantidad de chats (ni uno más ni uno menos). */
    public function chatsWaiting(int $chats): void
    {
        DB::table('conversations')->where('workspace_id', $this->ws->id)->delete();
        $since = now()->subMinutes(20)->toDateTimeString();
        DB::table('conversations')->insert(array_map(fn (int $i): array => [
            'id' => strtoupper((string) Str::ulid()), 'workspace_id' => $this->ws->id, 'contact_id' => strtoupper((string) Str::ulid()), 'channel_account_id' => strtoupper((string) Str::ulid()),
            'status' => 'open', 'awaiting_since' => $since, 'last_inbound_at' => $since, 'last_message_at' => $since, 'created_at' => $since, 'updated_at' => $since,
        ], $chats > 0 ? range(1, $chats) : []));
        Cache::forget(RedisKey::for($this->ws->id, 'inbox:ai-answers'));
    }

    /** La hora de Bogotá. */
    public static function bogota(string $at): CarbonImmutable
    {
        return CarbonImmutable::parse($at, 'America/Bogota');
    }

    public function at(string $at): static
    {
        $this->travelTo(self::bogota($at));

        return $this;
    }

    /** Una vuelta del minuto. */
    public function tick(): void
    {
        $this->artisan('igr:campaigns:tick', ['--sync' => true])->assertSuccessful();
    }

    /** Una vuelta cada minuto durante ese rato. */
    public function minutes(int $minutes): void
    {
        foreach (range(1, $minutes) as $_) {
            $this->travel(1)->minutes();
            $this->tick();
        }
    }

    /**
     * Una campaña por tandas, aprobada: aprobarla ya manda la primera tanda (el trabajo corre al momento).
     *
     * @param  array<string, mixed>|null  $pace
     * @param  array<string, mixed>  $patch
     */
    public function paced(Segment $group, ?array $pace, array $patch = [], string $channel = 'whatsapp'): Campaign
    {
        $campaign = $this->readyCampaign([$group], ['pace' => $pace] + $patch, $channel);
        $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/schedule"))->assertOk();

        return $campaign->refresh();
    }

    public function sentTo(Campaign $campaign): int
    {
        return $this->inWs(fn () => Message::query()->where('campaign_id', $campaign->id)->count());
    }

    /** @return array<string, int> estado (y motivo) → cuántas personas */
    public function recipients(Campaign $campaign): array
    {
        return DB::table('campaign_recipients')->where('campaign_id', $campaign->id)->selectRaw("CONCAT(status, IF(reason IS NULL, '', CONCAT(':', reason))) AS s, COUNT(*) AS n")
            ->groupBy('s')->orderBy('s')->pluck('n', 's')->map(fn ($n) => (int) $n)->all();
    }

    /** Lo que dice la página de la campaña. */
    public function paceOf(Campaign $campaign): array
    {
        return $this->actingAs($this->owner)->getJson($this->api("/{$campaign->publicId()}/pace"))->assertOk()->json();
    }
}
