<?php

declare(strict_types=1);

namespace App\Domain\Onsite\Actions;

use App\Domain\Commerce\Contracts\CouponIssuer;
use App\Domain\Commerce\Data\CouponSpec;
use App\Domain\Commerce\Exceptions\CouponIssueException;
use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Consent\Actions\ConsentTexts;
use App\Domain\Contacts\Actions\CaptureContact;
use App\Domain\Contacts\Data\CaptureInput;
use App\Domain\Contacts\Data\CaptureResult;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Onsite\Jobs\SendWidgetCoupon;
use App\Domain\Onsite\Models\OnsiteWidget;
use App\Domain\Onsite\Models\WidgetCapture;
use App\Domain\Onsite\Queries\VisitorProfile;
use App\Domain\Onsite\Support\WidgetCoupons;
use App\Domain\Onsite\Support\WidgetSchema;
use App\Domain\Referrals\Contracts\ReferralRewards;
use App\Domain\Referrals\Support\Fingerprints;
use App\Domain\Referrals\Support\Programs;
use App\Domain\Referrals\Support\ReferralCodes;
use App\Domain\Services\Contracts\LeadIntake;
use App\Domain\Services\Data\LeadIntakeInput;
use App\Domain\Services\Leads\Support\LeadSource;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Queries\WorkspaceFeatures;
use App\Support\Net\PublicLimit;
use App\Support\Phone\Phone;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * POST /p/{clave}/widgets/{id}/submit (api-connector.md §8.3): crea o une el contacto
 * (CaptureContact) con cada casilla marcada y su evidencia, da el cupón único del
 * widget (uno por persona: si lo pide otra vez ve el mismo código, y además se lo manda
 * `SendWidgetCoupon` por el canal que dejó, 0.78.0), sortea el premio de la ruleta en
 * el hub, guarda las respuestas del quiz como atributos y devuelve sus productos, da
 * el regalo del referido (M14) y envía el doble opt-in si el widget lo pide. En un
 * negocio de servicios, lo que deja la persona abre (o actualiza) su lead de origen
 * `form` (M18); en uno con tienda y servicios, solo si dejó su WhatsApp en un widget
 * que no regala nada (un formulario de contacto, no un cupón ni el boletín). Debe
 * correr dentro del contexto del espacio de trabajo.
 *
 * @phpstan-type Meta array{ip: string|null, user_agent: string|null, country: string|null}
 */
final class SubmitWidget
{
    public function __construct(
        private readonly CaptureContact $capture,
        private readonly CouponIssuer $coupons,
        private readonly ReferralRewards $referrals,
        private readonly ResolveQuizOutcome $quiz,
        private readonly SendDoubleOptIn $optIn,
        private readonly ConsentTexts $texts,
        private readonly LeadIntake $leads,
        private readonly WorkspaceFeatures $features,
        private readonly Programs $programs,
        private readonly ReferralCodes $codes,
    ) {}

