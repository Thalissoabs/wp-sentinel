<?php
/**
 * Plugin Name:       Sentinel — Monitor de Desempenho
 * Plugin URI:        https://github.com/Thalissoabs/wp-sentinel
 * Description:       Sonda o próprio site a cada 5 minutos (HTTP, MySQL, PHP e WP-Cron) e grava um histórico que explica por que ele fica lento — inclusive com o WordPress fora do ar.
 * Version:           0.3.0
 * Requires PHP:      7.4
 * Requires at least: 6.0
 * Author:            TuringTec LTDA
 * Author URI:        https://turingtec.com.br
 * License:           PolyForm Noncommercial License 1.0.0, com Termos Suplementares de atribuição
 * License URI:       https://polyformproject.org/licenses/noncommercial/1.0.0
 * Text Domain:       sentinel
 *
 * Desenvolvido por Thalisson André para a TuringTec LTDA.
 * A citação "Desenvolvido por Thalisson André — TuringTec LTDA" é obrigatória
 * em qualquer distribuição ou versão modificada (ver LICENSE e NOTICE).
 *
 * @package Sentinel
 * @author  Thalisson André <thalisson.sousa.ti@gmail.com>
 * @license PolyForm-Noncommercial-1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SENTINEL_VERSION', '0.3.0' );
define( 'SENTINEL_FILE', __FILE__ );
define( 'SENTINEL_DIR', plugin_dir_path( __FILE__ ) );
define( 'SENTINEL_URL', plugin_dir_url( __FILE__ ) );

require_once SENTINEL_DIR . 'includes/class-sentinel-store.php';
require_once SENTINEL_DIR . 'includes/class-sentinel-probe.php';
require_once SENTINEL_DIR . 'includes/class-sentinel-render.php';
require_once SENTINEL_DIR . 'includes/class-sentinel-guard.php';
require_once SENTINEL_DIR . 'includes/class-sentinel-hygiene.php';
require_once SENTINEL_DIR . 'includes/class-sentinel-admin.php';

/*
 * O guardião precisa decidir ANTES de o WordPress montar a query principal.
 * Este é o ponto mais cedo que um plugin comum alcança (o carregamento do
 * arquivo); um mu-plugin rodaria um pouco antes, mas exigiria escrever em
 * wp-content/mu-plugins — mais um lugar para quebrar na hospedagem.
 */
Sentinel_Guard::boot();

/**
 * Bootstrap do plugin: opções, cron, REST, log de requisições lentas.
 */
final class Sentinel_Plugin {

	const OPTION     = 'sentinel_settings';
	const CRON_HOOK  = 'sentinel_probe_event';
	const REST_NS    = 'sentinel/v1';

	/** @var bool */
	private static $booted = false;

	public static function boot() {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		add_action( self::CRON_HOOK, array( __CLASS__, 'run_probe_cron' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest' ) );
		add_action( 'shutdown', array( __CLASS__, 'log_slow_request' ), 0 );

		Sentinel_Hygiene::init();

		if ( is_admin() ) {
			Sentinel_Admin::init();
		}

		self::maybe_schedule();
	}

	/* --------------------------------------------------------------------
	 * Opções
	 * ------------------------------------------------------------------ */

	public static function defaults() {
		return array(
			'token'             => wp_generate_password( 40, false, false ),
			'alert_email'       => get_option( 'admin_email' ),
			'slow_threshold'    => 3.0,
			'retention_days'    => 90,
			'slow_log'          => 1,
			'probe_home'        => home_url( '/' ),
			'probe_login'       => wp_login_url(),
			'live_file'         => 'sentinel-live-' . substr( md5( uniqid( '', true ) ), 0, 8 ) . '.html',
			'http_timeout'      => 20,
			'alert_after_bad'   => 2,
			'max_slow_per_hour' => 30,

			// Guardião (P0). Limites generosos de propósito: o alvo é bot,
			// não visitante. Tudo configurável no painel.
			'guard_enabled'              => 1,
			'guard_preset'               => 'equilibrado',
			'guard_general_per_min'      => 120,
			'guard_search_per_min'       => 20,
			'guard_login_per_min'        => 6,
			'guard_login_user_per_10min' => 5,
			'guard_xmlrpc_per_min'       => 3,
			'guard_ajax_per_min'         => 60,
			'guard_rest_per_min'         => 60,
			'guard_ban_after'            => 3,
			'guard_ban_ttl'              => 900,
			'guard_trust_proxy'          => 0,
			'guard_ips_allow'            => '',
			'hygiene_heartbeat'          => 1,
			'hygiene_block_xmlrpc'       => 1,
			'hygiene_block_enumeration'  => 1,
			'hygiene_block_scans'        => 1,
		);
	}

	public static function settings() {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return array_merge( self::defaults(), $saved );
	}

	public static function update_settings( array $values ) {
		$settings = array_merge( self::settings(), $values );
		update_option( self::OPTION, $settings, false );
		if ( class_exists( 'Sentinel_Guard' ) ) {
			Sentinel_Guard::reset(); // a configuração do guardião mudou agora.
		}
		Sentinel_Store::write_runtime(
			array(
				'home'        => isset( $settings['probe_home'] ) ? $settings['probe_home'] : home_url( '/' ),
				'login'       => isset( $settings['probe_login'] ) ? $settings['probe_login'] : wp_login_url(),
				'live_file'   => isset( $settings['live_file'] ) ? $settings['live_file'] : 'sentinel-live.html',
				'alert_email' => isset( $settings['alert_email'] ) ? $settings['alert_email'] : '',
			)
		);
		return $settings;
	}

	/* --------------------------------------------------------------------
	 * Ciclo de vida
	 * ------------------------------------------------------------------ */

	public static function activate() {
		Sentinel_Store::ensure();
		$settings = self::settings();
		self::update_settings( $settings );
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 60, 'sentinel_five_minutes', self::CRON_HOOK );
		}
	}

