<?php

declare(strict_types=1);

namespace App\Domain\Onsite\Actions;

use App\Domain\Commerce\Contracts\CouponIssuer;
use App\Domain\Commerce\Data\CouponSpec;
use App\Domain\Commerce\Exceptions\CouponIssueException;
use App\Domain\Commerce\Jobs\FinishCoupon;
use App\Domain\Commerce\Models\CouponIssued;
use App\Domain\Commerce\Support\CouponStore;
use App\Domain\Consent\Actions\ConsentTexts;
use App\Domain\Contacts\Actions\CaptureContact;
use App\Domain\Contacts\Data\CaptureInput;
use App\Domain\Contacts\Data\CaptureResult;
use App\Domain\Contacts\Models\Contact;
use App\Domain\Onsite\Jobs\SendAskedCoupon;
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
use App\Domain\Sites\Jobs\AlertCouponCap;
use App\Domain\Sites\Models\Site;
use App\Domain\Sites\Support\PluginRelease;
use App\Domain\Sites\Support\SiteLine;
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
 * `SendWidgetCoupon` por el canal que dejó, 0.78.0; si la tienda no alcanza a crearlo en
 * 3 segundos se termina en la cola y le llega con `SendAskedCoupon`, 0.84.0), sortea el premio de la ruleta en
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
        $channels = array_keys(array_filter(['whatsapp' => $fields['phone'] !== null, 'email' => $fields['email'] !== null]));
        try {
            return Cache::lock('igr-onsite:submit:'.$widget->id.':'.$contact->id, 20)->block(10, fn () => $this->reward(
                $workspace, $site, $widget, $variant['key'], $content, $step, $result, $answers, $anonymousId, $body, $meta['ip'],
                $channels, self::hers($workspace, $contact, $fields), $recognized, $askedOptIn,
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
     * @param  list<string>  $hers  de esos, los que son los de su ficha: por ahí se le puede mandar el cupón que pidió
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function reward(Workspace $workspace, Site $site, OnsiteWidget $widget, string $variant, array $content, int $step, CaptureResult $result, array $answers, ?string $anonymousId, array $body, ?string $ip, array $channels, array $hers, bool $recognized, bool $askedOptIn): array
    {
        $contact = $result->contact;
        $existing = WidgetCoupons::capture($widget, $contact);
        $now = CarbonImmutable::now();
        // El que la tienda todavía no crea (0.84.0) sigue siendo el suyo; uno que nunca se pudo crear no cuenta como dado.
        $pending = WidgetCoupons::pending($existing);
        $lost = WidgetCoupons::lost($existing);

        $prize = null;
        $coupon = null;
        $couponSpec = null;
        $notForBuyer = false;
        // Su cupón se usó o venció y no sabemos si es la misma persona: uno nuevo, como a cualquiera, que solo vale si no ha comprado.
        // Lo revisa el plugin al pagar: con uno anterior serviría otra vez, así que ahí sigue siendo uno por persona.
        // La tienda que lo crea puede ser otra (0.95.0, `CouponStore`): quien deja sus datos en una página en Wix lo usa en la tienda del negocio. Sin
        // ninguna que lo cree, sus datos quedan y no se le promete nada: el editor ya lo dijo antes de publicar.
        $shop = CouponStore::for($site);
        $checksAtStore = $shop !== null && ! PluginRelease::behind($shop, PluginRelease::FIRST_PURCHASE);
        $renew = $checksAtStore && ! $recognized && $step === 1 && $existing?->coupon_id !== null && $pending === null && ! $lost && WidgetCoupons::usable($existing) === null;
        if ($widget->kind === 'spin_wheel') {
            if ($existing?->prize !== null && ! $renew) {
                // El mismo premio con el mismo código (0.78.0), si todavía sirve y sigue en la ruleta.
                $coupon = $pending ?? ($recognized ? self::own($widget, $contact, $existing) : WidgetCoupons::usable($existing));
                $prize = collect((array) ($widget->coupon_config['prizes'] ?? []))->first(fn ($p) => is_array($p) && ($p['key'] ?? null) === $existing->prize);
                if ($lost && is_array($prize['coupon'] ?? null)) {
                    $couponSpec = $prize['coupon'];
                } elseif ($coupon === null || $prize === null) {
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
            } elseif ($existing?->coupon_id !== null && ! $renew && ! $lost) {
                $coupon = $pending ?? ($recognized ? self::own($widget, $contact, $existing) : WidgetCoupons::usable($existing));
                if ($coupon === null && $step === 1) {
                    return [409, ['ok' => false, 'error' => 'already_claimed', 'message' => $recognized
                        ? __('Ya habías recibido el cupón de esta promoción y ya se usó o venció.')
                        : __('Con esos datos ya se pidió el cupón de esta promoción.')]];
                }
            } else {
                $couponSpec = (array) $widget->coupon_config;
            }
        }

        if ($couponSpec !== null && $shop === null) {
            $couponSpec = $prize = null;
        }
        $couponFailed = false;
        /** @var list<CouponIssued> $late los que la tienda no alcanzó a crear en esta visita */
        $late = [];
        if ($couponSpec !== null && $shop !== null) {
            $coupon = $this->issue($shop, $widget, $renew ? ['first_purchase_only' => true] + $couponSpec : $couponSpec, $contact->id, SiteLine::VISIT_SECONDS);
            if ($coupon === null) {
                // La captura queda; el cupón (o el giro de la ruleta) se puede pedir otra vez.
                $couponFailed = true;
                $prize = null;
            } elseif ($coupon->status !== 'active') {
                $late[] = $coupon;
            }
        }

        // Regalo del amigo referido (M14): con cualquier widget que traiga el código.
        $referralCoupon = null;
        $code = $body['referral_code'] ?? null;
        if (is_string($code) && preg_match('/^[A-Za-z0-9_-]{3,32}$/', $code) === 1) {
            try {
                $referralCoupon = $this->referrals->onFriendCaptured($contact->id, $code, $anonymousId, $result->wasKnown, $site->id, $ip)
                    ?? ($checksAtStore && ! $recognized && WidgetCoupons::hasBought($contact) ? $this->friendGift($contact, $code, $shop ?? $site) : null);
            } catch (Throwable $e) {
                report($e);
            }
            if ($referralCoupon?->status === 'failed') {
                $late[] = $referralCoupon;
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
        if (($renew || $lost) && ! $couponFailed) {
            // El cupón o el giro de antes ya no cuentan: si vuelve a enviarlo ve este, como alguien nuevo.
            $existing?->forceFill(['coupon_id' => null, 'prize' => null]);
        }
        $this->record($widget, $variant, $contact, $anonymousId, $existing, $gift, $prize, $answers, $result->wasKnown, $now);
        $usual = $channels !== [] ? new SendWidgetCoupon($workspace->id, $widget->id, $contact->id, $channels) : null;
        foreach ($late as $one) {
            FinishCoupon::later($one, new SendAskedCoupon($workspace->id, $one->id, $contact->id, $hers, $one->id === $gift?->id ? $usual : null));
        }
        $waiting = $gift !== null && $gift->status !== 'active';
        if ($gift !== null && ! $waiting && $usual !== null) {
            dispatch($usual);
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

        // En el segundo paso el cupón ya está en la pantalla desde el primero, si la tienda alcanzó a crearlo.
        $shown = ! $waiting && ($step === 1 || $couponSpec !== null) ? $gift : null;
        $sentBy = $late !== [] || $waiting ? SendAskedCoupon::channel($workspace, $contact, $hers) : null;
        $message = match (true) {
            $notForBuyer && $step === 1 => self::notForBuyerText(),
            // La ruleta ya muestra el premio: el texto del widget sin su código sería el de no haber ganado.
            $waiting => trim(($prize === null ? self::message($content, $widget, null, null, $outcome, false).' ' : '').self::waitingText($sentBy)),
            default => self::message($content, $widget, $shown, $prize, $outcome, $couponFailed),
        };
        if (! $waiting && $late !== [] && $sentBy !== null) {
            $message .= ' '.($sentBy === 'whatsapp' ? __('El regalo de tu amigo te lo enviamos por WhatsApp apenas esté listo.') : __('El regalo de tu amigo te lo enviamos a tu correo apenas esté listo.'));
        }
        if ($doubleOptIn) {
            $message = trim($message.' '.__('Revisa tu correo y confirma tu suscripción.'));
        }

        return [200, array_filter([
            'ok' => true,
            'message' => $message,
            'coupon' => $shown !== null ? self::couponOut($shown, $shop ?? $site) : null,
            'referral_coupon' => $referralCoupon?->status === 'active' && $shown?->id !== $referralCoupon->id ? self::couponOut($referralCoupon, $shop ?? $site) : null,
            // El cupón que la tienda no alcanzó a crear (0.84.0): su ID, para preguntar por él unos segundos más, y por dónde le llega.
            'pending' => $waiting ? ['coupon' => $gift->publicId(), 'sent_by' => $sentBy] : null,
            // No se pudo crear ni dejar pendiente (0.84.0): el navegador se lo vuelve a mostrar.
            'retry' => $couponFailed ?: null,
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
     * código, qué da, el vencimiento y dónde usarlo). Si la tienda no alcanza a crear el cupón, se le dice y le llega por ese
     * mismo chat (0.84.0). Sin una tienda donde crearlo no queda la captura (se reintenta). Debe correr dentro del contexto
     * del espacio de trabajo.
     *
     * @return array{status: 'delivered'|'already'|'failed', coupon: CouponIssued|null, text: string}
     */
    public function viaWhatsApp(Site $site, OnsiteWidget $widget, Contact $contact, ?string $variantKey, ?string $anonymousId, ?string $referralCode, bool $wasKnown): array
    {
        return Cache::lock('igr-onsite:submit:'.$widget->id.':'.$contact->id, 20)->block(10, function () use ($site, $widget, $contact, $variantKey, $anonymousId, $referralCode, $wasKnown): array {
            $variant = WidgetSchema::variant($widget, $variantKey);
            $existing = WidgetCoupons::capture($widget, $contact);
            $shop = CouponStore::for($site);
            if (WidgetCoupons::pending($existing) !== null) {
                return ['status' => 'already', 'coupon' => null, 'text' => __('Seguimos creando tu cupón. Te lo mandamos por aquí apenas esté listo.')];
            }
            if (WidgetCoupons::lost($existing)) {
                $existing?->forceFill(['coupon_id' => null, 'prize' => null]);   // nunca se pudo crear: empieza de nuevo
            }
            $prize = null;
            $spec = null;
            if ($widget->kind === 'spin_wheel') {
                if ($existing?->prize !== null) {
                    return $this->already($shop ?? $site, $widget, $contact, $existing);
                }
                $prize = $this->draw((array) ($widget->coupon_config['prizes'] ?? []));
                $spec = is_array($prize['coupon'] ?? null) ? $prize['coupon'] : null;
            } elseif ((bool) ($widget->coupon_config['enabled'] ?? false)) {
                if (WidgetCoupons::notForBuyer($widget, $contact)) {
                    return ['status' => 'already', 'coupon' => null, 'text' => self::notForBuyerText()];
                }
                if ($existing?->coupon_id !== null) {
                    return $this->already($shop ?? $site, $widget, $contact, $existing);
                }
                $spec = (array) $widget->coupon_config;
            }
            if ($spec !== null && $shop === null) {
                $spec = $prize = null;   // nadie lo puede crear (0.95.0): queda registrado, sin prometerle un código
            }
            $coupon = $spec !== null && $shop !== null ? $this->issue($shop, $widget, $spec, $contact->id, 10) : null;
            if ($spec !== null && $coupon === null) {
                return ['status' => 'failed', 'coupon' => null, 'text' => ''];
            }
            $late = $coupon !== null && $coupon->status !== 'active' ? [$coupon] : [];
            if ($referralCode !== null) {
                try {
                    $gift = $this->referrals->onFriendCaptured($contact->id, $referralCode, $anonymousId, $wasKnown, $site->id, null);
                    $late = $gift?->status === 'failed' ? [...$late, $gift] : $late;
                } catch (Throwable $e) {
                    report($e);
                }
            }
            $this->record($widget, $variant['key'], $contact, $anonymousId, $existing, $coupon, $prize, [], $wasKnown, CarbonImmutable::now(), 'whatsapp');
            foreach ($late as $one) {
                FinishCoupon::later($one, new SendAskedCoupon($site->workspace_id, $one->id, $contact->id, ['whatsapp']));
            }
            if ($coupon !== null && $coupon->status !== 'active') {
                return ['status' => 'delivered', 'coupon' => $coupon, 'text' => trim(($prize !== null ? __('¡Ganaste :premio!', ['premio' => (string) ($prize['label'] ?? '')]) : '')
                    .' '.__('Estamos creando tu cupón. Te lo mandamos por aquí apenas esté listo.'))];
            }
            $text = self::message($variant['content'], $widget, $coupon, $prize, null, false);

            return ['status' => 'delivered', 'coupon' => $coupon, 'text' => $coupon !== null ? $this->chatCoupon($text, $coupon, $shop ?? $site) : $text];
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
            ->whereIn('status', ['active', 'pending'])->where('expires_at', '>', now())->orderByDesc('id')->first();
        try {
            return $given ?? $this->coupons->issue(new CouponSpec(...['firstPurchaseOnly' => true, 'maxSeconds' => SiteLine::VISIT_SECONDS] + get_object_vars($settings->friendCoupon($contact->id, $source, $site->id))));
        } catch (CouponIssueException $e) {
            return $e->coupon;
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
        $lines = self::couponLines($coupon, $site);

        return implode("\n", str_contains($text, $coupon->code) ? [$text, ...array_slice($lines, 1)] : [trim($text.' '.$lines[0]), ...array_slice($lines, 1)]);
    }

    /**
     * El cupón en líneas para un chat: el código, qué da y hasta cuándo, y dónde usarlo.
     *
     * @return non-empty-list<string>
     */
    public static function couponLines(CouponIssued $coupon, Site $site): array
    {
        $url = self::shopUrl($site);

        return [
            __('Tu código: *:code*', ['code' => $coupon->code]),
            trim(self::couponOut($coupon, $site)['description'].'. '.self::expiresText($coupon, $site)),
            ...($url !== null ? [__('Úsalo en :url', ['url' => $url])] : []),
        ];
    }

    public static function expiresText(CouponIssued $coupon, Site $site): ?string
    {
        return $coupon->expires_at === null ? null
            : (string) __('Vence el :date.', ['date' => CarbonImmutable::instance($coupon->expires_at)->setTimezone($site->timezone ?: 'America/Bogota')->isoFormat('D [de] MMMM')]);
    }

    public static function shopUrl(Site $site): ?string
    {
        $url = (string) $site->getAttribute('url');

        return preg_match('#^https?://#i', $url) === 1 ? rtrim($url, '/') : null;
    }

    /**
     * El cupón, creado en la tienda. Si no alcanzó en `$seconds`, o ya se dieron los de hoy, vuelve sin crear
     * (`status` distinto de `active`) y lo termina la cola (`FinishCoupon`). Null si no hay cómo crearlo.
     *
     * @param  array<string, mixed>  $spec
     */
    private function issue(Site $site, OnsiteWidget $widget, array $spec, string $contactId, int $seconds): ?CouponIssued
    {
        // Cupones únicos por widget al día y del sitio por minuto (0.67.0, B6): cada uno se crea en la tienda. Pasado el
        // tope no se le llama en la visita (0.84.0): se crea después, con su propio tope del día.
        $today = 'igr-coupons:widget:'.$widget->id;
        $cap = (int) config('igr-public.forms.coupons_per_widget_per_day', 300);
        if (PublicLimit::attempt([[$today, $cap, 86400], ['igr-coupons:site:'.$site->id, (int) config('igr-public.forms.coupons_per_site_per_minute', 30), 60]]) !== null) {
            Log::warning('igr.onsite.coupon_capped', ['widget' => $widget->id, 'site' => $site->id]);
            if (PublicLimit::blocked($today, $cap) !== null) {
                AlertCouponCap::once($site, $widget->name, $widget->publicId(), $cap);
            }
            if (PublicLimit::attempt([['igr-coupons:late:widget:'.$widget->id, (int) config('igr-public.forms.coupons_late_per_widget_per_day', 1000), 86400]]) !== null) {
                return null;
            }
            $seconds = 0;
        }
        try {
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
                maxSeconds: $seconds,
            ));
        } catch (CouponIssueException $e) {
            Log::warning('igr.onsite.coupon_failed', ['widget' => $widget->id, 'site' => $site->id, 'later' => $e->coupon !== null]);

            return $e->coupon;
        }
    }

    /**
     * De lo que escribió, lo que es lo suyo: el número o el correo de su ficha. A uno distinto no se le manda nada.
     *
     * @param  array{email: string|null, phone: string|null, first_name: string|null, last_name: string|null}  $fields
     * @return list<string>
     */
    private static function hers(Workspace $workspace, Contact $contact, array $fields): array
    {
        $country = (string) $workspace->setting('default_phone_country', $workspace->country ?: 'CO');

        return array_keys(array_filter([
            'whatsapp' => $fields['phone'] !== null && $contact->phone !== null && Phone::toE164($fields['phone'], $country) === $contact->phone,
            'email' => $fields['email'] !== null && $contact->email !== null && mb_strtolower($fields['email']) === mb_strtolower($contact->email),
        ]));
    }

    /** Lo que ve quien pidió el cupón y la tienda no alcanzó a crearlo: por dónde le llega, o cómo verlo. */
    private static function waitingText(?string $sentBy): string
    {
        return match ($sentBy) {
            'whatsapp' => __('Estamos creando tu cupón. Te lo enviamos por WhatsApp apenas esté listo.'),
            'email' => __('Estamos creando tu cupón. Te lo enviamos a tu correo apenas esté listo.'),
            default => __('Estamos creando tu cupón. Vuelve en unos minutos, escribe los mismos datos y lo verás aquí.'),
        };
    }

    /**
     * Lo que muestra el navegador cuando el cupón pendiente ya está (`GET coupons/{id}`): el mismo mensaje final del widget.
     *
     * @return array{message: string, coupon: array{code: string, description: string, expires_at: string|null, expires_in: int|null}}|null null si no es de un widget
     */
    public static function ready(Site $site, CouponIssued $coupon): ?array
    {
        $capture = WidgetCapture::query()->where('contact_id', $coupon->contact_id)->where('coupon_id', $coupon->id)->first();
        $widget = $capture !== null ? OnsiteWidget::query()->find($capture->widget_id) : null;
        if ($capture === null || $widget === null) {
            return null;
        }
        $content = WidgetSchema::variant($widget, $capture->variant)['content'];
        if ($widget->kind === 'two_step') {
            $content = (array) ($content['step2'] ?? []) + $content;
        }
        $prize = $capture->prize !== null ? collect((array) ($widget->coupon_config['prizes'] ?? []))->first(fn ($p) => is_array($p) && ($p['key'] ?? null) === $capture->prize) : null;

        return ['message' => self::message($content, $widget, $coupon, $prize, null, false), 'coupon' => self::couponOut($coupon, $site)];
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
     * WhatsApp. Una tienda que no manda sus pedidos (0.95.0) vende conversando: como en servicios. La fuente sale de la URL
     * de la página (UTM e identificadores de clic). Si falla, la captura queda.
     *
     * @param  array<string, mixed>  $body
     */
    private function lead(Workspace $workspace, Site $site, OnsiteWidget $widget, Contact $contact, array $body, bool $rewarded): void
    {
        $features = $this->features->for($workspace);
        $type = WorkspaceFeatures::salesType($features['business_type'], $features['capabilities']['orders']);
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
    private static function message(array $content, OnsiteWidget $widget, ?CouponIssued $coupon, ?array $prize, ?array $outcome, bool $couponFailed): string
    {
        if ($widget->kind === 'spin_wheel' && $coupon === null && ! $couponFailed) {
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
    public static function couponOut(CouponIssued $coupon, Site $site): array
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
