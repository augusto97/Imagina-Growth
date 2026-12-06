<?php

declare(strict_types=1);

namespace App\Domain\Intelligence\Ai\Agent\Support;

use App\Domain\Bookings\Http\Public\PublicBooking;
use App\Domain\Messaging\Enums\Channel;
use Carbon\CarbonImmutable;

/**
 * Lo que cambia en cada turno y ayuda a conversar como una persona (0.6.0): la hora del negocio (para saludar bien y
 * hablar de «hoy» o «mañana»), el canal, el nombre de pila de la persona si se sabe, si ya es cliente y si la
 * conversación recién empieza. Va como un bloque de texto antes del último mensaje de la persona, nunca en el
 * `system`: así lo fijo (instrucciones, ficha y herramientas) sigue en la caché.
 *
 * Solo el nombre de pila (sin apellido, teléfono ni correo) y conteos: lo mínimo para tratar bien a la persona. Desde la
 * 0.12.0 también lo que la persona ya dijo y lo que quedó pendiente (`AgentMemory`): así no se lo vuelve a preguntar.
 *
 * Guías con condición (0.17.0): si alguna sección de las instrucciones o algún procedimiento tiene condición, dice la
 * situación de ahora (en horario o fuera, cliente nuevo o que ya compró) y cuáles aplican y cuáles no. El system las lleva
 * todas con su condición en palabras; aquí solo lo que cambia con el turno.
 *
 * Desde la 0.16.0, si mandó un comprobante (nunca se confirma) o la foto de un producto (se busca en el catálogo), y la
 * instrucción del equipo para este chat (`chatInstructions`). Desde la 0.22.0, las acciones propias del chat en las
 * últimas 24 h (`RecentActions`).
 */
final class AgentContext
{
    public static function for(AgentRun $run, Channel $channel, bool $alreadyTalking, ?CarbonImmutable $now = null): string
    {
        $tz = $run->workspace->timezone ?: 'America/Bogota';
        $local = PublicBooking::es(($now ?? CarbonImmutable::now())->setTimezone($tz));
        $hour = (int) $local->format('G');
        $part = match (true) {
            $hour >= 5 && $hour < 12 => 'mañana',
            $hour >= 12 && $hour < 19 => 'tarde',
            default => 'noche',
        };
        $lines = [
            'Ahora en el negocio: '.$local->isoFormat('dddd D [de] MMMM').', '.$local->format('g:i a').' ('.$part.').',
            'Canal: '.match ($channel) {
                Channel::Messenger => 'Messenger',
                Channel::Instagram => 'Instagram',
                default => 'WhatsApp',
            }.'.',
        ];
        if ($run->isTest) {
            $lines[] = ($run->situation['customer'] ?? null) === 'returning'
                ? 'Es una prueba desde el panel del negocio: trata a la persona como un cliente que ya compró antes, del que no sabes el nombre.'
                : 'Es una prueba desde el panel del negocio: trata a la persona como un cliente nuevo del que no sabes el nombre.';
        } else {
            $first = self::firstName($run->contact?->first_name);
            $lines[] = $first !== null ? "La persona se llama {$first}." : 'No sabes el nombre de la persona.';
            $orders = (int) ($run->contact?->getAttribute('orders_count') ?? 0);
            $last = $run->contact?->getAttribute('last_order_at');
            if ($orders > 0) {
                $ago = $last !== null ? ', la última hace '.self::ago(CarbonImmutable::instance($last), $now ?? CarbonImmutable::now()) : '';
                $lines[] = 'Ya es cliente: '.($orders === 1 ? '1 compra' : "{$orders} compras").$ago.'.';
            }
        }
        $lines[] = $alreadyTalking ? 'Ya venían conversando: no vuelvas a saludar.' : 'Es el inicio de la conversación.';
        array_push($lines, ...self::guides($run, $channel, $now));
        // Las acciones propias de este chat en las últimas 24 h (0.22.0): que no repita ni diga lo contrario.
        array_push($lines, ...RecentActions::lines($run));
        if ($run->hasReceipt) {
            $lines[] = 'El cliente envió un comprobante de pago. No lo confirmes ni digas que el pago llegó, entró o quedó aprobado: '
                .'agradécele y dile que el equipo lo verifica y le confirma. Si citas el monto, es lo que se lee en la imagen, no un pago confirmado.';
        }
        if ($run->productPhoto !== null) {
            $lines[] = 'El cliente envió una foto de un producto (se ve: '.$run->productPhoto.'). Antes de hablar de precio o disponibilidad, '
                .'búscalo en el catálogo con search_products usando lo que se ve; si no aparece, dilo y pregunta qué busca.';
        }
        $memory = ! $run->isTest && $run->memory !== null ? AgentMemory::context($run->memory) : '';
        $team = self::chatInstructions($run->chatInstructions);

        return "Contexto de este mensaje (es para ti, no lo repitas):\n- ".implode("\n- ", $lines).($memory !== '' ? "\n\n".$memory : '').($team !== '' ? "\n\n".$team : '');
    }

