<?php

declare(strict_types=1);

namespace App\Domain\SalesQuotes\Page;

use App\Domain\Messaging\WebChat\Verify\ChatChecks;
use App\Domain\Messaging\WebChat\Verify\CheckCode;
use App\Domain\Messaging\WebChat\Verify\CheckRules;
use App\Domain\SalesQuotes\Exceptions\QuoteRefused;
use App\Domain\SalesQuotes\Models\SalesQuote;
use App\Domain\SalesQuotes\Notices\QuoteCode;
use App\Domain\SalesQuotes\QuoteAcceptance;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Net\PublicLimit;
use App\Support\Tenancy\RedisKey;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Entre firmar y quedar aceptada, cuando el negocio pide un código (0.92.0, docs/diseno/venta-en-el-chat.md §2.3).
 *
 * - **Lo que firmó espera cifrado una hora** y se borra solo: el código llega a otra app, y al volver el navegador puede haber cargado la
 *   página otra vez. Cada firma tiene su `step`; nadie que tenga el enlace puede cambiar lo que otro firmó.
 * - **El código es de la cotización**, no de la firma: si corrige su nombre y firma otra vez, sirve el que ya le llegó. Vale 10 minutos y 5
 *   intentos, y solo el último (`igr-public.chat_check`, los mismos topes del chat de la web). Aquí solo queda su huella.
 *
 * @phpstan-type Signed array{v: int, con: list<string>, nombre: string, firma: string|null}
 * @phpstan-type Sent array{channel: string, to: string, hash: string, at: int, until: int, times: int}
 */
final class AcceptCode
{
    private const KEEP_SECONDS = 3600;

    /** Códigos de una cotización en un día: con el enlace no se le llena el teléfono a nadie. */
    private const PER_DAY = 6;

    /** Firmas de una cotización que esperan su código a la vez: quien tenga el enlace no llena la memoria firmando sin parar. */
    public const WAITING = 8;

    public function __construct(private readonly QuoteCode $message) {}

    /** ¿Hay a dónde mandárselo? */
    public function reaches(Workspace $ws, SalesQuote $q): bool
    {
        return $this->message->ways($ws, $q) !== [];
    }

    /**
     * Firmó: se guarda aparte y le llega el código, si no tiene uno que sirva. Null: no salió por ningún lado.
     *
     * @return string|null con qué se vuelve a este paso
     */
    public function ask(Workspace $ws, SalesQuote $q, QuoteAcceptance $by, string $network): ?string
    {
        $step = strtolower((string) Str::ulid());
        self::keep($ws, $q, $step, ['v' => (int) $by->version, 'con' => $by->chosen ?? [], 'nombre' => (string) $by->name, 'firma' => $by->signature]);
        if (! $this->alive($ws, $q, $this->sent($ws, $q)) && $this->deliver($ws, $q, null, $network) === false) {
            Cache::forget(self::key($ws, 'sign:'.$q->id.':'.$step));

            return null;
        }

        return $step;
    }

    /**
     * Lo que firmó en ese paso, si todavía espera.
     *
     * @return Signed|null
     */
    public function signed(Workspace $ws, SalesQuote $q, mixed $step): ?array
    {
        /** @var Signed|null */
        return is_string($step) && preg_match('/^[0-9a-z]{26}$/', $step) === 1 ? self::get($ws, 'sign:'.$q->id.':'.$step) : null;
    }

    /**
     * Lo que se le muestra mientras lo busca.
     *
     * @return array{step: string, channel: string|null, to: string, alive: bool, again: bool, wait: int, ways: array<string, string>}
     */
    public function view(Workspace $ws, SalesQuote $q, string $step): array
    {
        $sent = $this->sent($ws, $q);

        return ['step' => $step, 'channel' => $sent['channel'] ?? null, 'to' => $sent['to'] ?? '', 'alive' => $this->alive($ws, $q, $sent), 'again' => ($sent['times'] ?? 0) > 1,
            'wait' => PublicLimit::blocked(self::key($ws, 'again:'.$q->id.':'.($sent['channel'] ?? '')), 1) ?? 0, 'ways' => $this->message->ways($ws, $q)];
    }

    /** «Mandar otro», por el mismo lado o por el otro. El de antes deja de servir. Devuelve por qué no se pudo, si no se pudo. */
    public function again(Workspace $ws, SalesQuote $q, mixed $channel, string $network): ?string
    {
        $wait = $this->deliver($ws, $q, is_string($channel) ? $channel : null, $network);

        return match (true) {
            $wait === true => null,
            $wait === false => (string) __('No pudimos mandarte otro código. Inténtalo en unos minutos o escríbele a :business.', ['business' => QuotePage::business($ws)]),
            $wait <= 60 => (string) __('Espera :seconds segundos para pedir otro.', ['seconds' => $wait]),
            default => (string) __('Espera unos minutos para pedir otro. Si no te llega, escríbele a :business.', ['business' => QuotePage::business($ws)]),
        };
    }

    /**
     * Escribió el código. Si es, lo que firmó ya comprobado; si no, qué decirle.
     *
     * @param  Signed  $signed
     *
     * @throws QuoteRefused
     */
    public function confirm(Workspace $ws, SalesQuote $q, array $signed, mixed $typed): QuoteAcceptance|string
    {
        $code = CheckCode::clean($typed);
        if ($code === null) {
            return (string) __('Escribe los seis números del código.');
        }
        $sent = $this->sent($ws, $q);
        if ($sent === null || ! $this->alive($ws, $q, $sent)) {
            return ChatChecks::wrongCode(0);
        }
        $left = CheckRules::get('attempts', 5) - RateLimiter::hit(self::key($ws, 'tries:'.$q->id), self::KEEP_SECONDS); // se cuenta antes de mirar: diez a la vez no son diez intentos
        if ($left < 0 || ! hash_equals($sent['hash'], CheckCode::hash('sqt:'.$q->id, $code))) {
            return ChatChecks::wrongCode($left);
        }

        return QuoteAcceptance::contact($signed['v'], $signed['con'], $signed['nombre'], $signed['firma'], $sent['channel']);
    }

