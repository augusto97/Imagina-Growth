<?php
/**
 * `privacy.erase_local` (docs/api-connector.md §6, hub 0.45.0, plugin 0.1.15).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Commands\Handlers;

use ImaginaGrowth\Connector\Commands\Args;
use ImaginaGrowth\Connector\Commands\Command;
use ImaginaGrowth\Connector\Commands\CommandError;
use ImaginaGrowth\Connector\Privacy\PrivacyTools;

/**
 * Cuando el hub borra a una persona (cumplimiento.md §9), el sitio borra lo que el plugin guarda de ella: los eventos
 * del outbox que aún no salieron y que mencionan su correo o su teléfono, y el nivel VIP que el hub le puso en su
 * cuenta (metas `igr_tier*` y el rol del nivel, como `customer.set_tier` sin nivel). No toca pedidos, cuentas ni datos
 * de WooCommerce: son del negocio. Idempotente: repetirlo no borra nada más.
 */
final class PrivacyEraseLocal implements Command {

	private const MAX = 10;

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $args Argumentos.
	 */
	public function handle( array $args ): array {
		$a         = new Args( $args );
		$emails    = $a->emails( 'emails', self::MAX );
		$phones    = self::list( $args, 'phones', '/^\+[1-9]\d{6,14}$/' );
		$customers = self::list( $args, 'customer_refs', '/^wc:[1-9]\d{0,19}$/' );
		if ( array() === $emails && array() === $phones && array() === $customers ) {
			throw Args::invalid( 'emails', 'o phones o customer_refs: falta a quién borrar' );
		}
		$removed = 0;
		foreach ( array_merge( $emails, $phones ) as $value ) {
			$removed += PrivacyTools::erase_outbox_value( $value );
		}
		$cleared = 0;
		foreach ( $customers as $ref ) {
			$user = get_user_by( 'id', (int) substr( $ref, 3 ) );
			if ( ! $user instanceof \WP_User ) {
				continue;
			}
			$tier = (string) get_user_meta( $user->ID, CustomerSetTier::META, true ) . (string) get_user_meta( $user->ID, CustomerSetTier::META_ROLE, true );
			if ( '' === $tier ) {
				continue;
			}
			try {
				( new CustomerSetTier() )->handle( array( 'customer_ref' => $ref ) );
				++$cleared;
			} catch ( CommandError $e ) {
				continue;
			}
		}
		return array(
			'outbox_removed'    => $removed,
			'customers_cleared' => $cleared,
		);
	}

	/**
	 * Lista de textos que cumplen el patrón, sin repetidos.
	 *
	 * @param array<string, mixed> $args    Argumentos.
	 * @param string               $key     Clave.
	 * @param string               $pattern Patrón.
	 * @return list<string>
	 */
	private static function list( array $args, string $key, string $pattern ): array {
		$value = $args[ $key ] ?? null;
		if ( null === $value ) {
			return array();
		}
		if ( ! is_array( $value ) || count( $value ) > self::MAX ) {
			throw Args::invalid( $key, sprintf( 'debe ser una lista de hasta %d valores', self::MAX ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- respuesta JSON al hub, no HTML.
		}
		$out = array();
		foreach ( $value as $item ) {
			if ( ! is_string( $item ) || 1 !== preg_match( $pattern, $item ) ) {
				throw Args::invalid( $key, 'tiene un valor inválido' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- respuesta JSON al hub, no HTML.
			}
			$out[] = $item;
		}
		return array_values( array_unique( $out ) );
	}
}
