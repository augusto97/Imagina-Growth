<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Channels\ImaginaWhats;

use Illuminate\Http\Client\Response;

/**
 * El resultado de bajar un archivo de Imagina Whats (`ImaginaWhatsMedia::fetch`): el archivo, `pending` (Imagina Whats
 * aún no lo tiene) o una falla que vale la pena reintentar (`retry`: sin conexión, error del servidor, el archivo todavía
 * no está) o no. Desde la 0.23.4 la falla dice por qué (`problem`, una de `PROBLEMS`) con el código HTTP y el servidor
 * que respondió (`status`, `host`; nunca la URL, que lleva la firma): la bandeja lo muestra para que se pueda arreglar.
 */
final readonly class ImaginaWhatsDownload
{
    /**
     * - `not_ready`: Imagina Whats todavía no tenía el archivo (no trajo URL).
     * - `not_found`: el servidor respondió 404 o 410 (el archivo aún no estaba o ya no está).
     * - `locked`: Imagina Whats ocultó el mensaje (`locked_at`: plan, créditos o bandeja apagada).
     * - `key_permission`: a la clave le falta un permiso (`wa.read` para pedir el mensaje otra vez).
     * - `key_invalid`: la clave no sirve (vencida o revocada).
     * - `login_page`: en lugar del archivo llegó una página (el inicio de sesión de Imagina Whats).
     * - `unsafe_url`: la dirección del archivo no es pública.
     * - `connection`: no se pudo conectar o tardó demasiado.
     * - `http`: otra respuesta del servidor (va en `status`).
     * - `empty`: llegó vacío.
     */
    public const PROBLEMS = ['not_ready', 'not_found', 'locked', 'key_permission', 'key_invalid', 'login_page', 'unsafe_url', 'connection', 'http', 'empty'];

    private function __construct(
        public ?Response $response,
        public bool $pending,
        public bool $retry,
        public ?string $problem = null,
        public ?int $status = null,
        public ?string $host = null,
    ) {}

    public static function ok(Response $response): self
    {
        return new self($response, false, false);
    }

    public static function pending(): self
    {
        return new self(null, true, true, 'not_ready');
    }

    public static function failed(bool $retry, string $problem = 'http', ?int $status = null, ?string $host = null): self
    {
        return new self(null, false, $retry, in_array($problem, self::PROBLEMS, true) ? $problem : 'http', $status, $host);
    }

    /**
     * Lo que se guarda en el mensaje para la bandeja (`payload.media_problem`).
     *
     * @return array{code: string, status?: int, host?: string}|null
     */
    public function problemData(): ?array
    {
        if ($this->response !== null || $this->problem === null) {
            return null;
        }

        $data = ['code' => $this->problem];
        if ($this->status !== null) {
            $data['status'] = $this->status;
        }
        if ($this->host !== null && $this->host !== '') {
            $data['host'] = $this->host;
        }

        return $data;
    }
}
