<?php
/**
 * `secret.rotate`.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Commands\Handlers;

use ImaginaGrowth\Connector\Commands\Command;
use ImaginaGrowth\Connector\Commands\CommandContext;
use ImaginaGrowth\Connector\Commands\CommandError;
use ImaginaGrowth\Connector\Connection\Connection;
use ImaginaGrowth\Connector\Support\Logger;
use ImaginaGrowth\Connector\Support\SecretBox;

/**
 * Guarda el secreto nuevo; el anterior vale 24 h más (docs/api-connector.md §6).
 *
 * 0.1.23 (auditoría G3):
 * - El secreto nuevo llega cifrado en `secret_box` con el secreto que firma el comando; `secret` en claro se sigue
 *   aceptando de un hub anterior a la 0.67.0.
 * - Mientras el secreto anterior siga vigente (una rotación en curso) no se encadena otra: quien tenga un secreto
 *   filtrado no puede sacar al hub con dos rotaciones seguidas. Solo vale repetir la misma (el hub reintenta con el
 *   mismo secreto si no supo la respuesta), y no cambia nada.
 * - Queda en el registro de Diagnóstico, sin el secreto.
 */
final class SecretRotate implements Command {

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $args Argumentos.
	 * @throws CommandError Si el secreto no tiene el formato esperado o ya hay una rotación en curso.
	 */
	public function handle( array $args ): array {
		$signing = CommandContext::signing_secret();
		if ( isset( $args['secret_box'] ) ) {
			$secret = SecretBox::open( is_string( $args['secret_box'] ) ? $args['secret_box'] : '', $signing ) ?? '';
		} else {
			$secret = isset( $args['secret'] ) && is_string( $args['secret'] ) ? $args['secret'] : '';
		}
		if ( 1 !== preg_match( '/^sk_[A-Za-z0-9_-]{32,128}$/', $secret ) ) {
			throw new CommandError( 'invalid_args', 'secret no tiene el formato sk_…' );
		}
		$current = Connection::secret();
		if ( '' !== $current && hash_equals( $current, $secret ) ) {
			return array( 'rotated' => true ); // El hub repite una rotación que ya se aplicó: nada cambia.
		}
		if ( count( Connection::valid_secrets() ) > 1 || ( '' !== $signing && ! hash_equals( $current, $signing ) ) ) {
			Logger::warning( 'Se rechazó un cambio de la clave de conexión: ya hay uno en curso (la clave anterior todavía vale).' );
			throw new CommandError( 'rotation_in_progress', 'Ya hay una rotación en curso: el secreto anterior sigue vigente', 409 );
		}
		Connection::rotate( $secret );
		Logger::info( 'Se cambió la clave de conexión con Imagina Growth (la anterior vale 24 horas más).' );
		return array( 'rotated' => true );
	}
}