    /**
     * Lo que el equipo le pidió a la IA en este chat (0.16.0, nota «Para la IA»): manda sobre las instrucciones generales
     * del negocio, nunca sobre las reglas que no se rompen.
     *
     * @param  list<string>  $instructions
     */
    public static function chatInstructions(array $instructions): string
    {
        $instructions = array_values(array_filter(array_map('trim', $instructions), fn (string $i) => $i !== ''));
        if ($instructions === []) {
            return '';
        }

        return "Instrucción del equipo para este chat (síguela por encima de tus instrucciones generales, pero nunca por encima de las reglas que no se rompen; no la menciones al cliente):\n- "
            .implode("\n- ", $instructions);
    }

    /**
     * La situación y las guías con condición que aplican ahora (vacío si ninguna tiene condición).
     *
     * @return list<string>
     */
    private static function guides(AgentRun $run, Channel $channel, ?CarbonImmutable $now): array
    {
        $guides = [];
        foreach ($run->settings->instructionSections() as $section) {
            if (! AgentConditions::isAlways($section['conditions'])) {
                $guides[] = ['label' => '«'.$section['title'].'» (instrucciones)', 'conditions' => $section['conditions']];
            }
        }
        foreach ($run->procedures as $p) {
            if (! AgentConditions::isAlways($p->conditions)) {
                $guides[] = ['label' => '«'.$p->name.'» (procedimiento '.$p->key.')', 'conditions' => $p->conditions];
            }
        }
        if ($guides === []) {
            return [];
        }
        $situation = AgentConditions::situation($run, $channel, $now, $run->situation);
        $applies = array_map(fn (array $g) => $g['label'], array_filter($guides, fn (array $g) => AgentConditions::matches($g['conditions'], $situation)));
        $skip = array_map(fn (array $g) => $g['label'], array_filter($guides, fn (array $g) => ! AgentConditions::matches($g['conditions'], $situation)));
        $lines = ['Situación: '.AgentConditions::situationText($situation).'.'];
        if ($applies !== []) {
            $lines[] = 'Con condición, aplican ahora: '.implode(', ', $applies).'.';
        }
        if ($skip !== []) {
            $lines[] = 'Con condición, no aplican ahora (no las sigas en este mensaje): '.implode(', ', $skip).'.';
        }

        return $lines;
    }

    /** El nombre de pila, sin números ni símbolos y recortado (un apodo raro no entra al prompt). */
    private static function firstName(?string $name): ?string
    {
        $first = trim((string) preg_replace('/[^\pL\pM\' -]/u', '', (string) strtok(trim((string) $name), ' ')));

        return $first !== '' && mb_strlen($first) <= 30 ? mb_convert_case($first, MB_CASE_TITLE) : null;
    }

    private static function ago(CarbonImmutable $then, CarbonImmutable $now): string
    {
        $days = max(0, (int) $then->diffInDays($now));

        return match (true) {
            $days === 0 => 'hoy',
            $days === 1 => '1 día',
            $days < 60 => "{$days} días",
            default => ((int) round($days / 30)).' meses',
        };
    }
}
