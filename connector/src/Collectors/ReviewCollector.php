<?php
/**
 * `review.submitted` cuando una reseña de producto queda aprobada, y `review.updated` cuando cambia o se retira.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Collectors;

use ImaginaGrowth\Connector\Events\EventFactory;
use ImaginaGrowth\Connector\Events\Recorder;
use ImaginaGrowth\Connector\Support\Dates;
use ImaginaGrowth\Connector\Support\Logger;
use ImaginaGrowth\Connector\Support\Uuid;
use ImaginaGrowth\Connector\Support\Woo;

/**
 * Reseñas nativas de WooCommerce (comentarios `review` con la meta `rating`).
 */
final class ReviewCollector {

	/** Última reseña que ya se volvió a mandar con su texto, o `done` (0.1.27). */
	public const TEXT_OPTION = 'igr_reviews_text';

	/** Contrato en el que una reseña trae su texto y también se avisa cuando la tienda la retira. */
	private const SCHEMA = 19;

	private const STATUSES = array(
		'1'     => 'approved',
		'0'     => 'pending',
		'spam'  => 'spam',
		'trash' => 'trash',
	);

	/**
	 * Registra los hooks.
	 */
	public static function register(): void {
		add_action( 'comment_post', array( self::class, 'on_comment_post' ), 20, 2 );
		add_action( 'transition_comment_status', array( self::class, 'on_transition' ), 20, 3 );
		add_action( 'edit_comment', array( self::class, 'on_edit' ), 20, 1 );
		add_action( 'delete_comment', array( self::class, 'on_delete' ), 20, 2 );
	}

	/**
	 * Comentario nuevo (llega aprobado si la tienda no modera).
	 *
	 * @param mixed $comment_id ID.
	 * @param mixed $approved   1, 0 o 'spam'.
	 */
	public static function on_comment_post( mixed $comment_id, mixed $approved ): void {
		if ( 1 === (int) $approved ) {
			$comment = get_comment( (int) $comment_id );
			if ( $comment instanceof \WP_Comment ) {
				self::record( $comment );
			}
		}
	}

	/**
	 * Cambio de estado (moderación): también cuando la dejan pendiente, la marcan como spam o la mandan a la papelera.
	 *
	 * @param mixed $new_status Nuevo.
	 * @param mixed $old_status Anterior.
	 * @param mixed $comment    Comentario.
	 */
	public static function on_transition( mixed $new_status, mixed $old_status, mixed $comment ): void {
		// `delete` llega cuando la calificación ya no existe: de eso se encarga `on_delete`.
		if ( $comment instanceof \WP_Comment && 'delete' !== $new_status ) {
			if ( 'approved' === $new_status ) {
				self::record( $comment ); // la primera vez que se ve; con la misma clave, el hub no la cuenta dos veces
			}
			self::record( $comment, time() );
		}
	}

	/**
	 * Le cambiaron el texto o la calificación a una reseña que está a la vista.
	 *
	 * @param mixed $comment_id ID.
	 */
	public static function on_edit( mixed $comment_id ): void {
		$comment = get_comment( (int) $comment_id );
		if ( $comment instanceof \WP_Comment && '1' === (string) $comment->comment_approved ) {
			self::record( $comment, time() );
		}
	}

	/**
	 * La borran para siempre. Si ya estaba en spam o en la papelera, no cambia nada.
	 *
	 * @param mixed $comment_id ID.
	 * @param mixed $comment    Comentario, antes de borrarse.
	 */
	public static function on_delete( mixed $comment_id, mixed $comment = null ): void {
		$comment = $comment instanceof \WP_Comment ? clone $comment : null;
		if ( null !== $comment && in_array( (string) $comment->comment_approved, array( '1', '0' ), true ) ) {
			$comment->comment_approved = 'trash';
			self::record( $comment, time() );
		}
	}

