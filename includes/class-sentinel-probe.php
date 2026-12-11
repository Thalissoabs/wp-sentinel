<?php
/**
 * Coletor: mede o site por HTTP, MySQL, PHP e WP-Cron.
 *
 * PHP puro (mysqli + curl), sem depender do WordPress — assim a sonda roda
 * pelo cron do sistema mesmo quando o site está pendurado.
 *
 * @package Sentinel
 * @author  Thalisson André <thalisson.sousa.ti@gmail.com>
 * @license PolyForm-Noncommercial-1.0.0
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'SENTINEL_CLI' ) ) {
	exit;
}

class Sentinel_Probe {

	/** Último erro de conexão com o banco (para o veredito). */
	private static $connect_error = '';

	/** Executa um ciclo completo e persiste. */
	public static function run( $source = 'cron' ) {
		try {
			return self::run_internal( $source );
		} catch ( Throwable $e ) {
			// A sonda nunca pode morrer sem registrar: se algo explodir, grava o
			// incidente com o motivo e segue.
			$cycle = array(
				'ts'      => time(),
				'iso'     => gmdate( 'c' ),
				'source'  => $source,
				'http'    => array(),
				'db'      => array( 'ok' => false, 'error' => self::redact_error( $e->getMessage() ) ),
				'php'     => array( 'version' => PHP_VERSION ),
				'wp'      => array(),
				'cache'   => array(),
				'host'    => array(),
				'server'  => php_uname( 's' ),
				'verdict' => array(
					'level'   => 'bad',
					'reasons' => array( 'Falha interna da sonda: ' . self::redact_error( $e->getMessage() ) ),
				),
			);
			Sentinel_Store::append( $cycle );
			Sentinel_Render::live( $cycle, self::settings() );
			return $cycle;
		}
	}

	/**
	 * Remove credenciais de mensagens de erro antes de persistir ou exibir.
	 *
	 * O MySQL devolve "Access denied for user 'usuario'@'host' (using password: YES)"
	 * e essa string ia para o JSONL, para o e-mail e — pior — para a página
	 * pública de status. O usuário do banco não deve ser público.
	 *
	 * @param string $message Mensagem crua.
	 * @return string
	 */
	public static function redact_error( $message ) {
		$message = (string) $message;
		$message = preg_replace( "/for user '[^']*'@'[^']*'/", "for user '***'@'***'", $message );
		$message = str_replace( '(using password: YES)', '(senha informada)', $message );
		$message = str_replace( '(using password: NO)', '(sem senha)', $message );
		return $message;
	}

	private static function run_internal( $source ) {
		$config  = self::db_config();
		$link    = self::connect( $config );
		$options = $link ? self::read_options( $link, $config['prefix'] ) : array();
		$runtime  = Sentinel_Store::runtime();
		$settings = self::settings( $options, $runtime );

		// Mantém o espelho em disco para o próximo ciclo, inclusive se o banco cair.
		if ( $link ) {
			Sentinel_Store::write_runtime(
				array(
					'home'        => $settings['probe_home'],
					'login'       => $settings['probe_login'],
					'live_file'   => $settings['live_file'],
					'alert_email' => $settings['alert_email'],
					'blogname'    => $settings['blogname'],
				)
			);
		}

		// Quem mede HTTP é o processo externo (CLI). Rodando dentro do pool
		// (REST ou "Medir agora"), a requisição competiria com o próprio worker
		// e produziria timeout falso — então reaproveita o último bloco HTTP.
		$previous = Sentinel_Store::latest();
		$in_web   = ( 'cli' !== PHP_SAPI );
		$http     = ( $in_web && ! empty( $previous['http'] ) ) ? $previous['http'] : self::http_block( $settings );

		$cycle = array(
			'ts'     => time(),
			'iso'    => gmdate( 'c' ),
			'source' => $source,
			'http'   => $http,
			'http_stale' => $in_web,
			'db'     => self::db_block( $link, $config ),
			'php'    => self::php_block(),
			'wp'     => self::wp_block( $options, $link, $config ),
			'cache'  => self::cache_block(),
			'host'   => self::host_block(),
			'server' => isset( $_SERVER['SERVER_SOFTWARE'] ) ? $_SERVER['SERVER_SOFTWARE'] : php_uname( 's' ),
		);

		$cycle['verdict'] = self::verdict( $cycle, $previous, $settings );

		if ( $link ) {
			mysqli_close( $link );
		}

		Sentinel_Store::append( $cycle );
		Sentinel_Render::live( $cycle, $settings );
		self::maybe_alert( $cycle, $settings );
		Sentinel_Store::maybe_prune( (int) $settings['retention_days'] );

		return $cycle;
	}

	/* --------------------------------------------------------------------
	 * Configuração e conexão
	 * ------------------------------------------------------------------ */

	/** Lê DB_* e o prefixo direto do wp-config.php (sem carregar o WP). */
	public static function db_config() {
		$config = array(
			'name'     => '',
			'user'     => '',
			'password' => '',
			'host'     => 'localhost',
			'port'     => 3306,
			'prefix'   => 'wp_',
			'error'    => '',
		);

		$file = Sentinel_Store::root() . 'wp-config.php';
		if ( is_readable( $file ) ) {
			$src = (string) file_get_contents( $file );

			if ( preg_match( "/define\(\s*'DB_NAME'\s*,\s*'([^']*)'/", $src, $m ) ) {
				$config['name'] = $m[1];
			}
			if ( preg_match( "/define\(\s*'DB_USER'\s*,\s*'([^']*)'/", $src, $m ) ) {
				$config['user'] = $m[1];
			}
			if ( preg_match( "/define\(\s*'DB_PASSWORD'\s*,\s*'([^']*)'/", $src, $m ) ) {
				$config['password'] = $m[1];
			}
			if ( preg_match( "/define\(\s*'DB_HOST'\s*,\s*'([^']*)'/", $src, $m ) ) {
				$config['host'] = $m[1];
			}
			if ( preg_match( "/\\\$table_prefix\s*=\s*'([^']*)'/", $src, $m ) ) {
				$config['prefix'] = $m[1];
			}
		} else {
			$config['error'] = 'wp-config.php ilegível';
		}

		// localhost:3307 / 127.0.0.1:3307
		if ( false !== strpos( $config['host'], ':' ) ) {
			list( $host, $port ) = explode( ':', $config['host'], 2 );
			$config['host'] = $host;
			$config['port'] = (int) $port;
		}

		if ( '' === $config['name'] ) {
			$config['error'] = 'constantes de banco não encontradas';
		}

		return $config;
	}

	/** @return mysqli|null */
	private static function connect( $config ) {
		if ( ! empty( $config['error'] ) || ! class_exists( 'mysqli' ) ) {
			return null;
		}

		// Desde o PHP 8.1 o mysqli lança exceção por padrão; para uma sonda,
		// erro de conexão é um DADO a registrar, não um crash.
		if ( function_exists( 'mysqli_report' ) ) {
			@mysqli_report( MYSQLI_REPORT_OFF );
		}

		try {
			$link = @mysqli_connect( $config['host'], $config['user'], $config['password'], $config['name'], $config['port'] );
		} catch ( Throwable $e ) {
			self::$connect_error = $e->getMessage();
			return null;
		}

		if ( ! $link ) {
			self::$connect_error = function_exists( 'mysqli_connect_error' ) && mysqli_connect_error() ? mysqli_connect_error() : 'conexão recusada';
			return null;
		}
		@mysqli_set_charset( $link, 'utf8mb4' );
		return $link;
	}

	private static function read_options( $link, $prefix ) {
		$options = array();
		$wanted  = array( 'home', 'siteurl', 'blogname', 'admin_email', 'cron', 'active_plugins', 'template', 'stylesheet', 'sentinel_settings', 'db_version' );
		$in      = "'" . implode( "','", array_map( array( $link, 'real_escape_string' ), $wanted ) ) . "'";

		$res = @mysqli_query( $link, "SELECT option_name, option_value FROM {$prefix}options WHERE option_name IN ({$in})" );
		if ( $res ) {
			while ( $row = mysqli_fetch_assoc( $res ) ) {
				$options[ $row['option_name'] ] = $row['option_value'];
			}
			mysqli_free_result( $res );
		}
		return $options;
	}

	/** Configurações efetivas (option salva + defaults do momento). */
	public static function settings( $options = array(), $runtime = array() ) {
		$home = ! empty( $options['home'] ) ? $options['home'] : ( ! empty( $runtime['home'] ) ? $runtime['home'] : '' );

		$defaults = array(
			'token'             => '',
			'alert_email'       => isset( $options['admin_email'] ) ? $options['admin_email'] : ( isset( $runtime['alert_email'] ) ? $runtime['alert_email'] : '' ),
			'blogname'          => ! empty( $options['blogname'] ) ? $options['blogname'] : ( isset( $runtime['blogname'] ) ? $runtime['blogname'] : 'Sentinel' ),
			'slow_threshold'    => 3.0,
			'retention_days'    => 90,
			'slow_log'          => 1,
			'probe_home'        => $home ? sentinel_trailingslashit( $home ) : '',
			'probe_login'       => $home ? sentinel_trailingslashit( $home ) . 'wp-login.php' : '',
			'live_file'         => ! empty( $runtime['live_file'] ) ? $runtime['live_file'] : 'sentinel-live.html',
			'http_timeout'      => 20,
			'alert_after_bad'   => 2,
			'max_slow_per_hour' => 30,
		);

		$saved = array();
		if ( isset( $options['sentinel_settings'] ) ) {
			$decoded = unserialize( $options['sentinel_settings'], array( 'allowed_classes' => false ) );
			if ( is_array( $decoded ) ) {
				$saved = $decoded;
			}
		}

		return array_merge( $defaults, $saved );
	}

	/* --------------------------------------------------------------------
	 * Blocos de medição
	 * ------------------------------------------------------------------ */

	private static function http_block( $settings ) {
		$timeout = max( 5, (int) $settings['http_timeout'] );

		// Quando a sonda roda DENTRO do pool (admin/REST), as requisições a si
		// mesma disputam o mesmo worker. Limita o dano: 5s por alvo.
		if ( 'cli' !== PHP_SAPI ) {
			$timeout = min( $timeout, 5 );
		}

		$home = $settings['probe_home'];

		return array(
			'home'  => $home ? self::http_get( $home, $timeout ) : array( 'error' => 'home_url vazio' ),
			'login' => ! empty( $settings['probe_login'] ) ? self::http_get( $settings['probe_login'], $timeout ) : array( 'error' => 'url de login vazia' ),
			'admin' => $home ? self::http_get( sentinel_trailingslashit( $home ) . 'wp-admin/', $timeout ) : array( 'error' => 'home_url vazio' ),
		);
	}

	/** Requisição HTTP com tempos detalhados e TLS verificado. */
	public static function http_get( $url, $timeout = 20 ) {
		if ( ! function_exists( 'curl_init' ) ) {
			return array( 'error' => 'curl indisponível' );
		}

		// Verificação de certificado: usa o CA bundle que acompanha o WordPress
		// (wp-includes/certificates/ca-bundle.crt). Só cai no modo permissivo se
		// o bundle não existir — e nesse caso o ciclo registra tls_verify=false
		// para o monitor não acreditar cegamente nos números.
		$ca_bundle  = Sentinel_Store::root() . 'wp-includes/certificates/ca-bundle.crt';
		$tls_verify = is_readable( $ca_bundle );

		$ch = curl_init( $url );
		curl_setopt_array(
			$ch,
			array(
				CURLOPT_RETURNTRANSFER  => true,
				CURLOPT_TIMEOUT         => $timeout,
				CURLOPT_CONNECTTIMEOUT  => min( 10, $timeout ),
				CURLOPT_FOLLOWLOCATION  => false,
				CURLOPT_SSL_VERIFYPEER  => $tls_verify,
				CURLOPT_SSL_VERIFYHOST  => $tls_verify ? 2 : 0,
				CURLOPT_USERAGENT       => 'Sentinel-Monitor/' . SENTINEL_VERSION . ' (+https://github.com/Thalissoabs/wp-sentinel)',
				CURLOPT_HTTPHEADER      => array( 'Accept: text/html,application/json;q=0.9,*/*;q=0.8' ),
				CURLOPT_ENCODING        => '',
			)
		);
		if ( $tls_verify ) {
			curl_setopt( $ch, CURLOPT_CAINFO, $ca_bundle );
		}

		$body  = curl_exec( $ch );
		$info  = curl_getinfo( $ch );
		$errno = curl_errno( $ch );
		$error = curl_error( $ch );
		curl_close( $ch );

		if ( $errno ) {
			return array(
				'url'        => $url,
				'error'      => $error,
				'errno'      => $errno,
				'ttfb'       => round( (float) $info['starttransfer_time'], 3 ),
				'total'      => round( (float) $info['total_time'], 3 ),
				'code'       => 0,
				'bytes'      => 0,
				'encoding'   => '',
				'tls_verify' => $tls_verify,
			);
		}

		return array(
			'url'        => $url,
			'code'       => (int) $info['http_code'],
			'dns'        => isset( $info['namelookup_time'] ) ? round( (float) $info['namelookup_time'], 3 ) : null,
			'connect'    => isset( $info['connect_time'] ) ? round( (float) $info['connect_time'], 3 ) : null,
			'tls'        => isset( $info['appconnect_time'] ) ? round( (float) $info['appconnect_time'], 3 ) : null,
			'ttfb'       => round( (float) $info['starttransfer_time'], 3 ),
			'total'      => round( (float) $info['total_time'], 3 ),
			'bytes'      => (int) $info['size_download'],
			'encoding'   => '',
			'tls_verify' => $tls_verify,
		);
	}

	private static function db_block( $link, $config ) {
		if ( ! $link ) {
			return array(
				'ok'    => false,
				'error' => self::redact_error( $config['error'] ? $config['error'] : ( self::$connect_error ? self::$connect_error : 'conexão recusada' ) ),
			);
		}

		$status = array();
		$res    = @mysqli_query( $link, 'SHOW GLOBAL STATUS' );
		if ( $res ) {
			while ( $row = mysqli_fetch_row( $res ) ) {
				$status[ $row[0] ] = $row[1];
			}
			mysqli_free_result( $res );
		}

		$vars = array();
		$res  = @mysqli_query( $link, 'SHOW GLOBAL VARIABLES' );
		if ( $res ) {
			while ( $row = mysqli_fetch_row( $res ) ) {
				$vars[ $row[0] ] = $row[1];
			}
			mysqli_free_result( $res );
		}

		$processes = array();
		$slow      = array();
		$res       = @mysqli_query( $link, 'SHOW FULL PROCESSLIST' );
		if ( $res ) {
			while ( $row = mysqli_fetch_assoc( $res ) ) {
				$processes[] = $row;
				if ( (int) $row['Time'] >= 2 && 'Sleep' !== $row['Command'] ) {
					$slow[] = array(
						'time'  => (int) $row['Time'],
						'state' => (string) $row['State'],
						'query' => substr( preg_replace( '/\s+/', ' ', (string) $row['Info'] ), 0, 160 ),
					);
				}
			}
			mysqli_free_result( $res );
		}

		usort(
			$slow,
			function ( $a, $b ) {
				return $b['time'] - $a['time'];
			}
		);

		$max_conn = isset( $vars['max_connections'] ) ? (int) $vars['max_connections'] : 0;
		$running  = isset( $status['Threads_running'] ) ? (int) $status['Threads_running'] : 0;

		return array(
			'ok'              => true,
			'version'         => isset( $vars['version'] ) ? $vars['version'] : '',
			'uptime'          => isset( $status['Uptime'] ) ? (int) $status['Uptime'] : 0,
			'threads'         => isset( $status['Threads_connected'] ) ? (int) $status['Threads_connected'] : 0,
			'running'         => $running,
			'max_connections' => $max_conn,
			'usage_pct'       => $max_conn ? round( 100 * $running / $max_conn, 1 ) : null,
			'slow_queries'    => isset( $status['Slow_queries'] ) ? (int) $status['Slow_queries'] : 0,
			'aborted'         => isset( $status['Aborted_connects'] ) ? (int) $status['Aborted_connects'] : 0,
			'processes'       => count( $processes ),
			'slow_list'       => array_slice( $slow, 0, 5 ),
			'longest'         => $slow ? $slow[0]['time'] : 0,
			'questions'       => isset( $status['Questions'] ) ? (int) $status['Questions'] : 0,
			'wait_timeout'    => isset( $vars['wait_timeout'] ) ? (int) $vars['wait_timeout'] : 0,
		);
	}

	private static function php_block() {
		$opcache = array(
			'enabled'         => false,
			'hit_rate'        => null,
			'used_mb'         => null,
			'free_mb'         => null,
			'restart_pending' => false,
		);
		if ( function_exists( 'opcache_get_status' ) ) {
			$st = @opcache_get_status( false );
			// No CLI, o OPcache é outro processo (e normalmente desligado):
			// reportar os números dele confundiria o painel.
			$cli_opcache_off = ( 'cli' === PHP_SAPI && ! filter_var( ini_get( 'opcache.enable_cli' ), FILTER_VALIDATE_BOOLEAN ) );
			if ( is_array( $st ) && ! $cli_opcache_off ) {
				$hits   = isset( $st['opcache_statistics']['hits'] ) ? (int) $st['opcache_statistics']['hits'] : 0;
				$misses = isset( $st['opcache_statistics']['misses'] ) ? (int) $st['opcache_statistics']['misses'] : 0;
				$opcache = array(
					'enabled'   => ! empty( $st['opcache_enabled'] ),
					'hit_rate'  => ( $hits + $misses ) ? round( 100 * $hits / ( $hits + $misses ), 1 ) : null,
					'used_mb'   => isset( $st['memory_usage']['used_memory'] ) ? round( $st['memory_usage']['used_memory'] / 1048576, 1 ) : null,
					'free_mb'   => isset( $st['memory_usage']['free_memory'] ) ? round( $st['memory_usage']['free_memory'] / 1048576, 1 ) : null,
					'restart_pending' => ! empty( $st['restart_pending'] ),
				);
			}
		}

		return array(
			'version'           => PHP_VERSION,
			'sapi'              => PHP_SAPI,
			'memory_limit'      => ini_get( 'memory_limit' ),
			'max_execution'     => (int) ini_get( 'max_execution_time' ),
			'peak_mb'           => round( memory_get_peak_usage( true ) / 1048576, 1 ),
			'opcache'           => $opcache,
		);
	}

	private static function wp_block( $options, $link, $config ) {
		$block = array(
			'version'   => self::wp_version(),
			'cron'      => array( 'overdue' => null, 'next_in' => null, 'events' => null ),
			'autoload'  => null,
			'transients_expired' => null,
			'plugins'   => null,
		);

		if ( isset( $options['active_plugins'] ) ) {
			$plugins = unserialize( $options['active_plugins'], array( 'allowed_classes' => false ) );
			$block['plugins'] = is_array( $plugins ) ? count( $plugins ) : null;
		}

		if ( $link ) {
			$prefix = $config['prefix'];

			$res = @mysqli_query( $link, "SELECT SUM(LENGTH(option_value)) AS s FROM {$prefix}options WHERE autoload NOT IN ('no','off')" );
			if ( $res ) {
				$row = mysqli_fetch_assoc( $res );
				$block['autoload'] = isset( $row['s'] ) ? (int) $row['s'] : null;
				mysqli_free_result( $res );
			}

			$res = @mysqli_query( $link, "SELECT COUNT(*) AS c FROM {$prefix}options WHERE option_name LIKE '\_transient\_timeout\_%' AND option_value < UNIX_TIMESTAMP()" );
			if ( $res ) {
				$row = mysqli_fetch_assoc( $res );
				$block['transients_expired'] = isset( $row['c'] ) ? (int) $row['c'] : null;
				mysqli_free_result( $res );
			}
		}

		if ( isset( $options['cron'] ) ) {
			$cron = unserialize( $options['cron'], array( 'allowed_classes' => false ) );
			if ( is_array( $cron ) ) {
				$now     = time();
				$overdue = 0;
				$next    = null;
				$total   = 0;

				foreach ( $cron as $hook => $events ) {
					if ( ! is_array( $events ) ) {
						continue;
					}
					foreach ( $events as $event ) {
						if ( ! is_array( $event ) || empty( $event['timestamp'] ) ) {
							continue;
						}
						$total++;
						$ts = (int) $event['timestamp'];
						if ( $ts < $now ) {
							$overdue++;
						}
						if ( null === $next || $ts < $next ) {
							$next = $ts;
						}
					}
				}

				$block['cron'] = array(
					'overdue' => $overdue,
					'next_in' => null === $next ? null : $next - $now,
					'events'  => $total,
				);
			}
		}

		return $block;
	}

	private static function cache_block() {
		$content = Sentinel_Store::content_dir();
		$block   = array(
			'advanced_cache' => file_exists( $content . 'advanced-cache.php' ),
			'object_cache'   => file_exists( $content . 'object-cache.php' ),
			'plugin'         => '',
			'pages'          => null,
		);

		if ( file_exists( $content . 'cache/supercache' ) ) {
			$block['plugin'] = 'WP Super Cache';
			$block['pages']  = self::count_files( $content . 'cache/supercache', 5000 );
		} elseif ( file_exists( $content . 'cache/wp-fastest-cache' ) ) {
			$block['plugin'] = 'WP Fastest Cache';
			$block['pages']  = self::count_files( $content . 'cache/wp-fastest-cache', 5000 );
		} elseif ( file_exists( $content . 'cache/config' ) || file_exists( $content . 'w3tc-config' ) ) {
			$block['plugin'] = 'W3 Total Cache';
		}

		return $block;
	}

	private static function count_files( $dir, $cap ) {
		$count = 0;
		try {
			$it = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::LEAVES_ONLY
			);
			foreach ( $it as $file ) {
				$count++;
				if ( $count >= $cap ) {
					break;
				}
			}
		} catch ( Exception $e ) {
			return null;
		}
		return $count;
	}

	private static function host_block() {
		$root = Sentinel_Store::root();
		$load = function_exists( 'sys_getloadavg' ) ? @sys_getloadavg() : null;

		return array(
			'disk_free_mb'  => (int) round( @disk_free_space( $root ) / 1048576 ),
			'disk_total_mb' => (int) round( @disk_total_space( $root ) / 1048576 ),
			'load_1m'       => is_array( $load ) ? round( (float) $load[0], 2 ) : null,
			'load_5m'       => is_array( $load ) ? round( (float) $load[1], 2 ) : null,
			'host'          => php_uname( 'n' ),
		);
	}

	private static function wp_version() {
		$file = Sentinel_Store::root() . 'wp-includes/version.php';
		if ( is_readable( $file ) ) {
			$src = (string) file_get_contents( $file );
			if ( preg_match( '/\$wp_version\s*=\s*\'([^\']+)\'/', $src, $m ) ) {
				return $m[1];
			}
		}
		return '';
	}

	/* --------------------------------------------------------------------
	 * Veredito e alerta
	 * ------------------------------------------------------------------ */

	public static function verdict( $cycle, $previous, $settings ) {
		$level   = 'ok';
		$reasons = array();

		$home  = isset( $cycle['http']['home'] ) ? $cycle['http']['home'] : array();
		$login = isset( $cycle['http']['login'] ) ? $cycle['http']['login'] : array();
		$db    = isset( $cycle['db'] ) ? $cycle['db'] : array();
		$host  = isset( $cycle['host'] ) ? $cycle['host'] : array();
		$wp    = isset( $cycle['wp'] ) ? $cycle['wp'] : array();

		$raise = function ( $new, $why ) use ( &$level, &$reasons ) {
			$order = array( 'ok' => 0, 'warn' => 1, 'bad' => 2 );
			if ( $order[ $new ] > $order[ $level ] ) {
				$level = $new;
			}
			$reasons[] = $why;
		};

		if ( empty( $db['ok'] ) ) {
			$raise( 'bad', 'MySQL: ' . self::redact_error( isset( $db['error'] ) ? $db['error'] : 'sem conexão' ) );
		}

		// Números de HTTP reaproveitados de um ciclo interno não podem gerar
		// incidente: quem mede a borda é o processo externo (cron CLI).
		if ( empty( $cycle['http_stale'] ) ) {
			if ( ! empty( $home['error'] ) ) {
				$raise( 'bad', 'Home sem resposta: ' . $home['error'] );
			} elseif ( isset( $home['code'] ) && (int) $home['code'] >= 500 ) {
				$raise( 'bad', 'Home respondeu HTTP ' . $home['code'] );
			} elseif ( isset( $home['ttfb'] ) && (float) $home['ttfb'] >= 5 ) {
				$raise( 'bad', sprintf( 'Home com TTFB de %.1fs', $home['ttfb'] ) );
			} elseif ( isset( $home['ttfb'] ) && (float) $home['ttfb'] >= 2.5 ) {
				$raise( 'warn', sprintf( 'Home com TTFB de %.1fs', $home['ttfb'] ) );
			}

			if ( ! empty( $login['error'] ) ) {
				$raise( 'bad', 'Login sem resposta: ' . $login['error'] );
			} elseif ( isset( $login['code'] ) && (int) $login['code'] >= 500 ) {
				$raise( 'bad', 'Login respondeu HTTP ' . $login['code'] );
			} elseif ( ! empty( $login['ttfb'] ) && (float) $login['ttfb'] >= 8 ) {
				$raise( 'bad', sprintf( 'Login com TTFB de %.1fs', $login['ttfb'] ) );
			} elseif ( ! empty( $login['ttfb'] ) && (float) $login['ttfb'] >= 3 ) {
				$raise( 'warn', sprintf( 'Login com TTFB de %.1fs', $login['ttfb'] ) );
			}

			if ( isset( $cycle['http']['admin']['code'] ) && (int) $cycle['http']['admin']['code'] >= 500 ) {
				$raise( 'warn', 'wp-admin respondeu HTTP ' . $cycle['http']['admin']['code'] );
			}
		}

		if ( ! empty( $db['usage_pct'] ) && $db['usage_pct'] >= 95 ) {
			$raise( 'bad', sprintf( 'MySQL com %.0f%% das conexões em uso', $db['usage_pct'] ) );
		} elseif ( ! empty( $db['usage_pct'] ) && $db['usage_pct'] >= 80 ) {
			$raise( 'warn', sprintf( 'MySQL com %.0f%% das conexões em uso', $db['usage_pct'] ) );
		}

		if ( ! empty( $db['longest'] ) && $db['longest'] >= 10 ) {
			$raise( 'warn', sprintf( 'Query rodando há %ds', $db['longest'] ) );
		}

		if ( isset( $wp['cron']['overdue'] ) && null !== $wp['cron']['overdue'] && $wp['cron']['overdue'] > 3 ) {
			$raise( 'warn', sprintf( '%d tarefas do WP-Cron atrasadas', $wp['cron']['overdue'] ) );
		}

		if ( isset( $host['disk_free_mb'] ) && $host['disk_free_mb'] > 0 && $host['disk_free_mb'] < 500 ) {
			$raise( 'warn', sprintf( 'Disco com apenas %d MB livres', $host['disk_free_mb'] ) );
		}

		if ( empty( $reasons ) ) {
			$reasons[] = 'Tudo dentro do esperado';
		}

		return array(
			'level'   => $level,
			'reasons' => array_values( array_unique( $reasons ) ),
		);
	}

	/** Envia e-mail quando o site piora (com freio por arquivo de estado). */
	private static function maybe_alert( $cycle, $settings ) {
		// Valida o destinatário na hora do envio: o valor vem da option e pode
		// ter sido gravado por CLI/migração, não só pelo formulário.
		if ( empty( $settings['alert_email'] ) || ! filter_var( $settings['alert_email'], FILTER_VALIDATE_EMAIL ) || 'ok' === $cycle['verdict']['level'] ) {
			return;
		}

		$state_file = Sentinel_Store::dir() . 'alert-state.json';
		$state      = is_readable( $state_file ) ? json_decode( (string) file_get_contents( $state_file ), true ) : array();
		$last       = isset( $state['last_sent'] ) ? (int) $state['last_sent'] : 0;
		$streak     = isset( $state['streak'] ) ? (int) $state['streak'] : 0;

		$streak++;
		if ( $streak < max( 1, (int) $settings['alert_after_bad'] ) || ( time() - $last ) < 1800 ) {
			@file_put_contents( $state_file, json_encode( array( 'last_sent' => $last, 'streak' => $streak ) ), LOCK_EX );
			return;
		}

		$subject = sprintf( '[Sentinel] %s em %s', strtoupper( $cycle['verdict']['level'] ), sentinel_url_host( $settings['probe_home'] ) );
		$lines   = array(
			'Site: ' . $settings['probe_home'],
			'Quando: ' . gmdate( 'Y-m-d H:i:s' ) . ' UTC',
			'',
			'Motivos:',
		);
		foreach ( $cycle['verdict']['reasons'] as $reason ) {
			$lines[] = ' - ' . $reason;
		}
		$lines[] = '';
		$lines[] = sprintf(
			'Home: HTTP %s em %.2fs | Login: HTTP %s em %.2fs | MySQL: %s threads (%.0f%%)',
			isset( $cycle['http']['home']['code'] ) ? $cycle['http']['home']['code'] : '?',
			isset( $cycle['http']['home']['ttfb'] ) ? $cycle['http']['home']['ttfb'] : 0,
			isset( $cycle['http']['login']['code'] ) ? $cycle['http']['login']['code'] : '?',
			isset( $cycle['http']['login']['ttfb'] ) ? $cycle['http']['login']['ttfb'] : 0,
			isset( $cycle['db']['threads'] ) ? $cycle['db']['threads'] : '?',
			isset( $cycle['db']['usage_pct'] ) ? $cycle['db']['usage_pct'] : 0
		);
		$lines[] = '';
		$lines[] = 'Painel: ' . $settings['probe_home'] . 'wp-admin/admin.php?page=sentinel';

		@mail( $settings['alert_email'], $subject, implode( "\n", $lines ) );
		@file_put_contents( $state_file, json_encode( array( 'last_sent' => time(), 'streak' => 0 ) ), LOCK_EX );
	}
}

/**
 * trailingslashit sem depender do WP (prefixo sentinel_ evita colisão).
 *
 * @param string $url URL.
 * @return string
 */
function sentinel_trailingslashit( $url ) {
	return rtrim( (string) $url, '/' ) . '/';
}

/**
 * Host de uma URL sem depender do WP (prefixo sentinel_ evita colisão).
 *
 * @param string $url URL.
 * @return string
 */
function sentinel_url_host( $url ) {
	$host = parse_url( (string) $url, PHP_URL_HOST );
	return $host ? $host : (string) $url;
}
