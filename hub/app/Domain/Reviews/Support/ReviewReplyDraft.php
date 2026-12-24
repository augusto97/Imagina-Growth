<?php

declare(strict_types=1);

namespace App\Domain\Reviews\Support;

use App\Domain\Commerce\Models\Product;
use App\Domain\Inbox\Premium\ComposerRewrite;
use App\Domain\Intelligence\Ai\Contracts\AiGateway;
use App\Domain\Intelligence\Ai\Copilot\Support\BrandTone;
use App\Domain\Intelligence\Ai\Data\AiRequest;
use App\Domain\Intelligence\Ai\Exceptions\AiUnavailable;
use App\Domain\Intelligence\Ai\Support\NumberValidator;
use App\Domain\Intelligence\Ai\Support\PiiScrubber;
use App\Domain\Intelligence\Ai\Support\UntrustedText;
use App\Domain\Reviews\Models\Review;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Models\Workspace;

/**
 * «Sugerir respuesta» en la respuesta del dueño a una reseña (0.56.0, función `review_reply`, económica; modulos.md M15):
 * propone el texto y una persona lo revisa y lo publica como siempre (`review.reply`). Nada se guarda ni se envía aquí.
 *
 * - La IA no inventa números (CLAUDE.md §3.6): toda cifra tiene que estar en los hechos (la reseña, el producto, el nombre
 *   de la tienda y su WhatsApp) y solo puede llevar el enlace de WhatsApp de la tienda. Si no, se le pide una vez que lo
 *   arregle; si vuelve a fallar, no se propone nada (`null`).
 * - Nunca promete devoluciones, descuentos, cupones, regalos ni compensaciones: eso lo decide una persona.
 * - De 1 a 3 estrellas: una disculpa breve y la forma de contacto de la tienda si la tiene (WhatsApp, o el contacto de la
 *   ficha del negocio). Hasta `MAX_CHARS` caracteres y con el tono de la marca si ya se aprendió.
 * - La reseña va sin correos ni teléfonos (`PiiScrubber`); del autor solo el nombre de pila que ya se publica.
 */
final class ReviewReplyDraft
{
    public const FEATURE = 'review_reply';

    public const MAX_CHARS = 600;

    /** Promesas que el borrador no puede hacer. */
    private const PROMISES = '/\b(reembols\w*|devoluci\w*|devolv\w*|descuent\w*|cup[oó]n\w*|regal[oa]\w*|obsequi\w*|gratis|gratuit\w*|sin costo|compensa\w*|bonifica\w*|reposici[oó]n|refund\w*|discount\w*|coupon\w*|free)\b/iu';

    public function __construct(private readonly AiGateway $ai, private readonly NumberValidator $numbers, private readonly BrandTone $tone) {}

    /** @throws AiUnavailable si la IA no está disponible */
    public function write(Review $review): ?string
    {
        $workspace = Workspace::query()->findOrFail($review->workspace_id);
        $profile = BusinessProfile::for($workspace);
        $store = trim($profile['name']) ?: (string) $workspace->name;
        $product = $review->external_product_id !== null
            ? Product::query()->where('site_id', $review->site_id)->where('external_id', $review->external_product_id)->value('name')
            : null;
        $contact = self::contact($profile);
        $facts = [
            'calificacion' => (int) $review->rating,
            'titulo' => self::scrub(mb_substr(trim(UntrustedText::safe((string) $review->title)), 0, 200)),
            'resena' => self::scrub(mb_substr(trim(UntrustedText::safe((string) $review->body)), 0, 1500)),
            'autor' => self::firstName((string) $review->author_name),
            'producto' => is_string($product) ? $product : '',
            'tienda' => $store,
            'contacto' => $contact,
        ];
        $allowed = array_values(array_filter(array_map('strval', $facts), fn (string $v) => $v !== ''));
        $tone = $this->tone->cached($workspace);
        $request = AiRequest::ask($review->workspace_id, self::FEATURE,
            self::system((int) $review->rating, is_string($tone['summary'] ?? null) ? (string) $tone['summary'] : ''),
            (string) json_encode(array_filter($facts, fn ($v) => $v !== '' && $v !== 0), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), self::schema());
        for ($try = 1; $try <= 2; $try++) {
            $result = $this->ai->generate($request);
            if ($result->refused()) {
                return null;
            }
            $candidate = trim((string) ($result->json['texto'] ?? $result->text));
            $problems = $this->problems($candidate, $allowed);
            if ($problems === []) {
                return $candidate;
            }
            $request = $request->followUp((string) json_encode(['texto' => $candidate], JSON_UNESCAPED_UNICODE),
                'La respuesta no se puede usar: '.implode('; ', $problems).'. Escríbela otra vez en menos de '.self::MAX_CHARS.' caracteres, sin cifras ni enlaces que no estén en los datos y sin prometer devoluciones, descuentos, cupones ni regalos.');
        }

        return null;
    }

