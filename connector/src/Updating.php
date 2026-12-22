<?php
/**
 * La petición que reemplaza el plugin por otra versión.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector;

/**
 * Cuando WordPress cambia los archivos del plugin, la petición sigue con las clases que ya había cargado y toma del disco, ya
 * nuevo, las que le falten. Las dos versiones no siempre encajan: de la 0.1.2 a la 0.1.25, en las tiendas con WooCommerce, terminaba
 * en un error fatal al anotar el cambio de versión. Por eso en esa petición no se genera ningún evento (`EventFactory::current()` y
 * `Recorder::record()`) y la foto de versiones no se toca: el cambio lo anota la versión nueva en cuanto corre.
 *
 * Vale en los dos sentidos: desde la 0.1.26 se sabe por el instalador de WordPress, y las versiones anteriores, que no lo saben, lo
 * descubren aquí porque su `IGR_VERSION` no es la de estos archivos.
 */
final class Updating {

	/** Versión a la que pertenecen estos archivos: la misma de la cabecera del plugin (lo revisan las pruebas y `bin/build-zip.sh`). */
	public const VERSION = '0.1.29';

	/**
	 * ¿El instalador ya va a reemplazar la carpeta del plugin en esta petición?
	 *
	 * @var bool
	 */
	private static bool $replacing = false;

	/**
	 * Registra los avisos del instalador de WordPress. Va siempre, también sin conexión.
	 */
	public static function register(): void {
		add_filter( 'upgrader_source_selection', array( self::class, 'on_source' ), PHP_INT_MAX, 1 );
		add_filter( 'upgrader_post_install', array( self::class, 'on_installed' ), 1, 3 );
	}

	/**
	 * Justo antes de copiar los archivos: el nombre de la carpeta descargada dice qué plugin es, también al subir un zip.
	 *
	 * @param mixed $source Carpeta de donde se copia, o un error.
	 * @return mixed Lo mismo que llega.
	 */
	public static function on_source( mixed $source ): mixed {
		if ( is_string( $source ) && self::is_ours( basename( rtrim( $source, '/\\' ) ) ) ) {
			self::$replacing = true;
		}
		return $source;
	}

	/**
	 * Después de copiarlos, por si la carpeta descargada tenía otro nombre.
	 *
	 * @param mixed $response Respuesta.
	 * @param mixed $extra    Qué se actualiza.
	 * @param mixed $result   Resultado de la copia.
	 * @return mixed Lo mismo que llega.
	 */
	public static function on_installed( mixed $response, mixed $extra = null, mixed $result = null ): mixed {
		if ( is_array( $result ) && self::is_ours( (string) ( $result['destination_name'] ?? '' ) ) ) {
			self::$replacing = true;
		}
		return $response;
	}

	/**
	 * ¿Esta petición está cambiando el plugin de versión, o quedó a mitad de camino entre dos?
	 */
	public static function active(): bool {
		if ( ! self::$replacing && self::VERSION === IGR_VERSION ) {
			return false;
		}
		// El código de antes guarda la foto de versiones aunque no haya podido anotar los cambios, y se perderían (también los de
		// otros plugins actualizados a la vez).
		if ( false === has_filter( 'pre_update_option_igr_versions', array( self::class, 'keep_versions' ) ) ) {
			add_filter( 'pre_update_option_igr_versions', array( self::class, 'keep_versions' ), 10, 2 );
		}
		return true;
	}

	/**
	 * Deja la foto de versiones como estaba.
	 *
	 * @param mixed $value Foto nueva.
	 * @param mixed $old   Foto guardada.
	 * @return mixed La guardada.
	 */
	public static function keep_versions( mixed $value, mixed $old ): mixed {
		return $old;
	}

	/**
	 * ¿Es la carpeta de este plugin?
	 *
	 * @param string $folder Nombre de la carpeta.
	 */
	private static function is_ours( string $folder ): bool {
		return '' !== $folder && dirname( plugin_basename( IGR_PLUGIN_FILE ) ) === $folder;
	}
}
