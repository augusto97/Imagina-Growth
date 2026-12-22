<?php

/*
 * Una sola puerta para agendar (0.79.0, docs/diseno/acciones-chat-citas-pago.md §6.2): `ScheduleAppointment` revisa las
 * reglas del servicio y si se paga antes. Quien llame a `BookAppointment` por fuera se las salta.
 */

/** El código de un archivo sin comentarios (nombrar una clase en un comentario no es usarla). */
function bookingCodeOf(string $path): string
{
    $code = '';
    foreach (token_get_all((string) file_get_contents($path)) as $token) {
        $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? ' ' : $token[1]) : $token;
    }

    return $code;
}

it('solo las acciones de la agenda y las horas apartadas usan BookAppointment', function () {
    $outside = [];
    $inside = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php' || preg_match('/\bBookAppointment\b/', bookingCodeOf($file->getPathname())) !== 1) {
            continue;
        }
        $path = str_replace(app_path().'/', '', $file->getPathname());
        str_starts_with($path, 'Domain/Bookings/Actions/') || str_starts_with($path, 'Domain/Bookings/Holds/') ? $inside[] = $path : $outside[] = $path;
    }

    expect($outside)->toBe([], 'Agenda con ScheduleAppointment: BookAppointment se salta las reglas del servicio y el pago.')
        ->and($inside)->toContain('Domain/Bookings/Actions/ScheduleAppointment.php');
});
