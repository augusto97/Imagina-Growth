<?php
/**
 * `product.qa.set` (plugin 0.1.19, hub 0.56.0, docs/api-connector.md §6).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Commands\Handlers;

use ImaginaGrowth\Connector\Commands\Args;
use ImaginaGrowth\Connector\Commands\Command;
use ImaginaGrowth\Connector\Commands\CommandError;
use ImaginaGrowth\Connector\Onsite\ProductQa;

/**
 * Reemplaza la lista completa de preguntas publicadas de un producto (idempotente; `items` vacía la borra) y limpia la
 * caché de su página. Hasta 30, `q` ≤ 300 y `a` ≤ 1.000 caracteres en texto plano, `id` ≤ 40. Errores: sin WooCommerce
 * `409 woocommerce_missing`, argumentos `422 invalid_args`, producto inexistente, en la papelera o que no es un producto
 * con ficha propia (una variación) `404 not_found`.
 */
final class ProductQaSet implements Command {

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $args Argumentos.
	 */
	public function handle( array $args ): array {
		if ( ! function_exists( 'wc_get_product' ) ) {
			throw new CommandError( 'woocommerce_missing', 'WooCommerce no está activo', 409 );
		}
		$a          = new Args( $args );
		$product_id = (int) $a->string( 'product_id', true, 20, '/^[1-9]\d*$/' );
		if ( ! array_key_exists( 'items', $args ) ) {
			throw Args::invalid( 'items', 'es obligatorio' );
		}
		$items   = ProductQa::normalize( $args['items'] );
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product || $product->is_type( 'variation' ) || in_array( $product->get_status(), array( 'trash', 'auto-draft' ), true ) ) {
			throw new CommandError( 'not_found', 'No existe ese producto', 404 );
		}
		ProductQa::save( $product_id, $items );
		return array(
			'product_id' => (string) $product_id,
			'count'      => count( $items ),
		);
	}
}
