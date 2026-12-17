<?php
/**
 * Topes locales de los comandos del hub (auditoría G5).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Commands;

/**
 * Lo que el dueño del sitio puede apagar o limitar sin depender del hub: si el secreto se filtra o el hub pide algo
 * indebido, estos topes siguen valiendo.
 *
 * - `IGR_DISABLED_COMMANDS` (en `wp-config.php`, lista separada por comas, p. ej. `'order.mark_paid,coupon.create'`) o el
 *   filtro `igr_disabled_commands`: esos comandos responden `403 command_disabled` sin ejecutarse.
 * - `IGR_MAX_SHARED_COUPON_PERCENT` o el filtro `igr_max_shared_coupon_percent` (por defecto 50): el porcentaje máximo
 *   de un cupón de varios usos sin restricción de correo (el de un afiliado). Los cupones de un solo uso o con el
 *   correo del cliente no tienen este tope.
 */
final class CommandPolicy {

	public const MAX_SHARED_PERCENT = 50;

	/**
	 * Comandos apagados en este sitio.
	 *
	 * @return list<string>
	 */
	public static function disabled(): array {
		$raw  = defined( 'IGR_DISABLED_COMMANDS' ) ? constant( 'IGR_DISABLED_COMMANDS' ) : '';
		$list = is_array( $raw ) ? $raw : explode( ',', is_string( $raw ) ? $raw : '' );
		/**
		 * Comandos del hub que este sitio no ejecuta.
		 *
		 * @param list<string> $list Nombres (`order.mark_paid`, `coupon.create`…).
		 */
		$list = apply_filters( 'igr_disabled_commands', $list );
		$out  = array();
		foreach ( (array) $list as $name ) {
			$name = strtolower( trim( is_string( $name ) ? $name : '' ) );
			if ( 1 === preg_match( '/^[a-z_]+(\.[a-z_]+)+$/', $name ) ) {
				$out[] = $name;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * ¿Este comando está apagado?
	 *
	 * @param string $command Comando.
	 */
	public static function is_disabled( string $command ): bool {
		return in_array( strtolower( $command ), self::disabled(), true );
	}

	/**
	 * Porcentaje máximo de un cupón compartido (varios usos y sin correo).
	 */
	public static function max_shared_percent(): float {
		$max = defined( 'IGR_MAX_SHARED_COUPON_PERCENT' ) ? (float) constant( 'IGR_MAX_SHARED_COUPON_PERCENT' ) : (float) self::MAX_SHARED_PERCENT;
		/**
		 * Porcentaje máximo de un cupón de varios usos sin restricción de correo.
		 *
		 * @param float $max Por defecto 50.
		 */
		$max = (float) apply_filters( 'igr_max_shared_coupon_percent', $max );
		return min( 100.0, max( 0.0, $max ) );
	}
}
