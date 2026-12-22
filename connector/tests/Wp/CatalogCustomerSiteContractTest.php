<?php
/**
 * Contrato de catálogo, clientes, reseñas, carrito y sitio.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Wp;

use ImaginaGrowth\Connector\Catalog\CatalogCollector;
use ImaginaGrowth\Connector\Catalog\ProductPayload;
use ImaginaGrowth\Connector\Collectors\CartCollector;
use ImaginaGrowth\Connector\Collectors\CustomerCollector;
use ImaginaGrowth\Connector\Collectors\ReviewCollector;
use ImaginaGrowth\Connector\Collectors\SiteCollector;
use ImaginaGrowth\Connector\Collectors\VisitorGuard;
use ImaginaGrowth\Connector\Commands\Handlers\ReviewUnpublish;
use ImaginaGrowth\Connector\Connection\RemoteConfig;
use ImaginaGrowth\Connector\Events\EventFactory;
use ImaginaGrowth\Connector\Installer;
use ImaginaGrowth\Connector\Outbox\Outbox;
use ImaginaGrowth\Connector\Support\Uuid;
use ImaginaGrowth\Connector\Tests\Support\WpTestCase;

/**
 * Eventos fuera de pedidos.
 */
final class CatalogCustomerSiteContractTest extends WpTestCase {

	private function factory_igr(): EventFactory {
		return new EventFactory( self::SITE_ID, 'woocommerce' );
	}

	public function test_productos_simple_variable_y_variacion(): void {
		$this->connect();
		$cat    = wp_insert_term( 'Pinturas', 'product_cat' );
		$simple = $this->product( '45000' );
		$simple->set_category_ids( array( (int) $cat['term_id'] ) );
		$simple->save();

		$variable = new \WC_Product_Variable();
		$variable->set_name( 'Vinilo tipo 1' );
		$variable->set_status( 'publish' );
		$variable->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $variable->get_id() );
		$variation->set_regular_price( '89000' );
		$variation->set_sale_price( '79000' );
		$variation->save();
		\WC_Product_Variable::sync( $variable->get_id() );
		$variable = wc_get_product( $variable->get_id() );

		$f = $this->factory_igr();
		foreach ( array( $simple, $variable, wc_get_product( $variation->get_id() ) ) as $p ) {
			$this->assertTrue( CatalogCollector::upsert( $f, $p, true, 'import' ) );
		}
		CatalogCollector::category( $f, get_term( (int) $cat['term_id'], 'product_cat' ), true, 'import' );
		$this->assertContract( $this->outbox_raw() );

		$props = ProductPayload::from( $simple );
		$this->assertSame( array( (string) $cat['term_id'] ), $props['category_ids'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $props['hash'] );
		$this->assertSame( 20, $props['stock_qty'] );
		$this->assertFalse( CatalogCollector::upsert( $f, $simple ), 'sin cambios no se reenvía' );
	}

	public function test_la_ficha_dice_de_que_esta_hecho_y_para_que_sirve_en_texto_plano(): void {
		// Eventos v22 (hub 0.80.0): descripción corta, el comienzo de la larga, atributos visibles y etiquetas.
		$this->connect();
		$product = $this->product( '95000', array( 'name' => 'Cobija térmica' ) );
		$visible = new \WC_Product_Attribute();
		$visible->set_name( 'Material' );
		$visible->set_options( array( 'Lana', 'Algodón' ) );
		$visible->set_visible( true );
		$internal = new \WC_Product_Attribute();
		$internal->set_name( 'Proveedor' );
		$internal->set_options( array( 'Bodega 3' ) );
		$internal->set_visible( false );
		$product->set_attributes( array( $visible, $internal ) );
		$product->set_short_description( '<p>Abriga sin&nbsp;pesar.</p>' );
		$product->set_description( '[vc_row full="1"]<h2>Usos</h2><ul><li>Climas fríos</li><li>Viajes &amp; camping</li></ul>[/vc_row]' . str_repeat( ' Se lava en casa con agua fría.', 80 ) );
		$product->save();
		wp_set_object_terms( $product->get_id(), array( 'Regalo' ), 'product_tag' );
		$product = wc_get_product( $product->get_id() );

		// Un hub anterior no la recibe, y al actualizarse cambia el hash: la conciliación reenvía el catálogo una vez.
		$this->hub( 21 );
		$old = ProductPayload::from( $product );
		$this->assertArrayNotHasKey( 'attributes', $old );
		$this->assertArrayNotHasKey( 'short_description', $old );
		$this->hub( 22 );
		$new = ProductPayload::from( $product );
		$this->assertNotSame( $old['hash'], $new['hash'] );
		$this->assertSame( 'Abriga sin pesar.', $new['short_description'] );
		$this->assertStringStartsWith( "Usos\nClimas fríos\nViajes & camping\nSe lava en casa", (string) $new['description'] );
		$this->assertStringEndsWith( 'agua fría.', (string) $new['description'], 'se corta en una frase completa' );
		$this->assertLessThanOrEqual( 1500, mb_strlen( (string) $new['description'] ) );
		$this->assertSame(
			array(
				array(
					'name'   => 'Material',
					'values' => array( 'Lana', 'Algodón' ),
				),
			),
			$new['attributes'],
			'uno oculto en la ficha es interno'
		);
		$this->assertSame( array( 'Regalo' ), $new['tags'] );
		CatalogCollector::upsert( EventFactory::current(), $product, true );
		$this->assertContract( $this->outbox_raw( 'catalog.product_upserted' ) );

		// Sin nada escrito va vacío, y una variación lo toma de su producto.
		$plain = ProductPayload::from( $this->product() );
		$this->assertNull( $plain['short_description'] );
		$this->assertSame( array(), $plain['tags'] );
		[ , $options ] = $this->variable_product( array( '1 sitio' => array( 'price' => '21500' ) ) );
		$this->assertArrayNotHasKey( 'tags', ProductPayload::from( $options['1 sitio'] ) );
	}

