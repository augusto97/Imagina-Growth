<?php
/**
 * Configuración que entrega el hub (`GET /v1/s/config`), en caché un día.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Connection;

use ImaginaGrowth\Connector\Events\EventFactory;
use ImaginaGrowth\Connector\Support\Http;
use ImaginaGrowth\Connector\Support\Logger;

/**
 * Valores por defecto de docs/api-connector.md §5.1, sobrescritos por el hub.
 */
final class RemoteConfig {

	public const OPTION = 'igr_remote_config';

	private const DEFAULTS = array(
		// Con los estados de los plugins de envío (0.1.25): un pedido pagado que se despacha sigue siendo una venta.
		'paid_statuses'     => array( 'processing', 'completed', 'shipped', 'partial-shipped', 'in-transit', 'out-for-delivery', 'delivered' ),
		'cod_gateways'      => array( 'cod' ),
		'cod_paid_statuses' => array( 'completed' ),
		'offline_gateways'  => array( 'bacs', 'cheque', 'cod' ),
		'excluded_roles'    => array( 'administrator', 'shop_manager' ),
		'backfill_months'   => 24,
		'early_capture'     => false,
	);

	/**
	 * Caché por petición.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $settings = null;

	/**
	 * Ajustes efectivos.
	 *
	 * @return array<string, mixed>
	 */
	public static function settings(): array {
		if ( null === self::$settings ) {
			$stored         = get_option( self::OPTION, array() );
			$remote         = is_array( $stored ) && is_array( $stored['settings'] ?? null ) ? $stored['settings'] : array();
			self::$settings = array_merge( self::DEFAULTS, array_intersect_key( $remote, self::DEFAULTS ) );
			/**
			 * Permite ajustar la configuración efectiva (por ejemplo, estados pagados personalizados).
			 *
			 * @param array<string, mixed> $settings Ajustes.
			 */
			self::$settings = (array) apply_filters( 'igr_settings', self::$settings );
		}
		return self::$settings;
	}

	/**
	 * Un ajuste como lista de textos.
	 *
	 * @param string $key Clave.
	 * @return list<string>
	 */
	public static function list( string $key ): array {
		$value = self::settings()[ $key ] ?? array();
		return is_array( $value ) ? array_values( array_map( 'strval', $value ) ) : array();
	}

	/**
	 * ¿El pedido cuenta como pagado? Contraentrega solo en `cod_paid_statuses`.
	 *
	 * @param string $status  Estado sin `wc-`.
	 * @param string $gateway ID de la pasarela.
	 */
	public static function is_paid( string $status, string $gateway ): bool {
		if ( in_array( $gateway, self::list( 'cod_gateways' ), true ) ) {
			return in_array( $status, self::list( 'cod_paid_statuses' ), true );
		}
		return in_array( $status, self::list( 'paid_statuses' ), true );
	}

	/**
	 * ¿La pasarela es de pago fuera de línea?
	 *
	 * @param string $gateway ID de la pasarela.
	 */
	public static function is_offline( string $gateway ): bool {
		return '' !== $gateway && in_array( $gateway, self::list( 'offline_gateways' ), true );
	}

	/**
	 * Meses de historial a importar.
	 */
	public static function backfill_months(): int {
		return max( 1, (int) ( self::settings()['backfill_months'] ?? 24 ) );
	}

	/**
	 * Descarga la configuración del hub (solo desde un job, nunca en la petición del visitante). Le informa la versión
	 * del plugin (`plugin_version`, firmada en la consulta con la v2) y guarda las versiones de la firma que anuncia el
	 * hub (`signature`, docs/api-connector.md §2.3).
	 */
	public static function refresh(): bool {
		if ( ! Connection::is_connected() ) {
			return false;
		}
		$url      = add_query_arg( 'plugin_version', rawurlencode( IGR_VERSION ), Connection::api_url( 'v1/s/config' ) );
		$response = Http::signed( 'GET', $url, null, Connection::site_id(), Connection::secret(), false, 10 );
		if ( ! $response->ok() || ! is_array( $response->json ) ) {
			Logger::warning( 'No se pudo leer la configuración del hub: ' . $response->describe() );
			return false;
		}
		$data               = $response->json;
		$data['fetched_at'] = time();
		$data['address']    = array_merge( is_array( $data['address'] ?? null ) ? $data['address'] : array(), array( 'here' => Connection::address() ) );
		Connection::remember_hub_signature( $data['signature'] ?? null );
		$before = get_option( self::OPTION, array() );
		update_option( self::OPTION, $data, false );
		self::$settings = null;
		// La respuesta del dueño sobre esta dirección (0.1.30). Un hub que no la conoce no dice nada: se sigue como siempre.
		if ( 'copy' === ( $data['address']['status'] ?? '' ) ) {
			Connection::mark_copy();
		} else {
			Connection::clear_copy();
		}
		\ImaginaGrowth\Connector\Tracking\TrackerConfig::rebuild();
		// La ayuda y el formulario se pintan en el HTML (0.1.32): si cambiaron, las páginas donde están salen de la caché.
		if ( ( is_array( $before ) ? ( $before['help'] ?? null ) : null ) !== ( $data['help'] ?? null ) ) {
			\ImaginaGrowth\Connector\Onsite\HelpSlots::purge_pages();
		}
		return true;
	}

	/**
	 * Versión del contrato con la que salen los eventos: la del plugin o la del hub, la menor. Un hub rechaza las versiones
	 * que no conoce, así que hasta que anuncie la suya (`events.schema_version` de `/v1/s/config`, desde el hub 0.75.0) se
	 * manda la 16, la última que conocen los de antes.
	 */
	public static function schema_version(): int {
		$stored = get_option( self::OPTION, array() );
		$known  = is_array( $stored ) && is_array( $stored['events'] ?? null ) ? ( $stored['events']['schema_version'] ?? null ) : null;
		return min( EventFactory::SCHEMA_VERSION, is_int( $known ) && $known >= 16 ? $known : 16 );
	}

	/**
	 * Lo que el hub sabe de la dirección de este sitio (`address` de `/v1/s/config`, docs/api-connector.md §4.3): `ok`; `pending`,
	 * falta que el dueño responda si es una copia de prueba o si cambió de dirección; o `copy`. Una respuesta guardada para otra
	 * dirección (la base de datos se copió) no vale.
	 *
	 * @return array{status:string, url:string, answer_url:string}
	 */
	public static function address(): array {
		$stored  = get_option( self::OPTION, array() );
		$address = is_array( $stored ) && is_array( $stored['address'] ?? null ) ? $stored['address'] : array();
		$address = Connection::address() === ( $address['here'] ?? '' ) ? $address : array();
		$status  = $address['status'] ?? '';
		$url     = $address['url'] ?? '';
		$answer  = $address['answer_url'] ?? '';
		return array(
			'status'     => in_array( $status, array( 'pending', 'copy' ), true ) ? $status : 'ok',
			'url'        => is_string( $url ) ? $url : '',
			'answer_url' => is_string( $answer ) && Connection::is_hub_url( $answer ) ? $answer : '',
		);
	}

	/**
	 * Limpia la caché por petición.
	 */
	public static function reset(): void {
		self::$settings = null;
	}
}
