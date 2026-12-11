<?php
/**
 * Higiene do WordPress: heartbeat, XML-RPC e limpeza de transients.
 *
 * São ajustes pequenos, reversíveis e de baixo risco que reduzem carga de CPU
 * no admin (heartbeat é um carregamento completo do WP a cada 15 s) e fecham
 * superfícies usadas por bot (XML-RPC).
 *
 * @package Sentinel
 * @author  Thalisson André <thalisson.sousa.ti@gmail.com>
 * @license PolyForm-Noncommercial-1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sentinel_Hygiene {

	/** @var bool */
	private static $init = false;

	public static function init() {
		if ( self::$init ) {
			return;
		}
		self::$init = true;

		$settings = Sentinel_Plugin::settings();

		if ( ! empty( $settings['hygiene_heartbeat'] ) ) {
			add_filter( 'heartbeat_settings', array( __CLASS__, 'heartbeat_interval' ) );
			add_action( 'init', array( __CLASS__, 'drop_frontend_heartbeat' ), 1 );
		}

		if ( ! empty( $settings['hygiene_block_xmlrpc'] ) ) {
			// Desliga os métodos autenticados. O arquivo em si é barrado pelo
			// guardião (403), porque este filtro não impede o bootstrap do WP.
			add_filter( 'xmlrpc_enabled', '__return_false' );
			add_filter( 'wp_headers', array( __CLASS__, 'drop_pingback_header' ) );
		}
	}

	/**
	 * Heartbeat de 60 s no admin (padrão é 15 s no editor).
	 *
	 * @param array $settings Configuração do heartbeat.
	 * @return array
	 */
	public static function heartbeat_interval( $settings ) {
		$settings['interval'] = 60;
		return $settings;
	}

	/** Remove o heartbeat do site público (não há editor lá). */
	public static function drop_frontend_heartbeat() {
		if ( ! is_admin() && ! is_user_logged_in() ) {
			wp_deregister_script( 'heartbeat' );
		}
	}

	/**
	 * Esconde o cabeçalho X-Pingback (informa que XML-RPC está disponível).
	 *
	 * @param array $headers Cabeçalhos.
	 * @return array
	 */
	public static function drop_pingback_header( $headers ) {
		unset( $headers['X-Pingback'] );
		return $headers;
	}

	/**
	 * Apaga transients expirados em lotes.
	 *
	 * Sem cache persistente, transient é linha em wp_options; expirados ficam
	 * para trás e engordam a tabela (e o autoload, quando criados sem TTL).
	 *
	 * @param int $batch       Tamanho do lote.
	 * @param int $max_batches Teto de lotes por execução (evita timeout).
	 * @return array{before:int,deleted:int}
	 */
	public static function clean_transients( $batch = 500, $max_batches = 20 ) {
		global $wpdb;

		$batch       = max( 50, min( 2000, (int) $batch ) );
		$max_batches = max( 1, min( 100, (int) $max_batches ) );
		$now         = time();
		$like        = $wpdb->esc_like( '_transient_timeout_' ) . '%';

		$before = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %d",
				$like,
				$now
			)
		);

		$deleted = 0;
		for ( $i = 0; $i < $max_batches; $i++ ) {
			$names = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %d LIMIT %d",
					$like,
					$now,
					$batch
				)
			);
			if ( empty( $names ) ) {
				break;
			}
			foreach ( $names as $name ) {
				$key = substr( $name, strlen( '_transient_timeout_' ) );
				delete_option( $name );
				delete_option( '_transient_' . $key );
				$deleted++;
			}
			if ( count( $names ) < $batch ) {
				break;
			}
		}

		return array( 'before' => $before, 'deleted' => $deleted );
	}
}
