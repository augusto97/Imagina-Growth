<?php
/**
 * Tokens firmados de la página (docs/api-connector.md §7.1).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tracking;

use ImaginaGrowth\Connector\Support\Json;

/**
 * `token = base64url(JSON) "." hex(HMAC-SHA256(secreto, payload))`.
 * `igrUser` vence en 1 hora y `igrOrder` en 24 horas.
 *
 * Desde la 0.1.23 (0.67.0, G12) cada token dice para qué es (`typ`: `user`,
 * `order` o `cart`) y `verify()` con un tipo rechaza el token de otro propósito,
 * aunque la firma sea buena. Los tokens sin `typ` (hub 0.66.0 y anteriores, que
 * firman los enlaces de carrito) se reconocen por su forma: el campo de su tipo
 * y ninguno de los otros.
 *
 * Desde la 0.1.32, `order_help`: el botón «Tengo un problema con este pedido». Solo lo lee el hub y sus campos se
 * llaman distinto a propósito (`order_ref`, `customer_ref`): ninguna otra puerta lo toma por uno de los suyos.
 */
final class PageToken {

	public const USER_TTL  = HOUR_IN_SECONDS;
	public const ORDER_TTL = DAY_IN_SECONDS;

	public const TYP_USER  = 'user';
	public const TYP_ORDER = 'order';
	public const TYP_CART  = 'cart';
	public const TYP_HELP  = 'order_help';

	/**
	 * El campo que solo lleva cada tipo.
	 */
	private const FIELDS = array(
		self::TYP_USER  => 'ref',
		self::TYP_ORDER => 'order',
		self::TYP_CART  => 'items',
	);

	/**
	 * Firma un payload.
	 *
	 * @param array<string, mixed> $payload Datos (`ref`/`order`, `site`, `exp`).
	 * @param string               $secret  Secreto del sitio.
	 */
	public static function sign( array $payload, string $secret ): string {
		$encoded = rtrim( strtr( base64_encode( Json::encode( $payload ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Formato del contrato.
		return $encoded . '.' . hash_hmac( 'sha256', $encoded, $secret );
	}

	/**
	 * Verifica y devuelve el payload, o null (firma, vencimiento y sitio).
	 *
	 * @param string       $token   Token.
	 * @param list<string> $secrets Secretos válidos.
	 * @param string       $site_id Sitio esperado.
	 * @param int|null     $now     Hora actual.
	 * @param string|null  $typ     Tipo que se espera (`user`, `order` o `cart`).
	 * @return array<string, mixed>|null
	 */
	public static function verify( string $token, array $secrets, string $site_id, ?int $now = null, ?string $typ = null ): ?array {
		if ( 1 !== preg_match( '/^([A-Za-z0-9_-]+)\.([0-9a-f]{64})$/', $token, $m ) ) {
			return null;
		}
		$ok = false;
		foreach ( $secrets as $secret ) {
			$ok = $ok || ( '' !== $secret && hash_equals( hash_hmac( 'sha256', $m[1], $secret ), $m[2] ) );
		}
		$data = $ok ? Json::decode( (string) base64_decode( strtr( $m[1], '-_', '+/' ), true ) ) : null; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Formato del contrato.
		if ( null === $data || ( $data['site'] ?? '' ) !== $site_id || (int) ( $data['exp'] ?? 0 ) < ( $now ?? time() ) ) {
			return null;
		}
		return null === $typ || self::is_type( $data, $typ ) ? $data : null;
	}

	/**
	 * Si el payload es del tipo pedido: el `typ` coincide (o no viene) y lleva el
	 * campo de su tipo y ninguno de los otros.
	 *
	 * @param array<string, mixed> $data Payload.
	 * @param string               $typ  Tipo.
	 */
	public static function is_type( array $data, string $typ ): bool {
		if ( ! isset( self::FIELDS[ $typ ] ) || ( array_key_exists( 'typ', $data ) && $typ !== $data['typ'] ) ) {
			return false;
		}
		foreach ( self::FIELDS as $type => $field ) {
			if ( ( $type === $typ ) !== array_key_exists( $field, $data ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Token de `igrUser`.
	 *
	 * @param string $ref     `wc:77`.
	 * @param string $site_id Sitio.
	 * @param string $secret  Secreto.
	 */
	public static function user( string $ref, string $site_id, string $secret ): string {
		return self::sign(
			array(
				'typ'  => self::TYP_USER,
				'ref'  => $ref,
				'site' => $site_id,
				'exp'  => time() + self::USER_TTL,
			),
			$secret
		);
	}

	/**
	 * Token de `igrOrder`.
	 *
	 * @param string $order_id Pedido.
	 * @param string $site_id  Sitio.
	 * @param string $secret   Secreto.
	 */
	public static function order( string $order_id, string $site_id, string $secret ): string {
		return self::sign(
			array(
				'typ'   => self::TYP_ORDER,
				'order' => $order_id,
				'site'  => $site_id,
				'exp'   => time() + self::ORDER_TTL,
			),
			$secret
		);
	}

	/**
	 * Token de «Tengo un problema con este pedido» (0.1.32, api-connector.md §7.3): el pedido y la cuenta de la tienda que lo compró, por un día.
	 *
	 * @param string $order_id     Pedido (su ID en WooCommerce, no el número que ve el cliente).
	 * @param string $customer_ref `wc:77`.
	 * @param string $site_id      Sitio.
	 * @param string $secret       Secreto.
	 */
	public static function order_help( string $order_id, string $customer_ref, string $site_id, string $secret ): string {
		return self::sign(
			array(
				'typ'          => self::TYP_HELP,
				'site'         => $site_id,
				'order_ref'    => $order_id,
				'customer_ref' => $customer_ref,
				'exp'          => time() + self::ORDER_TTL,
			),
			$secret
		);
	}
}