	/**
	 * Vuelve a mandar una sola vez las reseñas de la tienda: las que llegaron antes de la 0.1.27 no traían el texto, y las
	 * que se retiraron no se avisaban. Lo pide la actualización del plugin (`Installer::after_update`); corre en la tarea de
	 * cada 5 minutos, por tandas, y como importación: no dispara nada.
	 */
	public static function catch_up(): void {
		$factory = EventFactory::current();
		$cursor  = get_option( self::TEXT_OPTION, 'done' );
		if ( 'done' === $cursor || null === $factory || $factory->schema < self::SCHEMA ) {
			return;
		}
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_type = 'review' AND comment_ID > %d ORDER BY comment_ID LIMIT 200", (int) $cursor ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $ids as $id ) {
			$comment  = get_comment( (int) $id );
			$envelope = $comment instanceof \WP_Comment ? self::envelope( $factory, $comment, true ) : null;
			if ( null !== $envelope ) {
				// Sin la persona: el hub ya la conoce, y si pidió borrar sus datos no debe volver a crearla.
				$envelope['identity']                   = (object) array();
				$envelope['properties']                 = (array) $envelope['properties'];
				$envelope['properties']['customer_ref'] = null;
			}
			if ( null !== $envelope && ! Recorder::record( $envelope ) ) {
				// La de los últimos 7 días ya salió sin su texto y la cola no acepta otra igual.
				$envelope['event_id'] = Uuid::event( $factory->site_id(), 'review:' . $id . ':text' );
				Recorder::record( $envelope );
			}
			$cursor = (int) $id;
		}
		update_option( self::TEXT_OPTION, count( $ids ) < 200 ? 'done' : $cursor, false );
	}

	/**
	 * Sobre de `review.submitted` (también lo usa la importación) o, con `$at`, de `review.updated`. Null si no es una
	 * reseña con nota.
	 *
	 * @param EventFactory $factory Fábrica.
	 * @param \WP_Comment  $comment Comentario.
	 * @param bool         $import  Importación histórica.
	 * @param int|null     $at      Cuándo cambió en WordPress (hora UNIX); null si es la reseña nueva o la importación.
	 * @return array<string, mixed>|null
	 */
	public static function envelope( EventFactory $factory, \WP_Comment $comment, bool $import = false, ?int $at = null ): ?array {
		// Las reseñas de producto son de la tienda: sin WooCommerce no hay producto al que pertenezcan.
		if ( ! Woo::active() || 'review' !== $comment->comment_type || 'product' !== get_post_type( (int) $comment->comment_post_ID ) ) {
			return null;
		}
		$full = $factory->schema >= self::SCHEMA;
		if ( null !== $at && ! $full ) {
			return null; // un hub anterior no conoce `review.updated`
		}
		// Las que publicó el hub (`review.publish`) ya están en el hub: solo se avisa si la tienda las retira o las vuelve a mostrar.
		if ( null === $at && '' !== (string) get_comment_meta( (int) $comment->comment_ID, 'igr_review_id', true ) ) {
			return null;
		}
		$rating = (int) get_comment_meta( (int) $comment->comment_ID, 'rating', true );
		if ( $rating < 1 || $rating > 5 ) {
			return null;
		}
		$status = self::STATUSES[ (string) $comment->comment_approved ] ?? null;
		// La de un producto en la papelera (`post-trashed`) vuelve sola con él. Y un hub anterior no espera que se la retiren.
		if ( null === $status || ( ! $full && 'approved' !== $status ) ) {
			return null;
		}
		$user_id = (int) $comment->user_id;
		$email   = strtolower( trim( (string) $comment->comment_author_email ) );
		$created = Dates::iso( (string) $comment->comment_date_gmt . ' UTC' );
		$props   = array(
			'product_id'     => (string) (int) $comment->comment_post_ID,
			'rating'         => $rating,
			'verified_owner' => (bool) get_comment_meta( (int) $comment->comment_ID, 'verified', true ),
			'review_id'      => (string) (int) $comment->comment_ID,
			'status'         => $status,
			'created_at'     => $created,
		);
		if ( $full ) {
			// v19: el texto y quién la firmó, los dos públicos en la ficha del producto.
			$props['body']        = mb_substr( trim( wp_strip_all_tags( (string) $comment->comment_content ) ), 0, 5000 );
			$props['author_name'] = mb_substr( trim( wp_strip_all_tags( (string) $comment->comment_author ) ), 0, 120 );
		}
		if ( null !== $at ) {
			// No es algo que haga la persona, así que va sin su identidad: no cuenta como otra reseña ni dispara nada.
			// Puede retirarse y volver varias veces: la hora del cambio va en la clave.
			return $factory->make(
				'review.updated',
				$props,
				array(
					'type'        => 'server',
					'occurred_at' => $at,
					'key'         => 'review:' . $comment->comment_ID . ':updated:' . $status . ':' . $at,
				)
			);
		}
		return $factory->make(
			'review.submitted',
			array(
				'body_length'  => mb_strlen( (string) $comment->comment_content ),
				'customer_ref' => $user_id > 0 ? 'wc:' . $user_id : null,
			) + $props,
			array(
				'type'        => $import ? 'import' : 'server',
				'occurred_at' => $created,
				'key'         => 'review:' . $comment->comment_ID . ':' . $status,
				'identity'    => array(
					'customer_ref' => $user_id > 0 ? 'wc:' . $user_id : null,
					'email'        => is_email( $email ) ? $email : null,
				),
			)
		);
	}

	/**
	 * Registra la reseña.
	 *
	 * @param \WP_Comment $comment Comentario.
	 * @param int|null    $at      Cuándo cambió (hora UNIX).
	 */
	private static function record( \WP_Comment $comment, ?int $at = null ): void {
		$factory = EventFactory::current();
		if ( null === $factory ) {
			return;
		}
		try {
			$envelope = self::envelope( $factory, $comment, false, $at );
			if ( null !== $envelope ) {
				Recorder::record( $envelope );
			}
		} catch ( \Throwable $e ) {
			Logger::error( 'Error al registrar la reseña: ' . $e->getMessage() );
		}
	}
}