    /** Quedó aceptada: lo que esperaba ya no hace falta. */
    public function done(Workspace $ws, SalesQuote $q, string $step): void
    {
        foreach ([$step, ...self::waiting($ws, $q)] as $signed) {
            Cache::forget(self::key($ws, 'sign:'.$q->id.':'.$signed));
        }
        Cache::forget(self::key($ws, 'signs:'.$q->id));
        Cache::forget(self::key($ws, 'code:'.$q->id));
    }

    /**
     * @param  string|null  $channel  por dónde lo pidió; null: por el primero que se pueda
     * @return bool|int salió, no salió, o los segundos que faltan para pedir otro
     */
    private function deliver(Workspace $ws, SalesQuote $q, ?string $channel, string $network): bool|int
    {
        $ways = $this->message->ways($ws, $q);
        $ways = $channel !== null ? array_intersect_key($ways, [$channel => 1]) : $ways;
        if ($ways === []) {
            return false;
        }
        // La espera es por el mismo lado: si vio que ese WhatsApp no lo tiene a la mano, pedirlo al correo es ya.
        $again = fn (string $way): string => self::key($ws, 'again:'.$q->id.':'.$way);
        $first = array_key_first($ways);
        $wait = PublicLimit::attempt([
            [$again($first), 1, CheckRules::get('resend_seconds', 30)],
            [self::key($ws, 'hour:'.$q->id), CheckRules::get('per_chat_per_hour', 3), 3600],
            [self::key($ws, 'day:'.$q->id), self::PER_DAY, 86400],
            // Los mismos contadores del chat de la web: entre los dos, un negocio no manda códigos sin parar.
            [RedisKey::for($ws->id, 'chat-check:all'), CheckRules::get('per_workspace_per_hour', 200), 3600],
            [RedisKey::for($ws->id, 'chat-check:net:'.$network), CheckRules::get('per_network_per_hour', 20), 3600],
        ]);
        if ($wait !== null) {
            return $wait;
        }
        $before = $this->sent($ws, $q);
        foreach ($ways as $way => $to) {
            $code = CheckCode::make();
            if ($this->message->send($ws, $q, $way, $code)) {
                if ($way !== $first) {
                    RateLimiter::hit($again($way), CheckRules::get('resend_seconds', 30));
                }
                RateLimiter::clear(self::key($ws, 'tries:'.$q->id));
                self::put($ws, 'code:'.$q->id, ['channel' => $way, 'to' => $to, 'hash' => CheckCode::hash('sqt:'.$q->id, $code), 'at' => now()->getTimestamp(),
                    'until' => now()->addMinutes(CheckRules::get('minutes', 10))->getTimestamp(), 'times' => ($before['times'] ?? 0) + 1]);

                return true;
            }
        }
        RateLimiter::clear($again($first)); // no salió ninguno: que pueda intentarlo ya

        return false;
    }

    /** @return Sent|null el último que se le mandó */
    private function sent(Workspace $ws, SalesQuote $q): ?array
    {
        /** @var Sent|null */
        return self::get($ws, 'code:'.$q->id);
    }

    /** @param Sent|null $sent */
    private function alive(Workspace $ws, SalesQuote $q, ?array $sent): bool
    {
        return $sent !== null && $sent['until'] > now()->getTimestamp() && PublicLimit::blocked(self::key($ws, 'tries:'.$q->id), CheckRules::get('attempts', 5)) === null;
    }

    /** @param Signed $signed lo que espera el código; la firma más vieja de esa cotización deja su lugar */
    private static function keep(Workspace $ws, SalesQuote $q, string $step, array $signed): void
    {
        $waiting = [...self::waiting($ws, $q), $step];
        foreach (array_splice($waiting, 0, max(0, count($waiting) - self::WAITING)) as $old) {
            Cache::forget(self::key($ws, 'sign:'.$q->id.':'.$old));
        }
        self::put($ws, 'signs:'.$q->id, ['steps' => $waiting]);
        self::put($ws, 'sign:'.$q->id.':'.$step, $signed);
    }

    /** @return list<string> los pasos de las firmas que esperan, de la más vieja a la de ahora */
    private static function waiting(Workspace $ws, SalesQuote $q): array
    {
        return array_values(array_filter((array) (self::get($ws, 'signs:'.$q->id)['steps'] ?? []), is_string(...)));
    }

    /** @param array<string, mixed> $value */
    private static function put(Workspace $ws, string $what, array $value): void
    {
        Cache::put(self::key($ws, $what), Crypt::encryptString((string) json_encode($value)), self::KEEP_SECONDS);
    }

    /** @return array<string, mixed>|null */
    private static function get(Workspace $ws, string $what): ?array
    {
        $sealed = Cache::get(self::key($ws, $what));
        try {
            $value = is_string($sealed) ? json_decode(Crypt::decryptString($sealed), true) : null;
        } catch (DecryptException) {
            return null; // se cambió la clave de la app: es como si hubiera vencido
        }

        return is_array($value) ? $value : null;
    }

    private static function key(Workspace $ws, string $what): string
    {
        return RedisKey::for($ws->id, 'quote-accept:'.$what);
    }
}
