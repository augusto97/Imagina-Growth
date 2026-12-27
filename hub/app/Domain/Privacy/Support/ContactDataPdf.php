<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Support;

use App\Domain\Cases\Support\CaseTexts;
use App\Domain\Contacts\Models\ContactField;
use App\Domain\Contacts\Support\ContactFieldValues;
use App\Domain\Surveys\Support\HdyhauAnswers;
use App\Domain\Workspaces\Models\Workspace;
use App\Support\Tenancy\CurrentWorkspace;
use App\Support\Tenancy\WorkspaceLocale;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Spatie\LaravelPdf\Facades\Pdf;
use Throwable;

/**
 * La copia de sus datos que una persona puede leer (0.78.0, cumplimiento.md §9): el mismo contenido del archivo técnico
 * (`ExportContactData`), en un PDF en español y ordenado por temas. Se arma al descargarla, así no queda otra copia guardada.
 * De lo que puede ser muy largo van los más recientes y dice cuántos hay en total: el archivo técnico los trae todos.
 */
final class ContactDataPdf
{
    private const MAX_ROWS = 200;

    private const MAX_MESSAGES = 500;

    /** @param array<string, mixed> $data lo que devolvió `ExportContactData` */
    public function bytes(Workspace $workspace, array $data): string
    {
        return WorkspaceLocale::run($workspace, fn (): string => Pdf::view('privacy.contact-data-pdf', self::view($workspace, $data))->format('a4')->generatePdfContent());
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{business: string, person: string, generated: string, facts: list<array{0: string, 1: string}>, sections: list<array{title: string, total: int, shown: int, head: list<string>, rows: list<list<string>>}>, messages: list<array{at: string, who: string, text: string}>, messages_total: int}
     */
    public static function view(Workspace $workspace, array $data): array
    {
        $tz = (string) $workspace->timezone;
        $day = fn (mixed $v): string => self::date($v, $tz, 'D MMM YYYY');
        $time = fn (mixed $v): string => self::date($v, $tz, 'D MMM YYYY, h:mm a');
        $list = fn (string $key): array => self::rows($data[$key] ?? []);
        $money = fn (mixed $v, mixed $currency): string => self::money($v, (string) ($currency ?? $workspace->currency));
        $loyalty = is_array($data['loyalty'] ?? null) ? $data['loyalty'] : [];
        $profile = is_array($data['profile'] ?? null) ? $data['profile'] : [];

        $forms = [];
        foreach ([['form_submissions', 'created_at', 'form'], ['landing_submissions', 'created_at', 'page'], ['ad_leads', 'received_at', 'form'], ['surveys', 'created_at', null]] as [$key, $at, $name]) {
            foreach ($list($key) as $f) {
                $forms[] = [(string) ($f[$at] ?? ''), $name === null ? (string) __('Encuesta') : self::plain($f[$name] ?? ''), self::answers($f['answers'] ?? [])];
            }
        }
        usort($forms, fn (array $a, array $b) => strcmp($a[0], $b[0]));

        $remembered = [];
        foreach ($list('ai_memory') as $memory) {
            foreach ([...(array) ($memory['facts'] ?? []), $memory['pending'] ?? ''] as $fact) {
                if (self::plain($fact) !== '') {
                    $remembered[] = [self::plain($fact)];
                }
            }
        }

        $sections = array_values(array_filter([
            self::section(__('Permisos para escribirte'), [__('Canal'), __('Estado'), __('Desde'), __('Dónde')], array_map(fn (array $c) => [
                self::channel($c['channel'] ?? ''),
                match ($c['status'] ?? '') {
                    'granted' => (string) __('Aceptaste'),
                    'revoked' => (string) __('Te diste de baja'),
                    default => (string) __('Por confirmar'),
                },
                $day(($c['status'] ?? '') === 'revoked' ? ($c['revoked_at'] ?? null) : ($c['granted_at'] ?? null)), self::source($c['source'] ?? ''),
            ], $list('consents'))),
            self::section(__('Pedidos'), [__('Pedido'), __('Fecha'), __('Estado'), __('Qué compraste'), __('Total')], array_map(fn (array $o) => [
                self::plain($o['number'] ?? ''), $day($o['created_at'] ?? null), self::label('order_status', $o['status'] ?? ''),
                implode("\n", array_map(fn (array $i) => (float) ($i['qty'] ?? 0).' × '.self::plain($i['name'] ?? ''), self::rows($o['items'] ?? []))), $money($o['total'] ?? null, $o['currency'] ?? null),
            ], $list('orders'))),
            self::section(__('Suscripciones'), [__('Suscripción'), __('Estado'), __('Valor'), __('Próximo pago')], array_map(fn (array $u) => [
                self::plain($u['external_id'] ?? ''), self::subscription($u['status'] ?? ''), $money($u['total'] ?? null, $u['currency'] ?? null), ($u['status'] ?? '') === 'active' ? $day($u['next_payment_at'] ?? null) : '',
            ], $list('subscriptions'))),
            self::section(__('Pagos'), [__('Fecha'), __('Concepto'), __('Valor'), __('Pagado el')], array_map(fn (array $p) => [
                $day($p['created_at'] ?? null), self::plain($p['concept'] ?? ''), $money($p['amount'] ?? null, $p['currency'] ?? null), $day($p['paid_at'] ?? null) ?: (string) __('Sin pagar'),
            ], $list('payment_links'))),
            self::section(__('Citas'), [__('Fecha'), __('Servicio'), __('Estado'), __('Lo que respondiste')], array_map(fn (array $a) => [
                $time($a['starts_at'] ?? null), self::plain($a['service'] ?? ''), self::appointment($a['status'] ?? ''), self::answers($a['answers'] ?? []),
            ], $list('appointments'))),
            self::section(__('Horas que apartaste sin confirmar'), [__('Fecha'), __('Servicio'), __('Valor'), __('Lo que respondiste')], array_map(fn (array $h) => [
                $time($h['starts_at'] ?? null), self::plain($h['service'] ?? ''), $money($h['price'] ?? null, $h['currency'] ?? null), self::answers($h['answers'] ?? []),
            ], $list('held_times'))),
            self::section(__('Paquetes de sesiones'), [__('Fecha'), __('Paquete'), __('Sesiones'), __('Valor')], array_map(fn (array $p) => [
                $day($p['paid_at'] ?? null), self::plain($p['name'] ?? ''),
                (string) __(':used usadas de :total. Disponibles: :available.', ['used' => (int) ($p['used'] ?? 0), 'total' => (int) ($p['total'] ?? 0), 'available' => (int) ($p['available'] ?? 0)]),
                $money($p['price'] ?? null, $p['currency'] ?? null),
            ], $list('packages'))),
            self::section(__('Preguntas que respondiste por el chat'), [__('Fecha'), __('Preguntas'), __('Lo que respondiste')], array_map(fn (array $q) => [
                $day($q['created_at'] ?? null), self::plain($q['name'] ?? ''), self::answers($q['answers'] ?? []),
            ], $list('chat_questions'))),
            self::section(__('Solicitudes de información'), [__('Fecha'), __('Interés'), __('Por dónde'), __('Lo que contaste')], array_map(fn (array $l) => [
                $day($l['created_at'] ?? null), self::plain($l['service'] ?? ''), self::label('origin', $l['origin'] ?? ''), self::answers((array) ($l['brief'] ?? []) + (array) ($l['qualification'] ?? [])),
            ], $list('leads'))),
            self::section(__('Cotizaciones'), [__('Fecha'), __('Cotizador'), __('Lo que respondiste'), __('Estimado')], array_map(fn (array $q) => [
                $day($q['created_at'] ?? null), self::plain($q['calculator'] ?? ''), self::answers($q['answers'] ?? []),
                implode(' – ', array_filter([$money($q['estimate_min'] ?? null, $q['currency'] ?? null), $money($q['estimate_max'] ?? null, $q['currency'] ?? null)])),
            ], $list('quotes'))),
            self::section(__('Tus casos y reclamos'), [__('Fecha'), __('Número'), __('Qué pasó'), __('Lo que te respondieron')], array_map(fn (array $c) => [
                $day($c['received_at'] ?? null), self::plain($c['number'] ?? '').' · '.CaseTexts::kind((string) ($c['kind'] ?? '')),
                trim(self::plain($c['subject'] ?? '')."\n".self::plain($c['what'] ?? '')), self::plain($c['answer'] ?? $c['cancel_reason'] ?? ''),
            ], $list('support_cases'))),
            self::section(__('Cotizaciones que recibiste'), [__('Fecha'), __('Número'), __('Qué incluye'), __('Total'), __('Lo que respondiste')], array_map(fn (array $q) => [
                $day($q['sent_at'] ?? null), self::plain($q['number'] ?? ''),
                implode("\n", array_map(fn (array $i) => (float) ($i['quantity'] ?? 0).' × '.self::plain($i['name'] ?? ''), self::rows($q['items'] ?? []))), $money($q['total'] ?? null, $q['currency'] ?? null),
                match (true) {
                    ($q['accepted_at'] ?? null) !== null => (string) __('La aceptaste el :date', ['date' => $day($q['accepted_at'])]),
                    ($q['declined_at'] ?? null) !== null => trim((string) __('Dijiste que no')."\n".self::plain($q['decline_note'] ?? '')),
                    default => '',
                },
            ], $list('sales_quotes'))),
            self::section(__('Formularios y encuestas'), [__('Fecha'), __('Formulario'), __('Lo que respondiste')], array_map(fn (array $f) => [$day($f[0]), $f[1], $f[2]], $forms)),
            self::section(__('Reseñas'), [__('Fecha'), __('Calificación'), __('Lo que escribiste')], array_map(fn (array $r) => [
                $day($r['created_at'] ?? null), is_numeric($r['rating'] ?? null) ? $r['rating'].'/5' : '', trim(self::plain($r['title'] ?? '')."\n".self::plain($r['body'] ?? '')),
            ], $list('reviews'))),
            self::section(__('Puntos y saldo a favor'), [__('Fecha'), __('Qué'), __('Movimiento')], array_map(fn (array $m) => [
                $day($m['created_at'] ?? null), (string) (($m['kind'] ?? '') === 'wallet' ? __('Saldo') : __('Puntos')), ((float) ($m['delta'] ?? 0) > 0 ? '+' : '').(float) ($m['delta'] ?? 0),
            ], self::rows($loyalty['ledger'] ?? []))),
            self::section(__('Cupones que recibiste'), [__('Cupón'), __('Fecha'), __('Vence')], array_map(fn (array $c) => [
                self::plain($c['code'] ?? ''), $day($c['created_at'] ?? null), $day($c['expires_at'] ?? null),
            ], $list('coupons'))),
            self::section(__('Llamadas de WhatsApp'), [__('Fecha'), __('Quién llamó'), __('Duración')], array_map(fn (array $c) => [
                $time($c['started_at'] ?? null), (string) (($c['direction'] ?? '') === 'in' ? __('Tú') : __('El negocio')),
                (int) ($c['duration_seconds'] ?? 0) > 0 ? gmdate('H:i:s', (int) $c['duration_seconds']) : (string) __('Sin contestar'),
            ], $list('calls'))),
            self::section(__('Otros correos que mandaste'), [__('Fecha'), __('Asunto')], array_map(fn (array $e) => [
                $time($e['received_at'] ?? null), self::plain($e['subject'] ?? '') ?: (string) __('Sin asunto'),
            ], $list('other_emails'))),
            self::section(__('Lo que el asistente anotó de tus chats'), [__('Dato')], $remembered),
            self::section(__('Copias en hojas de cálculo del negocio'), [__('Qué guarda'), __('Filas'), __('Desde')], array_map(fn (array $s) => [
                self::plain($s['what'] ?? ''), (string) (int) ($s['rows'] ?? 0), $day($s['since'] ?? null),
            ], $list('spreadsheets'))),
            self::section(__('Páginas del sitio que visitaste'), [__('Página'), __('Veces'), __('Última vez')], self::visits($list('events'), $day), sorted: true),
        ]));

        $messages = array_values(array_filter($list('messages'), fn (array $m) => trim((string) ($m['text'] ?? '')) !== ''));
        $business = is_array($data['workspace'] ?? null) ? $data['workspace'] : [];

        return [
            'business' => (string) (($business['legal_name'] ?? null) ?: ($business['name'] ?? $workspace->name)),
            'person' => trim(self::plain($profile['first_name'] ?? '').' '.self::plain($profile['last_name'] ?? '')) ?: self::plain($profile['email'] ?? $profile['phone'] ?? ''),
            'generated' => $time($data['generated_at'] ?? null),
            'facts' => self::facts($profile, $loyalty, $day),
            'sections' => $sections,
            'messages' => array_map(fn (array $m) => [
                'at' => $time($m['created_at'] ?? null), 'who' => (($m['direction'] ?? '') === 'in' ? __('Tú') : __('El negocio')).' · '.self::channel($m['channel'] ?? ''), 'text' => (string) $m['text'],
            ], array_slice($messages, -self::MAX_MESSAGES)),
            'messages_total' => count($messages),
        ];
    }

    /**
     * @param  array<string, mixed>  $profile
     * @param  array<string, mixed>  $loyalty
     * @param  callable(mixed): string  $day
     * @return list<array{0: string, 1: string}>
     */
    private static function facts(array $profile, array $loyalty, callable $day): array
    {
        $rows = [
            [__('Nombre'), trim(self::plain($profile['first_name'] ?? '').' '.self::plain($profile['last_name'] ?? ''))],
            [__('Correo'), self::plain($profile['email'] ?? '')],
            [__('Teléfono'), self::plain($profile['phone'] ?? '')],
            [__('Ciudad'), self::plain([$profile['city'] ?? '', $profile['region_code'] ?? '', $profile['country'] ?? ''])],
            [__('Cumpleaños'), $day($profile['birthday'] ?? null)],
            [__('Cómo nos conociste'), (string) HdyhauAnswers::text(HdyhauAnswers::labels((string) app(CurrentWorkspace::class)->id()), $profile['hdyhau'] ?? null)],
            [__('Etiquetas'), self::plain($profile['tags'] ?? [])],
        ];
        $labels = ContactField::query()->pluck('label', 'key')->all();
        foreach ((array) ($profile['custom_attributes'] ?? []) as $key => $value) {
            $rows[] = [(string) ($labels[$key] ?? Str::headline((string) $key)), ContactFieldValues::display($value)];
        }
        if ((int) ($loyalty['points_balance'] ?? 0) !== 0) {
            $rows[] = [__('Puntos'), number_format((int) $loyalty['points_balance'], 0, ',', '.')];
        }
        $rows[] = [__('Te conocemos desde'), $day($profile['first_seen_at'] ?? null)];

        return array_values(array_map(fn (array $r) => [(string) $r[0], $r[1]], array_filter($rows, fn (array $r) => $r[1] !== '')));
    }

    /**
     * Una tabla, con los más recientes primero (las filas llegan de la más vieja a la más nueva), o null si no hay nada.
     *
     * @param  list<string>  $head
     * @param  list<list<string>>  $rows
     * @return array{title: string, total: int, shown: int, head: list<string>, rows: list<list<string>>}|null
     */
    private static function section(string $title, array $head, array $rows, bool $sorted = false): ?array
    {
        if ($rows === []) {
            return null;
        }
        $shown = array_slice($sorted ? $rows : array_reverse($rows), 0, self::MAX_ROWS);

        return ['title' => $title, 'total' => count($rows), 'shown' => count($shown), 'head' => $head, 'rows' => $shown];
    }

    /**
     * Las páginas que vio, de la más visitada a la menos.
     *
     * @param  list<array<string, mixed>>  $events
     * @param  callable(mixed): string  $day
     * @return list<list<string>>
     */
    private static function visits(array $events, callable $day): array
    {
        $count = [];
        $last = [];
        foreach ($events as $event) {
            $path = self::plain($event['path'] ?? '');
            if (($event['event'] ?? '') === 'page.viewed' && $path !== '') {
                $count[$path] = ($count[$path] ?? 0) + 1;
                $last[$path] = max($last[$path] ?? '', self::plain($event['occurred_at'] ?? ''));
            }
        }
        arsort($count);

        return array_map(fn ($path) => [(string) $path, (string) $count[$path], $day($last[$path])], array_keys($count));
    }

    /** @return list<array<string, mixed>> */
    private static function rows(mixed $value): array
    {
        return array_values(array_filter((array) $value, 'is_array'));
    }

    /** «pregunta: respuesta», una por línea, sea cual sea la forma en que se guardó. */
    private static function answers(mixed $answers): string
    {
        $lines = [];
        foreach ((array) $answers as $key => $value) {
            $question = is_array($value) && isset($value['question']) ? self::plain($value['question']) : (is_string($key) ? $key : '');
            $answer = self::plain(is_array($value) && array_key_exists('answer', $value) ? $value['answer'] : $value);
            if ($answer !== '') {
                $lines[] = ($question !== '' ? $question.': ' : '').$answer;
            }
        }

        return implode("\n", $lines);
    }

    private static function money(mixed $value, string $currency): string
    {
        return is_numeric($value) ? $currency.' '.number_format((float) $value, in_array($currency, ['COP', 'CLP'], true) ? 0 : 2, ',', '.') : '';
    }

    private static function date(mixed $value, string $tz, string $format): string
    {
        if (! is_string($value) || $value === '') {
            return '';
        }
        try {
            // Un cumpleaños no tiene hora: no se corre de día al pasarlo a la zona del negocio.
            $at = CarbonImmutable::parse($value, 'UTC');

            return (strlen($value) === 10 ? $at : $at->setTimezone($tz))->settings(['locale' => 'es'])->isoFormat($format);
        } catch (Throwable) {
            return $value;
        }
    }

    private static function plain(mixed $value): string
    {
        return match (true) {
            is_bool($value) => (string) ($value ? __('Sí') : __('No')),
            is_array($value) => implode(', ', array_filter(array_map(self::plain(...), $value), fn (string $v) => $v !== '')),
            is_scalar($value) => trim((string) $value),
            default => '',
        };
    }

    /** Las palabras que ya usa la app para estos estados. */
    private static function label(string $group, mixed $key): string
    {
        $line = "imagina_base.{$group}.".self::plain($key);
        $text = __($line);

        return is_string($text) && $text !== $line ? $text : self::plain($key);
    }

    private static function channel(mixed $channel): string
    {
        return (string) match ($channel) {
            'whatsapp' => 'WhatsApp',
            'email' => __('Correo'),
            'sms' => 'SMS',
            'instagram' => 'Instagram',
            'messenger' => 'Messenger',
            'web' => __('Chat del sitio'),
            'push' => __('Avisos del navegador'),
            default => self::plain($channel),
        };
    }

    private static function source(mixed $source): string
    {
        return (string) match (true) {
            $source === 'checkout' => __('Al comprar'),
            in_array($source, ['form', 'widget', 'landing'], true) => __('En un formulario'),
            in_array($source, ['whatsapp_reply', 'web_chat'], true) => __('En el chat'),
            in_array($source, ['unsubscribe', 'preference_center'], true) => __('En el enlace de un mensaje'),
            $source === 'import' => __('En una lista del negocio'),
            default => __('Registrado por el negocio'),
        };
    }

    /** El estado de una suscripción de la tienda, en palabras (los de WooCommerce). */
    private static function subscription(mixed $status): string
    {
        return (string) match ($status) {
            'active' => __('Activa'),
            'on-hold' => __('En pausa'),
            'pending-cancel' => __('Cancelada: termina con lo que ya pagaste'),
            'cancelled' => __('Cancelada'),
            'expired' => __('Terminada'),
            default => self::plain($status),
        };
    }

    private static function appointment(mixed $status): string
    {
        return (string) match ($status) {
            'booked', 'rescheduled' => __('Agendada'),
            'confirmed' => __('Confirmada'),
            'completed' => __('Atendida'),
            'cancelled' => __('Cancelada'),
            'no_show' => __('No asististe'),
            default => self::plain($status),
        };
    }
}
