<?php
/**
 * Guardião de borda: limita o custo por requisição antes do trabalho caro.
 *
 * Roda no carregamento do plugin (antes do init, antes da query principal),
 * olha a requisição, e decide: deixa passar, responde 429 (orçamento
 * estourado) ou 403 (banido por reincidência). Nunca usa banco de dados —
 * contadores ficam em arquivo com flock, para funcionar mesmo com o MySQL
 * fora e para custar menos que a requisição que ele evita.
 *
 * Princípios (ver docs/PROPOSTA-ACOES-MITIGACAO.md):
 *  - falha aberto: se não conseguir contar, deixa passar;
 *  - nunca pune sessão autenticada com o mesmo rigor do anônimo;
 *  - toda punição tem TTL e teto; nada é permanente;
 *  - whitelist obrigatória (loopback, IP do servidor, UA da sonda, lista do admin);
 *  - kill switch em três lugares: constante, arquivo e botão no painel.
 *
 * @package Sentinel
 * @author  Thalisson André <thalisson.sousa.ti@gmail.com>
 * @license PolyForm-Noncommercial-1.0.0
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'SENTINEL_CLI' ) ) {
	exit;
}

class Sentinel_Guard {

	const STATE_TTL = 21600; // 6 h: estado de contador é descartável.

	/** @var array|null Configuração em memória (uma leitura por requisição). */
	private static $settings = null;

	/** @var bool */
	private static $ran = false;

	/** @var bool|null APCu disponível (null = ainda não checado). */
	private static $apcu = null;

	/* --------------------------------------------------------------------
	 * Níveis de proteção (presets)
	 * ------------------------------------------------------------------ */

	/**
	 * Fonte única dos níveis: o painel usa estes mesmos números no PHP e no JS.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function presets() {
		return array(
			'leve'        => array(
				'label'     => 'Leve',
				'desc'      => 'Muitas pessoas usam o mesmo endereço de internet (escritório, universidade, Wi-Fi público).',
				'general'   => 300,
				'search'    => 40,
				'login'     => 10,
				'user'      => 8,
				'ajax'      => 120,
				'rest'      => 120,
				'ban_after' => 5,
			),
			'equilibrado' => array(
				'label'     => 'Equilibrado',
				'desc'      => 'Serve para a maioria dos sites: protege sem incomodar quem navega.',
				'general'   => 120,
				'search'    => 20,
				'login'     => 6,
				'user'      => 5,
				'ajax'      => 60,
				'rest'      => 60,
				'ban_after' => 3,
			),
			'firme'       => array(
				'label'     => 'Firme',
				'desc'      => 'Site pequeno, com poucos editores, que recebe muito ataque.',
				'general'   => 60,
				'search'    => 10,
				'login'     => 4,
				'user'      => 3,
				'ajax'      => 30,
				'rest'      => 30,
				'ban_after' => 2,
			),
		);
	}

	/** Mapa chave-do-preset → campo da option. */
	public static function preset_map() {
		return array(
			'general'   => 'guard_general_per_min',
			'search'    => 'guard_search_per_min',
			'login'     => 'guard_login_per_min',
			'user'      => 'guard_login_user_per_10min',
			'ajax'      => 'guard_ajax_per_min',
			'rest'      => 'guard_rest_per_min',
			'ban_after' => 'guard_ban_after',
		);
	}

	/**
	 * Qual preset corresponde aos valores atuais?
	 *
	 * @param array $settings Configuração efetiva.
	 * @return string Nome do preset ou 'custom'.
	 */
	public static function detect_preset( array $settings ) {
		$map = self::preset_map();
		foreach ( self::presets() as $name => $preset ) {
			$match = true;
			foreach ( $map as $key => $field ) {
				if ( (int) ( isset( $settings[ $field ] ) ? $settings[ $field ] : 0 ) !== (int) $preset[ $key ] ) {
					$match = false;
					break;
				}
			}
			if ( $match ) {
				return $name;
			}
		}
		return 'custom';
	}

	/** Valores de configuração de um preset (para salvar de uma vez). */
	public static function preset_values( $name ) {
		$presets = self::presets();
		if ( ! isset( $presets[ $name ] ) ) {
			return array();
		}
		$out = array();
		foreach ( self::preset_map() as $key => $field ) {
			$out[ $field ] = (int) $presets[ $name ][ $key ];
		}
		return $out;
	}

	/* --------------------------------------------------------------------
	 * Entrada
	 * ------------------------------------------------------------------ */

	/**
	 * Ponto de entrada. Chamado uma vez, no carregamento do plugin.
	 *
	 * @return void
	 */
	public static function boot() {
		if ( self::$ran ) {
			return;
		}
		self::$ran = true;

		// Fora do contexto web não há requisição de visitante para limitar.
		if ( PHP_SAPI === 'cli' || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
			return;
		}

		if ( defined( 'SENTINEL_GUARD_OFF' ) && SENTINEL_GUARD_OFF ) {
			return;
		}

		$settings = self::settings();
		if ( empty( $settings['guard_enabled'] ) ) {
			return;
		}

		if ( self::off_until() > time() ) {
			return;
		}

		$ip = self::client_ip();
		if ( '' === $ip ) {
			return; // sem IP confiável: falha aberto (não dá para atribuir).
		}

		if ( self::is_whitelisted( $ip ) ) {
			return;
		}

		$ipk = self::hash_ip( $ip );

		// Um único arquivo por IP: ban + contadores por endpoint.
		$state = self::load( $ipk );
		$now   = time();

		if ( ! empty( $state['ban'] ) && (int) $state['ban'] > $now ) {
			self::log_event( 'banido', '403' );
			self::deny_403( (int) $state['ban'] - $now );
			return;
		}

		$class = self::classify();
		if ( 'notfound' === $class['action'] ) {
			self::log_event( $class['rule'], '404' );
			self::deny_404();
			return;
		}
		if ( 'deny' === $class['action'] ) {
			self::log_event( $class['rule'], '403' );
			self::save( $ipk, $state );
			self::deny_403( 3600 );
			return;
		}

		// Sessão com cookie de login: multiplica o orçamento (não isenta) —
		// um cookie forjado ganha folga, não passe livre.
		$mult = self::has_login_cookie() ? 5 : 1;

		$result = self::consume( $state, 'general', (int) $settings['guard_general_per_min'] * $mult, 60, $now );

		if ( $result['ok'] && ! empty( $class['bucket'] ) && 'general' !== $class['bucket'] ) {
			$limit = (int) $class['limit'] * ( 'rest' === $class['bucket'] || 'ajax' === $class['bucket'] ? $mult : 1 );
			$result = self::consume( $state, $class['bucket'], $limit, (int) $class['window'], $now );
		}

		// Login: dois baldes independentes. O de usuário é global (não fica
		// neste arquivo) e impede varredura de contas a partir de um IP.
		if ( $result['ok'] && 'login' === $class['bucket'] && '' !== $class['user'] ) {
			$user_limit = (int) $settings['guard_login_user_per_10min'];
			$uresult    = self::consume_user( $class['user'], $user_limit, 600, $now );
			if ( ! $uresult['ok'] ) {
				$result = $uresult;
			}
		}

		if ( ! $result['ok'] ) {
			self::note_violation( $state, $settings, $now );
			self::save( $ipk, $state );
			self::log_event( $class['bucket'] ? $class['bucket'] : 'general', '429' );
			self::deny_429( $result['retry'] );
			return;
		}

		self::save( $ipk, $state );
	}

	/* --------------------------------------------------------------------
	 * Configuração
	 * ------------------------------------------------------------------ */

	/**
	 * Configuração efetiva. Usa a option do plugin quando o WordPress está
	 * carregado; no CLI cai no espelho em disco.
	 *
	 * @return array
	 */
	private static function settings() {
		if ( is_array( self::$settings ) ) {
			return self::$settings;
		}

		$defaults = array(
			'guard_enabled'             => 1,
			'guard_general_per_min'     => 120,
			'guard_search_per_min'      => 20,
			'guard_login_per_min'       => 6,
			'guard_login_user_per_10min'=> 5,
			'guard_xmlrpc_per_min'      => 3,
			'guard_ajax_per_min'        => 60,
			'guard_rest_per_min'        => 60,
			'guard_ban_after'           => 3,
			'guard_ban_ttl'             => 900,
			'guard_trust_proxy'         => 0,
			'guard_ips_allow'           => '',
			'hygiene_heartbeat'         => 1,
			'hygiene_block_xmlrpc'      => 1,
			'hygiene_block_enumeration' => 1,
			'hygiene_block_scans'       => 1,
		);

		$saved = array();
		if ( function_exists( 'get_option' ) ) {
			$option = get_option( 'sentinel_settings', array() );
			if ( is_array( $option ) ) {
				$saved = $option;
			}
		}
		if ( ! $saved && class_exists( 'Sentinel_Store' ) ) {
			$runtime = Sentinel_Store::runtime();
			// O espelho guarda o que a sonda precisa; o guardião exige a option.
			if ( is_array( $runtime ) ) {
				$saved = $runtime;
			}
		}

		self::$settings = array_merge( $defaults, $saved );
		return self::$settings;
	}

	/**
	 * Descarta a configuração em memória (usado quando ela acabou de mudar).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$settings = null;
	}

	/* --------------------------------------------------------------------
	 * Classificação
	 * ------------------------------------------------------------------ */

	/**
	 * Decide o que fazer com a requisição atual.
	 *
	 * @return array{action:string,bucket:string,limit:int,window:int,user:string,rule:string}
	 */
	public static function classify() {
		$settings = self::settings();

		$uri   = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '/';
		$path  = (string) parse_url( $uri, PHP_URL_PATH );
		$query = isset( $_SERVER['QUERY_STRING'] ) ? urldecode( (string) $_SERVER['QUERY_STRING'] ) : '';
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';

		$out = array(
			'action' => 'allow',
			'bucket' => 'general',
			'limit'  => (int) $settings['guard_general_per_min'],
			'window' => 60,
			'user'   => '',
			'rule'   => '',
		);

		// 1. Caminhos de varredura: resposta barata, não vale carregar o WP.
		if ( ! empty( $settings['hygiene_block_scans'] ) ) {
			$scan_dir = '#(?:^|/)(?:\.env(?:\.[^/]*)?|\.git|\.svn|\.hg|vendor)(?:/|$)#i';
			$scan_end = '#(?:wp-config(?:\.php)?\.(?:bak|old|save|txt|swp|zip)|wp-links-opml\.php|readme\.html|license\.txt|install\.php|setup-config\.php)$#i';
			// xmlrpc tem tratamento próprio abaixo (pode estar liberado na option).
			if ( false === strpos( $path, 'xmlrpc.php' ) && ( preg_match( $scan_dir, $path ) || preg_match( $scan_end, $path ) ) ) {
				$out['action'] = 'notfound';
				$out['rule']   = 'scan';
				return $out;
			}
		}

		// 2. XML-RPC: porta preferida de força bruta (multicall = vários logins
		//    por requisição). Desligado por padrão; se ligado, entra em balde.
		if ( false !== strpos( $path, 'xmlrpc.php' ) ) {
			if ( ! empty( $settings['hygiene_block_xmlrpc'] ) ) {
				$out['action'] = 'deny';
				$out['rule']   = 'xmlrpc_off';
				return $out;
			}
			$out['bucket'] = 'xmlrpc';
			$out['limit']  = (int) $settings['guard_xmlrpc_per_min'];
			$out['rule']   = 'xmlrpc';
			return $out;
		}

		// 3. Login: POST conta; GET (formulário) é barato e não conta.
		if ( false !== strpos( $path, 'wp-login.php' ) ) {
			if ( 'POST' !== $method ) {
				$out['bucket'] = 'general';
				return $out;
			}
			$out['bucket'] = 'login';
			$out['limit']  = (int) $settings['guard_login_per_min'];
			$out['rule']   = 'login';
			$log = isset( $_POST['log'] ) ? (string) sentinel_unslash_light( $_POST['log'] ) : '';
			$out['user'] = '' !== $log ? $log : '';
			return $out;
		}

		// 4. Enumeração de usuário: ?author=N e /wp/v2/users.
		if ( ! empty( $settings['hygiene_block_enumeration'] ) ) {
			if ( preg_match( '/(?:^|&)author=\d+/', $query ) || preg_match( '#^/author/[^/]+#', $path ) ) {
				$out['action'] = 'notfound';
				$out['rule']   = 'enum_author';
				return $out;
			}
			if ( ( false !== strpos( $path, '/wp/v2/users' ) || false !== strpos( $query, 'rest_route=/wp/v2/users' ) )
				&& false === strpos( $path, '/wp/v2/users/me' )
				&& ! self::has_login_cookie() ) {
				$out['action'] = 'notfound';
				$out['rule']   = 'enum_rest_users';
				return $out;
			}
		}

		// 5. REST e admin-ajax: endpoints caros e muito usados por bot.
		if ( false !== strpos( $path, '/wp-json/' ) || false !== strpos( $query, 'rest_route=' ) ) {
			$out['bucket'] = 'rest';
			$out['limit']  = (int) $settings['guard_rest_per_min'];
			$out['rule']   = 'rest';
			return $out;
		}
		if ( false !== strpos( $path, 'admin-ajax.php' ) ) {
			$out['bucket'] = 'ajax';
			$out['limit']  = (int) $settings['guard_ajax_per_min'];
			$out['rule']   = 'ajax';
			return $out;
		}

		// 6. Busca: o hit mais caro de bot (`?s=`), e o que enchia o log de erro.
		if ( preg_match( '/(?:^|&)s=([^&]*)/', $query, $m ) && '' !== trim( urldecode( $m[1] ) ) ) {
			$out['bucket'] = 'search';
			$out['limit']  = (int) $settings['guard_search_per_min'];
			$out['rule']   = 'search';
			return $out;
		}

		return $out;
	}

	/* --------------------------------------------------------------------
	 * Contadores
	 * ------------------------------------------------------------------ */

	/**
	 * Consome uma unidade do orçamento (janela deslizante aproximada).
	 *
	 * Guarda a contagem da janela atual e da anterior; a estimativa pondera
	 * a anterior pelo quanto já passou da atual. Evita a rajada na virada
	 * que uma janela fixa permite.
	 *
	 * @param array  $state  Estado do IP (por referência).
	 * @param string $bucket Nome do balde.
	 * @param int    $limit  Limite por janela.
	 * @param int    $window Tamanho da janela em segundos.
	 * @param int    $now    Agora.
	 * @return array{ok:bool,retry:int}
	 */
	public static function consume( array &$state, $bucket, $limit, $window, $now ) {
		$window = max( 1, (int) $window );
		$limit  = max( 1, (int) $limit );

		if ( ! isset( $state['b'] ) || ! is_array( $state['b'] ) ) {
			$state['b'] = array();
		}
		$slot = isset( $state['b'][ $bucket ] ) && is_array( $state['b'][ $bucket ] )
			? $state['b'][ $bucket ]
			: array( 'w' => $now, 'c' => 0, 'p' => 0 );

		$slot['w'] = (int) $slot['w'];
		$slot['c'] = (int) $slot['c'];
		$slot['p'] = (int) $slot['p'];

		$elapsed = $now - $slot['w'];
		if ( $elapsed >= $window ) {
			$windows   = (int) floor( $elapsed / $window );
			// Uma janela de distância: a contagem atual vira "anterior".
			$slot['p'] = ( 1 === $windows ) ? $slot['c'] : 0;
			$slot['c'] = 0;
			$slot['w'] = $slot['w'] + $windows * $window;
			$elapsed   = max( 0, $now - $slot['w'] );
		}

		$weight = 1 - ( $elapsed / $window ); // 1 no início, 0 no fim da janela.
		$est    = $slot['c'] + ( $slot['p'] * max( 0, min( 1, $weight ) ) );

		$state['b'][ $bucket ] = $slot;

		if ( $est + 1 > $limit ) {
			return array( 'ok' => false, 'retry' => max( 1, $window - $elapsed ) );
		}

		$state['b'][ $bucket ]['c'] = $slot['c'] + 1;
		return array( 'ok' => true, 'retry' => 0 );
	}

	/**
	 * Balde por identidade (nome de usuário no login), global entre IPs.
	 *
	 * @param string $user   Login digitado.
	 * @param int    $limit  Limite.
	 * @param int    $window Janela.
	 * @param int    $now    Agora.
	 * @return array{ok:bool,retry:int}
	 */
	private static function consume_user( $user, $limit, $window, $now ) {
		$key  = substr( hash( 'sha256', 'u|' . strtolower( trim( (string) $user ) ) ), 0, 24 );
		$path = self::dir() . 'user-' . $key . '.json';

		$state = array( 'b' => array() );
		$raw   = self::read( $path );
		if ( is_array( $raw ) ) {
			$state = $raw;
		}

		$res = self::consume( $state, 'login_user', $limit, $window, $now );
		self::write( $path, $state );
		return $res;
	}

	/**
	 * Conta uma violação e aplica ban com TTL progressivo (teto de 6 h).
	 *
	 * @param array $state    Estado do IP.
	 * @param array $settings Configuração.
	 * @param int   $now      Agora.
	 * @return void
	 */
	private static function note_violation( array &$state, array $settings, $now ) {
		// Uma violação por minuto, no máximo: uma rajada não vira ban em 1 s.
		$vw = isset( $state['vw'] ) ? (int) $state['vw'] : 0;
		if ( $now - $vw < 60 ) {
			return;
		}
		$state['vw'] = $now;
		$state['v']  = ( isset( $state['v'] ) ? (int) $state['v'] : 0 ) + 1;

		$after = max( 1, (int) $settings['guard_ban_after'] );
		if ( $state['v'] < $after ) {
			return;
		}

		$level = isset( $state['lvl'] ) ? (int) $state['lvl'] : 0;
		$ttl   = (int) $settings['guard_ban_ttl'] * (int) pow( 2, min( 4, $level ) );
		$ttl   = min( 21600, max( 60, $ttl ) );

		$state['ban'] = $now + $ttl;
		$state['lvl'] = $level + 1;
	}

	/* --------------------------------------------------------------------
	 * Estado em disco
	 * ------------------------------------------------------------------ */

	public static function dir() {
		return Sentinel_Store::dir() . 'guard' . DIRECTORY_SEPARATOR;
	}

	private static function path( $ipk ) {
		return self::dir() . 'ip-' . $ipk . '.json';
	}

	private static function load( $ipk ) {
		// APCu quando existir: contador em memória custa ~1 µs; arquivo custa
		// I/O por requisição. Em hospedagem sem APCu, o arquivo é o caminho.
		if ( self::apcu_on() ) {
			$hit  = false;
			$data = apcu_fetch( 'sentinel_g_' . $ipk, $hit );
			if ( $hit && is_array( $data ) ) {
				return $data;
			}
		}
		$data = self::read( self::path( $ipk ) );
		return is_array( $data ) ? $data : array();
	}

	private static function save( $ipk, array $state ) {
		if ( self::apcu_on() ) {
			apcu_store( 'sentinel_g_' . $ipk, $state, self::STATE_TTL );
			return true;
		}
		return self::write( self::path( $ipk ), $state );
	}

	/** APCu disponível? (checado uma vez por requisição) */
	private static function apcu_on() {
		if ( null === self::$apcu ) {
			self::$apcu = function_exists( 'apcu_fetch' ) && function_exists( 'apcu_store' )
				&& ( ! function_exists( 'apcu_enabled' ) || apcu_enabled() );
		}
		return self::$apcu;
	}

	private static function read( $path ) {
		if ( ! is_readable( $path ) ) {
			return null;
		}
		$raw = @file_get_contents( $path );
		if ( false === $raw || '' === $raw ) {
			return null;
		}
		$data = json_decode( $raw, true );
		return is_array( $data ) ? $data : null;
	}

	private static function write( $path, array $data ) {
		$dir = dirname( $path );
		if ( ! is_dir( $dir ) ) {
			@mkdir( $dir, 0755, true );
		}
		$line = json_encode( $data, JSON_UNESCAPED_SLASHES );
		if ( false === $line ) {
			return false;
		}
		return false !== @file_put_contents( $path, $line, LOCK_EX );
	}

	/* --------------------------------------------------------------------
	 * Identidade e whitelist
	 * ------------------------------------------------------------------ */

	/** IP do cliente, sem confiar em cabeçalho por padrão. */
	public static function client_ip() {
		$settings = self::settings();
		$ip       = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : '';

		if ( ! empty( $settings['guard_trust_proxy'] ) && ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
			$parts = explode( ',', (string) $_SERVER['HTTP_X_FORWARDED_FOR'] );
			$first = trim( $parts[0] );
			if ( filter_var( $first, FILTER_VALIDATE_IP ) ) {
				$ip = $first;
			}
		}

		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/** Hash pseudônimo com sal rotativo diário (nunca guardamos o IP cru). */
	public static function hash_ip( $ip ) {
		$settings = self::settings();
		$secret   = isset( $settings['token'] ) ? (string) $settings['token'] : 'sentinel';
		return substr( hash_hmac( 'sha256', (string) $ip, $secret . '|' . gmdate( 'Ymd' ) ), 0, 24 );
	}

	/**
	 * Whitelist: loopback, IP do próprio site, lista do admin e a sonda.
	 *
	 * @param string $ip IP já validado.
	 * @return bool
	 */
	public static function is_whitelisted( $ip ) {
		if ( '127.0.0.1' === $ip || '::1' === $ip ) {
			return true;
		}

		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
		if ( false !== strpos( $ua, 'Sentinel-Monitor' ) ) {
			return true;
		}

		// IP do próprio servidor: usa SERVER_ADDR (sem DNS). Só resolve o
		// nome do site se o SAPI não informar, e ainda assim uma vez só.
		$server_addr = isset( $_SERVER['SERVER_ADDR'] ) ? (string) $_SERVER['SERVER_ADDR'] : '';
		if ( '' !== $server_addr && $server_addr === $ip ) {
			return true;
		}
		if ( '' === $server_addr && function_exists( 'home_url' ) ) {
			$host = (string) parse_url( home_url( '/' ), PHP_URL_HOST );
			if ( '' !== $host ) {
				$own = @gethostbyname( $host );
				if ( $own && $own === $ip ) {
					return true;
				}
			}
		}

		$settings = self::settings();
		$allow    = isset( $settings['guard_ips_allow'] ) ? (string) $settings['guard_ips_allow'] : '';
		foreach ( preg_split( '/[\s,]+/', $allow ) as $entry ) {
			$entry = trim( $entry );
			if ( '' === $entry ) {
				continue;
			}
			if ( $entry === $ip ) {
				return true;
			}
			// CIDR IPv4 simples (ex.: 203.0.113.0/24).
			if ( false !== strpos( $entry, '/' ) && filter_var( $entry, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) === false ) {
				list( $subnet, $bits ) = array_pad( explode( '/', $entry, 2 ), 2, '32' );
				$bits = (int) $bits;
				if ( filter_var( $subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) && $bits >= 0 && $bits <= 32 ) {
					$mask = $bits > 0 ? ( -1 << ( 32 - $bits ) ) : 0;
					if ( ( ip2long( $ip ) & $mask ) === ( ip2long( $subnet ) & $mask ) ) {
						return true;
					}
				}
			}
		}

		return false;
	}

	/** Presença de cookie de login (não valida assinatura: só dá folga). */
	private static function has_login_cookie() {
		foreach ( array_keys( $_COOKIE ) as $name ) {
			if ( 0 === strpos( (string) $name, 'wordpress_logged_in_' ) ) {
				return true;
			}
		}
		return false;
	}

	/* --------------------------------------------------------------------
	 * Kill switch
	 * ------------------------------------------------------------------ */

	public static function off_path() {
		return self::dir() . 'off.json';
	}

	/** Timestamp até quando o guardião está desligado (0 = ligado). */
	public static function off_until() {
		$data = self::read( self::off_path() );
		return ( is_array( $data ) && isset( $data['until'] ) ) ? (int) $data['until'] : 0;
	}

	public static function set_off( $minutes = 60 ) {
		$minutes = max( 1, min( 1440, (int) $minutes ) );
		return self::write( self::off_path(), array( 'until' => time() + ( $minutes * 60 ) ) );
	}

	public static function clear_off() {
		$path = self::off_path();
		return is_file( $path ) ? @unlink( $path ) : true;
	}

	/* --------------------------------------------------------------------
	 * Registro (agregado, sem IP)
	 * ------------------------------------------------------------------ */

	/**
	 * Contagem de decisões por dia e por classe.
	 *
	 * Só negações entram aqui (volume baixo por definição). Nada de IP.
	 *
	 * @param string $class    Classe/endpoint.
	 * @param string $decision 429, 403 ou 404.
	 * @return void
	 */
	private static function log_event( $class, $decision ) {
		$dir = self::dir();
		if ( ! is_dir( $dir ) ) {
			@mkdir( $dir, 0755, true );
		}
		$file = $dir . 'stats-' . gmdate( 'Y-m-d' ) . '.json';

		$data = self::read( $file );
		if ( ! is_array( $data ) ) {
			$data = array();
		}
		$key = substr( preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $class ) ), 0, 24 );
		if ( '' === $key ) {
			$key = 'outros';
		}
		if ( ! isset( $data[ $key ] ) || ! is_array( $data[ $key ] ) ) {
			$data[ $key ] = array( 'n' => 0, 'ban' => 0 );
		}
		$data[ $key ]['n'] = (int) $data[ $key ]['n'] + 1;
		if ( '403' === $decision ) {
			$data[ $key ]['ban'] = (int) $data[ $key ]['ban'] + 1;
		}
		self::write( $file, $data );
	}

	/**
	 * Totais das últimas 24 h (hoje + ontem, aproximado).
	 *
	 * @return array<string,array{n:int,ban:int}>
	 */
	public static function stats() {
		$out = array();
		foreach ( array( gmdate( 'Y-m-d' ), gmdate( 'Y-m-d', time() - 86400 ) ) as $day ) {
			$data = self::read( self::dir() . 'stats-' . $day . '.json' );
			if ( ! is_array( $data ) ) {
				continue;
			}
			foreach ( $data as $class => $counts ) {
				if ( ! isset( $out[ $class ] ) ) {
					$out[ $class ] = array( 'n' => 0, 'ban' => 0 );
				}
				$out[ $class ]['n']   += (int) $counts['n'];
				$out[ $class ]['ban'] += (int) $counts['ban'];
			}
		}
		arsort( $out );
		return $out;
	}

	/** Remove estado e estatística velhos (chamado pela poda do cron). */
	public static function prune() {
		$dir = self::dir();
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$limit = time() - self::STATE_TTL;
		foreach ( (array) glob( $dir . '*.json' ) as $file ) {
			$base = basename( $file );
			if ( 0 === strpos( $base, 'stats-' ) ) {
				if ( @filemtime( $file ) < time() - ( 14 * 86400 ) ) {
					@unlink( $file );
				}
				continue;
			}
			if ( 0 === strpos( $base, 'off.json' ) ) {
				$data = self::read( $file );
				if ( is_array( $data ) && isset( $data['until'] ) && (int) $data['until'] < time() - 3600 ) {
					@unlink( $file );
				}
				continue;
			}
			if ( @filemtime( $file ) < $limit ) {
				@unlink( $file );
			}
		}
	}

	/* --------------------------------------------------------------------
	 * Respostas
	 * ------------------------------------------------------------------ */

	/** Cliente REST espera JSON; página espera HTML. */
	private static function wants_json() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
		return ( false !== strpos( $uri, '/wp-json/' ) || false !== strpos( $uri, 'rest_route=' ) );
	}

	/** 429: orçamento estourado. Genérico de propósito (não diz qual balde). */
	private static function deny_429( $retry ) {
		$retry = max( 1, min( 3600, (int) $retry ) );
		if ( ! headers_sent() ) {
			http_response_code( 429 );
			header( 'Retry-After: ' . $retry );
			header( 'Cache-Control: no-store' );
		}
		if ( self::wants_json() ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			echo json_encode( array( 'code' => 'sentinel_rate_limited', 'message' => 'Muitas requisições.', 'data' => array( 'status' => 429 ) ) );
			exit;
		}
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="robots" content="noindex"><title>Muitas requisições</title></head><body><h1>Muitas requisições</h1><p>Tente novamente em ' . (int) $retry . ' segundos.</p></body></html>';
		exit;
	}

	/** 403: banido por reincidência (TTL). */
	private static function deny_403( $retry ) {
		$retry = max( 1, min( 21600, (int) $retry ) );
		if ( ! headers_sent() ) {
			http_response_code( 403 );
			header( 'Retry-After: ' . $retry );
			header( 'Cache-Control: no-store' );
		}
		if ( self::wants_json() ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			echo json_encode( array( 'code' => 'sentinel_forbidden', 'message' => 'Acesso bloqueado.', 'data' => array( 'status' => 403 ) ) );
			exit;
		}
		header( 'Content-Type: text/html; charset=utf-8' );
		echo '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="robots" content="noindex"><title>Acesso bloqueado</title></head><body><h1>Acesso bloqueado</h1><p>Requisições excessivas a partir deste endereço.</p></body></html>';
		exit;
	}

	/** 404 barato para varredura e enumeração. */
	private static function deny_404() {
		if ( ! headers_sent() ) {
			http_response_code( 404 );
			header( 'Content-Type: text/html; charset=utf-8' );
			header( 'Cache-Control: no-store' );
		}
		echo '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="robots" content="noindex"><title>Não encontrado</title></head><body><h1>Não encontrado</h1></body></html>';
		exit;
	}
}

/**
 * wp_unslash sem depender do WP estar totalmente carregado.
 *
 * @param mixed $value Valor.
 * @return mixed
 */
function sentinel_unslash_light( $value ) {
	if ( function_exists( 'wp_unslash' ) ) {
		return wp_unslash( $value );
	}
	return is_string( $value ) ? stripslashes( $value ) : $value;
}
