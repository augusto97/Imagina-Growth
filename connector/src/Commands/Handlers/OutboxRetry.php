<?php
/**
 * `outbox.retry` (0.1.30, hub 0.84.0).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Commands\Handlers;

use ImaginaGrowth\Connector\Commands\Command;
use ImaginaGrowth\Connector\Outbox\Flusher;
use ImaginaGrowth\Connector\Outbox\Outbox;
use ImaginaGrowth\Connector\Scheduler;

/**
 * Vuelve a poner en la cola lo que no se pudo enviar: lo mismo que «Volver a intentar los que fallaron» de Diagnóstico, pedido
 * desde la salud del sitio en el panel. El envío corre en una tarea, fuera de esta respuesta.
 */
final class OutboxRetry implements Command {

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $args Argumentos.
	 */
	public function handle( array $args ): array {
		$retried = Outbox::retry_dead();
		$stats   = Outbox::stats();
		Flusher::resume();
		Scheduler::async( Scheduler::FLUSH_NOW );
		return array(
			'retried' => $retried,
			'pending' => $stats['pending'] + $stats['sending'],
			'dead'    => $stats['dead'],
		);
	}
}
