<?php

declare(strict_types=1);

namespace App\Domain\Cases\Support;

use App\Domain\Agency\Reports\MonthlyReportPdf;
use App\Domain\Templates\Support\BusinessProfile;
use App\Domain\Workspaces\Models\Workspace;
use App\Domain\Workspaces\Support\BrandKit;
use App\Domain\Workspaces\Support\BrandLogo;
use App\Support\Tenancy\WorkspaceLocale;
use Spatie\LaravelPdf\Facades\Pdf;

/**
 * «Descargar el caso» (0.91.0, docs/diseno/casos-pqr-ayuda.md §2.4): todo lo que pasó con uno, con fecha y hora y con la marca del negocio.
 *
 * - **Para entregar** (de fábrica): lo que el cliente ya vio en su página y qué pasó. Sin las notas ni los nombres del equipo.
 * - **Completo:** además, las notas, quién hizo cada cosa y a quién pasó. Lo dice arriba, para que nadie lo mande por error.
 *
 * Sale de lo mismo que se ve en la pantalla (`CaseDetail`): a quien ve los datos del cliente a medias, le salen a medias.
 */
final class CasePdf
{
    /** @param  array<string, mixed>  $case  lo que devolvió `CaseDetail` */
    public static function bytes(Workspace $ws, array $case, bool $notes): string
    {
        return WorkspaceLocale::run($ws, fn (): string => Pdf::view('cases.pdf', self::view($ws, $case, $notes))->format('a4')->generatePdfContent());
    }

    /**
     * @param  array<string, mixed>  $case
     * @return array<string, mixed>
     */
    public static function view(Workspace $ws, array $case, bool $notes): array
    {
        $file = BrandKit::logoFile($ws);
        $steps = array_values(array_filter($case['history'], fn (array $e): bool => $notes || $e['visible']));
        $contact = $case['contact'] ?? [];
        $sender = $case['sender'];
        $about = $case['about'];
        $join = fn (?string ...$parts): string => implode(' · ', array_filter($parts, fn (?string $v): bool => $v !== null && $v !== ''));
        $email = $case['email'] ?? $sender['email'] ?? null;
        $phone = $contact['phone'] ?? $sender['phone'] ?? null;
        $facts = [
            [__('Entró'), $join(CaseRecord::moment($ws, $case['received_at']), CaseRecord::via($case['via']))],
            [__('Plazo'), $case['first_due_on'] !== null
                ? __('Hasta el :day. Antes era hasta el :first (:days).', ['day' => CaseRecord::day($case['due_on']), 'first' => CaseRecord::day($case['first_due_on']), 'days' => trans_choice('{1} un día hábil|[2,*] :count días hábiles', $case['days'])])
                : __('Hasta el :day (:days)', ['day' => CaseRecord::day($case['due_on']), 'days' => trans_choice('{1} un día hábil|[2,*] :count días hábiles', $case['days'])])],
            [__('Respondido'), $case['resolved_at'] !== null ? $join(CaseRecord::moment($ws, $case['resolved_at']),
                ($case['on_time'] === false ? __('después de la fecha') : __('a tiempo')).($case['took'] !== null ? ', '.CaseRecord::days((int) $case['took']) : '')) : ''],
            [__('Cliente'), $join($contact['name'] ?? $sender['name'] ?? null, $email, $phone)],
            // Lo escribió en la página pública y nadie comprobó que sea suyo.
            [__('En el formulario escribió'), $sender !== null ? $join($sender['name'] ?? null, $sender['email'] ?? null, $sender['phone'] ?? null) : ''],
            [($about['type'] ?? null) === 'appointment' ? __('Cita') : __('Pedido'), match ($about['type'] ?? null) {
                'order' => '#'.ltrim($about['number'], '#').($about['at'] !== null ? ' · '.CaseRecord::day(substr($about['at'], 0, 10)) : ''),
                'appointment' => $join($about['service'], CaseRecord::moment($ws, $about['at'])),
                default => (string) $case['reference'],
            }],
            [__('Viene del caso'), $case['parent'] !== null ? (string) $case['parent']['number'] : ''],
            [__('Responsable'), $notes ? $join($case['owner']['name'] ?? null, $case['team']['name'] ?? null) : ''],
            [__('Se volvió a abrir'), $case['reopened'] > 0 ? trans_choice('{1} una vez|[2,*] :count veces', $case['reopened']) : ''],
        ];

        return [
            'business' => trim(BusinessProfile::for($ws)['name']) ?: $ws->name,
            'logo' => $file !== null ? 'data:image/png;base64,'.base64_encode((string) file_get_contents(BrandLogo::path($file))) : null,
            'color' => MonthlyReportPdf::barColor(BrandKit::colorOrFallback($ws)),
            'lang' => str_replace('_', '-', WorkspaceLocale::of($ws)),
            'number' => $case['number'],
            'kind' => CaseRecord::kind($case['kind']),
            'status' => CaseRecord::status($case['status'], $case['waiting_on']),
            'notes' => $notes,
            'facts' => array_values(array_filter(array_map(fn (array $f): array => [$f[0], self::ink((string) $f[1])], $facts), fn (array $f): bool => trim((string) $f[1]) !== '')),
            'subject' => self::ink($case['subject']), 'what' => self::ink($case['what']),
            'whose' => match (true) {
                $case['theirs'] => __('Como lo escribió el cliente'),
                $case['via'] === 'agent' && ! in_array('edited', array_column($case['history'], 'kind'), true) => $case['reads'] ? __('Como lo resumió el agente con IA y lo confirmó el cliente') : __('Como lo resumió el agente con IA'),
                default => __('Como lo registró el equipo'),
            },
            'checklist' => array_map(fn (array $s): array => ['label' => self::ink($s['label']), 'done' => $s['done_at'] !== null ? CaseRecord::moment($ws, $s['done_at']) : null], $case['checklist']),
            'answer' => self::ink($case['answer']), 'cancelled' => self::ink($case['cancel_reason']),
            'history' => array_map(fn (array $e): array => [
                'at' => CaseRecord::moment($ws, (string) $e['at']), 'what' => CaseRecord::step($e, $notes), 'by' => $notes ? $e['by'] : null, 'note' => $e['kind'] === 'note',
                'text' => self::ink($e['body']), 'files' => array_map(self::ink(...), array_column($e['files'], 'name')), 'sent' => CaseRecord::sent($e['sent']),
            ], $steps),
            'copy' => CaseRecord::moment($ws, now()->toIso8601String()),
            'zone' => 'UTC'.CaseDeadline::local($ws, now())->format('P'),
        ];
    }

    /** La letra del PDF no tiene los emojis y saldrían cuadros vacíos: se dice que ahí iba uno. */
    private static function ink(?string $text): ?string
    {
        $said = preg_replace('/[\x{10000}-\x{10FFFF}](?:[\x{200D}\x{FE0F}\x{2640}\x{2642}]|\s?[\x{10000}-\x{10FFFF}])*/u', '('.__('emoji').')', (string) $text);

        return $text === null ? null : (string) preg_replace('/[\x{200D}\x{FE0F}\x{20E3}]/u', '', (string) $said);
    }
}
