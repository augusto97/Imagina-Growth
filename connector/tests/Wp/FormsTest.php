<?php
/**
 * Formularios → `form.submitted` con los plugins reales de wordpress.org.
 *
 * @package ImaginaGrowth\Connector
 */

declare(strict_types=1);

namespace ImaginaGrowth\Connector\Tests\Wp;

use ImaginaGrowth\Connector\Collectors\Forms\ElementorFormsAdapter;
use ImaginaGrowth\Connector\Collectors\Forms\FieldMapper;
use ImaginaGrowth\Connector\Collectors\Forms\FormCollector;
use ImaginaGrowth\Connector\Collectors\Forms\FluentFormsAdapter;
use ImaginaGrowth\Connector\Collectors\Forms\FormSubmission;
use ImaginaGrowth\Connector\Collectors\Forms\GravityFormsAdapter;
use ImaginaGrowth\Connector\Collectors\Forms\JetFormBuilderAdapter;
use ImaginaGrowth\Connector\Collectors\Forms\NinjaFormsAdapter;
use ImaginaGrowth\Connector\Connection\RemoteConfig;
use ImaginaGrowth\Connector\Settings;
use ImaginaGrowth\Connector\Tests\Support\WpTestCase;

/**
 * Mapeo automático, consentimientos, campos secretos y contrato.
 */
