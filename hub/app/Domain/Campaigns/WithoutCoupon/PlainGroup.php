<?php

declare(strict_types=1);

namespace App\Domain\Campaigns\WithoutCoupon;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Campaigns\Support\HeldRecipients;
use App\Domain\Consent\Policy\PolicyDecision;
use App\Domain\Messaging\Models\Message;
use App\Domain\Messaging\Sending\StopQueuedMessage;
use App\Domain\Notices\Data\TeamNotice;
use App\Domain\Notices\Jobs\DeliverTeamNotice;
use App\Domain\Templates\Support\WhatsAppApproval;
use App\Domain\Workspaces\Actions\RecordAuditLog;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Money\NumberStyle;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Quienes reciben el mensaje sin cupón cuando Meta todavía no lo aprueba, lo rechaza o lo pausa (0.94.0): esperan ellos (`held`) y los del
 * cupón siguen saliendo. Mientras la campaña no ha empezado no hace falta: ahí se revisa todo junto y, si alguien elige «Enviar ya a los del
 * cupón», queda `coupon_need.later`.
 *
 * - `sync` mira cada minuto en qué va su plantilla: los pone a esperar con su motivo, los suelta cuando Meta la aprueba y, si no la aprueba,
 *   avisa una vez. Nadie se queda esperando para siempre: a los `WAIT_DAYS` días quedan por fuera con su motivo y se avisa.
 * - `decide` es lo que puede hacer la persona: mandarles el que lleva cupón, dejarlas por fuera o intentar otra vez.
 * - `refused`: Meta no lo recibió al enviarlo, aunque aquí figure aprobado. Esos mensajes esperan con los demás y no paran la campaña.
 *
 * `coupon_need.wait`: {since, code, message, told}.
 */
final class PlainGroup
{
    /** Meta está revisando su mensaje. */
    public const WAITING = 'plain_waiting';

    /** Meta no lo aprobó o lo pausó: falta que alguien decida. */
    public const BLOCKED = 'plain_blocked';

    /** Pasaron los días y no se pudo. */
    public const EXPIRED = 'plain_expired';

    /** Alguien eligió dejarlas por fuera. */
    public const LEFT_OUT = 'plain_left_out';

    public const WAIT_DAYS = 3;

    /** Lo que puede decidir la persona. */
    public const DECISIONS = ['coupon', 'skip', 'retry'];

    /** El código cuando Meta no recibe la plantilla al enviarla. */
    private const REFUSED = 'refused';

    public function __construct(private readonly RecordAuditLog $audit) {}

    /** Pone a esperar o suelta a los del mensaje sin cupón según cómo va su plantilla. No hace nada en una campaña que no reparte el cupón. */
    public function sync(Workspace $workspace, Campaign $campaign, CarbonImmutable $now): void
    {
        $templateId = CouponNeed::templateId($campaign);
        if ($templateId === null || $campaign->channel !== 'whatsapp' || $campaign->status !== Campaign::SENDING) {
            return;
        }
        $wait = (array) ($campaign->coupon_need['wait'] ?? []);
        $issue = WhatsAppApproval::issue($workspace->id, $templateId, $campaign->channel_account_id);
        if ($issue === null && ($wait['code'] ?? null) === self::REFUSED) {
            $issue = ['code' => self::REFUSED, 'message' => (string) $wait['message'], 'name' => null];
        }
        if ($issue === null) {
            $this->release($workspace, $campaign, $now);

            return;
        }
        $blocked = $issue['code'] !== WhatsAppApproval::PENDING;
        $reason = $blocked ? self::BLOCKED : self::WAITING;
        self::recipients($campaign)->where(fn (Builder $q) => $q->whereIn('status', [CampaignRecipient::PENDING, CampaignRecipient::DEFERRED])
            ->orWhere(fn (Builder $q) => $q->where('status', CampaignRecipient::HELD)->where('reason', '!=', $reason)))
            ->update(['status' => CampaignRecipient::HELD, 'reason' => $reason, 'scheduled_for' => null, 'updated_at' => now()]);
        $people = self::people($campaign);
        if ($people === 0) {
            return;
        }
        $since = isset($wait['since']) ? CarbonImmutable::parse((string) $wait['since'])->utc() : $now;
        if ($since->addDays(self::WAIT_DAYS)->lessThanOrEqualTo($now)) {
            $this->leaveOut($workspace, $campaign, self::EXPIRED);
            $this->notify($workspace, $campaign, 'campaign.plain_expired', __('Unas personas se quedaron sin tu campaña'),
                trans_choice('{1} «:name»: el mensaje sin cupón no se pudo enviar en :days días y 1 persona quedó por fuera.|[2,*] «:name»: el mensaje sin cupón no se pudo enviar en :days días y :n personas quedaron por fuera.', $people,
                    ['name' => $campaign->name, 'days' => self::WAIT_DAYS, 'n' => NumberStyle::format($people)]));

            return;
        }
        $told = ($wait['told'] ?? false) === true;
        self::remember($campaign, ['since' => $since->toIso8601String(), 'code' => $issue['code'], 'message' => $issue['message'], 'told' => $told || $blocked]);
        if ($blocked && ! $told) {
            $this->notify($workspace, $campaign, 'campaign.plain_blocked', __('Falta decidir qué reciben unas personas de tu campaña'),
                trans_choice('{1} «:name»: Meta no deja enviar el mensaje sin cupón y 1 persona espera. Mándale el que lleva cupón o déjala por fuera.|[2,*] «:name»: Meta no deja enviar el mensaje sin cupón y :n personas esperan. Mándales el que lleva cupón o déjalas por fuera.', $people,
                    ['name' => $campaign->name, 'n' => NumberStyle::format($people)]));
        }
    }

