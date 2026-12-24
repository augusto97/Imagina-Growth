<?php

declare(strict_types=1);

namespace Tests\Feature\Campaigns;

use App\Domain\Campaigns\Models\Campaign;
use App\Domain\Campaigns\Models\CampaignRecipient;
use App\Domain\Campaigns\WithoutCoupon\CouponNeed;
use App\Domain\Commerce\Contracts\CouponIssuer;
use App\Domain\Commerce\Data\CouponSpec;
use App\Domain\Commerce\Exceptions\CouponIssueException;
use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\WaTemplate;
use App\Domain\Segments\Models\Segment;
use App\Domain\Sites\Models\Site;
use App\Domain\Templates\Models\Template;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ayudas del cupón solo para quien lo necesita (0.94.0): compras con y sin descuento, una tienda de mentira que crea los cupones y campañas
 * con su cupón. Va con `CampaignFixtures`.
 */
trait CouponNeedFixtures
{
    /** Crea los cupones como si la tienda respondiera; con `$fail`, como si no respondiera. */
    public object $issuer;

    public function fakeIssuer(): void
    {
        $this->connectedSite($this->ws);
        $this->issuer = new class implements CouponIssuer
        {
            public bool $fail = false;

            /** @var list<string> a quién se le creó uno */
            public array $gave = [];

            public function issue(CouponSpec $spec): CouponIssued
            {
                if ($this->fail) {
                    throw new CouponIssueException('El sitio no pudo crear el cupón: tiempo de espera agotado');
                }
                $this->gave[] = $spec->contactId;
                $site = Site::query()->firstOrFail();

                return CouponIssued::query()->create([
                    'workspace_id' => $site->workspace_id, 'site_id' => $site->id, 'code' => 'CMP-'.str_pad((string) count($this->gave), 6, '0', STR_PAD_LEFT), 'contact_id' => $spec->contactId,
                    'source_type' => $spec->sourceType, 'source_id' => $spec->sourceId, 'kind' => $spec->kind, 'amount' => $spec->amount, 'status' => 'active',
                    'expires_at' => now()->addDays($spec->expiresInDays)->endOfDay(),
                ]);
            }
        };
        app()->instance(CouponIssuer::class, $this->issuer);
    }

