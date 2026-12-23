<?php

declare(strict_types=1);

namespace App\Domain\Onsite\Jobs;

use App\Domain\Bookings\Support\BookingMail;
use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Commerce\Support\OrderChat;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Messaging\Contracts\MessageDispatcher;
use App\Domain\Messaging\Data\DispatchResult;
use App\Domain\Messaging\Data\OutboundMessage;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Enums\MessageKind;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\Conversation;
use App\Domain\Onsite\Actions\ConfirmDoubleOptIn;
use App\Domain\Onsite\Actions\SubmitWidget;
use App\Domain\Onsite\Support\WidgetCoupons;
use App\Domain\Quotes\Actions\SendQuoteCopy;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Contracts\Branding;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Net\PublicLimit;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\RedisKey;
use App\Support\Tenancy\SetWorkspaceContext;
use App\Support\Tenancy\WorkspaceAware;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/**
 * El cupón que la persona pidió y no alcanzó a ver en la pantalla porque la tienda tardó (0.84.0, `FinishCoupon`): se lo
 * manda por lo que acaba de escribir en el formulario. Es la entrega de algo que pidió (cumplimiento.md §4.1): no necesita la
 * casilla de publicidad ni espera al horario, pero sale una sola vez, con topes, y solo si no lo vio.
 *
 * - WhatsApp: por un número no oficial, o por su chat si está abierto. Con el oficial no se le puede escribir primero con
 *   texto libre.
 * - Correo: si hay cómo mandarlo.
 * - Si no hay por dónde, `otherwise`: el envío de siempre (`SendWidgetCoupon`), que es publicidad y necesita su permiso.
 */