	public function test_cliente_registrado_y_actualizado(): void {
		$this->connect();
		$user = self::factory()->user->create(
			array(
				'role'       => 'customer',
				'user_email' => 'luis@example.com',
				'first_name' => 'Luis',
			)
		);
		update_user_meta( $user, 'billing_phone', '310 555 1234' );
		update_user_meta( $user, 'billing_city', 'Pereira' );
		update_user_meta( $user, 'billing_state', 'CO-RIS' );
		update_user_meta( $user, 'billing_country', 'CO' );
		$registered = CustomerCollector::registered( $this->factory_igr(), $user, true );
		$this->assertContract( array( $registered ) );
		$this->assertSame( '+573105551234', $registered['properties']['phone'] );
		$this->assertSame( 'Pereira', $registered['properties']['billing']['city'] );

		$bare = self::factory()->user->create( array( 'role' => 'customer' ) );
		$this->assertContract( array( CustomerCollector::registered( $this->factory_igr(), $bare, true ) ) );

		CustomerCollector::on_register( $user );
		update_user_meta( $user, 'billing_city', 'Manizales' );
		CustomerCollector::on_update( $user );
		$updated = $this->outbox( 'customer.updated' );
		$this->assertCount( 1, $updated );
		$this->assertSame( array( 'billing.city' ), $updated[0]['properties']['changed'] );
		$this->assertContract( $this->outbox_raw( 'customer.updated' ) );
	}

