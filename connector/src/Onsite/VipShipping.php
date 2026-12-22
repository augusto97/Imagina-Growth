<?php
/**
 * Envío gratis del nivel VIP (0.1.27, hub 0.78.0).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Onsite;

use ImaginaGrowth\Connector\Commands\Handlers\CustomerSetTier;
use ImaginaGrowth\Connector\Tracking\TrackerConfig;

/**
 * A quien compra con su cuenta y tiene un nivel con «Envío gratis», la entrega más económica de la tienda le sale gratis
 * (la recogida en el local no cuenta). El nivel ya está en la cuenta (`igr_tier`, lo pone `customer.set_tier`) y los niveles
 * que lo dan vienen en `igr_state`: no hay llamadas al hub ni consultas de más. Solo cambia las tarifas del carrito y del
 * pago, clásicos y de bloques, que no se guardan en la caché de página.
 */
final class VipShipping {

	/** Marca en el paquete: entra en la huella con la que WooCommerce decide si recalcula las tarifas guardadas. */
	private const MARK = 'igr_vip_shipping';

	/**
	 * Registra los filtros (solo con WooCommerce: `Plugin::boot`).
	 */
	public static function register(): void {
		add_filter( 'woocommerce_cart_shipping_packages', array( self::class, 'mark' ), 100 );
		add_filter( 'woocommerce_package_rates', array( self::class, 'rates' ), 100, 2 );
	}

	/**
	 * El nombre del nivel con envío gratis de quien compra, o vacío.
	 */
	private static function tier(): string {
		$tiers = TrackerConfig::get()['fst'] ?? array();
		$user  = get_current_user_id();
		if ( array() === $tiers || $user <= 0 || ! in_array( (string) get_user_meta( $user, CustomerSetTier::META, true ), $tiers, true ) ) {
			return '';
		}
		$name = (string) get_user_meta( $user, CustomerSetTier::META_NAME, true );
		return '' !== $name ? $name : 'VIP';
	}

	/**
	 * Marca los paquetes de quien tiene el nivel: al ganarlo o perderlo, las tarifas se calculan de nuevo.
	 *
	 * @param mixed $packages Paquetes del carrito.
	 */
	public static function mark( mixed $packages ): mixed {
		$tier = is_array( $packages ) ? self::tier() : '';
		if ( '' !== $tier ) {
			foreach ( $packages as $key => $package ) {
				if ( is_array( $package ) ) {
					$packages[ $key ][ self::MARK ] = $tier;
				}
			}
		}
		return $packages;
	}

	/**
	 * Deja gratis la entrega más económica y la pone de primera. Si ya hay una entrega gratis, no cambia nada.
	 *
	 * @param mixed $rates   Tarifas del paquete.
	 * @param mixed $package Paquete.
	 */
	public static function rates( mixed $rates, mixed $package ): mixed {
		$tier = is_array( $package ) ? (string) ( $package[ self::MARK ] ?? '' ) : '';
		if ( '' === $tier || ! is_array( $rates ) ) {
			return $rates;
		}
		$best = null;
		foreach ( $rates as $key => $rate ) {
			if ( ! $rate instanceof \WC_Shipping_Rate || in_array( $rate->get_method_id(), array( 'local_pickup', 'pickup_location' ), true ) ) {
				continue;
			}
			if ( null === $best || (float) $rate->get_cost() < (float) $rates[ $best ]->get_cost() ) {
				$best = $key;
			}
		}
		if ( null === $best || (float) $rates[ $best ]->get_cost() <= 0 ) {
			return $rates;
		}
		$free = clone $rates[ $best ];
		$free->set_cost( 0 );
		$free->set_taxes( array_map( static fn(): int => 0, (array) $free->get_taxes() ) );
		/* translators: 1: nombre de la entrega, 2: nivel del cliente. */
		$free->set_label( sprintf( __( '%1$s (gratis por tu nivel %2$s)', 'imagina-growth' ), $free->get_label(), $tier ) );
		return array( $best => $free ) + $rates;
	}
}