final class SendAskedCoupon implements ShouldQueue, WorkspaceAware
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /** Lo que se le da al navegador para mostrarlo él antes de mandar un mensaje. */
    private const SCREEN_SECONDS = 15;

    private const MAX_ROUNDS = 8;

    public int $tries = 3;

    /** @param  list<string>  $channels  whatsapp y email, los que dejó en ese envío y son suyos */
    public function __construct(public string $workspaceIdValue, public string $couponId, public string $contactId, public array $channels, public ?SendWidgetCoupon $otherwise = null, public int $round = 0)
    {
        $this->onQueue('default');
        $this->afterCommit();
        $this->delay(self::SCREEN_SECONDS);
    }

    public function workspaceId(): string
    {
        return $this->workspaceIdValue;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new SetWorkspaceContext];
    }

    /**
     * Por dónde le puede llegar: es lo que promete la página, así que solo dice lo que de verdad se puede.
     *
     * @param  list<string>  $channels
     * @return 'whatsapp'|'email'|null
     */
    public static function channel(Workspace $workspace, Contact $contact, array $channels): ?string
    {
        foreach ($channels as $channel) {
            if ($channel === 'whatsapp' && (self::unofficial() !== null || self::openChat($contact) !== null)) {
                return 'whatsapp';
            }
            if ($channel === 'email' && SendQuoteCopy::emailWorks($workspace)) {
                return 'email';
            }
        }

        return null;
    }

    /** El navegador ya lo mostró (`OnsitePublicController::coupon`). */
    public static function seen(string $workspaceId, string $couponId): void
    {
        Cache::put(self::seenKey($workspaceId, $couponId), 1, 3600);
    }

    public function handle(CurrentWorkspace $current, MessageDispatcher $dispatcher, OrderChat $chat, Branding $branding): void
    {
        $workspace = $current->get();
        $coupon = CouponIssued::query()->find($this->couponId);
        $contact = ConfirmDoubleOptIn::canonical($this->contactId);
        $site = $coupon !== null ? Site::query()->find($coupon->site_id) : null;
        if ($coupon === null || $contact === null || $site === null || $coupon->status !== 'active' || ($coupon->expires_at !== null && $coupon->expires_at->isPast()) || $this->round >= self::MAX_ROUNDS) {
            return;
        }
        if (Cache::get(self::seenKey($workspace->id, $coupon->id)) !== null) {
            $this->usual();

            return;
        }
        // La tienda se lo rechazaría: el cupón es para la primera compra y ya compró. No se le dice a quien llenó el formulario.
        if (($coupon->rules['first_purchase_only'] ?? false) && WidgetCoupons::hasBought($contact)) {
            return;
        }
        $wait = PublicLimit::attempt([[RedisKey::for($workspace->id, 'coupon-messages'), (int) config('igr-public.forms.coupon_messages_per_workspace_per_hour', 120), 3600]]);
        if ($wait !== null) {
            $this->again(CarbonImmutable::now()->addSeconds($wait + random_int(0, 60)));

            return;
        }
        foreach ($this->channels as $channel) {
            $to = $channel === 'whatsapp' ? $contact->phone : ($channel === 'email' ? $contact->email : null);
            // Varios mensajes al mismo número o correo en un día son de alguien que escribe el dato de otra persona.
            if ($to === null || $to === '' || PublicLimit::blocked($this->destination($to), (int) config('igr-public.forms.messages_per_destination_per_day', 3)) !== null) {
                continue;
            }
            $result = $channel === 'whatsapp' ? $this->whatsApp($dispatcher, $chat, $contact, $coupon, $site) : $this->email($workspace, $dispatcher, $branding, $contact, $coupon, $site);
            if ($result?->status === DispatchResult::DEFERRED && $result->until !== null) {
                $this->again($result->until);

                return;
            }
            if ($result?->sent() === true) {
                PublicLimit::attempt([[$this->destination($to), (int) config('igr-public.forms.messages_per_destination_per_day', 3), 86400]]);

                return;
            }
        }
        $this->usual();
    }

    private function whatsApp(MessageDispatcher $dispatcher, OrderChat $chat, Contact $contact, CouponIssued $coupon, Site $site): ?DispatchResult
    {
        $text = __('Tu cupón ya está listo.')."\n".implode("\n", SubmitWidget::couponLines($coupon, $site));
        $open = self::openChat($contact);
        if ($open !== null && ($said = $chat->say($open, $text, null, $this->key(), 'auto'))->sent()) {
            return $said;
        }
        $account = self::unofficial();

        return $account === null ? null : $dispatcher->dispatch(new OutboundMessage(
            workspaceId: $coupon->workspace_id, contactId: $contact->id, channel: Channel::WhatsApp, kind: MessageKind::Transactional, sourceType: 'system', sourceId: $coupon->publicId(),
            context: ['text' => $text], idempotencyKey: $this->key().':wa', channelAccountId: $account->id,
        ));
    }

    private function email(Workspace $workspace, MessageDispatcher $dispatcher, Branding $branding, Contact $contact, CouponIssued $coupon, Site $site): ?DispatchResult
    {
        if (! SendQuoteCopy::emailWorks($workspace)) {
            return null;
        }
        $out = SubmitWidget::couponOut($coupon, $site);
        $url = SubmitWidget::shopUrl($site);

        return $dispatcher->dispatch(new OutboundMessage(
            workspaceId: $workspace->id, contactId: $contact->id, channel: Channel::Email, kind: MessageKind::Transactional, sourceType: 'system', sourceId: $coupon->publicId(),
            context: ['subject' => __('Tu cupón ya está listo')] + BookingMail::body($workspace, $branding->for($workspace)->primaryColor, (string) __('Tu cupón ya está listo'),
                $coupon->code, $out['description'], SubmitWidget::expiresText($coupon, $site) ?? (string) __('Escríbelo al pagar.'), (string) __('Ir a la tienda'), $url ?? (string) config('app.url')),
            idempotencyKey: $this->key().':email',
        ));
    }

    private static function unofficial(): ?ChannelAccount
    {
        $account = ChannelAccount::defaultFor(Channel::WhatsApp);

        return $account !== null && $account->isUnofficial() ? $account : null;
    }

    /** Su última conversación de WhatsApp a la que hoy se le puede escribir. */
    private static function openChat(Contact $contact): ?Conversation
    {
        return Conversation::query()->where('contact_id', $contact->id)->where('window_expires_at', '>', now())
            ->whereIn('channel_account_id', ChannelAccount::query()->select('id')->where('channel', Channel::WhatsApp->value))->orderByDesc('last_message_at')->first();
    }

    private function usual(): void
    {
        if ($this->otherwise !== null) {
            dispatch($this->otherwise);
        }
    }

    private function again(CarbonImmutable $at): void
    {
        dispatch((new self($this->workspaceIdValue, $this->couponId, $this->contactId, $this->channels, $this->otherwise, $this->round + 1))->delay($at));
    }

    private function key(): string
    {
        return 'asked-coupon:'.$this->couponId;
    }

    private function destination(string $to): string
    {
        return PublicLimit::hashed('form-message:'.$this->workspaceIdValue, mb_strtolower($to));
    }

    private static function seenKey(string $workspaceId, string $couponId): string
    {
        return RedisKey::for($workspaceId, 'coupon_seen:'.$couponId);
    }
}
