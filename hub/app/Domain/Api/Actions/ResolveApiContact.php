<?php

declare(strict_types=1);

namespace App\Domain\Api\Actions;

use App\Domain\Contacts\Models\Contact;
use App\Domain\Identity\IdentityInput;
use App\Domain\Identity\IdentityResolver;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Phone\Phone;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Crea o une un contacto con los datos que manda la API (la misma resolución de identidad
 * de la ingesta: correo y teléfono con índice ciego). Devuelve el contacto y si es nuevo.
 */
final class ResolveApiContact
{
    public function __construct(private readonly IdentityResolver $identity) {}

    /**
     * El sitio con el que se registra la identidad: el pedido o el primero conectado. Null si no hay (un negocio que solo
     * vende por WhatsApp crea contactos y leads igual, 0.80.0) o si el que piden no existe (`missing`).
     */
    public static function site(?string $publicId): ?Site
    {
        if ($publicId !== null && $publicId !== '') {
            return Site::findByPublicId($publicId);
        }

        return Site::query()->whereIn('status', [Site::STATUS_CONNECTED, Site::STATUS_DEGRADED])->orderBy('created_at')->first()
            ?? Site::query()->orderBy('created_at')->first();
    }

    /** ¿Pidieron un sitio que no existe en este negocio? */
    public static function missing(?string $publicId, ?Site $site): bool
    {
        return $site === null && $publicId !== null && $publicId !== '';
    }

    /** El sitio de una página, por su dominio; null si ninguno la tiene. */
    public static function siteOf(string $url): ?Site
    {
        $host = preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
        if ($host === null || $host === '') {
            return null;
        }
        $same = fn (mixed $h): bool => is_string($h) && preg_replace('/^www\./', '', strtolower($h)) === $host;

        return Site::query()->orderBy('created_at')->get()->first(fn (Site $s) => $same($s->host) || array_filter((array) ($s->domains ?? []), $same) !== []);
    }

    /**
     * @param  array{email?: string|null, phone?: string|null, first_name?: string|null, last_name?: string|null, city?: string|null, country?: string|null, overwrite?: bool}  $data
     * @return array{0: Contact, 1: bool}
     */
    public function handle(Workspace $workspace, ?Site $site, array $data): array
    {
        $email = isset($data['email']) && filter_var(trim((string) $data['email']), FILTER_VALIDATE_EMAIL) ? trim((string) $data['email']) : null;
        $country = isset($data['country']) ? strtoupper((string) $data['country']) : null;
        $phone = isset($data['phone']) ? Phone::toE164((string) $data['phone'], $country ?? (string) $workspace->setting('default_phone_country', $workspace->country)) : null;
        if ($email === null && $phone === null) {
            throw new InvalidArgumentException(__('Escribe un correo o un WhatsApp válido.'));
        }
        $resolved = $this->identity->resolve($workspace, $site, new IdentityInput(
            email: $email,
            phone: $phone,
            firstName: isset($data['first_name']) ? mb_substr(trim((string) $data['first_name']), 0, 80) : null,
            lastName: isset($data['last_name']) ? mb_substr(trim((string) $data['last_name']), 0, 80) : null,
            city: $data['city'] ?? null,
            country: $country,
            overwriteProfile: (bool) ($data['overwrite'] ?? false),
        ), CarbonImmutable::now());

        return [Contact::query()->findOrFail((string) $resolved['contact_id']), (bool) $resolved['created']];
    }
}