final class FormsTest extends WpTestCase {

	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
		$this->connect();
		FormCollector::boot();
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Linux; Android 14) Chrome/130.0';
		$_SERVER['HTTP_REFERER']    = home_url( '/contacto/?utm_source=ig' );
	}

	public function tear_down(): void {
		$_POST = array();
		unset( $_SERVER['HTTP_REFERER'] );
		if ( class_exists( 'WPCF7_Submission' ) ) {
			$prop = new \ReflectionProperty( 'WPCF7_Submission', 'instance' );
			$prop->setAccessible( true );
			$prop->setValue( null, null );
		}
		parent::tear_down();
	}

	public function test_mapeo_automatico_en_espanol(): void {
		$mapped = FieldMapper::map(
			array(
				array(
					'name'  => 'nombre-completo',
					'label' => 'Nombre completo',
					'value' => 'Ana María Ruiz',
				),
				array(
					'label' => 'Correo electrónico',
					'type'  => 'text',
					'value' => 'ana@example.com',
				),
				array(
					'label' => 'Celular / WhatsApp',
					'value' => '+57 300 123 4567',
				),
				array(
					'label' => 'Nombre de la empresa',
					'value' => 'Pinturas La 14',
				),
				array(
					'label' => 'Ciudad',
					'value' => 'Manizales',
				),
				array(
					'label' => '¿En qué servicio estás interesado?',
					'value' => array( 'Pintura', 'Impermeabilización' ),
				),
				array(
					'label' => 'Contraseña',
					'type'  => 'password',
					'value' => 'secreto123',
				),
				array(
					'label' => 'Número de cédula',
					'value' => '1053123456',
				),
				array(
					'name'  => 'adjunto',
					'type'  => 'file',
					'value' => '/tmp/x.pdf',
				),
				array(
					'label' => 'Acepto recibir ofertas por WhatsApp',
					'type'  => 'checkbox',
					'value' => array( 'Sí' ),
				),
				array(
					'label' => 'Acepto la política de tratamiento de datos',
					'type'  => 'acceptance',
					'value' => '1',
				),
				array(
					'label' => 'Quiero el boletín por correo',
					'type'  => 'checkbox',
					'value' => '',
				),
				array(
					'label' => 'Cuéntanos más',
					'type'  => 'textarea',
					'value' => "Hola,\nnecesito una cotización.",
				),
			)
		);
		$this->assertSame(
			array(
				'first_name' => 'Ana',
				'last_name'  => 'María Ruiz',
				'email'      => 'ana@example.com',
				'phone'      => '+57 300 123 4567',
				'company'    => 'Pinturas La 14',
				'city'       => 'Manizales',
				'service'    => 'Pintura, Impermeabilización',
				'message'    => "Hola,\nnecesito una cotización.",
			),
			$mapped['fields']
		);
		$this->assertSame(
			array(
				'whatsapp_marketing' => true,
				'privacy_policy'     => true,
				'email_marketing'    => false,
			),
			$mapped['consents']
		);
		$json = (string) wp_json_encode( $mapped );
		foreach ( array( 'secreto123', '1053123456', 'x.pdf' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $json, 'nunca contraseñas, documentos ni archivos' );
		}
	}

	public function test_manda_todas_las_respuestas_con_su_pregunta_y_el_texto_que_vio_la_persona(): void {
		$mapped = FieldMapper::map(
			array(
				array(
					'name'  => 'your-email',
					'label' => 'Correo',
					'type'  => 'email',
					'value' => 'ana@example.com',
				),
				array(
					'name'  => 'confirma-email',
					'label' => 'Confirma tu correo',
					'type'  => 'email',
					'value' => 'ana@example.com',
				),
				array(
					'name'    => 'tipo',
					'label'   => '¿Qué tipo de inmueble es?',
					'type'    => 'select',
					'value'   => 'opt_2',
					'options' => array( 'opt_2' => 'Casa campestre' ),
				),
				array(
					'name'    => 'dias',
					'label'   => '¿Qué días puedes?',
					'type'    => 'checkbox',
					'value'   => array( '1', '3' ),
					'options' => array(
						1 => 'Lunes',
						3 => 'Miércoles',
					),
				),
				array(
					'name'  => 'metros_cuadrados',
					'type'  => 'number',
					'value' => '0',
				),
				array(
					'label' => '¿Cuál es tu presupuesto?',
					'value' => '5 a 10 millones',
				),
				array(
					'label' => '¿Tienes WhatsApp Business?',
					'value' => 'Sí',
				),
				array(
					'label' => 'Cuéntanos',
					'type'  => 'textarea',
					'value' => str_repeat( 'a', 3000 ),
				),
				array(
					'label' => 'Algo más',
					'type'  => 'text',
					'value' => 'pago con 4111 1111 1111 1111',
				),
				array(
					'label' => 'Número de identificación',
					'value' => '1053123456',
				),
				array(
					'name'  => 'origen',
					'type'  => 'hidden',
					'value' => 'interno-77',
				),
			)
		);
		$this->assertSame(
			array(
				array( 'tipo', '¿Qué tipo de inmueble es?', 'Casa campestre' ),
				array( 'dias', '¿Qué días puedes?', 'Lunes, Miércoles' ),
				array( 'metros_cuadrados', 'Metros cuadrados', '0' ),
				array( 'cual_es_tu_presupuesto', '¿Cuál es tu presupuesto?', '5 a 10 millones' ),
				array( 'tienes_whatsapp_business', '¿Tienes WhatsApp Business?', 'Sí' ),
				array( 'cuentanos', 'Cuéntanos', str_repeat( 'a', 2000 ) ),
			),
			array_map( 'array_values', $mapped['answers'] )
		);
		$this->assertSame( '5 a 10 millones', $mapped['fields']['budget'] );
		$json = (string) wp_json_encode( $mapped );
		foreach ( array( '4111', '1053123456', 'interno-77' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $json, 'nunca tarjetas, documentos ni campos ocultos' );
		}
		// Un formulario enorme no pasa de los topes.
		$many = FieldMapper::map( array_map( static fn( int $i ): array => array( 'label' => 'Pregunta ' . $i, 'value' => str_repeat( 'b', 900 ) ), range( 1, 60 ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertLessThanOrEqual( 40, count( $many['answers'] ) );
		$this->assertLessThanOrEqual( 12000, array_sum( array_map( static fn( array $a ): int => strlen( $a['answer'] ), $many['answers'] ) ) );
	}

	public function test_los_datos_del_evento_llegan_para_la_automatizacion_de_inscripcion(): void {
		$map = static fn( string $name, string $label, string $type, string $value ): array => FieldMapper::map(
			array(
				array(
					'name'  => $name,
					'label' => $label,
					'type'  => $type,
					'value' => $value,
				),
			)
		)['fields'];
		$this->assertSame( array( 'event_date' => '2027-03-19 18:00' ), $map( 'event_date', '', 'hidden', '2027-03-19 18:00' ) );
		$this->assertSame( array( 'event_date' => '2027-03-19 18:00' ), $map( 'fecha', 'Fecha del evento', 'select', '19/03/2027 6:00 pm' ) );
		$this->assertSame( array( 'event_name' => 'Webinar de color' ), $map( 'x', 'Nombre del evento', 'hidden', 'Webinar de color' ) );
		$this->assertSame( array(), $map( 'event_date', '', 'text', 'el próximo sábado' ), 'una fecha que no se entiende va solo como respuesta' );
	}

	public function test_las_respuestas_van_solo_si_el_hub_las_conoce(): void {
		$send = static fn( string $entry ): bool => FormCollector::record(
			new FormSubmission(
				'fluentforms',
				'3',
				'Cotización',
				array(
					array(
						'name'  => 'email',
						'type'  => 'email',
						'value' => 'luis@example.com',
					),
					array(
						'label' => '¿Para cuándo lo necesitas?',
						'value' => 'Este mes',
					),
				),
				$entry
			)
		);
		update_option( RemoteConfig::OPTION, array( 'settings' => array() ), false );
		$this->assertTrue( $send( '1' ) );
		update_option( RemoteConfig::OPTION, array( 'events' => array( 'schema_version' => 17 ) ), false );
		$this->assertTrue( $send( '2' ) );
		delete_option( RemoteConfig::OPTION );

		$raw = $this->outbox_raw( 'form.submitted' );
		$this->assertCount( 2, $raw );
		$this->assertContract( $raw );
		$this->assertSame( array( 16, 17 ), array_map( static fn( string $r ): int => json_decode( $r, true )['schema_version'], $raw ) );
		$props = array_map( static fn( string $r ): array => json_decode( $r, true )['properties'], $raw );
		$this->assertArrayNotHasKey( 'answers', $props[0], 'un hub sin la v17 rechazaría el envío' );
		$this->assertSame(
			array(
				array(
					'key'      => 'para_cuando_lo_necesitas',
					'question' => '¿Para cuándo lo necesitas?',
					'answer'   => 'Este mes',
				),
			),
			$props[1]['answers']
		);
	}

	public function test_cada_plugin_da_el_texto_de_la_opcion_y_no_su_valor(): void {
		update_option( RemoteConfig::OPTION, array( 'events' => array( 'schema_version' => 17 ) ), false );
		$answers = function (): array {
			$raw = $this->outbox_raw( 'form.submitted' );
			$this->assertContract( $raw );
			return array_column( json_decode( (string) end( $raw ), true )['properties']['answers'], 'answer', 'question' );
		};
		GravityFormsAdapter::handle(
			array(
				'id'  => '900',
				'1'   => 'v2',
				'2.1' => 'l',
				'2.2' => 'm',
				'3'   => '["x"]',
				'4'   => 'Instalación|50000',
			),
			array(
				'id'     => 4,
				'title'  => 'Contacto',
				'fields' => array(
					array(
						'id'      => 1,
						'type'    => 'select',
						'label'   => 'Tamaño',
						'choices' => array(
							array(
								'text'  => 'Más de 100 m²',
								'value' => 'v2',
							),
						),
					),
					array(
						'id'      => 2,
						'type'    => 'checkbox',
						'label'   => 'Días',
						'choices' => array(
							array(
								'text'  => 'Lunes',
								'value' => 'l',
							),
							array(
								'text'  => 'Martes',
								'value' => 'm',
							),
						),
					),
					array(
						'id'      => 3,
						'type'    => 'multiselect',
						'label'   => 'Zonas',
						'choices' => array(
							array(
								'text'  => 'Exterior',
								'value' => 'x',
							),
						),
					),
					array(
						'id'    => 4,
						'type'  => 'option',
						'label' => 'Extra',
					),
				),
			)
		);
		$this->assertSame(
			array(
				'Tamaño' => 'Más de 100 m²',
				'Días'   => 'Lunes, Martes',
				'Zonas'  => 'Exterior',
				'Extra'  => 'Instalación',
			),
			$answers()
		);

		FluentFormsAdapter::handle(
			901,
			array(
				'dropdown' => 'opt_a',
				'clave_x'  => 'secreto',
				'lead_src' => 'oculto',
			),
			(object) array(
				'id'          => 2,
				'title'       => 'Cotización',
				'form_fields' => (string) wp_json_encode(
					array(
						'fields' => array(
							array(
								'element' => 'container',
								'columns' => array(
									array(
										'fields' => array(
											array(
												'element'  => 'select',
												'attributes' => array( 'name' => 'dropdown' ),
												'settings' => array(
													'label' => '¿Qué buscas?',
													'advanced_options' => array(
														array(
															'label' => 'Un apartamento',
															'value' => 'opt_a',
														),
													),
												),
											),
										),
									),
								),
							),
							array(
								'element'    => 'input_password',
								'attributes' => array( 'name' => 'clave_x' ),
							),
							array(
								'element'    => 'input_hidden',
								'attributes' => array( 'name' => 'lead_src' ),
							),
						),
					)
				),
			)
		);
		$this->assertSame( array( '¿Qué buscas?' => 'Un apartamento' ), $answers() );

		NinjaFormsAdapter::handle(
			array(
				'form_id' => 5,
				'fields'  => array(
					array(
						'key'     => 'listselect_1',
						'label'   => 'Sede',
						'type'    => 'listselect',
						'value'   => 'n',
						'options' => array(
							array(
								'label' => 'Norte',
								'value' => 'n',
							),
						),
					),
				),
			)
		);
		$this->assertSame( array( 'Sede' => 'Norte' ), $answers() );

		ElementorFormsAdapter::handle(
			new class() {
				public function get( string $key ): array {
					return 'fields' === $key ? array(
						'sede' => array(
							'id'        => 'sede',
							'title'     => '¿En qué sede?',
							'type'      => 'select',
							'value'     => 's1',
							'raw_value' => 's1',
						),
					) : array();
				}
				public function get_form_settings( string $key ): mixed {
					return 'form_fields' === $key ? array(
						array(
							'custom_id'     => 'sede',
							'field_options' => "Centro|s1\nNorte|s2",
						),
					) : 'Contacto';
				}
			}
		);
		$this->assertSame( array( '¿En qué sede?' => 'Centro' ), $answers() );

		$jet = new \ReflectionMethod( JetFormBuilderAdapter::class, 'fields' );
		$jet->setAccessible( true );
		$this->assertSame(
			array(
				'plan'  => array(
					'label'   => '¿Qué plan?',
					'type'    => 'select',
					'options' => array( 'p1' => 'Básico' ),
				),
				'clave' => array(
					'label'   => 'Clave',
					'type'    => 'password',
					'options' => array(),
				),
			),
			$jet->invoke( null, parse_blocks( '<!-- wp:jet-forms/select-field {"name":"plan","label":"¿Qué plan?","field_options":[{"label":"Básico","value":"p1"}]} /--><!-- wp:jet-forms/text-field {"name":"clave","label":"Clave","field_type":"password"} /-->' ) )
		);
		delete_option( RemoteConfig::OPTION );
	}

	public function test_envio_generico_cumple_el_contrato(): void {
		$ok = FormCollector::record(
			new FormSubmission(
				'fluentforms',
				'3',
				'Cotización',
				array(
					array(
						'name'  => 'email',
						'type'  => 'email',
						'value' => 'Luis@Example.com',
					),
				),
				'91'
			)
		);
		$this->assertTrue( $ok );
		$raw = $this->outbox_raw( 'form.submitted' );
		$this->assertCount( 1, $raw );
		$this->assertContract( $raw );
		$env = json_decode( $raw[0], true );
		$this->assertSame( 'luis@example.com', $env['identity']['email'] );
		$this->assertSame( '/contacto/', $env['properties']['page_path'], 'del Referer del envío AJAX' );
		$this->assertStringContainsString( '"consents":{}', $raw[0] );
		$this->assertArrayHasKey( 'consent', $env['context'] );

		// Mismo envío (misma entrada): mismo event_id, el outbox no duplica.
		FormCollector::record( new FormSubmission( 'fluentforms', '3', 'Cotización', array(), '91' ) );
		$this->assertCount( 1, $this->outbox_raw( 'form.submitted' ) );
	}

	public function test_las_entradas_marcadas_como_spam_no_son_leads(): void {
		$form  = array(
			'id'     => 4,
			'title'  => 'Contacto',
			'fields' => array(
				array(
					'id'         => 1,
					'type'       => 'email',
					'label'      => 'Correo',
					'adminLabel' => 'email',
				),
			),
		);
		$entry = array(
			'id'     => '501',
			'status' => 'spam',
			'1'      => 'bot@example.com',
		);
		// Gravity Forms dispara gform_after_submission también con lo que su antispam marcó (G8).
		GravityFormsAdapter::handle( $entry, $form );
		$this->assertSame( array(), $this->outbox_raw( 'form.submitted' ) );
		$entry['status'] = 'active';
		GravityFormsAdapter::handle( $entry, $form );
		$this->assertCount( 1, $this->outbox_raw( 'form.submitted' ) );

		// Fluent Forms: la fila de la entrada dice si quedó como spam.
		global $wpdb;
		$table = $wpdb->prefix . 'fluentform_submissions';
		$wpdb->query( "CREATE TABLE {$table} (id bigint unsigned NOT NULL, status varchar(45) NULL, PRIMARY KEY (id))" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
		$wpdb->insert(
			$table,
			array(
				'id'     => 77,
				'status' => 'spam',
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			$table,
			array(
				'id'     => 78,
				'status' => 'unread',
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$data = array( 'email' => 'otro-bot@example.com' );
		FluentFormsAdapter::handle(
			77,
			$data,
			(object) array(
				'id'    => 2,
				'title' => 'Cotización',
			)
		);
		$this->assertCount( 1, $this->outbox_raw( 'form.submitted' ) );
		FluentFormsAdapter::handle(
			78,
			$data,
			(object) array(
				'id'    => 2,
				'title' => 'Cotización',
			)
		);
		$this->assertCount( 2, $this->outbox_raw( 'form.submitted' ) );
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange
	}

	public function test_contact_form_7(): void {
		if ( ! class_exists( 'WPCF7_ContactForm' ) ) {
			$this->markTestSkipped( 'Contact Form 7 no está instalado.' );
		}
		$form = \WPCF7_ContactForm::get_template( array( 'title' => 'Contacto' ) );
		$form->set_properties(
			array(
				'form' => '<label>Tu nombre [text* your-name]</label> <label>Correo [email* your-email]</label> <label>Celular [tel your-phone]</label> <label>¿Qué área? [select area "Ventas|ventas@tienda.co" "Soporte|soporte@tienda.co"]</label> <label>¿Cuántas paredes son? <br> [number paredes]</label> [textarea your-message] [acceptance acepto-whatsapp optional] Quiero recibir ofertas por WhatsApp [/acceptance] [submit "Enviar"]',
			)
		);
		$id = $form->save();
		$this->assertGreaterThan( 0, $id );
		update_option( RemoteConfig::OPTION, array( 'events' => array( 'schema_version' => 17 ) ), false );
		$form  = \WPCF7_ContactForm::get_instance( $id );
		$_POST = array(
			'_wpcf7'          => (string) $id,
			'_wpcf7_version'  => WPCF7_VERSION,
			'_wpcf7_locale'   => 'es_CO',
			'_wpcf7_unit_tag' => 'wpcf7-f' . $id . '-o1',
			'your-name'       => 'Ana Ruiz',
			'your-email'      => 'ANA@Example.com',
			'your-phone'      => '300 123 4567',
			'area'            => 'Soporte',
			'paredes'         => '4',
			'your-message'    => 'Quiero una cotización',
			'acepto-whatsapp' => '1',
		);
		add_filter( 'wpcf7_skip_spam_check', '__return_true' );
		$result = $form->submit( array( 'skip_mail' => true ) );
		$this->assertSame( 'mail_sent', $result['status'] );

		$raw = $this->outbox_raw( 'form.submitted' );
		$this->assertCount( 1, $raw );
		$this->assertContract( $raw );
		$env = json_decode( $raw[0], true );
		$this->assertSame( 'cf7', $env['properties']['form_plugin'] );
		$this->assertSame( (string) $id, $env['properties']['form_id'] );
		$this->assertSame( 'Contacto', $env['properties']['form_name'] );
		$this->assertSame(
			array(
				'first_name' => 'Ana',
				'last_name'  => 'Ruiz',
				'email'      => 'ANA@Example.com',
				'phone'      => '300 123 4567',
				'message'    => 'Quiero una cotización',
			),
			$env['properties']['fields']
		);
		$this->assertSame(
			array(
				'¿Qué área?'            => 'Soporte',
				'¿Cuántas paredes son?' => '4',
				'Your message'          => 'Quiero una cotización',
			),
			array_column( $env['properties']['answers'], 'answer', 'question' )
		);
		$this->assertStringNotContainsString( 'soporte@tienda.co', $raw[0], 'el correo interno del área no se manda' );
		$this->assertSame( array( 'whatsapp_marketing' => true ), $env['properties']['consents'] );
		$this->assertSame( 'ana@example.com', $env['identity']['email'] );
		$this->assertSame( '300 123 4567', $env['identity']['phone'] );
		$this->assertSame( 'server', $env['source']['type'] ?? 'server' );
	}

	public function test_contact_form_7_con_errores_no_registra(): void {
		if ( ! class_exists( 'WPCF7_ContactForm' ) ) {
			$this->markTestSkipped( 'Contact Form 7 no está instalado.' );
		}
		$form = \WPCF7_ContactForm::get_template( array( 'title' => 'Contacto' ) );
		$form->set_properties( array( 'form' => '[email* your-email] [submit]' ) );
		$id    = $form->save();
		$_POST = array(
			'_wpcf7'          => (string) $id,
			'_wpcf7_unit_tag' => 'wpcf7-f' . $id . '-o1',
			'your-email'      => 'no-es-correo',
		);
		add_filter( 'wpcf7_skip_spam_check', '__return_true' );
		$result = \WPCF7_ContactForm::get_instance( $id )->submit( array( 'skip_mail' => true ) );
		$this->assertSame( 'validation_failed', $result['status'] );
		$this->assertSame( array(), $this->outbox_raw( 'form.submitted' ) );
	}

	public function test_wpforms_lite(): void {
		if ( ! function_exists( 'wpforms' ) ) {
			$this->markTestSkipped( 'WPForms Lite no está instalado.' );
		}
		$form_id = wp_insert_post(
			array(
				'post_type'   => 'wpforms',
				'post_status' => 'publish',
				'post_title'  => 'Cotización',
			)
		);
		$data    = array(
			'id'       => (string) $form_id,
			'field_id' => 6,
			'fields'   => array(
				1 => array(
					'id'     => '1',
					'type'   => 'name',
					'label'  => 'Nombre',
					'format' => 'first-last',
				),
				2 => array(
					'id'    => '2',
					'type'  => 'email',
					'label' => 'Correo electrónico',
				),
				3 => array(
					'id'    => '3',
					'type'  => 'text',
					'label' => 'Celular / WhatsApp',
				),
				4 => array(
					'id'    => '4',
					'type'  => 'textarea',
					'label' => 'Mensaje',
				),
				5 => array(
					'id'      => '5',
					'type'    => 'checkbox',
					'label'   => 'Novedades',
					'choices' => array(
						1 => array(
							'label' => 'Acepto recibir ofertas por WhatsApp',
							'value' => '',
						),
					),
				),
			),
			'settings' => array(
				'form_title'          => 'Cotización',
				'antispam'            => '0',
				'antispam_v3'         => '0',
				'ajax_submit'         => '0',
				'notification_enable' => '0',
			),
		);
		wp_update_post(
			array(
				'ID'           => $form_id,
				'post_content' => wpforms_encode( $data ),
			)
		);
		wpforms()->obj( 'process' )->process(
			array(
				'id'     => (string) $form_id,
				'fields' => array(
					1 => array(
						'first' => 'Ana',
						'last'  => 'Ruiz',
					),
					2 => 'ana@example.com',
					3 => '300 123 4567',
					4 => 'Necesito pintar mi casa',
					5 => array( 'Acepto recibir ofertas por WhatsApp' ),
				),
			)
		);
		$this->assertSame( array(), (array) ( wpforms()->obj( 'process' )->errors[ $form_id ] ?? array() ), 'WPForms aceptó el envío' );

		$raw = $this->outbox_raw( 'form.submitted' );
		$this->assertCount( 1, $raw );
		$this->assertContract( $raw );
		$env = json_decode( $raw[0], true );
		$this->assertSame( 'wpforms', $env['properties']['form_plugin'] );
		$this->assertSame( (string) $form_id, $env['properties']['form_id'] );
		$this->assertSame( 'Cotización', $env['properties']['form_name'] );
		$this->assertSame( 'Ana', $env['properties']['fields']['first_name'] );
		$this->assertSame( 'Ruiz', $env['properties']['fields']['last_name'] );
		$this->assertSame( 'ana@example.com', $env['properties']['fields']['email'] );
		$this->assertSame( '300 123 4567', $env['properties']['fields']['phone'] );
		$this->assertSame( 'Necesito pintar mi casa', $env['properties']['fields']['message'] );
		$this->assertTrue( $env['properties']['consents']['whatsapp_marketing'] );
	}

	public function test_formularios_apagados_en_la_pestana_datos(): void {
		remove_all_actions( 'wpcf7_submit' );
		remove_all_actions( 'wpforms_process_complete' );
		Settings::save( array( 'forms' => false ) );
		FormCollector::boot();
		$this->assertFalse( has_action( 'wpcf7_submit' ) );
		$this->assertFalse( has_action( 'wpforms_process_complete' ) );
		Settings::save( array( 'forms' => true ) );
		FormCollector::boot();
		$this->assertSame( class_exists( 'WPCF7_ContactForm' ), (bool) has_action( 'wpcf7_submit' ) );
		$this->assertSame( array_values( array_filter( array( class_exists( 'WPCF7_ContactForm' ) ? 'cf7' : null, function_exists( 'wpforms' ) ? 'wpforms' : null ) ) ), FormCollector::detected() );
	}

	public function test_administradores_no_generan_leads(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertFalse(
			FormCollector::record(
				new FormSubmission(
					'cf7',
					'1',
					'Contacto',
					array(
						array(
							'type'  => 'email',
							'value' => 'admin@example.com',
						),
					)
				)
			)
		);
		wp_set_current_user( 0 );
		$this->assertSame( array(), $this->outbox_raw( 'form.submitted' ) );
	}
}
