<?php

declare(strict_types=1);

namespace App\Domain\Approvals\Support;

use App\Domain\Approvals\Models\ApprovalRequest;
use App\Domain\Bookings\Support\BookingSettings;
use App\Domain\Workspaces\Models\Workspace;
use Illuminate\Support\Str;

/**
 * El enlace para aprobar (0.94.0): quien lo tiene ve esas campañas y responde a nombre de la persona a la que se le pidió, sin una cuenta. Es
 * de un solo pedido: al pedirla otra vez hay uno nuevo y el de antes dice que ya cambió.
 *
 * En la base queda su huella y nunca la clave: con una copia de la base no se puede abrir ninguno. Se vuelve a armar con la llave de la
 * plataforma para el recordatorio y para «Copiar enlace».
 */
final class ApprovalLink
{
    private const SIGNATURE = 38;

    public const PATTERN = '[0-9A-Za-z]{64}';

    public static function token(string $workspaceId, string $requestId): string
    {
        $id = strtoupper($requestId);

        return $id.substr(hash_hmac('sha256', 'igr-approval|'.$workspaceId.'|'.$id, (string) config('app.key')), 0, self::SIGNATURE);
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function url(Workspace $workspace, ApprovalRequest $request): string
    {
        return BookingSettings::origin($workspace).'/p/'.BookingSettings::publicKey($workspace).'/aprobar/'.self::token($workspace->id, $request->id);
    }

    /** El pedido de ese enlace, si la clave es la suya. Corre con el negocio activo. */
    public static function find(string $token): ?ApprovalRequest
    {
        if (preg_match('/^'.self::PATTERN.'$/', $token) !== 1 || ! Str::isUlid($id = substr($token, 0, 26))) {
            return null;
        }
        $request = ApprovalRequest::query()->with('items')->find($id);

        return $request !== null && $request->link_hash !== null && hash_equals($request->link_hash, self::hash($token)) ? $request : null;
    }
}
