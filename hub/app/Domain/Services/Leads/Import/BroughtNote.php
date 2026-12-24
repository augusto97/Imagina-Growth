<?php

declare(strict_types=1);

namespace App\Domain\Services\Leads\Import;

use App\Domain\Commerce\Support\OrderActions;
use App\Domain\Services\Leads\Close\LostWords;
use App\Domain\Services\Leads\Models\LeadImport;
use App\Support\Phone\Phone;
use Carbon\CarbonImmutable;

/**
 * Lo que decía el otro programa y no tiene un lugar propio aquí (0.92.0): quién la atendía, de dónde vino, los otros teléfonos, lo que
 * venía en otras columnas y sus notas. Va en una sola nota de la venta, cifrada como cualquiera, para que nada se pierda sin decirlo.
 */
final class BroughtNote
{
    private const MAX = 8000;

    /** Cómo se llama cada programa en una frase. */
    public static function program(string $source): string
    {
        return match ($source) {
            'kommo' => 'Kommo', 'hubspot' => 'HubSpot', 'pipedrive' => 'Pipedrive', 'zoho' => 'Zoho CRM', 'bitrix24' => 'Bitrix24', 'clientify' => 'Clientify', 'sheet' => (string) __('tu hoja de cálculo'), default => (string) __('el otro programa'),
        };
    }

    /**
     * El texto de la nota; null si no hay nada que decir.
     *
     * @param  bool  $titled  el nombre de la venta ya quedó en la ficha
     * @param  string|null  $mainPhone  el teléfono y el correo que quedaron en la persona
     * @param  list<string>  $phones  los demás teléfonos y correos que trae el archivo
     * @param  list<string>  $emails
     */
    public static function text(Step $step, LeadImport $import, string $currency, string $timezone, bool $titled, ?string $mainPhone, ?string $mainEmail, array $phones, array $emails): ?string
    {
        $row = $step->row;
        $person = $row->person;
        $day = fn (?CarbonImmutable $at): string => $at?->setTimezone($timezone)->format('d/m/Y') ?? '';
        $lines = [];
        $add = function (string $label, ?string $value) use (&$lines): void {
            if ($value !== null && trim($value) !== '') {
                $lines[] = $label.': '.trim($value);
            }
        };
        if ($step->outcome !== Step::CREATED) {
            // Se anota en una venta que ya estaba: aquí va entera, porque de ella no queda nada más.
            $lines[] = (string) ($step->outcome === Step::JOINED ? __('Otra venta abierta de esta persona en :program:', ['program' => self::program($import->source)]) : __('Lo que decía :program de esta venta:', ['program' => self::program($import->source)]));
            $add((string) __('Venta'), $row->title);
            $add((string) __('Etapa'), implode(' · ', array_filter([$row->stage, $row->pipeline])));
            $add((string) __('Valor'), $row->value !== null ? OrderActions::money($row->value, $currency) : null);
            $add((string) __('Creada'), $day($row->created));
            $add((string) __('Servicio'), $row->service);
        } elseif (! $titled && Words::key((string) $row->title) !== Words::key($person->name())) {
            $add((string) __('Venta'), $row->title);
        }
        $add((string) __('La atendía'), $step->owner === null ? $row->owner : null);
        $add((string) __('Origen'), $row->source);
        $add((string) __('Empresa'), $person->isCompany ? null : $person->company);
        $add((string) __('Valor original'), $row->original);
        $add((string) __('Otros teléfonos'), implode(' · ', [...array_map(Phone::display(...), array_values(array_diff(array_unique([...$person->phones, ...$phones]), [$mainPhone]))), ...$person->oddPhones]));
        $add((string) __('Otros correos'), implode(' · ', array_diff(array_unique([...$person->emails, ...$emails]), [$mainEmail])));
        $add((string) __('También participan'), implode(' · ', $person->others));
        if ($step->nextAt === null && $step->next === null && ($row->next !== null || $row->nextAt !== null)) {
            $add((string) __('Próximo paso que tenía'), implode(' · ', array_filter([$row->next, $day($row->nextAt)])));
        }
        $add((string) __('Motivo'), $step->state === 'lost' && ($row->reason === $step->reason || LostWords::plain((string) $row->reason) === LostWords::plain((string) $step->why)) ? null : $row->reason);
        foreach ($row->extra as [$label, $value]) {
            $add($label, $value);
        }
        foreach ($row->notes as $note) {
            $lines[] = ($lines === [] ? '' : "\n").trim($note);
        }
        $text = implode("\n", $lines);

        return $text === '' ? null : mb_strimwidth($text, 0, self::MAX, '…', 'UTF-8');
    }

    /**
     * El nombre de la venta, si dice qué necesita: «Pintura fachada» sí; «Lead #18332», «Negocio de Ana Ruiz» o su teléfono, no.
     */
    public static function need(DealRow $row): ?string
    {
        $noise = [...explode(' ', Words::key($row->person->name().' '.$row->person->company.' '.$row->service)), 'lead', 'leads', 'deal', 'negocio', 'trato', 'oportunidad', 'opportunity', 'venta', 'cliente', 'contacto', 'contact', 'nuevo', 'nueva',
            'new', 'de', 'del', 'para', 'con', 'con', 'la', 'el', 'a', 'y', 'from', 'for', 'whatsapp', 'instagram', 'facebook', 'messenger', 'sin', 'nombre', 'n', 'no', 'id', 'test', 'prueba'];
        $words = array_filter(explode(' ', Words::key((string) $row->title)), fn (string $word) => preg_match('/\p{L}{2,}/u', $word) === 1 && ! in_array($word, $noise, true));

        return $words === [] ? null : $row->title;
    }
}