    /**
     * @param  array<string, mixed>  $body
     * @param  Meta  $meta
     * @return array{0: int, 1: array<string, mixed>} código HTTP y cuerpo
     */
    public function handle(Workspace $workspace, Site $site, OnsiteWidget $widget, array $body, array $meta): array
    {
        $variant = WidgetSchema::variant($widget, is_string($body['variant'] ?? null) ? $body['variant'] : null);
        $step = $widget->kind === 'two_step' ? max(1, min(2, (int) ($body['step'] ?? 1))) : 1;
        $content = $step === 2 ? (array) ($variant['content']['step2'] ?? []) : $variant['content'];
        $anonymousId = is_string($body['anonymous_id'] ?? null) && $body['anonymous_id'] !== '' ? mb_substr($body['anonymous_id'], 0, 64) : null;
        $pageUrl = is_string($body['page_url'] ?? null) ? mb_substr($body['page_url'], 0, 500) : null;

        // 1. Datos y respuestas.
        [$fields, $errors] = $this->fields($workspace, (array) ($content['fields'] ?? []), is_array($body['fields'] ?? null) ? $body['fields'] : []);
        $answers = [];
        $quiz = $widget->kind === 'quiz' ? $widget->quiz : null;
        if ($quiz !== null) {
            $answers = $this->quiz->answers($quiz, is_array($body['answers'] ?? null) ? $body['answers'] : []);
            if ($answers === null) {
                $errors['answers'][] = __('Una de las respuestas no es válida.');
            }
        }
        $hasContact = $fields['email'] !== null || $fields['phone'] !== null;
        $contactOptional = $quiz !== null && (bool) ($variant['content']['contact_optional'] ?? false);
        if (! $hasContact && ! $contactOptional && $errors === []) {
            $errors['fields'][] = __('Escribe un correo o un WhatsApp válido.');
        }
        if ($errors !== []) {
            return [422, ['ok' => false, 'message' => __('Revisa los datos e inténtalo de nuevo.'), 'errors' => $errors]];
        }
        $answers ??= [];
        // Un mismo correo o WhatsApp por día en los formularios de este sitio (0.67.0, B6): más que esto es alguien
        // escribiendo el dato de otra persona, que recibiría un mensaje por cada envío.
        $destinations = [];
        foreach (['email', 'phone'] as $key) {
            if ($fields[$key] !== null) {
                $destinations[] = [PublicLimit::hashed('form-dest:'.$site->id, strtolower($fields[$key])), (int) config('igr-public.forms.per_destination_per_day', 5), 86400];
            }
        }
        if ($destinations !== [] && ($wait = PublicLimit::attempt($destinations)) !== null) {
            return [429, ['ok' => false, 'error' => 'rate_limited', 'retry_after' => $wait,
                'message' => __('Ya recibimos varios envíos con ese correo o WhatsApp hoy. Inténtalo de nuevo mañana.')]];
        }

        // Quiz sin datos de contacto (opcional): solo el resultado.
        if (! $hasContact && $quiz !== null) {
            $outcome = $this->quiz->outcome($quiz, $site, $answers, null, $anonymousId);

            return [200, ['ok' => true, 'message' => $outcome['message'] !== '' ? $outcome['message'] : (string) ($content['success'] ?? ''),
                'products' => $outcome['products'], 'double_opt_in' => false]];
        }

        // 2. Contacto y consentimientos (solo los canales que el widget ofrece).
        $offered = (array) ($widget->consent_config['channels'] ?? []);
        $consents = [];
        foreach ((array) ($body['consents'] ?? []) as $channel => $checked) {
            if (in_array($channel, $offered, true)) {
                $consents[(string) $channel] = $checked === true;
            }
        }
        // Las casillas que vio la persona son las del texto legal vigente (widgets.json crea la v1 si no hay).
        $this->texts->current($workspace);
        // Segundo paso del formulario en 2 pasos: es la misma persona del primero (mismo widget y
        // navegador, hace menos de una hora), así que el WhatsApp se une a su correo y no a un perfil nuevo.
        $known = $step === 2 ? $this->firstStep($widget, $anonymousId) : null;
        // Quién era este navegador antes de este envío, que puede unirlo a la persona que nace con él.
        $browser = VisitorProfile::contact($anonymousId);
        try {
            $result = $this->capture->handle($workspace, $site, new CaptureInput(
                source: 'widget:'.$widget->publicId(),
                email: $fields['email'] ?? $known?->email,
                phone: $fields['phone'] ?? $known?->phone,
                firstName: $fields['first_name'],
                lastName: $fields['last_name'],
                anonymousId: $anonymousId,
                consents: $consents,
                pageUrl: $pageUrl,
                ip: $meta['ip'],
                userAgent: $meta['user_agent'],
                doubleOptInEmail: (bool) ($widget->consent_config['double_opt_in'] ?? false),
            ));
        } catch (InvalidArgumentException $e) {
            return [422, ['ok' => false, 'message' => $e->getMessage(), 'errors' => ['fields' => [$e->getMessage()]]]];
        }
        $contact = $result->contact;
        $recognized = $browser?->id === $contact->id;
        $askedOptIn = ($consents['email'] ?? false) && $fields['email'] !== null && (bool) ($widget->consent_config['double_opt_in'] ?? false);
        if ($browser === null && $result->wasKnown && $anonymousId !== null) {
            VisitorProfile::remember($workspace->id, $anonymousId, ($consents['email'] ?? false) && $fields['email'] !== null && ! $askedOptIn,
                ($consents['whatsapp'] ?? false) && $fields['phone'] !== null);
        }

        // 3. Cupón, premio, quiz y referido, con un candado por widget y persona.
        try {
            return Cache::lock('igr-onsite:submit:'.$widget->id.':'.$contact->id, 20)->block(10, fn () => $this->reward(
                $workspace, $site, $widget, $variant['key'], $content, $step, $result, $answers, $anonymousId, $body, $meta['ip'],
                array_keys(array_filter(['whatsapp' => $fields['phone'] !== null, 'email' => $fields['email'] !== null])),
                $recognized, $askedOptIn,
            ));
        } catch (LockTimeoutException) {
            return [429, ['ok' => false, 'message' => __('Estamos procesando tu solicitud. Inténtalo de nuevo en unos segundos.')]];
        }
    }