    /** Meta no recibió el mensaje sin cupón (la plantilla se pausó, se desactivó o cambió): espera ese grupo, no la campaña. */
    public function refused(Workspace $workspace, Campaign $campaign, CarbonImmutable $now): void
    {
        $wait = (array) ($campaign->coupon_need['wait'] ?? []);
        if (($wait['code'] ?? null) !== self::REFUSED) {
            self::remember($campaign, ['since' => (string) ($wait['since'] ?? $now->toIso8601String()), 'code' => self::REFUSED, 'told' => ($wait['told'] ?? false) === true,
                'message' => __('Meta dice que la plantilla del mensaje sin cupón ya no se puede enviar: la pausó, la desactivó o cambió.')]);
        }
        $this->sync($workspace, $campaign, $now);
    }

    /**
     * Lo que decidió la persona sobre los que esperan. Devuelve a cuántos les cambió; 0 si ya no esperaba nadie.
     *
     * @param  string  $do  `DECISIONS`
     */
    public function decide(Workspace $workspace, Campaign $campaign, string $do, CarbonImmutable $now): int
    {
        $people = self::people($campaign);
        if ($people === 0) {
            return 0;
        }
        match ($do) {
            'coupon' => $this->giveCoupon($workspace, $campaign, $now),
            'skip' => $this->leaveOut($workspace, $campaign, self::LEFT_OUT),
            default => self::remember($campaign, null),
        };
        if ($do === 'retry') {
            $this->sync($workspace, $campaign, $now);
        }
        $this->audit->handle('campaign.coupon_need_decided', $campaign, ['do' => $do, 'people' => $people], $workspace->id);

        return $people;
    }

    /**
     * Para la página de la campaña: cuántas personas esperan su mensaje sin cupón, por qué y hasta cuándo.
     *
     * @return array{people: int, blocked: bool, message: string, since: string, until: string}|null
     */
    public static function present(Campaign $campaign): ?array
    {
        $wait = $campaign->coupon_need['wait'] ?? null;
        $people = is_array($wait) && in_array($campaign->status, [Campaign::SENDING, Campaign::PAUSED], true) ? self::people($campaign) : 0;
        if ($people === 0 || ! is_array($wait)) {
            return null;
        }
        $until = CarbonImmutable::parse((string) $wait['since'])->addDays(self::WAIT_DAYS);
        if ($campaign->send_until !== null) {
            $until = $until->min($campaign->send_until);
        }

        return ['people' => $people, 'blocked' => $wait['code'] !== WhatsAppApproval::PENDING, 'message' => (string) $wait['message'], 'since' => (string) $wait['since'], 'until' => $until->toIso8601String()];
    }

    /** Cuántas personas esperan: las que no han salido y las que Meta devolvió. */
    public static function people(Campaign $campaign): int
    {
        return self::recipients($campaign)->where('status', CampaignRecipient::HELD)->count() + self::returned($campaign)->count();
    }

    /** @return Builder<Message> los mensajes sin cupón que Meta no recibió y esperan con los demás */
    public static function returned(Campaign $campaign): Builder
    {
        return Message::query()->where('campaign_id', $campaign->id)->where('template_id', (string) CouponNeed::templateId($campaign))->where('status', 'deferred')
            ->whereNull('deferred_until')->where('policy_reason', PolicyDecision::CAMPAIGN_PAUSED)->whereNotNull('error_code');
    }

    /** @return Builder<CampaignRecipient> quienes reciben el mensaje sin cupón (sin el grupo de control) */
    private static function recipients(Campaign $campaign): Builder
    {
        return CampaignRecipient::query()->where('campaign_id', $campaign->id)->where('coupon_group', CouponNeed::PLAIN)->where('is_holdout', false);
    }

    private function release(Workspace $workspace, Campaign $campaign, CarbonImmutable $now): void
    {
        if (! isset($campaign->coupon_need['wait']) && self::people($campaign) === 0) {
            return; // nadie espera
        }
        HeldRecipients::release($workspace, $campaign, $now, fn ($q) => $q->where('r.coupon_group', CouponNeed::PLAIN));
        self::returned($campaign)->update(['deferred_until' => now(), 'updated_at' => now()]);
        self::remember($campaign, null);
    }

