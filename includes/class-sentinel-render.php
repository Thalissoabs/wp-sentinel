<?php
/**
 * Página de emergência estática (HTML puro, sem PHP e sem WordPress).
 *
 * A sonda regrava este arquivo a cada ciclo; o Apache o serve mesmo com o
 * pool de PHP esgotado.
 *
 * @package Sentinel
 * @author  Thalisson André <thalisson.sousa.ti@gmail.com>
 * @license PolyForm-Noncommercial-1.0.0
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'SENTINEL_CLI' ) ) {
	exit;
}

class Sentinel_Render {

	/** Gera e grava o HTML de emergência. */
	public static function live( $cycle, $settings ) {
		$file = ! empty( $settings['live_file'] ) ? $settings['live_file'] : 'sentinel-live.html';
		$html = self::html( $cycle, $settings );
		Sentinel_Store::write_live( $file, $html );
	}

	/** Monta o HTML. */
	public static function html( $cycle, $settings = array() ) {
		// Nome exibido: o do próprio site (opção blogname), nunca fixo no código.
		$site_name = ! empty( $settings['blogname'] ) ? (string) $settings['blogname'] : 'Sentinel';
		$verdict = isset( $cycle['verdict']['level'] ) ? $cycle['verdict']['level'] : 'ok';
		$reasons = isset( $cycle['verdict']['reasons'] ) ? $cycle['verdict']['reasons'] : array();

		$labels = array( 'ok' => 'NORMAL', 'warn' => 'DEGRADADO', 'bad' => 'FORA DO AR / CRÍTICO' );
		$colors = array( 'ok' => '#10b981', 'warn' => '#f59e0b', 'bad' => '#ef4444' );

		$home  = isset( $cycle['http']['home'] ) ? $cycle['http']['home'] : array();
		$login = isset( $cycle['http']['login'] ) ? $cycle['http']['login'] : array();
		$db    = isset( $cycle['db'] ) ? $cycle['db'] : array();
		$host  = isset( $cycle['host'] ) ? $cycle['host'] : array();

		$metrics = array(
			array( self::fmt_seconds( isset( $home['ttfb'] ) ? $home['ttfb'] : null ), 'TTFB home' ),
			array( self::fmt_seconds( isset( $login['ttfb'] ) ? $login['ttfb'] : null ), 'TTFB login' ),
			array( isset( $home['code'] ) ? (string) $home['code'] : '—', 'HTTP home' ),
			array( isset( $db['threads'] ) ? $db['threads'] . '/' . $db['max_connections'] : '—', 'threads MySQL' ),
			array( isset( $db['longest'] ) && $db['longest'] ? $db['longest'] . ' s' : '—', 'maior query' ),
			array( isset( $host['disk_free_mb'] ) ? round( $host['disk_free_mb'] / 1024, 1 ) . ' GB' : '—', 'disco livre' ),
		);

		$cards = '';
		foreach ( $metrics as $m ) {
			$cards .= '<div class="cell"><b>' . self::e( $m[0] ) . '</b><small>' . self::e( $m[1] ) . '</small></div>';
		}

		$bullets = '';
		foreach ( $reasons as $reason ) {
			// Redação também na saída: cobre histórico gravado antes da correção.
			$bullets .= '<li>' . self::e( Sentinel_Probe::redact_error( $reason ) ) . '</li>';
		}

		$spark = self::sparkline_svg();

		$generated = gmdate( 'd/m/Y H:i:s' ) . ' UTC';
		$site      = isset( $cycle['http']['home']['url'] ) ? $cycle['http']['home']['url'] : '';

		return '<!DOCTYPE html>
<html lang="pt-BR"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Status do site — ' . self::e( sentinel_url_host( $site ) ) . '</title>
<style>
:root{color-scheme:dark}
*{box-sizing:border-box}
body{margin:0;background:#0b0d12;color:#e9edf5;font:14px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif}
.wrap{max-width:920px;margin:0 auto;padding:28px 20px 40px}
header{display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:6px}
h1{font-size:16px;margin:0;font-weight:650;letter-spacing:.01em}
.sub{color:#8493aa;font-size:12px}
.pill{font-size:11px;font-weight:800;letter-spacing:.06em;padding:5px 11px;border-radius:999px}
.big{display:flex;align-items:center;gap:12px;margin:20px 0 14px}
.big strong{font-size:24px;letter-spacing:-.02em}
.dot{width:13px;height:13px;border-radius:50%;display:inline-block}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(128px,1fr));gap:9px}
.cell{border:1px solid #1e2635;border-radius:9px;padding:9px 11px;background:#0f131b}
.cell b{display:block;font-size:17px;font-variant-numeric:tabular-nums}
.cell small{color:#8493aa;font-size:10.5px;text-transform:uppercase;letter-spacing:.05em}
ul{margin:10px 0 0;padding-left:18px;color:#c8d2e2;font-size:13px}
svg{width:100%;height:120px;display:block;margin-top:6px}
footer{margin-top:22px;color:#6f7d93;font-size:11px;border-top:1px solid #1a2230;padding-top:12px}
a{color:#06b6d4}
</style></head><body><div class="wrap">
<header><span class="dot" style="background:' . $colors[ $verdict ] . '"></span><h1>' . self::e( $site_name ) . ' · status do site</h1>
<span class="pill" style="background:' . $colors[ $verdict ] . '1f;color:' . $colors[ $verdict ] . ';border:1px solid ' . $colors[ $verdict ] . '66">' . self::e( $labels[ $verdict ] ) . '</span></header>
<div class="sub">página de emergência · gerada pela sonda em ' . self::e( $generated ) . ' · não usa PHP nem banco de dados</div>
<div class="big" style="border-left:3px solid ' . $colors[ $verdict ] . ';padding-left:12px"><span class="dot" style="background:' . $colors[ $verdict ] . '"></span><strong style="color:' . $colors[ $verdict ] . '">' . self::e( $labels[ $verdict ] ) . '</strong></div>
<div class="grid">' . $cards . '</div>
<h2 style="font-size:12px;text-transform:uppercase;letter-spacing:.07em;color:#8493aa;margin:22px 0 0">Motivos</h2>
<ul>' . $bullets . '</ul>
<h2 style="font-size:12px;text-transform:uppercase;letter-spacing:.07em;color:#8493aa;margin:22px 0 0">TTFB da home — últimos ciclos</h2>
' . $spark . '
<footer>Atualizado a cada 5 minutos. Histórico completo em <a href="' . self::e( sentinel_trailingslashit( $site ) . 'wp-admin/admin.php?page=sentinel' ) . '">Sentinel</a>.<br>
Esta página não contém credenciais: apenas as métricas acima.<br>
Sentinel ' . self::e( defined( 'SENTINEL_VERSION' ) ? SENTINEL_VERSION : '' ) . ' · © ' . self::e( gmdate( 'Y' ) ) . ' TuringTec LTDA · desenvolvimento: Thalisson André</footer>
</div></body></html>';
	}

	private static function sparkline_svg() {
		$cycles = array_slice( Sentinel_Store::tail( 200 ), -96 );
		$values = array();
		$labels = array();
		foreach ( $cycles as $row ) {
			if ( ! isset( $row['http']['home']['ttfb'] ) ) {
				continue;
			}
			$values[] = (float) $row['http']['home']['ttfb'];
			$labels[] = isset( $row['verdict']['level'] ) ? $row['verdict']['level'] : 'ok';
		}

		if ( count( $values ) < 2 ) {
			return '<p class="sub">Sem histórico suficiente ainda — a sonda precisa de alguns ciclos.</p>';
		}

		$w    = 640;
		$h    = 120;
		$raw  = max( max( $values ), 0.1 );
		$max  = max( $raw, 3.6 ); // mantém a linha de alerta dentro do gráfico
		$step = $w / max( 1, count( $values ) - 1 );

		$points = array();
		$dots   = '';
		foreach ( $values as $i => $v ) {
			$x = round( $i * $step, 1 );
			$y = round( $h - ( $v / $max ) * ( $h - 12 ) - 4, 1 );
			$points[] = $x . ',' . $y;
			if ( 'bad' === $labels[ $i ] ) {
				$dots .= '<circle cx="' . $x . '" cy="' . $y . '" r="2.4" fill="#ef4444"/>';
			}
		}

		$poly   = implode( ' ', $points );
		$area   = '0,' . $h . ' ' . $poly . ' ' . $w . ',' . $h;
		$limitY = round( $h - ( 3.0 / $max ) * ( $h - 12 ) - 4, 1 );

		return '<svg viewBox="0 0 ' . $w . ' ' . $h . '" preserveAspectRatio="none" role="img" aria-label="TTFB recente">
<g stroke="#22304a" stroke-width="1"><line x1="0" y1="' . $limitY . '" x2="' . $w . '" y2="' . $limitY . '" stroke-dasharray="4 4"/></g>
<polygon points="' . $area . '" fill="#06b6d433"/>
<polyline points="' . $poly . '" fill="none" stroke="#06b6d4" stroke-width="2" stroke-linejoin="round"/>
' . $dots . '
</svg><div class="sub">linha tracejada = limite de alerta (3,0 s) · pontos vermelhos = ciclos críticos · máx. ' . self::e( round( $raw, 1 ) ) . ' s</div>';
	}

	private static function fmt_seconds( $v ) {
		return null === $v || '' === $v ? '—' : number_format( (float) $v, 2, ',', '.' ) . ' s';
	}

	private static function e( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}
