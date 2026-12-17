<?php
/**
 * Desinstalación (auditoría G9).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Wp;

use ImaginaGrowth\Connector\Installer;
use ImaginaGrowth\Connector\Support\RateLimit;
use ImaginaGrowth\Connector\Tests\Support\WpTestCase;

/**
 * Al desinstalar no quedan secretos, respuestas de comandos, correos, roles ni metas del plugin; lo que es del
 * negocio (pedidos, consentimientos, roles de otros plugins, opciones de otros) se queda.
 */
final class UninstallTest extends WpTestCase {

	public function test_desinstalar_no_deja_secretos_datos_ni_roles_del_plugin(): void {
		global $wpdb;
		$this->connect();
		update_option( 'igr_settings', array( 'a' => 1 ) );
		update_option( 'igr_privacy_pending', array( array( 'email' => 'ana@example.com' ) ), false );
		update_option( 'igr_demo_store', 1 );
		set_transient( 'igr_cmd_r_' . str_repeat( 'a', 32 ), array( 'body' => array( 'email' => 'ana@example.com' ) ), DAY_IN_SECONDS );
		set_transient( 'igr_connect_nonce', 'n', 600 );
		set_transient( 'igr_batch_cap', 100, 600 );
		RateLimit::lock( 'prueba', 60 );
		update_option( 'otro_plugin_igr_', 'se queda' );

		$user = self::factory()->user->create( array( 'role' => 'customer' ) );
		update_user_meta( $user, 'igr_tier', 'tr_oro' );
		update_user_meta( $user, 'igr_tier_role', 'igr_vip' );
		update_user_meta( $user, '_igr_profile', array( 'email' => 'ana@example.com' ) );
		update_user_meta( $user, 'igr_dismissed_update', '0.1.22' );
		update_user_meta( $user, 'nickname_otro', 'se queda' );
		add_role( 'igr_vip', 'VIP', array( 'read' => true ) );
		add_role( 'mayorista', 'Mayorista', array( 'read' => true ) );
		update_option( 'igr_roles', array( 'igr_vip' ), false );
		get_userdata( $user )->add_role( 'igr_vip' );

		$product = new \WC_Product_Simple();
		$product->set_name( 'Pintura' );
		$product->set_regular_price( '1000' );
		$product->save();
		update_post_meta( $product->get_id(), '_igr_hash', 'abc' );
		$order = wc_create_order();
		$order->update_meta_data( '_igr_ctx', array( 'aid' => 'a_1' ) );
		$order->update_meta_data( '_igr_consents', array( 'whatsapp' => true ) );
		$order->save();

		Installer::uninstall();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$left = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( 'igr_' ) . '%', '%' . $wpdb->esc_like( '_transient_igr_' ) . '%' ) );
		$this->assertSame( array(), $left );
		$this->assertSame( 'se queda', get_option( 'otro_plugin_igr_' ) );
		$this->assertSame( array(), $wpdb->get_col( $wpdb->prepare( "SELECT meta_key FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key LIKE %s", $user, '%' . $wpdb->esc_like( 'igr_' ) . '%' ) ) );
		$this->assertSame( 'se queda', get_user_meta( $user, 'nickname_otro', true ) );
		$this->assertNull( get_role( 'igr_vip' ) );
		$this->assertNotNull( get_role( 'mayorista' ), 'el rol de otro plugin se queda' );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s", '_igr_hash' ) ) );

		$ctx      = 0;
		$consents = 0;
		foreach ( array( $wpdb->postmeta, $wpdb->prefix . 'wc_orders_meta' ) as $table ) {
			if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
				continue;
			}
			$ctx      += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE meta_key = %s", '_igr_ctx' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$consents += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE meta_key = %s", '_igr_consents' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 0, $ctx, 'los identificadores de seguimiento del pedido se van' );
		$this->assertSame( 1, $consents, 'el registro de consentimiento del pedido es del negocio' );
		remove_role( 'mayorista' );
	}
}