    /**
     * Cualquiera puede escribir el correo o el WhatsApp de otra persona (0.78.0). Que ya compró, que ya usó su cupón o que ya
     * está suscrita solo se dice si `$recognized` (el navegador ya era de esa persona antes de este envío); si no, la
     * respuesta es la misma que para alguien nuevo y la tienda revisa el cupón al usarlo.
     *
     * @param  array<string, mixed>  $content
     * @param  array<string, string>  $answers
     * @param  array<string, mixed>  $body
     * @param  list<string>  $channels  los que dejó en este envío (whatsapp, email)
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function reward(Workspace $workspace, Site $site, OnsiteWidget $widget, string $variant, array $content, int $step, CaptureResult $result, array $answers, ?string $anonymousId, array $body, ?string $ip, array $channels, bool $recognized, bool $askedOptIn): array
    {
        $contact = $result->contact;
        $existing = WidgetCoupons::capture($widget, $contact);
        $now = CarbonImmutable::now();

        $prize = null;
        $coupon = null;
        $couponSpec = null;
        $notForBuyer = false;
        // Su cupón se usó o venció y no sabemos si es la misma persona: uno nuevo, como a cualquiera, que solo vale si no ha comprado.
        // Lo revisa el plugin al pagar: con uno anterior serviría otra vez, así que ahí sigue siendo uno por persona.
        $checksAtStore = ! PluginRelease::older($site->getAttribute('plugin_version'), PluginRelease::FIRST_PURCHASE);
        $renew = $checksAtStore && ! $recognized && $step === 1 && $existing?->coupon_id !== null && WidgetCoupons::usable($existing) === null;
        if ($widget->kind === 'spin_wheel') {
            if ($existing?->prize !== null && ! $renew) {
                // El mismo premio con el mismo código (0.78.0), si todavía sirve y sigue en la ruleta.
                $coupon = $recognized ? self::own($widget, $contact, $existing) : WidgetCoupons::usable($existing);
                $prize = collect((array) ($widget->coupon_config['prizes'] ?? []))->first(fn ($p) => is_array($p) && ($p['key'] ?? null) === $existing->prize);
                if ($coupon === null || $prize === null) {
                    return [409, ['ok' => false, 'error' => 'already_played', 'message' => $coupon !== null
                        ? __('Ya giraste esta ruleta. Tu cupón es :code.', ['code' => $coupon->code])
                        : __('Ya giraste esta ruleta. ¡Gracias por participar!')]];
                }
            } else {
                $prize = $this->draw((array) ($widget->coupon_config['prizes'] ?? []));
                $couponSpec = is_array($prize['coupon'] ?? null) ? $prize['coupon'] : null;
            }
        } elseif ((bool) ($widget->coupon_config['enabled'] ?? false)) {
            if ($recognized && WidgetCoupons::notForBuyer($widget, $contact)) {
                $notForBuyer = true;
            } elseif ($existing?->coupon_id !== null && ! $renew) {
                $coupon = $recognized ? self::own($widget, $contact, $existing) : WidgetCoupons::usable($existing);
                if ($coupon === null && $step === 1) {
                    return [409, ['ok' => false, 'error' => 'already_claimed', 'message' => $recognized
                        ? __('Ya habías recibido el cupón de esta promoción y ya se usó o venció.')
                        : __('Con esos datos ya se pidió el cupón de esta promoción.')]];
                }
            } else {
                $couponSpec = (array) $widget->coupon_config;
            }
        }

        $couponFailed = false;
        if ($couponSpec !== null) {
            try {
                $coupon = $this->issue($site, $widget, $renew ? ['first_purchase_only' => true] + $couponSpec : $couponSpec, $contact->id);
            } catch (CouponIssueException) {
                // La captura queda; el cupón (o el giro de la ruleta) se puede pedir otra vez.
                $couponFailed = true;
                $prize = null;
                Log::warning('igr.onsite.coupon_failed', ['widget' => $widget->id, 'site' => $site->id]);
            }
        }

        // Regalo del amigo referido (M14): con cualquier widget que traiga el código.
        $referralCoupon = null;
        $code = $body['referral_code'] ?? null;
        if (is_string($code) && preg_match('/^[A-Za-z0-9_-]{3,32}$/', $code) === 1) {
            try {
                $referralCoupon = $this->referrals->onFriendCaptured($contact->id, $code, $anonymousId, $result->wasKnown, $site->id, $ip)
                    ?? ($checksAtStore && ! $recognized && WidgetCoupons::hasBought($contact) ? $this->friendGift($contact, $code, $site) : null);
            } catch (Throwable $e) {
                report($e);
            }
        }

        // Quiz: atributos del perfil y productos del resultado.
        $outcome = null;
        if ($widget->kind === 'quiz' && $widget->quiz !== null) {
            $attributes = $this->quiz->attributes($widget->quiz, $answers);
            if ($attributes !== []) {
                $contact->forceFill(['custom_attributes' => array_merge((array) ($contact->custom_attributes ?? []), $attributes)])->save();
            }
            $outcome = $this->quiz->outcome($widget->quiz, $site, $answers, $recognized ? $contact->id : null, $anonymousId);
        }

        $gift = $coupon ?? ($widget->kind === 'referral_welcome' ? $referralCoupon : null);
        if ($renew && ! $couponFailed) {
            // El cupón o el giro de antes ya no cuentan: si vuelve a enviarlo ve este, como alguien nuevo.
            $existing->forceFill(['coupon_id' => null, 'prize' => null]);
        }
        $this->record($widget, $variant, $contact, $anonymousId, $existing, $gift, $prize, $answers, $result->wasKnown, $now);
        if ($gift !== null && $channels !== []) {
            SendWidgetCoupon::dispatch($workspace->id, $widget->id, $contact->id, $channels);
        }
        $this->lead($workspace, $site, $widget, $contact, $body, $coupon !== null || $prize !== null || $referralCoupon !== null);

        // A un correo ya suscrito también se le manda la confirmación (la página dice que ya lo estaba).
        $doubleOptIn = in_array('email', $result->pendingDoubleOptIn, true) || ($askedOptIn && ! $recognized);
        if ($doubleOptIn) {
            try {
                $this->optIn->handle($workspace, $site, $widget, $contact->id);
            } catch (Throwable $e) {
                report($e);
            }
        }

        // En el segundo paso el cupón ya está en la pantalla desde el primero.
        $shown = $step === 1 || $couponSpec !== null ? $gift : null;
        $message = $notForBuyer && $step === 1 ? self::notForBuyerText() : $this->message($content, $widget, $shown, $prize, $outcome, $couponFailed);
        if ($doubleOptIn) {
            $message = trim($message.' '.__('Revisa tu correo y confirma tu suscripción.'));
        }

        return [200, array_filter([
            'ok' => true,
            'message' => $message,
            'coupon' => $shown !== null ? $this->couponOut($shown, $site) : null,
            'referral_coupon' => $referralCoupon !== null && $shown?->id !== $referralCoupon->id ? $this->couponOut($referralCoupon, $site) : null,
            'prize' => $prize !== null ? ['key' => (string) $prize['key'], 'label' => (string) $prize['label']] : null,
            'products' => $outcome['products'] ?? null,
            'double_opt_in' => $doubleOptIn,
            'next_step' => $widget->kind === 'two_step' && $step === 1 ? 2 : null,
        ], fn ($v) => $v !== null)];
    }

    /**
     * «Recíbelo por WhatsApp» (0.30.0, W3): la persona escribió al WhatsApp del negocio con el código del widget. El
     * mismo cupón (uno por persona), premio de la ruleta, regalo del referido, registro y candado que el formulario, sin
     * casillas: el consentimiento se pregunta en el chat. `text` es lo que se le responde (el `success` del widget con el
     * código, qué da, el vencimiento y dónde usarlo). Si el cupón no se pudo crear no queda la captura (se reintenta).
     * Debe correr dentro del contexto del espacio de trabajo.
     *
     * @return array{status: 'delivered'|'already'|'failed', coupon: CouponIssued|null, text: string}
     */
    public function viaWhatsApp(Site $site, OnsiteWidget $widget, Contact $contact, ?string $variantKey, ?string $anonymousId, ?string $referralCode, bool $wasKnown): array
    {
        return Cache::lock('igr-onsite:submit:'.$widget->id.':'.$contact->id, 20)->block(10, function () use ($site, $widget, $contact, $variantKey, $anonymousId, $referralCode, $wasKnown): array {
            $variant = WidgetSchema::variant($widget, $variantKey);
            $existing = WidgetCoupons::capture($widget, $contact);
            $prize = null;
            $spec = null;
            if ($widget->kind === 'spin_wheel') {
                if ($existing?->prize !== null) {
                    return $this->already($site, $widget, $contact, $existing);
                }
                $prize = $this->draw((array) ($widget->coupon_config['prizes'] ?? []));
                $spec = is_array($prize['coupon'] ?? null) ? $prize['coupon'] : null;
            } elseif ((bool) ($widget->coupon_config['enabled'] ?? false)) {
                if (WidgetCoupons::notForBuyer($widget, $contact)) {
                    return ['status' => 'already', 'coupon' => null, 'text' => self::notForBuyerText()];
                }
                if ($existing?->coupon_id !== null) {
                    return $this->already($site, $widget, $contact, $existing);
                }
                $spec = (array) $widget->coupon_config;
            }
            $coupon = null;
            if ($spec !== null) {
                try {
                    $coupon = $this->issue($site, $widget, $spec, $contact->id);
                } catch (CouponIssueException) {
                    Log::warning('igr.onsite.coupon_failed', ['widget' => $widget->id, 'site' => $site->id, 'via' => 'whatsapp']);

                    return ['status' => 'failed', 'coupon' => null, 'text' => ''];
                }
            }
            if ($referralCode !== null) {
                try {
                    $this->referrals->onFriendCaptured($contact->id, $referralCode, $anonymousId, $wasKnown, $site->id, null);
                } catch (Throwable $e) {
                    report($e);
                }
            }
            $this->record($widget, $variant['key'], $contact, $anonymousId, $existing, $coupon, $prize, [], $wasKnown, CarbonImmutable::now(), 'whatsapp');
            $text = $this->message($variant['content'], $widget, $coupon, $prize, null, false);

            return ['status' => 'delivered', 'coupon' => $coupon, 'text' => $coupon !== null ? $this->chatCoupon($text, $coupon, $site) : $text];
        });
    }

