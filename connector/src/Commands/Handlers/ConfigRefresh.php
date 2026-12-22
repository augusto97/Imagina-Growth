<?php
/**
 * `config.refresh` (0.1.25, hub 0.75.0).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Commands\Handlers;

use ImaginaGrowth\Connector\Commands\Command;
use ImaginaGrowth\Connector\Connection\RemoteConfig;

/**
 * Lee ya la configuración del hub: el dueño cambió qué estados cuentan como venta o qué métodos se pagan a mano, y la
 * lectura diaria llegaría tarde. Es una llamada del hub, no la petición de un visitante.
 */
final class ConfigRefresh implements Command {

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $args Argumentos.
	 */
	public function handle( array $args ): array {
		return array( 'refreshed' => RemoteConfig::refresh() );
	}
}
