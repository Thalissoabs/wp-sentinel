<?php
/**
 * Armazenamento dos ciclos da sonda em JSONL, fora do docroot público.
 *
 * Usa apenas PHP puro para funcionar também no probe de linha de comando,
 * onde o WordPress não é carregado.
 *
 * @package Sentinel
 * @author  Thalisson André <thalisson.sousa.ti@gmail.com>
 * @license PolyForm-Noncommercial-1.0.0
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'SENTINEL_CLI' ) ) {
	exit;
}

class Sentinel_Store {

	/** Raiz da instalação (public_html). */
	public static function root() {
		if ( defined( 'ABSPATH' ) ) {
			return rtrim( ABSPATH, '/\\' ) . DIRECTORY_SEPARATOR;
		}
		// includes/ -> sentinel/ -> plugins/ -> wp-content/ -> raiz
		return rtrim( dirname( __FILE__, 5 ), '/\\' ) . DIRECTORY_SEPARATOR;
	}

	/** wp-content */
	public static function content_dir() {
		return self::root() . 'wp-content' . DIRECTORY_SEPARATOR;
	}

	/** Pasta de dados do plugin. */
	public static function dir() {
		return self::content_dir() . 'sentinel' . DIRECTORY_SEPARATOR;
	}

	/** Cria a pasta com proteção contra acesso web. */
	public static function ensure() {
		$dir = self::dir();
		if ( ! is_dir( $dir ) ) {
			if ( ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) {
				return false;
			}
		}

		$htaccess = $dir . '.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			@file_put_contents(
				$htaccess,
				"# Sentinel: dados de monitoramento não podem ser servidos pela web\n" .
				"<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n" .
				"<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n"
			);
		}

		$index = $dir . 'index.php';
		if ( ! file_exists( $index ) ) {
			@file_put_contents( $index, "<?php // Silence is golden.\n" );
		}

		return true;
	}

	/** Arquivo do mês corrente. */
	public static function month_file( $ts = null ) {
		$ts = $ts ? $ts : time();
		return self::dir() . gmdate( 'Y-m', $ts ) . '.jsonl';
	}

	/**
	 * Grava um registro (uma linha JSON).
	 *
	 * @param array $record Ciclo ou evento.
	 * @return bool
	 */
	public static function append( array $record ) {
		if ( ! self::ensure() ) {
			return false;
		}

		$line = sentinel_json_encode( $record );
		if ( false === $line ) {
			return false;
		}

		$ok = (bool) @file_put_contents( self::month_file(), $line . "\n", FILE_APPEND | LOCK_EX );

		if ( isset( $record['http'] ) ) {
			$tmp = self::dir() . 'latest.json.tmp';
			if ( @file_put_contents( $tmp, $line, LOCK_EX ) ) {
				@rename( $tmp, self::dir() . 'latest.json' );
			}
		}

		return $ok;
	}

	/** Último ciclo gravado. */
	public static function latest() {
		$file = self::dir() . 'latest.json';
		if ( is_readable( $file ) ) {
			$raw = @file_get_contents( $file );
			$data = json_decode( (string) $raw, true );
			if ( is_array( $data ) ) {
				return $data;
			}
		}

		$tail = self::tail( 1 );
		return $tail ? $tail[0] : null;
	}

	/**
	 * Últimas N linhas do arquivo do mês (ordem cronológica).
	 *
	 * @param int $n Quantidade.
	 * @return array
	 */
	public static function tail( $n = 60 ) {
		$file = self::month_file();
		if ( ! is_readable( $file ) ) {
			return array();
		}

		$fp = @fopen( $file, 'rb' );
		if ( ! $fp ) {
			return array();
		}

		$buffer = '';
		$chunk  = 8192;
		fseek( $fp, 0, SEEK_END );
		$pos = ftell( $fp );

		while ( $pos > 0 && substr_count( $buffer, "\n" ) <= $n ) {
			$read = min( $chunk, $pos );
			$pos -= $read;
			fseek( $fp, $pos );
			$buffer = fread( $fp, $read ) . $buffer;
		}
		fclose( $fp );

		$lines = preg_split( '/\r?\n/', trim( $buffer ) );
		$lines = array_slice( $lines, -$n );

		$out = array();
		foreach ( $lines as $line ) {
			$data = json_decode( $line, true );
			if ( is_array( $data ) ) {
				$out[] = $data;
			}
		}
		return $out;
	}

	/** Ciclos das últimas N horas. */
	public static function cycles_since( $seconds ) {
		$limit = time() - (int) $seconds;
		$out   = array();
		foreach ( self::tail( 2000 ) as $row ) {
			if ( ! isset( $row['http'] ) ) {
				continue; // ignora eventos de requisição lenta
			}
			if ( (int) $row['ts'] >= $limit ) {
				$out[] = $row;
			}
		}
		return $out;
	}

	/** Apaga arquivos além do período de retenção. */
	public static function maybe_prune( $days = 90 ) {
		$dir = self::dir();
		$files = glob( $dir . '*.jsonl' );
		if ( ! $files ) {
			return;
		}
		$limit = time() - ( (int) $days * 86400 );
		foreach ( $files as $file ) {
			if ( @filemtime( $file ) < $limit ) {
				@unlink( $file );
			}
		}
	}

	/** Escreve a página de emergência estática. */
	public static function write_live( $filename, $html ) {
		// O nome vem das configurações e vira CAMINHO de arquivo: restringir ao
		// padrão impede escrita fora do docroot (path traversal). Em caso de
		// valor inesperado, cai no nome fixo em vez de falhar em silêncio.
		if ( ! preg_match( '/^sentinel-live-[a-z0-9]{4,16}\.html$/', (string) $filename ) ) {
			$filename = 'sentinel-live.html';
		}

		$targets = array(
			self::root() . $filename,
			self::dir() . 'live.html',
		);
		foreach ( $targets as $target ) {
			$tmp = $target . '.tmp';
			if ( @file_put_contents( $tmp, $html, LOCK_EX ) ) {
				@rename( $tmp, $target );
			}
		}
	}

	/**
	 * Espelho das configurações essenciais em disco.
	 *
	 * Existe para a sonda continuar medindo HTTP quando o MySQL está fora
	 * (sem banco não há options para ler).
	 */
	public static function write_runtime( array $data ) {
		self::ensure();
		$file = self::dir() . 'runtime.json';
		$tmp  = $file . '.tmp';
		if ( @file_put_contents( $tmp, sentinel_json_encode( $data ), LOCK_EX ) ) {
			@rename( $tmp, $file );
		}
	}

	/** Lê o espelho de configurações. */
	public static function runtime() {
		$file = self::dir() . 'runtime.json';
		if ( ! is_readable( $file ) ) {
			return array();
		}
		$data = json_decode( (string) file_get_contents( $file ), true );
		return is_array( $data ) ? $data : array();
	}
}

/**
 * json_encode com fallback (o plugin roda fora do WP no CLI).
 *
 * Prefixo `sentinel_` de propósito: função global com nome genérico colide com
 * outro plugin e derruba o site inteiro com "cannot redeclare function".
 *
 * @param mixed $data Dados.
 * @return string|false
 */
function sentinel_json_encode( $data ) {
	if ( function_exists( 'wp_json_encode' ) ) {
		return wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}
	return json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
}
