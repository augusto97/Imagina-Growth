<?php
/**
 * `WC_Subscription` falsa para probar el recolector sin WooCommerce Subscriptions (no está instalado en la suite).
 * Como la real, extiende `WC_Order`; solo trae lo que lee el plugin (`get_date`, `get_billing_period`, `needs_payment`).
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

if ( ! class_exists( 'WC_Subscription', false ) ) {
	/**
	 * Suscripción de prueba.
	 */
	class WC_Subscription extends WC_Order { // phpcs:ignore

		/**
		 * Fechas en UTC `Y-m-d H:i:s` por tipo (`next_payment`, `cancelled`, `end`).
		 *
		 * @var array<string, string>
		 */
		public array $igr_dates = array();

		/**
		 * Periodo de cobro.
		 *
		 * @var string
		 */
		public string $igr_period = 'month';

		/**
		 * Estado propio de la suscripción (`active`, `on-hold`, `pending-cancel`, `cancelled`, `expired`), sin pasar por los de pedido.
		 *
		 * @var string
		 */
		public string $igr_status = 'active';

		/**
		 * ¿Tiene un pedido sin pagar (el que la creó o el de la última renovación)?
		 *
		 * @var bool
		 */
		public bool $igr_needs_payment = false;

		/**
		 * Periodo de cobro.
		 *
		 * @param string $context Contexto.
		 */
		public function get_billing_period( $context = 'view' ) {
			return $this->igr_period;
		}

		/**
		 * Una fecha de la suscripción, como la real: texto MySQL en UTC o 0.
		 *
		 * @param string $date_type Tipo.
		 * @param string $timezone  Zona (solo `gmt`).
		 * @return string|int
		 */
		public function get_date( $date_type, $timezone = 'gmt' ) {
			return $this->igr_dates[ $date_type ] ?? 0;
		}

		/**
		 * Estado de la suscripción.
		 *
		 * @param string $context Contexto.
		 */
		public function get_status( $context = 'view' ) {
			return $this->igr_status;
		}

		/**
		 * Como la real: mira también el pedido que la creó y el de la última renovación.
		 */
		public function needs_payment() {
			return $this->igr_needs_payment;
		}

		/**
		 * Tipo, como la real.
		 */
		public function get_type() {
			return 'shop_subscription';
		}
	}
}