    /** @return array{status: 'already', coupon: CouponIssued|null, text: string} */
    private function already(Site $site, OnsiteWidget $widget, Contact $contact, WidgetCapture $existing): array
    {
        $coupon = self::own($widget, $contact, $existing);
        $text = match (true) {
            $coupon !== null => $this->chatCoupon(__('Ya tenías el cupón de esta promoción: *:code*', ['code' => $coupon->code]), $coupon, $site),
            $existing->coupon_id !== null => __('Ya habías recibido el cupón de esta promoción y ya se usó o venció.'),
            default => __('Ya participaste en esta promoción. ¡Gracias!'),
        };

        return ['status' => 'already', 'coupon' => $coupon, 'text' => $text];
    }

    /** El cupón de la captura para quien sí está reconocido: si ya compró, uno que la tienda le va a rechazar no le sirve. */
    private static function own(OnsiteWidget $widget, Contact $contact, WidgetCapture $existing): ?CouponIssued
    {
        $coupon = WidgetCoupons::usable($existing);

        return $coupon !== null && WidgetCoupons::notForBuyer($widget, $contact, $coupon) ? null : $coupon;
    }

    /**
     * El regalo del amigo es para quien no ha comprado. Si ese correo o WhatsApp ya compró y quien lo escribió no está
     * reconocido, ve un cupón como el de un amigo nuevo (0.78.0): sin referido, y la tienda lo rechaza al usarlo.
     */
    private function friendGift(Contact $contact, string $code, Site $site): ?CouponIssued
    {
        $settings = $this->programs->active();
        $referrer = $this->codes->contactFor($code);
        if ($settings === null || $referrer === null || Fingerprints::samePerson($referrer, $contact)) {
            return null;
        }
        $source = 'friend:'.$contact->id;
        $given = CouponIssued::query()->where('source_type', 'referral')->where('source_id', $source)
            ->where('status', 'active')->where('expires_at', '>', now())->orderByDesc('id')->first();
        try {
            return $given ?? $this->coupons->issue(new CouponSpec(...['firstPurchaseOnly' => true] + get_object_vars($settings->friendCoupon($contact->id, $source, $site->id))));
        } catch (CouponIssueException) {
            return null;
        }
    }