	public static function deactivate() {
		$ts = wp_next_scheduled( self::CRON_HOOK );
		while ( $ts ) {
			wp_unschedule_event( $ts, self::CRON_HOOK );
			$ts = wp_next_scheduled( self::CRON_HOOK );
		}
	}

	public static function maybe_schedule() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 60, 'sentinel_five_minutes', self::CRON_HOOK );
		}
	}

	public static function run_probe_cron() {
		$cycle = Sentinel_Probe::run( 'wp-cron' );
		if ( $cycle ) {
			$settings = self::settings();
			Sentinel_Store::maybe_prune( (int) $settings['retention_days'] );
			Sentinel_Guard::prune();
		}
	}

	/* --------------------------------------------------------------------
	 * REST (gatilho alternativo quando o cron do sistema não existe)
	 * ------------------------------------------------------------------ */

	public static function register_rest() {
		register_rest_route(
			self::REST_NS,
			'/probe',
			array(
				'methods'             => 'GET',
				'permission_callback' => array( __CLASS__, 'rest_permission' ),
				'callback'            => array( __CLASS__, 'rest_probe' ),
			)
		);
	}

	public static function rest_permission( $request ) {
		$settings = self::settings();

		// Preferência: cabeçalho (não fica no log de acesso). O parâmetro
		// ?token= continua aceito por compatibilidade com cron em curl.
		$token = (string) $request->get_header( 'x_sentinel_token' );
		if ( '' === $token ) {
			$token = (string) $request->get_param( 'token' );
		}

		return '' !== $token && hash_equals( (string) $settings['token'], $token );
	}

	public static function rest_probe( $request ) {
		// Freio: um ciclo a cada 60s. Sem isso, quem tiver o token (ou um bot
		// que o encontre em log) consegue transformar o endpoint em carga.
		$latest = Sentinel_Store::latest();
		if ( $latest && isset( $latest['ts'] ) && ( time() - (int) $latest['ts'] ) < 60 ) {
			return array(
				'ok'      => true,
				'skipped' => true,
				'age'     => time() - (int) $latest['ts'],
				'verdict' => isset( $latest['verdict'] ) ? $latest['verdict'] : null,
			);
		}

		$start = microtime( true );
		$cycle = Sentinel_Probe::run( 'rest' );
		return array(
			'ok'      => is_array( $cycle ),
			'elapsed' => round( microtime( true ) - $start, 2 ),
			'verdict' => is_array( $cycle ) ? $cycle['verdict'] : null,
		);
	}

	/* --------------------------------------------------------------------
	 * Requisições lentas (captura entre dois ciclos da sonda)
	 * ------------------------------------------------------------------ */

	public static function log_slow_request() {
		if ( ! isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ) {
			return;
		}
		$settings = self::settings();
		if ( empty( $settings['slow_log'] ) ) {
			return;
		}

		$elapsed = microtime( true ) - (float) $_SERVER['REQUEST_TIME_FLOAT'];
		if ( $elapsed < (float) $settings['slow_threshold'] ) {
			return;
		}

		// Não registra a própria sonda nem o cron.
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? $_SERVER['HTTP_USER_AGENT'] : '';
		if ( false !== strpos( $ua, 'Sentinel-Monitor' ) || ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) ) {
			return;
		}

		// Freio de mão: no máximo N registros por hora.
		$key   = 'sentinel_slow_count';
		$count = (int) get_transient( $key );
		if ( $count >= (int) $settings['max_slow_per_hour'] ) {
			return;
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );

		$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
		if ( '' === $request_uri ) {
			// Sem URI não é uma página do site (ex.: execução interna): não há o
			// que diagnosticar e a linha só polui a tabela.
			return;
		}

		// Grava só o CAMINHO: query strings carregam tokens, chaves de
		// redefinição de senha e e-mail — não devem ficar em histórico.
		$uri = (string) parse_url( $request_uri, PHP_URL_PATH );
		if ( '' === $uri ) {
			$uri = '/';
		}
		Sentinel_Store::append(
			array(
				'ts'      => time(),
				'iso'     => gmdate( 'c' ),
				'source'  => 'slow-hook',
				'context' => ( function_exists( 'is_admin' ) && is_admin() ) ? 'admin' : 'front',
				'slow'    => array(
					'elapsed' => round( $elapsed, 2 ),
					'uri'     => substr( $uri, 0, 160 ),
					'method'  => isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '',
					'peak_mb' => round( memory_get_peak_usage( true ) / 1048576, 1 ),
				),
				'verdict' => array(
					'level'   => $elapsed >= 10 ? 'bad' : 'warn',
					'reasons' => array( sprintf( 'Requisição de %.1fs em %s', $elapsed, substr( $uri, 0, 80 ) ) ),
				),
			)
		);
	}
}

add_action( 'plugins_loaded', array( 'Sentinel_Plugin', 'boot' ) );
add_filter(
	'cron_schedules',
	function ( $schedules ) {
		$schedules['sentinel_five_minutes'] = array(
			'interval' => 300,
			// Rótulo literal de propósito: __() em tempo de carregamento dispara
			// o aviso "translation loading too early" (WP 6.7+) porque o filtro
			// roda antes do init.
			'display'  => 'A cada 5 minutos (Sentinel)',
		);
		return $schedules;
	}
);
register_activation_hook( __FILE__, array( 'Sentinel_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Sentinel_Plugin', 'deactivate' ) );