    /**
     * Lo que impide usar el borrador (vacío si se puede usar).
     *
     * @param  list<string>  $facts
     * @return list<string>
     */
    public function problems(string $candidate, array $facts): array
    {
        if ($candidate === '' || mb_strlen($candidate) > self::MAX_CHARS) {
            return ['el texto quedó vacío o pasa de '.self::MAX_CHARS.' caracteres'];
        }
        $out = [];
        $check = $this->numbers->exact($candidate, $facts);
        if (! $check->ok()) {
            $out[] = 'cifras que no estaban: '.implode(', ', $check->unknown);
        }
        $extra = array_diff(ComposerRewrite::links($candidate), ComposerRewrite::links(implode("\n", $facts)));
        if ($extra !== []) {
            $out[] = 'enlaces que no estaban: '.implode(', ', $extra);
        }
        if (preg_match(self::PROMISES, $candidate, $m) === 1) {
            $out[] = 'promete algo que decide una persona («'.$m[0].'»)';
        }

        return $out;
    }

    public static function system(int $rating, string $tone): string
    {
        $task = $rating <= 3
            ? 'La reseña es de '.$rating.' estrellas: discúlpate en una frase, reconoce lo que le molestó sin discutir ni culpar al cliente y, si los datos traen `contacto`, invítalo a escribir por ahí para revisarlo (pon el contacto tal cual).'
            : 'La reseña es buena: agradece de forma concreta mencionando algo de lo que dijo, sin exagerar.';

        return 'Escribes la respuesta pública del negocio a una reseña de su tienda en línea, que se ve en la ficha del producto. '.$task.' '
            .'Reglas: de 1 a 3 frases y menos de '.self::MAX_CHARS.' caracteres; en el idioma de la reseña, en español neutro si es español; '
            .'puedes saludar por el nombre de `autor` si está; no inventes cifras, fechas, plazos, precios ni enlaces que no estén en los datos; '
            .'nunca prometas devoluciones, reembolsos, descuentos, cupones, regalos ni compensaciones; no pidas datos personales; no firmes; como mucho un emoji.'
            .($tone !== '' ? ' Tono de la marca: '.$tone : '')
            .' Devuelve solo el texto.';
    }

    /**
     * La forma de contacto de la tienda para una reseña baja: su WhatsApp (como enlace wa.me) o, si no, el contacto de la
     * ficha del negocio. Vacío si no tiene.
     *
     * @param  array{name: string, address: string, contact: string, whatsapp: string, logo_url: string}  $profile
     */
    private static function contact(array $profile): string
    {
        $digits = (string) preg_replace('/\D+/', '', $profile['whatsapp']);
        if (strlen($digits) >= 8 && strlen($digits) <= 15) {
            return 'https://wa.me/'.$digits;
        }

        return mb_substr(trim($profile['contact']), 0, 120);
    }

    /** «Ana R.» → «Ana»: el nombre de pila que ya se publica. */
    private static function firstName(string $author): string
    {
        $first = trim((string) strtok(trim($author), ' '));

        return mb_strlen($first) >= 2 && preg_match('/^\p{L}[\p{L}\'-]*$/u', $first) === 1 ? $first : '';
    }

    /** El texto sin correos ni teléfonos (`PiiScrubber`). */
    private static function scrub(string $text): string
    {
        $clean = PiiScrubber::scrub($text);

        return is_string($clean) ? $clean : '';
    }

    /** @return array<string, mixed> */
    private static function schema(): array
    {
        return ['type' => 'object', 'properties' => ['texto' => ['type' => 'string']], 'required' => ['texto'], 'additionalProperties' => false];
    }
}