    /** El regalo es para la primera compra y esta persona ya compró (0.78.0): sus datos quedan, sin cupón. */
    private static function notForBuyerText(): string
    {
        return __('¡Gracias por volver! Este cupón es solo para la primera compra y tú ya nos compraste.');
    }

    /** El cupón en el chat: el texto, qué da, el vencimiento y dónde usarlo. */
    private function chatCoupon(string $text, CouponIssued $coupon, Site $site): string
    {
        $out = $this->couponOut($coupon, $site);
        $lines = [str_contains($text, $coupon->code) ? $text : trim($text.' '.__('Tu código: *:code*', ['code' => $coupon->code]))];
        $date = $coupon->expires_at !== null ? CarbonImmutable::instance($coupon->expires_at)->setTimezone($site->timezone ?: 'America/Bogota')->isoFormat('D [de] MMMM') : null;
        $lines[] = trim($out['description'].'. '.($date !== null ? __('Vence el :date.', ['date' => $date]) : ''));
        $url = (string) $site->getAttribute('url');
        if (preg_match('#^https?://#i', $url) === 1) {
            $lines[] = __('Úsalo en :url', ['url' => rtrim($url, '/')]);
        }

        return implode("\n", array_filter($lines, fn (string $l) => $l !== ''));
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function issue(Site $site, OnsiteWidget $widget, array $spec, string $contactId): CouponIssued
    {
        // Cupones únicos por widget al día y del sitio por minuto (0.67.0, B6): cada uno se crea en la tienda. Pasado el
        // tope, la captura queda y el cupón se puede pedir otra vez más tarde (como cuando la tienda no responde).
        $wait = PublicLimit::attempt([
            ['igr-coupons:widget:'.$widget->id, (int) config('igr-public.forms.coupons_per_widget_per_day', 300), 86400],
            ['igr-coupons:site:'.$site->id, (int) config('igr-public.forms.coupons_per_site_per_minute', 30), 60],
        ]);
        if ($wait !== null) {
            Log::warning('igr.onsite.coupon_capped', ['widget' => $widget->id, 'site' => $site->id]);

            throw new CouponIssueException('Tope de cupones del widget o del sitio.');
        }

        return $this->coupons->issue(new CouponSpec(
            kind: (string) ($spec['kind'] ?? 'percent'),
            amount: (string) ($spec['amount'] ?? '0'),
            sourceType: 'widget',
            sourceId: $widget->publicId(),
            contactId: $contactId,
            expiresInDays: (int) ($spec['expires_in_days'] ?? 7),
            prefix: (string) ($spec['prefix'] ?? 'IGR'),
            minimumAmount: isset($spec['minimum_amount']) ? (string) $spec['minimum_amount'] : null,
            siteId: $site->id,
            description: __('Widget «:name»', ['name' => $widget->name]),
            firstPurchaseOnly: (bool) ($spec['first_purchase_only'] ?? false),
        ));
    }

    /**
     * @param  array<int, mixed>  $configured  campos del widget (o del paso)
     * @param  array<mixed>  $given
     * @return array{0: array{email: string|null, phone: string|null, first_name: string|null, last_name: string|null}, 1: array<string, list<string>>}
     */
    private function fields(Workspace $workspace, array $configured, array $given): array
    {
        $values = ['email' => null, 'phone' => null, 'first_name' => null, 'last_name' => null];
        /** @var array<string, list<string>> $errors */
        $errors = [];
        foreach ($configured as $field) {
            if (! is_array($field) || ! is_string($field['key'] ?? null) || ! array_key_exists($field['key'], $values)) {
                continue;
            }
            $key = $field['key'];
            $raw = $given[$key] ?? null;
            $value = is_scalar($raw) ? trim((string) $raw) : '';
            if ($value === '') {
                if ((bool) ($field['required'] ?? false)) {
                    $errors[$key][] = match ($key) {
                        'email' => __('Escribe tu correo.'),
                        'phone' => __('Escribe tu número de WhatsApp.'),
                        default => __('Este dato es obligatorio.'),
                    };
                }

                continue;
            }
            [$clean, $error] = $this->clean($workspace, $key, $value);
            if ($error !== null) {
                $errors[$key][] = $error;

                continue;
            }
            $values[$key] = $clean;
        }

        return [['email' => $values['email'], 'phone' => $values['phone'], 'first_name' => $values['first_name'], 'last_name' => $values['last_name']], $errors];
    }

    /** @return array{0: string|null, 1: string|null} valor limpio y error */
    private function clean(Workspace $workspace, string $key, string $value): array
    {
        if ($key === 'email') {
            return filter_var($value, FILTER_VALIDATE_EMAIL) === false || mb_strlen($value) > 190
                ? [null, __('Escribe un correo válido.')]
                : [mb_strtolower($value), null];
        }
        if ($key === 'phone') {
            $country = (string) $workspace->setting('default_phone_country', $workspace->country ?: 'CO');

            return Phone::toE164($value, $country) === null
                ? [null, __('Escribe un número de WhatsApp válido, con el indicativo si no es de :country.', ['country' => $country])]
                : [mb_substr($value, 0, 40), null];
        }

        return [mb_substr(strip_tags($value), 0, 80), null];
    }

    private function firstStep(OnsiteWidget $widget, ?string $anonymousId): ?Contact
    {
        if ($anonymousId === null) {
            return null;
        }
        $contactId = WidgetCapture::query()->where('widget_id', $widget->id)->where('anonymous_id', $anonymousId)
            ->where('captured_at', '>=', now()->subHour())->orderByDesc('id')->value('contact_id');

        return is_string($contactId) ? ConfirmDoubleOptIn::canonical($contactId) : null;
    }

    /**
     * Sorteo del premio con las probabilidades guardadas en el hub.
     *
     * @param  array<int, mixed>  $prizes
     * @return array<string, mixed>|null
     */
    public function draw(array $prizes): ?array
    {
        $prizes = array_values(array_filter($prizes, fn ($p) => is_array($p) && (int) ($p['weight'] ?? 0) > 0));
        $total = array_sum(array_map(fn (array $p) => (int) $p['weight'], $prizes));
        if ($total <= 0) {
            return null;
        }
        $roll = random_int(1, $total);
        foreach ($prizes as $prize) {
            $roll -= (int) $prize['weight'];
            if ($roll <= 0) {
                return $prize;
            }
        }

        return $prizes[count($prizes) - 1];
    }

    /**
     * El lead del contacto (M18) cuando el negocio vende servicios: el mismo de siempre si ya tiene uno abierto. Sin
     * tienda, cualquier widget; con tienda y servicios, solo uno que no regala nada y donde la persona dejó su
     * WhatsApp. La fuente sale de la URL de la página (UTM e identificadores de clic). Si falla, la captura queda.
     *
     * @param  array<string, mixed>  $body
     */
    private function lead(Workspace $workspace, Site $site, OnsiteWidget $widget, Contact $contact, array $body, bool $rewarded): void
    {
        $type = $this->features->for($workspace)['business_type'];
        $gives = $rewarded || in_array($widget->kind, ['spin_wheel', 'referral_welcome'], true) || (bool) ($widget->coupon_config['enabled'] ?? false);
        $phone = is_array($body['fields'] ?? null) && is_string($body['fields']['phone'] ?? null) && trim($body['fields']['phone']) !== '';
        if ($type !== 'services' && ($type !== 'both' || $gives || ! $phone)) {
            return;
        }
        $pageUrl = is_string($body['page_url'] ?? null) ? mb_substr($body['page_url'], 0, 500) : null;
        $query = [];
        parse_str((string) parse_url((string) $pageUrl, PHP_URL_QUERY), $query);
        $utm = [];
        $clicks = [];
        foreach ($query as $key => $value) {
            if (is_string($value) && $value !== '' && str_starts_with((string) $key, 'utm_')) {
                $utm[substr((string) $key, 4)] = $value;
            } elseif (is_string($value) && $value !== '' && in_array($key, ['gclid', 'gbraid', 'wbraid', 'fbclid', 'ttclid', 'msclkid', 'li_fat_id'], true)) {
                $clicks[(string) $key] = $value;
            }
        }
        $source = LeadSource::fromEnvelope([
            'context' => ['utm' => $utm, 'click_ids' => $clicks, 'page' => ['path' => parse_url((string) $pageUrl, PHP_URL_PATH) ?: null,
                'referrer' => is_string($body['referrer'] ?? null) ? $body['referrer'] : null]],
            'properties' => ['form_id' => $widget->publicId(), 'form_plugin' => 'widget', 'form_name' => $widget->name],
        ], parse_url((string) $site->url, PHP_URL_HOST) ?: null);
        try {
            $this->leads->capture(new LeadIntakeInput(
                workspaceId: $workspace->id,
                contactId: $contact->id,
                origin: 'form',
                originRef: 'widget:'.Str::ulid(),
                source: $source,
                siteId: $site->id,
            ));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * @param  array<string, mixed>|null  $prize
     * @param  array<string, string>  $answers
     */
    private function record(OnsiteWidget $widget, string $variant, Contact $contact, ?string $anonymousId, ?WidgetCapture $existing, ?CouponIssued $coupon, ?array $prize, array $answers, bool $wasKnown, CarbonImmutable $now, string $via = 'form'): void
    {
        if ($existing === null) {
            WidgetCapture::query()->create([
                'via' => $via,
                'widget_id' => $widget->id,
                'variant' => mb_substr($variant, 0, 8),
                'contact_id' => $contact->id,
                'anonymous_id' => $anonymousId,
                'coupon_id' => $coupon?->id,
                'prize' => $prize !== null ? mb_substr((string) $prize['key'], 0, 40) : null,
                'answers' => $answers !== [] ? $answers : null,
                'was_known' => $wasKnown,
                'captured_at' => $now,
            ]);

            return;
        }
        $existing->forceFill(array_filter([
            'coupon_id' => $existing->coupon_id ?? $coupon?->id,
            'prize' => $existing->prize ?? ($prize !== null ? mb_substr((string) $prize['key'], 0, 40) : null),
            'answers' => $answers !== [] ? array_merge((array) ($existing->answers ?? []), $answers) : $existing->answers,
            'anonymous_id' => $existing->anonymous_id ?? $anonymousId,
        ], fn ($v) => $v !== null) + ['updated_at' => $now])->save();
    }

    /**
     * @param  array<string, mixed>  $content
     * @param  array<string, mixed>|null  $prize
     * @param  array{rule: string|null, message: string, products: list<array<string, mixed>>}|null  $outcome
     */
    private function message(array $content, OnsiteWidget $widget, ?CouponIssued $coupon, ?array $prize, ?array $outcome, bool $couponFailed): string
    {
        if ($widget->kind === 'spin_wheel' && $coupon === null && $prize !== null) {
            return (string) ($content['lose'] ?? '') ?: __('¡Gracias por participar!');
        }
        $text = $outcome !== null && $outcome['message'] !== '' ? $outcome['message'] : (string) ($content['success'] ?? '');
        if ($couponFailed) {
            return __('¡Listo, quedaste registrado! No pudimos generar tu cupón en este momento; inténtalo de nuevo en unos minutos.');
        }
        if ($coupon === null) {
            // Sin cupón: se quitan las frases que lo mencionan.
            $text = trim((string) preg_replace('/[^.!?¡]*\{\{\s*codigo\s*\}\}[^.!?]*[.!?]?/u', '', $text));
        }
        $text = strtr($text, [
            '{{codigo}}' => $coupon->code ?? '', '{{ codigo }}' => $coupon->code ?? '',
            '{{premio}}' => (string) ($prize['label'] ?? ''), '{{ premio }}' => (string) ($prize['label'] ?? ''),
        ]);

        return $text !== '' ? $text : __('¡Gracias! Ya quedaste registrado.');
    }

    /**
     * `expires_in` (0.30.0, W4): los segundos que le quedan, para la cuenta regresiva del popup cuando vence pronto.
     *
     * @return array{code: string, description: string, expires_at: string|null, expires_in: int|null}
     */
    private function couponOut(CouponIssued $coupon, Site $site): array
    {
        return [
            'code' => $coupon->code,
            'description' => self::describe($coupon->kind, $coupon->amount, (string) ($site->getAttribute('currency') ?: 'COP'), $coupon->rules['minimum_amount'] ?? null),
            'expires_at' => $coupon->expires_at?->setTimezone($site->timezone ?: 'America/Bogota')->toDateString(),
            'expires_in' => $coupon->expires_at !== null ? max(0, (int) now()->diffInSeconds($coupon->expires_at, false)) : null,
        ];
    }

    public static function describe(string $kind, string $amount, string $currency, mixed $minimum = null): string
    {
        $money = fn (mixed $v) => ($currency === 'USD' ? 'US$' : '$').number_format((float) $v, $currency === 'USD' ? 2 : 0, ',', '.');
        $text = match ($kind) {
            'percent' => __(':n% de descuento', ['n' => rtrim(rtrim(number_format((float) $amount, 2, ',', '.'), '0'), ',')]),
            'free_shipping' => __('Envío gratis'),
            default => __(':amount de descuento', ['amount' => $money($amount)]),
        };

        return is_numeric($minimum) && (float) $minimum > 0 ? $text.' '.__('en compras desde :min', ['min' => $money($minimum)]) : $text;
    }
}
