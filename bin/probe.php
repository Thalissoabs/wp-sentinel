<?php
/**
 * Entrada da sonda por linha de comando (cron do cPanel).
 *
 * Não carrega o WordPress: mede HTTP, MySQL e PHP de forma independente,
 * para funcionar justamente quando o site está com problema.
 *
 * Uso:
 *   php -q /caminho/wp-content/plugins/sentinel/bin/probe.php
 *
 * @package Sentinel
 * @author  Thalisson André <thalisson.sousa.ti@gmail.com>
 * @license PolyForm-Noncommercial-1.0.0
 */

if ( PHP_SAPI !== 'cli' ) {
	http_response_code( 403 );
	exit( 'CLI only' );
}

define( 'SENTINEL_CLI', true );
define( 'SENTINEL_VERSION', '0.2.0' );

$root = dirname( __FILE__, 5 ); // .../public_html

require_once $root . '/wp-content/plugins/sentinel/includes/class-sentinel-store.php';
require_once $root . '/wp-content/plugins/sentinel/includes/class-sentinel-probe.php';
require_once $root . '/wp-content/plugins/sentinel/includes/class-sentinel-render.php';
require_once $root . '/wp-content/plugins/sentinel/includes/class-sentinel-guard.php';

$started = microtime( true );

try {
	$cycle = Sentinel_Probe::run( 'cli' );
	// Poda estado velho do guardião. Falhar aqui não pode derrubar a sonda.
	try {
		Sentinel_Guard::prune();
	} catch ( Throwable $e ) {
		unset( $e );
	}
} catch ( Throwable $e ) {
	fwrite( STDERR, 'Sentinel: ' . $e->getMessage() . PHP_EOL );
	exit( 1 );
}

$elapsed = round( microtime( true ) - $started, 2 );
$level   = isset( $cycle['verdict']['level'] ) ? $cycle['verdict']['level'] : 'ok';
$home    = isset( $cycle['http']['home'] ) ? $cycle['http']['home'] : array();
$login   = isset( $cycle['http']['login'] ) ? $cycle['http']['login'] : array();

printf(
	"[sentinel] %s level=%s home=%s/%.2fs login=%s/%.2fs db=%s threads=%s tempo=%.2fs\n",
	gmdate( 'Y-m-d H:i:s' ),
	$level,
	isset( $home['code'] ) ? $home['code'] : 'ERR',
	isset( $home['ttfb'] ) ? (float) $home['ttfb'] : 0,
	isset( $login['code'] ) ? $login['code'] : 'ERR',
	isset( $login['ttfb'] ) ? (float) $login['ttfb'] : 0,
	! empty( $cycle['db']['ok'] ) ? 'ok' : 'erro',
	isset( $cycle['db']['threads'] ) ? $cycle['db']['threads'] : '-',
	$elapsed
);

exit( 0 );