    /**
     * Compras pagadas hace esos días, de una vez.
     *
     * @param  iterable<Contact|string>  $contacts
     * @param  list<int>  $daysAgo
     */
    public function bought(iterable $contacts, array $daysAgo = [10, 40], bool $coupon = false, float $amount = 100000, float $shipping = 10000): void
    {
        $rows = [];
        foreach ($contacts as $contact) {
            foreach ($daysAgo as $days) {
                $id = strtoupper((string) Str::ulid());
                $at = now()->subDays($days)->subMinutes(5)->toDateTimeString();
                $off = $coupon ? $amount * 0.1 : 0;
                $rows[] = ['id' => $id, 'workspace_id' => $this->ws->id, 'site_id' => 'S1', 'external_id' => $id, 'contact_id' => is_string($contact) ? $contact : $contact->id, 'status' => 'completed',
                    'is_paid' => true, 'paid_at' => $at, 'currency' => 'COP', 'subtotal' => $amount, 'discount' => $off, 'shipping' => $shipping, 'total' => $amount - $off + $shipping, 'total_ws' => $amount - $off + $shipping,
                    'refunded' => 0, 'coupon_codes' => $coupon ? '["HOLA10"]' : '[]', 'created_at' => $at, 'updated_at' => $at];
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('orders')->insert($chunk);
        }
    }

    /** Las personas de un grupo creado con `crowd()`. @return list<string> */
    public function peopleOf(Segment $group): array
    {
        return DB::table('segment_memberships')->where('segment_id', $group->id)->orderBy('contact_id')->pluck('contact_id')->map(fn ($id) => (string) $id)->all();
    }

    /** Un mensaje que muestra el cupón; devuelve su ID público. En WhatsApp queda aprobado por Meta. */
    public function couponMessage(string $channel = 'email', string $name = 'Oferta con cupón'): string
    {
        $id = strtoupper((string) Str::ulid());
        $text = "Hola {{ contacto.nombre }}, llegó la colección nueva.\n\nCon el código {{ cupon.codigo }} tienes {{ cupon.descuento }} de descuento hasta el {{ cupon.vence }}.\n\nMírala cuando quieras.";
        $waId = null;
        if ($channel === 'whatsapp') {
            $waId = strtoupper((string) Str::ulid());
            DB::table('wa_templates')->insert(['id' => $waId, 'workspace_id' => $this->ws->id, 'channel_account_id' => DB::table('channel_accounts')->where('workspace_id', $this->ws->id)->where('channel', 'whatsapp')->first()->id,
                'name' => Str::slug($name, '_').'_'.Str::lower(Str::random(4)), 'language' => 'es_CO', 'category' => 'MARKETING', 'status' => 'APPROVED',
                'components' => json_encode([['type' => 'BODY', 'text' => 'Hola {{1}}, llegó la colección nueva. Con el código {{2}} tienes {{3}} de descuento hasta el {{4}}. Mírala cuando quieras.']]), 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('templates')->insert(['id' => $id, 'workspace_id' => $this->ws->id, 'channel' => $channel, 'name' => $name, 'category' => 'marketing', 'status' => 'ready', 'wa_template_id' => $waId,
            'variables' => $channel === 'whatsapp' ? json_encode(['body' => ['1' => '{{ contacto.nombre }}', '2' => '{{ cupon.codigo }}', '3' => '{{ cupon.descuento }}', '4' => '{{ cupon.vence }}']]) : null, 'body_text' => $channel === 'sms' ? $text."\nResponde BAJA para salir" : $text,
            'subject' => $channel === 'email' ? 'Tu 10 % de descuento te espera' : null,
            'body_mjml' => $channel === 'email' ? '<mjml><mj-body><mj-section><mj-column><mj-text>Hola {{ contacto.nombre }}, llegó la colección nueva.</mj-text><mj-text>Tu código: {{ cupon.codigo }}</mj-text><mj-text><a href="{{ enlace_baja }}">Darme de baja</a></mj-text></mj-column></mj-section></mj-body></mjml>' : null,
            'body_html' => $channel === 'email' ? '<p>Hola {{ contacto.nombre }}, llegó la colección nueva.</p><p>Tu código: {{ cupon.codigo }}</p><p><a href="{{ enlace_baja }}">Darme de baja</a></p>' : null,
            'created_at' => now(), 'updated_at' => now()]);

        return 'tpl_'.$id;
    }

    /**
     * Una campaña con 10 % de descuento para ese grupo, en borrador.
     *
     * @param  array<string, mixed>  $patch
     */
    public function couponDraft(Segment $group, array $patch = [], string $channel = 'email'): Campaign
    {
        return $this->readyCampaign([$group], $patch + ['template_id' => $this->couponMessage($channel), 'coupon' => ['kind' => 'percent', 'amount' => 10, 'expires_in_days' => 5]], $channel);
    }

    /** @return array<string, mixed>|null lo que dice la revisión del cupón */
    public function reviewSplit(Campaign $campaign): ?array
    {
        return $this->actingAs($this->owner)->postJson($this->api("/{$campaign->publicId()}/review"))->assertOk()->json('compliance.coupon_split');
    }

    /** Prende «Mandarles el mensaje sin cupón». @param array<string, mixed> $rule */
    public function plainOn(Campaign $campaign, array $rule = []): Campaign
    {
        $this->actingAs($this->owner)->putJson($this->api("/{$campaign->publicId()}/coupon-need"), $rule)->assertOk();

        return $campaign->refresh();
    }

    /** Deja la plantilla del mensaje sin cupón en ese estado de Meta (la crea si todavía no se había enviado). */
    public function plainInMeta(Campaign $campaign, string $status, ?string $reason = null): void
    {
        $template = $this->inWs(fn () => Template::query()->findOrFail(CouponNeed::templateId($campaign->refresh())));
        if ($template->wa_template_id === null) {
            $wa = $this->inWs(fn () => WaTemplate::query()->create(['workspace_id' => $this->ws->id, 'channel_account_id' => ChannelAccount::query()->where('channel', 'whatsapp')->firstOrFail()->id,
                'name' => 'sin_cupon_'.Str::lower(Str::random(5)), 'language' => 'es_CO', 'category' => 'MARKETING', 'status' => $status, 'components' => [['type' => 'BODY', 'text' => 'Hola {{1}}, llegó la colección nueva.']]]));
            $template->forceFill(['wa_template_id' => $wa->id, 'variables' => ['body' => ['1' => '{{ contacto.nombre }}']]])->save();
        }
        $this->inWs(fn () => WaTemplate::query()->findOrFail($template->wa_template_id)->forceFill(['status' => $status, 'rejected_reason' => $reason])->save());
    }

    /** @return array<string, CampaignRecipient> por persona */
    public function recipientsOf(Campaign $campaign): array
    {
        return $this->inWs(fn () => CampaignRecipient::query()->where('campaign_id', $campaign->id)->get()->keyBy('contact_id')->all());
    }
}
