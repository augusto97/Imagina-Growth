<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Email\Mailbox;

use App\Domain\Messaging\Email\Reception\Reception;
use App\Domain\Messaging\Enums\Channel;
use App\Domain\Messaging\Models\ChannelAccount;
use App\Domain\Messaging\Models\InboundMailbox;
use App\Domain\Services\Leads\Support\LeadDefaults;
use App\Domain\Sites\Models\Site;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Pii\BlindIndex;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Las direcciones que reciben correos (0.96.0, docs/diseno/correo-que-entra.md §2). **La** forma de crearlas y de encontrarlas:
 *
 * - Cada una es una cuenta de la bandeja (`ChannelAccount`, proveedor `mailbox`) con su fila en `inbound_mailboxes`. Nunca envía: lo que se
 *   contesta sale por el correo del negocio (`MailReply`).
 * - La dirección es `tu-negocio-7k2m@correo.<la plataforma>`. No se repite en toda la plataforma ni se vuelve a usar: los correos de quien
 *   la tenía seguirían llegando a otro negocio.
 */
final class Mailboxes
{
    /** Sin letras ni números que se confunden al dictarlos (0 y o, 1, l e i). */
    private const ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    private const TRIES = 6;

    /** El dominio de la plataforma que recibe correos (Plataforma → Ajustes), o null si no se ha conectado. */
    public static function domain(): ?string
    {
        $domain = strtolower(trim((string) config('igr-messaging.inbound_mail.domain')));

        return $domain !== '' ? $domain : null;
    }

    /** ¿Ya se pueden recibir correos? Hasta que quien administra la plataforma lo deje listo, a los negocios no se les ofrece. */
    public static function ready(): bool
    {
        return Reception::ready();
    }

    /** La dirección a la que se reenvían los correos. */
    public static function address(InboundMailbox $box): string
    {
        $alias = self::alias();

        return ($alias !== null ? $alias.'+' : '').$box->local_part.'@'.(self::domain() ?? 'invalid');
    }

    /** Cuántas direcciones tienen conectadas los negocios: si el dominio cambia, a ellas deja de llegar. */
    public static function inUse(): int
    {
        return ChannelAccount::withoutWorkspaceScope()->where('provider', ChannelAccount::MAILBOX)->where('status', '!=', 'disconnected')->count();
    }

    /**
     * Lo de antes del «+» en todas las direcciones, si quien recibe solo entrega en una fija (Cloudflare en un subdominio):
     * `entra+tu-negocio-7k2m@…`. null con Amazon, que recibe en cualquiera.
     */
    private static function alias(): ?string
    {
        $alias = strtolower(trim((string) config('igr-messaging.inbound_mail.alias')));

        return $alias !== '' && Reception::via() === Reception::DOOR ? $alias : null;
    }

    /**
     * @param  string  $name  cómo la ve el equipo: «Ventas»
     * @param  string|null  $public  la dirección del negocio (ventas@…) desde la que se reenvía, si ya se sabe
     * @param  string|null  $provider  en qué servicio está (`MailHost`)
     */
    public static function create(Workspace $workspace, string $name, ?string $public = null, ?string $provider = null): InboundMailbox
    {
        $public = $public !== null ? BlindIndex::normalizeEmail($public) : null;
        $base = trim(Str::limit(Str::slug((string) $workspace->name), 30, ''), '-');
        for ($try = 1; ; $try++) {
            try {
                return DB::transaction(function () use ($workspace, $name, $public, $provider, $base): InboundMailbox {
                    $box = new InboundMailbox(['workspace_id' => $workspace->id, 'local_part' => ($base !== '' ? $base : 'negocio').'-'.self::code(),
                        'public_address' => $public, 'provider' => $provider]);
                    $box->id = strtoupper((string) Str::ulid());
                    $account = ChannelAccount::query()->create(['workspace_id' => $workspace->id, 'channel' => Channel::Email, 'provider' => ChannelAccount::MAILBOX,
                        'display_name' => $name, 'identity' => $public, 'external_id' => $box->id, 'status' => 'active', 'is_default' => false, 'config' => []]);
                    $box->channel_account_id = $account->id;
                    $box->save();

                    return $box;
                }, 3);
            } catch (UniqueConstraintViolationException $e) {
                if ($try >= self::TRIES) {
                    throw $e;
                }
            }
        }
    }