    /** Se quedan sin la campaña, con el motivo a la vista. */
    private function leaveOut(Workspace $workspace, Campaign $campaign, string $reason): void
    {
        foreach ($this->closeReturned($workspace, $campaign) as $contactId) {
            self::recipients($campaign)->where('contact_id', $contactId)->update(['status' => CampaignRecipient::SKIPPED, 'reason' => $reason, 'updated_at' => now()]);
        }
        self::recipients($campaign)->where('status', CampaignRecipient::HELD)->update(['status' => CampaignRecipient::SKIPPED, 'reason' => $reason, 'updated_at' => now()]);
        self::remember($campaign, null);
    }

    /**
     * Pasan al grupo del cupón y les toca lo mismo que a los demás de ese grupo: la versión de la campaña, la ganadora de la prueba A/B o
     * esperar a que se elija. Del grupo de control pasan también los de esa parte de la lista: así cada grupo se sigue comparando con
     * personas parecidas.
     */
    private function giveCoupon(Workspace $workspace, Campaign $campaign, CarbonImmutable $now): void
    {
        foreach ($this->closeReturned($workspace, $campaign, free: true) as $contactId) {
            self::recipients($campaign)->where('contact_id', $contactId)->update(['status' => CampaignRecipient::HELD, 'reason' => self::BLOCKED, 'message_id' => null, 'updated_at' => now()]);
        }
        $first = (int) self::recipients($campaign)->where('status', CampaignRecipient::HELD)->min('id');
        // La lista sale en orden: los que ya recibieron el suyo van antes. Si no le llegó a nadie, el control pasa completo.
        $some = self::recipients($campaign)->where('status', '!=', CampaignRecipient::HELD)->where('id', '<', $first)->exists();
        CampaignRecipient::query()->where('campaign_id', $campaign->id)->where('coupon_group', CouponNeed::PLAIN)->where('is_holdout', true)
            ->when($some, fn (Builder $q) => $q->where('id', '>=', $first))->update(['coupon_group' => CouponNeed::COUPON, 'updated_at' => now()]);
        $undecided = $campaign->hasAbTest() && $campaign->winner_variant === null;
        if ($undecided) {
            self::recipients($campaign)->where('status', CampaignRecipient::HELD)->update(['coupon_group' => CouponNeed::COUPON, 'reason' => null, 'updated_at' => now()]);
        } else {
            HeldRecipients::release($workspace, $campaign, $now, fn ($q) => $q->where('r.coupon_group', CouponNeed::PLAIN),
                ['coupon_group' => CouponNeed::COUPON, 'variant' => $campaign->winner_variant ?? $campaign->variantList()[0]['key']]);
        }
        self::remember($campaign, null);
    }

    /**
     * Cierra los mensajes que Meta devolvió. Con `$free` suelta su clave de envío, para que a esa persona le pueda salir el otro: Meta nunca
     * recibió este, así que no le llegan dos.
     *
     * @return list<string> de quiénes eran
     */
    private function closeReturned(Workspace $workspace, Campaign $campaign, bool $free = false): array
    {
        $contacts = [];
        foreach (self::returned($campaign)->get() as $message) {
            if (! app(StopQueuedMessage::class)->handle($workspace, $message, PolicyDecision::CANCELLED)) {
                continue;
            }
            if ($free) {
                $message->forceFill(['idempotency_key' => $message->idempotency_key.':'.CouponNeed::PLAIN])->save();
            }
            $contacts[] = (string) $message->contact_id;
        }

        return $contacts;
    }

    /**
     * Guarda en qué va la espera (null = ya no espera nadie), sin tocar `updated_at` y con la fila bloqueada: dos procesos pueden escribirla.
     *
     * @param  array<string, mixed>|null  $wait
     */
    private static function remember(Campaign $campaign, ?array $wait): void
    {
        DB::transaction(function () use ($campaign, $wait): void {
            $row = Campaign::query()->lockForUpdate()->find($campaign->id);
            if ($row === null || $row->coupon_need === null || ($row->coupon_need['wait'] ?? null) === $wait) {
                return;
            }
            $need = ($wait === null ? [] : ['wait' => $wait]) + $row->coupon_need;
            if ($wait === null) {
                unset($need['wait'], $need['later']);
            }
            Campaign::query()->whereKey($campaign->id)->toBase()->update(['coupon_need' => json_encode($need, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
        });
        $campaign->refresh();
    }

    private function notify(Workspace $workspace, Campaign $campaign, string $kind, string $title, string $body): void
    {
        DeliverTeamNotice::for($workspace, new TeamNotice(
            kind: $kind, group: 'connections', title: $title, body: mb_substr($body, 0, 300), path: 'campanas/'.$campaign->publicId(),
            dedupe: $kind.':'.$campaign->id.':'.CarbonImmutable::now()->format('YmdHi'),
            subjectType: 'campaign', subjectId: $campaign->id, userIds: $campaign->created_by !== null ? [(string) $campaign->created_by] : [],
        ));
    }
}
