<?php

declare(strict_types=1);

namespace App\Domain\Sheets\Exports;

use App\Domain\Sheets\Models\SheetLink;
use App\Domain\Sheets\Support\SheetsConnection;

/**
 * Qué le pasó a una hoja, en una línea, y con qué se arregla (0.90.0). La tarjeta, el aviso y el correo dicen lo mismo. El primer arreglo es
 * el botón; los demás, los que también sirven.
 */
final class ExportProblems
{
    /** Volver a conectar la cuenta de Google: lo hace la pantalla, no `FixExport`. */
    public const CONNECT = 'connect';

    /** La cuenta de Google que se tenía antes: su hoja no se abre con la de ahora. */
    private const OTHER_ACCOUNT = 'other_account';

    private const FIXES = [
        'auth' => [self::CONNECT],
        'gone' => ['new', 'file', 'retry'],
        self::OTHER_ACCOUNT => ['new', 'file'],
        'tab' => ['tab', 'new'],
        'forbidden' => ['retry', 'new', 'file'],
        'rejected' => ['retry', 'tab', 'new'],
        'column_missing' => ['column', 'drop'],
        'column_twice' => ['retry'],
        'full' => ['continue'],
        'setup' => [],
    ];

    /** @return array{reason: string, text: string, fixes: list<string>}|null */
    public static function of(SheetLink $link): ?array
    {
        if ($link->status !== 'broken' || $link->problem === null) {
            return null;
        }
        $reason = in_array($link->problem, ['gone', 'forbidden'], true) && self::from($link) !== null ? self::OTHER_ACCOUNT : $link->problem;
        $fixes = self::FIXES[$reason] ?? ['retry'];
        if ($reason === 'column_missing' && $link->problem_detail === (SheetPage::titles($link)[ExportColumn::CODE] ?? null)) {
            $fixes = ['column'];   // sin el código no hay cómo seguir
        }

        return ['reason' => $reason, 'text' => self::text($link, $reason), 'fixes' => $fixes];
    }

    /** Lleva un rato sin poder escribir por algo pasajero: se dice, y nadie tiene que hacer nada. */
    public static function waiting(SheetLink $link): ?string
    {
        return $link->status === 'on' && $link->problem !== null && $link->problem_at !== null && $link->problem_at->lessThan(now()->subMinutes(5))
            ? (string) __('sheets.waiting') : null;
    }

    /** Lo mismo cuando pasa mientras la persona cambia algo. */
    public static function say(SheetProblem $problem): string
    {
        return self::words($problem->reason, ['column' => (string) $problem->detail]);
    }

    private static function text(SheetLink $link, string $reason): string
    {
        return self::words($reason, ['file' => $link->file_name, 'tab' => $link->tab_name, 'column' => (string) $link->problem_detail, 'account' => (string) self::from($link)]);
    }

    /** @param array<string, string> $with */
    private static function words(string $reason, array $with): string
    {
        $key = 'sheets.problems.'.$reason;
        $text = __($key, ['max' => number_format(SheetWriter::TAB_ROWS, 0, ',', '.')] + $with);

        return is_string($text) && $text !== $key ? $text : (string) __('sheets.problems.rejected');
    }

    /** Con qué cuenta se hizo, si no es la que está conectada ahora. */
    private static function from(SheetLink $link): ?string
    {
        $made = $link->options['account'] ?? null;
        $now = SheetsConnection::of($link->workspace_id)?->account_name;

        return is_string($made) && $made !== '' && $now !== null && $now !== $made ? $made : null;
    }
}