    /** La que recibe en esa dirección, de cualquier negocio. «…+algo@» llega a la misma, y con dirección fija la de verdad va después del «+». */
    public static function find(string $recipient): ?InboundMailbox
    {
        $local = self::localPart($recipient);

        return $local !== null ? InboundMailbox::withoutWorkspaceScope()->where('local_part', $local)->first() : null;
    }

    /** ¿Es la dirección a la que se reenvía este buzón? */
    public static function receivesAt(InboundMailbox $box, string $address): bool
    {
        return self::localPart($address) === $box->local_part;
    }

    /**
     * ¿Se lo mandaron directo a la dirección de la app, sin pasar por el correo del negocio? Llega igual, pero no dice que el reenvío funcione:
     * un reenvío deja «Para» como venía.
     *
     * @param  list<string>  $recipients  lo que dicen «Para» y «CC»
     */
    public static function cameDirect(InboundMailbox $box, array $recipients): bool
    {
        return ! in_array($box->public_address, $recipients, true) && array_filter($recipients, fn (string $a): bool => self::receivesAt($box, $a)) !== [];
    }

    /** Lo que identifica a un buzón en una dirección de las nuestras; null si no es de aquí. */
    private static function localPart(string $address): ?string
    {
        $email = BlindIndex::normalizeEmail($address);
        $at = (int) strrpos($email, '@');
        if ($at < 1 || substr($email, $at + 1) !== self::domain()) {
            return null;
        }
        $parts = explode('+', substr($email, 0, $at));

        return count($parts) > 1 && $parts[0] === self::alias() ? $parts[1] : $parts[0];
    }

    public static function of(ChannelAccount $account): ?InboundMailbox
    {
        return $account->isMailbox() ? InboundMailbox::withoutWorkspaceScope()->where('workspace_id', $account->workspace_id)->where('channel_account_id', $account->id)->first() : null;
    }

    public static function account(InboundMailbox $box): ?ChannelAccount
    {
        return ChannelAccount::withoutWorkspaceScope()->where('workspace_id', $box->workspace_id)->where('id', $box->channel_account_id)->first();
    }

    /** Se vuelve a conectar o ahora es de otra dirección: hasta que llegue el primero no se sabe si reenvía, y lo que se avisó era de antes (`MailSilence`). */
    public static function startOver(InboundMailbox $box): void
    {
        $box->forceFill(['verified_at' => null])->save();
        self::account($box)?->forceFill(['problem' => null, 'problem_since' => null, 'alert_state' => null, 'alert_sent_at' => null])->save();
    }

    /**
     * Los dominios y las direcciones del negocio: quien escribe desde ahí es el negocio mismo (el formulario de su web, un compañero que
     * reenvía), no un cliente. De un correo gratuito, solo la dirección: medio mundo tiene uno de Gmail. También el correo de la plataforma: el
     * aviso «te escribieron» que llega al buzón que se reenvía no puede volverse otro chat, que avisaría otra vez.
     *
     * @return list<string>
     */
    public static function own(Workspace $workspace): array
    {
        $addresses = InboundMailbox::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->whereNotNull('public_address')->pluck('public_address')->all();
        foreach (ChannelAccount::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->where('channel', Channel::Email->value)->sends()->notRemoved()->get() as $account) {
            array_push($addresses, $account->credential('from_email'), $account->credential('reply_to'), $account->credential('domain'));
        }
        foreach (Site::withoutWorkspaceScope()->where('workspace_id', $workspace->id)->get(['id', 'workspace_id', 'host', 'domains']) as $site) {
            array_push($addresses, $site->host, ...array_filter((array) $site->domains, 'is_string'));
        }
        $addresses[] = config('mail.from.address');
        $own = [(string) self::domain()];
        foreach ($addresses as $one) {
            $one = BlindIndex::normalizeEmail((string) $one);
            $domain = (string) preg_replace('/^www\.|:\d+$/', '', str_contains($one, '@') ? substr((string) strrchr($one, '@'), 1) : $one);
            array_push($own, ...(str_contains($one, '@') ? [$one] : []), ...(in_array($domain, LeadDefaults::FREE_EMAIL_DOMAINS, true) ? [] : [$domain]));
        }

        return array_values(array_unique(array_filter($own, fn (string $o): bool => $o !== '' && str_contains($o, '.'))));
    }

    /** @param list<string> $own `own()` */
    public static function isOwn(string $email, array $own): bool
    {
        return in_array($email, $own, true) || in_array(substr((string) strrchr($email, '@'), 1), $own, true);
    }

    private static function code(): string
    {
        $code = '';
        for ($i = 0; $i < 4; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $code;
    }
}
