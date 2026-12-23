<?php
/**
 * Pregunta por la dirección del sitio (0.1.30, hub 0.84.0, docs/api-connector.md §4.3).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Admin;

use ImaginaGrowth\Connector\Connection\Connection;
use ImaginaGrowth\Connector\Connection\RemoteConfig;

/**
 * El hub vio las claves de este sitio en otra dirección y espera que el dueño diga si es una copia de prueba o si cambió de
 * dirección. Se responde en el panel; aquí solo se avisa, en el Escritorio, en Plugins y en la página de Imagina Growth, con lo
 * que ya está guardado de `/v1/s/config`.
 */
final class AddressNotice {

	/**
	 * Registra el aviso (solo en el admin).
	 */
	public static function register(): void {
		add_action( 'admin_notices', array( self::class, 'render' ) );
	}

	/**
	 * Pinta el aviso mientras falta la respuesta.
	 */
	public static function render(): void {
		if ( ! Connection::is_connected() || ! current_user_can( AdminPage::CAPABILITY ) || ! UpdateNotice::on_info_screen() ) {
			return;
		}
		$address = RemoteConfig::address();
		if ( 'pending' !== $address['status'] || '' === $address['answer_url'] ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p><strong>%s</strong> %s</p><p><a class="button button-primary" href="%s">%s</a></p></div>',
			esc_html__( 'Imagina Growth: ¿Cambiaste de dirección o es una copia de prueba?', 'imagina-growth' ),
			esc_html(
				sprintf(
					/* translators: 1: dirección actual del sitio, 2: dirección con la que se conectó. */
					__( 'Este sitio está en %1$s, pero usa la conexión de %2$s. Sus datos se guardan aparte, sin mezclarse con los reales, hasta que respondas.', 'imagina-growth' ),
					Connection::address(),
					self::short( $address['url'] )
				)
			),
			esc_url( $address['answer_url'] ),
			esc_html__( 'Responder en Imagina Growth', 'imagina-growth' )
		);
	}

	/**
	 * Una dirección sin `https://` para mostrarla.
	 *
	 * @param string $url Dirección.
	 */
	public static function short( string $url ): string {
		return '' === $url ? __( 'otro sitio', 'imagina-growth' ) : untrailingslashit( (string) preg_replace( '#^https?://#i', '', $url ) );
	}
}