	public function test_resena_verificada(): void {
		$product = $this->product();
		$comment = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $product->get_id(),
				'comment_type'     => 'review',
				'comment_approved' => 1,
				'comment_content'  => 'Excelente cubrimiento',
			)
		);
		update_comment_meta( $comment, 'rating', 5 );
		update_comment_meta( $comment, 'verified', 1 );
		$envelope = ReviewCollector::envelope( $this->factory_igr(), get_comment( $comment ), true );
		$this->assertNotNull( $envelope );
		$this->assertContract( array( $envelope ) );
		$this->assertSame( 5, $envelope['properties']['rating'] );
	}

	/**
	 * El hub anuncia hasta qué contrato entiende.
	 *
	 * @param int $schema Versión.
	 */
	private function hub( int $schema ): void {
		update_option( RemoteConfig::OPTION, array( 'events' => array( 'schema_version' => $schema ) ), false );
		RemoteConfig::reset();
	}

	/**
	 * Reseña de un producto.
	 *
	 * @param array<string, mixed> $extra Cambios.
	 */
	private function review_of( array $extra = array() ): int {
		$comment = self::factory()->comment->create(
			$extra + array(
				'comment_post_ID'      => $this->product()->get_id(),
				'comment_type'         => 'review',
				'comment_approved'     => 1,
				'comment_content'      => 'Excelente cubrimiento',
				'comment_author'       => 'Ana María Ruiz',
				'comment_author_email' => 'ana@example.com',
			)
		);
		update_comment_meta( $comment, 'rating', 5 );
		return $comment;
	}

	public function test_una_resena_que_la_tienda_retira_tambien_se_avisa_con_su_texto_0_1_26(): void {
		$this->connect();
		$this->hub( 19 );
		ReviewCollector::register();
		$review = $this->review_of();
		$told   = fn(): array => array_column( array_column( $this->outbox( 'review.updated' ), 'properties' ), 'status' );

		wp_set_comment_status( $review, 'hold' );
		wp_spam_comment( $review );
		wp_set_comment_status( $review, 'approve' );
		wp_trash_comment( $review );
		$this->assertSame( array( 'pending', 'spam', 'approved', 'trash' ), $told() );
		$this->assertContract( $this->outbox_raw() );
		$first = $this->outbox( 'review.updated' )[0];
		$this->assertArrayNotHasKey( 'email', array_filter( (array) $first['identity'] ), 'lo hizo la tienda, no la persona' );
		// Volver a mostrarla no es otra reseña: sale con la clave de siempre y el hub la cuenta una sola vez.
		$this->assertSame( array( Uuid::event( self::SITE_ID, 'review:' . $review . ':approved' ) ), array_column( $this->outbox( 'review.submitted' ), 'event_id' ) );
		$this->assertSame( 'Excelente cubrimiento', $first['properties']['body'] );
		$this->assertSame( 'Ana María Ruiz', $first['properties']['author_name'] );
		wp_delete_comment( $review, true );
		$this->assertCount( 4, $told(), 'ya estaba en la papelera' );

		// Corregida en WordPress, y borrada de una vez.
		$other = $this->review_of();
		wp_update_comment(
			array(
				'comment_ID'      => $other,
				'comment_content' => 'Excelente cubrimiento y sin olor',
			)
		);
		$this->assertSame( 'Excelente cubrimiento y sin olor', $this->outbox( 'review.updated' )[4]['properties']['body'] );
		wp_delete_comment( $other, true );
		$this->assertSame( 'trash', $told()[5] );

		// Una del hub: solo se avisa si alguien la retira aquí, no cuando lo pide el hub.
		$hub = $this->review_of();
		update_comment_meta( $hub, 'igr_review_id', 'rv_1' );
		( new ReviewUnpublish() )->handle( array( 'comment_id' => (string) $hub ) );
		$this->assertCount( 6, $told() );
		wp_set_comment_status( $hub, 'approve' );
		wp_spam_comment( $hub );
		$this->assertSame( array( 'approved', 'spam' ), array_slice( $told(), 6 ) );
	}

	public function test_un_hub_anterior_solo_recibe_las_resenas_aprobadas_y_sin_texto(): void {
		$this->connect();
		$this->hub( 17 );
		ReviewCollector::register();
		$review = $this->review_of( array( 'comment_approved' => 0 ) );
		wp_set_comment_status( $review, 'approve' );
		wp_spam_comment( $review );
		wp_unspam_comment( $review );
		$events = $this->outbox();
		$this->assertSame( array( 'review.submitted' ), array_column( $events, 'event' ) );
		$this->assertSame( 'approved', $events[0]['properties']['status'] );
		$this->assertArrayNotHasKey( 'body', $events[0]['properties'] );
		$this->assertSame( Uuid::event( self::SITE_ID, 'review:' . $review . ':approved' ), $events[0]['event_id'] );
	}

	public function test_al_actualizar_las_resenas_vuelven_una_sola_vez_con_su_texto(): void {
		$this->connect();
		$this->hub( 17 );
		ReviewCollector::register();
		delete_option( ReviewCollector::TEXT_OPTION );
		$recent = $this->review_of( array( 'comment_approved' => 0 ) );
		wp_set_comment_status( $recent, 'approve' ); // salió esta semana, sin texto
		$old     = $this->review_of();
		$removed = $this->review_of( array( 'comment_approved' => 'spam' ) );
		$own     = $this->review_of();
		update_comment_meta( $own, 'igr_review_id', 'rv_1' );
		ReviewCollector::catch_up();
		$this->assertCount( 1, $this->outbox( 'review.submitted' ), 'en una tienda nueva no hace nada: el texto va con la importación' );

		Installer::after_update();
		ReviewCollector::catch_up();
		$this->assertCount( 1, $this->outbox( 'review.submitted' ), 'espera a un hub que lo entienda' );
		$this->hub( 19 );
		ReviewCollector::catch_up();
		$sent = array_slice( $this->outbox( 'review.submitted' ), 1 );
		$this->assertContract( $this->outbox_raw( 'review.submitted' ) );
		$this->assertSame( array( (string) $recent, (string) $old, (string) $removed ), array_column( array_column( $sent, 'properties' ), 'review_id' ) );
		$this->assertSame( array( 'approved', 'approved', 'spam' ), array_column( array_column( $sent, 'properties' ), 'status' ) );
		$this->assertSame( array( 'Excelente cubrimiento' ), array_values( array_unique( array_column( array_column( $sent, 'properties' ), 'body' ) ) ) );
		$this->assertSame( array( 'import' ), array_values( array_unique( array_column( array_column( $sent, 'source' ), 'type' ) ) ) );
		$this->assertStringNotContainsString( '@', (string) wp_json_encode( $sent ), 'sin el correo: si la persona pidió borrar sus datos, no vuelve' );

		Installer::after_update();
		ReviewCollector::catch_up();
		$this->assertCount( 4, $this->outbox( 'review.submitted' ) );
	}

	public function test_un_producto_que_vuelve_a_como_estaba_se_avisa_otra_vez_0_1_26(): void {
		$product = $this->product();
		$save    = function ( string $status, int $minutes ) use ( $product ): void {
			$product->set_status( $status );
			$product->save();
			global $wpdb;
			$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => gmdate( 'Y-m-d H:i:s', time() - $minutes * 60 ) ), array( 'ID' => $product->get_id() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			clean_post_cache( $product->get_id() );
			CatalogCollector::upsert( $this->factory_igr(), wc_get_product( $product->get_id() ) );
		};
		$save( 'publish', 90 );
		$save( 'draft', 60 );
		$save( 'draft', 59 ); // guardarlo igual no manda nada
		$save( 'publish', 10 );
		$events = $this->outbox( 'catalog.product_upserted' );
		$this->assertSame( array( 'publish', 'draft', 'publish' ), array_column( array_column( $events, 'properties' ), 'status' ) );
	}

	public function test_al_quitar_una_talla_sale_ya_la_foto_del_carrito_0_1_26(): void {
		$this->connect();
		WC()->frontend_includes();
		WC()->initialize_session();
		WC()->initialize_cart();
		WC()->cart->empty_cart();
		CartCollector::reset_token();
		VisitorGuard::reset();
		CartCollector::register();
		[ $shirt, $sizes ] = $this->variable_product(
			array(
				'M' => array(),
				'L' => array(),
			)
		);
		$keys              = array();
		foreach ( $sizes as $size => $variation ) {
			$keys[ $size ] = WC()->cart->add_to_cart( $shirt->get_id(), 1, $variation->get_id(), array( 'attribute_licencia' => $size ) );
		}
		CartCollector::record_now(); // hace un segundo: el límite de 30 s está corriendo
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . Outbox::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared

		WC()->cart->remove_cart_item( $keys['M'] );
		WC()->cart->calculate_totals();
		WC()->cart->calculate_totals();
		$events = $this->outbox();
		$this->assertSame( array( 'cart.item_removed', 'cart.updated' ), array_column( $events, 'event' ) );
		$this->assertSame( (string) $sizes['M']->get_id(), $events[0]['properties']['variation_id'] );
		$this->assertSame( array( (string) $sizes['L']->get_id() ), array_column( $events[1]['properties']['items'], 'variation_id' ) );

		// Quitar lo último también manda cómo quedó: vacío.
		WC()->cart->remove_cart_item( $keys['L'] );
		WC()->cart->calculate_totals();
		$last = array_slice( $this->outbox(), -1 )[0];
		$this->assertSame( 'cart.updated', $last['event'] );
		$this->assertSame( array(), $last['properties']['items'] );
		$this->assertContract( $this->outbox_raw() );
		CartCollector::reset_token();
	}

	public function test_carrito_y_cupon(): void {
		$this->connect();
		WC()->frontend_includes();
		WC()->initialize_session();
		WC()->initialize_cart();
		$product = $this->product( '12000' );
		CartCollector::register();
		WC()->cart->add_to_cart( $product->get_id(), 3 );
		CartCollector::on_cart_updated();
		$coupon = new \WC_Coupon();
		$coupon->set_code( 'bienvenida10' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 10 );
		$coupon->save();
		WC()->cart->apply_coupon( 'bienvenida10' );
		$events = $this->outbox();
		$names  = array_column( $events, 'event' );
		$this->assertContains( 'cart.item_added', $names );
		$this->assertContains( 'cart.updated', $names );
		$this->assertContains( 'coupon.applied', $names );
		$this->assertContract( $this->outbox_raw() );
		WC()->cart->empty_cart();
	}

	public function test_latido_y_cambio_del_sitio(): void {
		$this->connect();
		SiteCollector::heartbeat();
		$beat = $this->outbox( 'site.heartbeat' );
		$this->assertCount( 1, $beat );
		$this->assertContract( $this->outbox_raw( 'site.heartbeat' ) );
		$this->assertTrue( $beat[0]['properties']['capabilities']['woocommerce'] );

		update_option(
			'igr_versions',
			array(
				'wp'            => '6.0',
				'plugins'       => array( 'woocommerce' => '9.0.0' ),
				'theme'         => 'x',
				'theme_version' => '1',
				'checked_at'    => 0,
			),
			false
		);
		update_option( 'active_plugins', array( 'woocommerce/woocommerce.php' ) );
		SiteCollector::detect_changes();
		$changes = $this->outbox( 'site.changed' );
		$this->assertNotEmpty( $changes );
		$this->assertContract( $this->outbox_raw( 'site.changed' ) );
	}
}
