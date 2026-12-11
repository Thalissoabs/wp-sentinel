<?php
/**
 * Tela do administrador (dentro do wp-admin).
 *
 * @package Sentinel
 * @author  Thalisson André <thalisson.sousa.ti@gmail.com>
 * @license PolyForm-Noncommercial-1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sentinel_Admin {

	const PAGE = 'sentinel';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_sentinel_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_sentinel_now', array( __CLASS__, 'handle_now' ) );
		add_action( 'admin_post_sentinel_token', array( __CLASS__, 'handle_token' ) );
		add_action( 'admin_post_sentinel_guard', array( __CLASS__, 'handle_guard' ) );
		add_action( 'admin_post_sentinel_clean', array( __CLASS__, 'handle_clean' ) );
		add_action( 'admin_post_sentinel_guard_off', array( __CLASS__, 'handle_guard_off' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function capability() {
		return apply_filters( 'sentinel_capability', 'manage_options' );
	}

	public static function menu() {
		add_menu_page(
			__( 'Sentinel', 'sentinel' ),
			__( 'Sentinel', 'sentinel' ),
			self::capability(),
			self::PAGE,
			array( __CLASS__, 'render' ),
			'dashicons-shield-alt',
			58
		);
	}

	public static function assets( $hook ) {
		if ( 'toplevel_page_' . self::PAGE !== $hook ) {
			return;
		}
		// Versão pelo mtime: trocar o CSS não exige bump de versão para o
		// navegador do admin ver a mudança.
		$css = SENTINEL_DIR . 'assets/admin.css';
		wp_enqueue_style( 'sentinel-admin', SENTINEL_URL . 'assets/admin.css', array(), file_exists( $css ) ? (string) filemtime( $css ) : SENTINEL_VERSION );

		$js = SENTINEL_DIR . 'assets/admin.js';
		wp_enqueue_script( 'sentinel-admin', SENTINEL_URL . 'assets/admin.js', array(), file_exists( $js ) ? (string) filemtime( $js ) : SENTINEL_VERSION, true );
	}

	/* --------------------------------------------------------------------
	 * Ações
	 * ------------------------------------------------------------------ */

	public static function handle_save() {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sem permissão.', 'sentinel' ) );
		}
		check_admin_referer( 'sentinel_save' );

		$in = isset( $_POST['sentinel'] ) ? (array) wp_unslash( $_POST['sentinel'] ) : array();

		Sentinel_Plugin::update_settings(
			array(
				'alert_email'       => sanitize_email( isset( $in['alert_email'] ) ? $in['alert_email'] : '' ),
				'slow_threshold'    => max( 1, min( 60, (float) ( isset( $in['slow_threshold'] ) ? $in['slow_threshold'] : 3 ) ) ),
				'retention_days'    => max( 7, min( 365, (int) ( isset( $in['retention_days'] ) ? $in['retention_days'] : 90 ) ) ),
				'http_timeout'      => max( 5, min( 60, (int) ( isset( $in['http_timeout'] ) ? $in['http_timeout'] : 20 ) ) ),
				'slow_log'          => empty( $in['slow_log'] ) ? 0 : 1,
			)
		);

		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'sentinel_msg' => 'saved' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_now() {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sem permissão.', 'sentinel' ) );
		}
		check_admin_referer( 'sentinel_now' );

		// Mesmo freio do endpoint REST: evita que cliques repetidos (ou um
		// script no navegador do admin) disparem ciclos em série.
		$latest = Sentinel_Store::latest();
		if ( $latest && isset( $latest['ts'] ) && ( time() - (int) $latest['ts'] ) < 60 ) {
			wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'sentinel_msg' => 'skipped' ), admin_url( 'admin.php' ) ) );
			exit;
		}

		Sentinel_Probe::run( 'manual' );

		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'sentinel_msg' => 'probed' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/** Gera um token novo (rotina de segurança quando há suspeita de vazamento). */
	public static function handle_token() {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sem permissão.', 'sentinel' ) );
		}
		check_admin_referer( 'sentinel_token' );

		Sentinel_Plugin::update_settings( array( 'token' => wp_generate_password( 40, false, false ) ) );

		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'sentinel_msg' => 'token' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/* --------------------------------------------------------------------
	 * Tela
	 * ------------------------------------------------------------------ */
	/** Salva as opções do guardião e da higiene. */
	public static function handle_guard() {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sem permissão.', 'sentinel' ) );
		}
		check_admin_referer( 'sentinel_guard' );

		$in      = isset( $_POST['sentinel'] ) ? (array) wp_unslash( $_POST['sentinel'] ) : array();
		$current = Sentinel_Plugin::settings();

		$clamp = static function ( $key, $default, $min, $max ) use ( $in ) {
			$value = isset( $in[ $key ] ) ? (int) $in[ $key ] : (int) $default;
			return max( (int) $min, min( (int) $max, $value ) );
		};

		// TTL em segundos na option, minutos no formulário (linguagem de gente).
		$ttl_seconds = $clamp( 'guard_ban_ttl_min', 15, 1, 360 ) * 60;

		$numbers = array(
			'guard_general_per_min'      => $clamp( 'guard_general_per_min', 120, 10, 3000 ),
			'guard_search_per_min'       => $clamp( 'guard_search_per_min', 20, 2, 600 ),
			'guard_login_per_min'        => $clamp( 'guard_login_per_min', 6, 2, 120 ),
			'guard_login_user_per_10min' => $clamp( 'guard_login_user_per_10min', 5, 1, 100 ),
			'guard_xmlrpc_per_min'       => $clamp( 'guard_xmlrpc_per_min', 3, 1, 120 ),
			'guard_ajax_per_min'         => $clamp( 'guard_ajax_per_min', 60, 5, 3000 ),
			'guard_rest_per_min'         => $clamp( 'guard_rest_per_min', 60, 5, 3000 ),
			'guard_ban_after'            => $clamp( 'guard_ban_after', 3, 1, 20 ),
		);

		// Sem JavaScript, o rádio de nível chega sem atualizar os campos: nesse
		// caso (números intactos) aplicamos o preset escolhido no servidor.
		$posted_preset = isset( $in['guard_preset'] ) ? sanitize_key( $in['guard_preset'] ) : '';
		$presets       = Sentinel_Guard::presets();
		$numbers_now   = array();
		foreach ( array_keys( $numbers ) as $field ) {
			$numbers_now[ $field ] = (int) ( isset( $current[ $field ] ) ? $current[ $field ] : 0 );
		}

		if ( isset( $presets[ $posted_preset ] ) && $numbers === $numbers_now ) {
			$numbers = array_merge( $numbers, Sentinel_Guard::preset_values( $posted_preset ) );
		}

		$values = array_merge(
			$numbers,
			array(
				'guard_enabled'             => empty( $in['guard_enabled'] ) ? 0 : 1,
				'guard_ban_ttl'             => $ttl_seconds,
				'guard_trust_proxy'         => empty( $in['guard_trust_proxy'] ) ? 0 : 1,
				'guard_ips_allow'           => sanitize_textarea_field( isset( $in['guard_ips_allow'] ) ? $in['guard_ips_allow'] : '' ),
				'hygiene_heartbeat'         => empty( $in['hygiene_heartbeat'] ) ? 0 : 1,
				'hygiene_block_xmlrpc'      => empty( $in['hygiene_block_xmlrpc'] ) ? 0 : 1,
				'hygiene_block_enumeration' => empty( $in['hygiene_block_enumeration'] ) ? 0 : 1,
				'hygiene_block_scans'       => empty( $in['hygiene_block_scans'] ) ? 0 : 1,
			)
		);

		// Personalizado é consequência, não escolha: deriva dos números finais.
		$values['guard_preset'] = Sentinel_Guard::detect_preset( array_merge( $current, $values ) );

		Sentinel_Plugin::update_settings( $values );

		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'sentinel_msg' => 'guard' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/** Limpa transients expirados (ação segura: só apaga o que já venceu). */
	public static function handle_clean() {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sem permissão.', 'sentinel' ) );
		}
		check_admin_referer( 'sentinel_clean' );

		$result = Sentinel_Hygiene::clean_transients();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => self::PAGE,
					'sentinel_msg' => 'cleaned',
					'sentinel_n'   => (int) $result['deleted'],
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/** Desliga o guardião por 1 h (ou religa) sem sair do painel. */
	public static function handle_guard_off() {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sem permissão.', 'sentinel' ) );
		}
		check_admin_referer( 'sentinel_guard_off' );

		$do = isset( $_POST['sentinel_do'] ) ? sanitize_key( wp_unslash( $_POST['sentinel_do'] ) ) : '';
		if ( 'off' === $do ) {
			Sentinel_Guard::set_off( 60 );
			$msg = 'guardoff';
		} else {
			Sentinel_Guard::clear_off();
			$msg = 'guardon';
		}

		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'sentinel_msg' => $msg ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function render() {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sem permissão.', 'sentinel' ) );
		}

		$settings = Sentinel_Plugin::settings();
		$latest   = Sentinel_Store::latest();
		$rows     = Sentinel_Store::tail( 2000 );

		$cycles = array();
		$slow   = array();
		foreach ( $rows as $row ) {
			if ( isset( $row['http'] ) ) {
				$cycles[] = $row;
			} elseif ( isset( $row['slow'] ) ) {
				$slow[] = $row;
			}
		}
		$cycles = array_slice( $cycles, -288 );

		$level   = isset( $latest['verdict']['level'] ) ? $latest['verdict']['level'] : 'ok';
		$reasons = isset( $latest['verdict']['reasons'] ) ? $latest['verdict']['reasons'] : array( 'Sem dados ainda — clique em "Medir agora".' );
		$live    = sentinel_trailingslashit( home_url( '/' ) ) . $settings['live_file'];
		?>
		<div class="wrap sentinel">

			<h1 class="sentinel__title">
				Sentinel
				<span class="sentinel__pill sentinel__pill--<?php echo esc_attr( $level ); ?>">
					<?php echo esc_html( self::label( $level ) ); ?>
				</span>
			</h1>

			<p class="sentinel__sub">
				<?php
				printf(
					/* translators: 1: data/hora, 2: origem */
					esc_html__( 'Último ciclo: %1$s (%2$s). Sonda a cada 5 minutos; o histórico fica em wp-content/sentinel.', 'sentinel' ),
					esc_html( isset( $latest['ts'] ) ? get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $latest['ts'] ), 'd/m/Y H:i:s' ) : '—' ),
					esc_html( isset( $latest['source'] ) ? $latest['source'] : '—' )
				);
				if ( ! empty( $latest['http_stale'] ) ) {
					echo ' <strong>' . esc_html__( 'Medição interna: os tempos de HTTP são do último ciclo externo (CLI).', 'sentinel' ) . '</strong>';
				}
				?>
			</p>

			<?php
			// Mensagem de retorno: chave fixa → texto fixo (nada do usuário é ecoado).
			$smsg    = isset( $_GET['sentinel_msg'] ) ? sanitize_key( wp_unslash( $_GET['sentinel_msg'] ) ) : '';
			$notices = array(
				'probed'   => array( 'success', __( 'Medição executada agora.', 'sentinel' ) ),
				'saved'    => array( 'success', __( 'Configurações salvas.', 'sentinel' ) ),
				'token'    => array( 'success', __( 'Novo token gerado. Atualize o cron ou a URL que o utiliza.', 'sentinel' ) ),
				'skipped'  => array( 'warning', __( 'O último ciclo tem menos de 60 segundos — aguarde para medir de novo.', 'sentinel' ) ),
				'guard'    => array( 'success', __( 'Guardião: configurações salvas.', 'sentinel' ) ),
				'guardoff' => array( 'warning', __( 'Guardião desligado por 1 hora (as regras param de ser aplicadas).', 'sentinel' ) ),
				'guardon'  => array( 'success', __( 'Guardião religado.', 'sentinel' ) ),
				'cleaned'  => array(
					'success',
					sprintf(
						/* translators: %d: quantidade de transients removidos */
						__( 'Transients expirados removidos: %d.', 'sentinel' ),
						isset( $_GET['sentinel_n'] ) ? (int) $_GET['sentinel_n'] : 0
					),
				),
			);
			if ( isset( $notices[ $smsg ] ) ) :
				?>
				<div class="notice notice-<?php echo esc_attr( $notices[ $smsg ][0] ); ?> is-dismissible"><p>
					<?php echo esc_html( $notices[ $smsg ][1] ); ?>
				</p></div>
			<?php endif; ?>

			<?php if ( 'ok' !== $level ) : ?>
				<div class="notice notice-<?php echo 'bad' === $level ? 'error' : 'warning'; ?>">
					<p><strong><?php echo esc_html( self::label( $level ) ); ?>:</strong> <?php echo esc_html( Sentinel_Probe::redact_error( implode( ' · ', $reasons ) ) ); ?></p>
				</div>
			<?php endif; ?>

			<div class="sentinel__kpis">
				<?php
				$home  = isset( $latest['http']['home'] ) ? $latest['http']['home'] : array();
				$login = isset( $latest['http']['login'] ) ? $latest['http']['login'] : array();
				$db    = isset( $latest['db'] ) ? $latest['db'] : array();
				$php   = isset( $latest['php'] ) ? $latest['php'] : array();
				$wp    = isset( $latest['wp'] ) ? $latest['wp'] : array();
				$cache = isset( $latest['cache'] ) ? $latest['cache'] : array();

				self::kpi( isset( $home['ttfb'] ) ? number_format( (float) $home['ttfb'], 2, ',', '.' ) . ' s' : '—', 'TTFB home', isset( $home['code'] ) ? 'HTTP ' . $home['code'] : '' );
				self::kpi( isset( $login['ttfb'] ) ? number_format( (float) $login['ttfb'], 2, ',', '.' ) . ' s' : '—', 'TTFB login', isset( $login['code'] ) ? 'HTTP ' . $login['code'] : '' );
				self::kpi(
					isset( $db['threads'] ) ? $db['threads'] . ' / ' . $db['max_connections'] : '—',
					'MySQL threads',
					isset( $db['usage_pct'] ) && null !== $db['usage_pct'] ? $db['usage_pct'] . '% do limite' : ''
				);
				self::kpi(
					isset( $db['longest'] ) && $db['longest'] ? $db['longest'] . ' s' : '0 s',
					'Maior query',
					isset( $db['slow_list'] ) ? count( $db['slow_list'] ) . ' acima de 2 s' : ''
				);
				self::kpi(
					isset( $php['opcache']['hit_rate'] ) && null !== $php['opcache']['hit_rate'] ? $php['opcache']['hit_rate'] . '%' : '—',
					'OPcache hit',
					isset( $php['version'] ) ? 'PHP ' . $php['version'] : ''
				);
				self::kpi(
					! empty( $cache['plugin'] ) ? $cache['plugin'] : ( ! empty( $cache['advanced_cache'] ) ? 'ativo' : 'nenhum' ),
					'Cache de página',
					isset( $cache['pages'] ) && null !== $cache['pages'] ? $cache['pages'] . ' páginas em disco' : 'sem métrica'
				);
				?>
			</div>

			<div class="sentinel__cols">
				<div class="sentinel__card">
					<h2>TTFB da home — últimos ciclos</h2>
					<?php echo self::sparkline( $cycles ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					<p class="sentinel__legend">
						<span><i class="sentinel__sw" style="background:#06b6d4"></i> TTFB</span>
						<span><i class="sentinel__sw" style="background:#ef4444"></i> ciclo crítico</span>
						<span>limite de alerta: 3,0 s</span>
					</p>
				</div>

				<div class="sentinel__card">
					<h2>Agora</h2>
					<ul class="sentinel__facts">
						<li><span>Requisições HTTP ok</span><b><?php echo esc_html( self::ok_ratio( $cycles ) ); ?></b></li>
						<li><span>Queries &gt; 2 s</span><b><?php echo esc_html( isset( $db['slow_list'] ) ? count( $db['slow_list'] ) : 0 ); ?></b></li>
						<li><span>Processos MySQL</span><b><?php echo esc_html( isset( $db['processes'] ) ? $db['processes'] : '—' ); ?></b></li>
						<li><span>MySQL uptime</span><b><?php echo esc_html( self::uptime( isset( $db['uptime'] ) ? $db['uptime'] : 0 ) ); ?></b></li>
						<li><span>WP-Cron atrasado</span><b><?php echo esc_html( isset( $wp['cron']['overdue'] ) ? $wp['cron']['overdue'] : '—' ); ?></b></li>
						<li><span>Autoload de options</span><b><?php echo esc_html( isset( $wp['autoload'] ) ? size_format( (int) $wp['autoload'] ) : '—' ); ?></b></li>
						<li><span>Disco livre</span><b><?php echo esc_html( isset( $latest['host']['disk_free_mb'] ) ? size_format( $latest['host']['disk_free_mb'] * 1048576 ) : '—' ); ?></b></li>
					</ul>
				</div>
			</div>

			<div class="sentinel__card">
				<h2>Incidentes (histórico do mês)</h2>
				<?php echo self::incidents_table( $cycles ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			</div>

			<div class="sentinel__cols">
				<div class="sentinel__card">
					<h2>Página de emergência</h2>
					<p class="sentinel__sub">HTML estático regravado a cada ciclo. Abre mesmo com o WordPress ou o PHP fora do ar.</p>
					<p><a class="sentinel__live" href="<?php echo esc_url( $live ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $live ); ?></a></p>
					<p class="sentinel__sub">Não contém credenciais nem dados de usuário. Marque como favorito no navegador da equipe.</p>
				</div>

				<div class="sentinel__card">
					<h2>Agendamento</h2>
					<p class="sentinel__sub">O WP-Cron é disparado por visita — durante um incidente ele justamente não roda. Configure no cPanel:</p>
					<code class="sentinel__code">*/5 * * * * /usr/local/bin/php -q <?php echo esc_html( ABSPATH ); ?>wp-content/plugins/sentinel/bin/probe.php &gt;/dev/null 2>&amp;1</code>
					<p class="sentinel__sub">Se o binário for outro no servidor (ex.: <code>/opt/cpanel/ea-php82/root/usr/bin/php</code>), ajuste o caminho. Alternativa via HTTP — o token vai no <strong>cabeçalho</strong>, fora do log de acesso:</p>
					<code class="sentinel__code sentinel__code--small">curl -H "X-Sentinel-Token: &lt;TOKEN&gt;" <?php echo esc_html( rest_url( 'sentinel/v1/probe' ) ); ?></code>
					<p class="sentinel__sub">
						Token: <code class="sentinel__token" data-full="<?php echo esc_attr( $settings['token'] ); ?>"><?php echo esc_html( substr( $settings['token'], 0, 8 ) ); ?>…</code>
						<button type="button" class="button button-small" id="sentinel-toggle-token"><?php esc_html_e( 'mostrar', 'sentinel' ); ?></button>
					</p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sentinel__tokenform">
						<?php wp_nonce_field( 'sentinel_token' ); ?>
						<input type="hidden" name="action" value="sentinel_token">
						<button class="button button-small"><?php esc_html_e( 'Gerar novo token', 'sentinel' ); ?></button>
					</form>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'sentinel_now' ); ?>
						<input type="hidden" name="action" value="sentinel_now">
						<button class="button button-primary"><?php esc_html_e( 'Medir agora', 'sentinel' ); ?></button>
					</form>
				</div>
			</div>

			<?php if ( $slow ) : ?>
				<div class="sentinel__card">
					<h2>Requisições lentas capturadas (hook)</h2>
					<div class="sentinel__tablewrap">
					<table class="sentinel__table">
						<thead><tr><th>Quando</th><th>Tempo</th><th>Contexto</th><th>URI</th></tr></thead>
						<tbody>
						<?php foreach ( array_slice( array_reverse( $slow ), 0, 15 ) as $row ) : ?>
							<tr>
								<td><?php echo esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $row['ts'] ), 'd/m H:i' ) ); ?></td>
								<td><?php echo esc_html( number_format( (float) $row['slow']['elapsed'], 1, ',', '.' ) ); ?> s</td>
								<td><?php echo esc_html( $row['context'] ); ?></td>
								<td class="sentinel__mono">
									<?php
									// Linhas antigas podem ter query string com token:
									// exibe só o caminho, como no formato novo.
									echo esc_html( (string) parse_url( (string) $row['slow']['uri'], PHP_URL_PATH ) );
									?>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
					</div>
				</div>
			<?php endif; ?>

			<div class="sentinel__card" id="sentinel-guard">
				<h2>Guardião — contenção e higiene</h2>
				<p class="sentinel__sub">O guardião impede que robôs e ataques automáticos derrubem o site. Ele conta quantas vezes cada visitante pede as páginas mais caras e responde “espere um pouco” quando passa do limite. <strong>Visitantes normais não são afetados</strong> e quem está logado tem 5× mais folga.</p>

				<?php
				$off_until  = Sentinel_Guard::off_until();
				$gstats     = Sentinel_Guard::stats();
				$presets    = Sentinel_Guard::presets();
				$preset_now = Sentinel_Guard::detect_preset( $settings );

				$g_total = 0;
				$g_top   = array();
				foreach ( $gstats as $gclass => $counts ) {
					$g_total += (int) $counts['n'];
				}
				foreach ( array_slice( $gstats, 0, 2, true ) as $gclass => $counts ) {
					$g_top[] = number_format_i18n( (int) $counts['n'] ) . ' ' . self::guard_label( $gclass );
				}
				?>
				<div class="sentinel__guardbar">
					<?php if ( $off_until > time() ) : ?>
						<span class="sentinel__pill sentinel__pill--warn">desligado até <?php echo esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $off_until ), 'H:i' ) ); ?></span>
					<?php elseif ( empty( $settings['guard_enabled'] ) ) : ?>
						<span class="sentinel__pill sentinel__pill--warn">desativado</span>
					<?php else : ?>
						<span class="sentinel__pill sentinel__pill--ok">ativo</span>
					<?php endif; ?>
					<span class="sentinel__hint">
						<?php
						if ( $g_total > 0 ) {
							/* translators: %s: quantidade de requisições */
							echo esc_html( sprintf( __( '%s requisições barradas nas últimas 24 h', 'sentinel' ), number_format_i18n( $g_total ) ) );
							if ( $g_top ) {
								echo ' — ' . esc_html( implode( ', ', $g_top ) );
							}
						} else {
							esc_html_e( 'Nenhuma requisição barrada nas últimas 24 h.', 'sentinel' );
						}
						?>
					</span>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sentinel__tokenform">
						<?php wp_nonce_field( 'sentinel_guard_off' ); ?>
						<input type="hidden" name="action" value="sentinel_guard_off">
						<?php if ( $off_until > time() || empty( $settings['guard_enabled'] ) ) : ?>
							<input type="hidden" name="sentinel_do" value="on">
							<button class="button button-small"><?php esc_html_e( 'Religar agora', 'sentinel' ); ?></button>
						<?php else : ?>
							<input type="hidden" name="sentinel_do" value="off">
							<button class="button button-small"><?php esc_html_e( 'Desligar por 1 hora', 'sentinel' ); ?></button>
						<?php endif; ?>
					</form>
				</div>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sentinel__guardform" data-presets="<?php echo esc_attr( (string) wp_json_encode( Sentinel_Guard::presets() ) ); ?>">
					<?php wp_nonce_field( 'sentinel_guard' ); ?>
					<input type="hidden" name="action" value="sentinel_guard">

					<p class="sentinel__master">
						<label><input type="checkbox" name="sentinel[guard_enabled]" value="1" <?php checked( ! empty( $settings['guard_enabled'] ) ); ?>> <strong><?php esc_html_e( 'Guardião ativo', 'sentinel' ); ?></strong></label>
						<span class="sentinel__hint"><?php esc_html_e( 'Desmarcar para de limitar na hora, sem apagar histórico.', 'sentinel' ); ?></span>
					</p>

					<h3 class="sentinel__h3"><?php esc_html_e( 'Nível de proteção', 'sentinel' ); ?></h3>
					<p class="sentinel__sub"><?php esc_html_e( 'Escolha o mais parecido com o seu site. Dá para mudar depois.', 'sentinel' ); ?></p>

					<div class="sentinel__tiles">
						<?php foreach ( $presets as $pname => $p ) : ?>
							<label class="sentinel__tile<?php echo $preset_now === $pname ? ' is-selected' : ''; ?>" data-preset="<?php echo esc_attr( $pname ); ?>">
								<input type="radio" name="sentinel[guard_preset]" value="<?php echo esc_attr( $pname ); ?>" <?php checked( $preset_now, $pname ); ?>>
								<?php if ( 'equilibrado' === $pname ) : ?>
									<span class="sentinel__tag"><?php esc_html_e( 'recomendado', 'sentinel' ); ?></span>
								<?php endif; ?>
								<b><?php echo esc_html( $p['label'] ); ?></b>
								<span><?php echo esc_html( $p['desc'] ); ?></span>
							</label>
						<?php endforeach; ?>
						<label class="sentinel__tile<?php echo 'custom' === $preset_now ? ' is-selected' : ''; ?>" data-preset="custom">
							<input type="radio" name="sentinel[guard_preset]" value="custom" <?php checked( $preset_now, 'custom' ); ?>>
							<b><?php esc_html_e( 'Personalizado', 'sentinel' ); ?></b>
							<span><?php esc_html_e( 'Você ajustou os números abaixo. Eles continuam valendo.', 'sentinel' ); ?></span>
						</label>
					</div>

					<p class="sentinel__summary" id="sentinel-guard-summary">
						<?php
						printf(
							/* translators: 1: páginas por minuto, 2: buscas por minuto */
							esc_html__( 'Hoje: cada visitante pode abrir %1$s páginas e fazer %2$s buscas por minuto. Passando disso, recebe “espere” por até 1 minuto.', 'sentinel' ),
							'<b>' . esc_html( number_format_i18n( (int) $settings['guard_general_per_min'] ) ) . '</b>',
							'<b>' . esc_html( number_format_i18n( (int) $settings['guard_search_per_min'] ) ) . '</b>'
						);
						?>
					</p>

					<details class="sentinel__details">
						<summary><?php esc_html_e( 'Ajustes avançados (opcional)', 'sentinel' ); ?></summary>
						<div class="sentinel__details-body">
							<p class="sentinel__hint"><?php esc_html_e( 'Estes são os números por trás do nível escolhido. Mude só se souber o efeito.', 'sentinel' ); ?></p>

							<div class="sentinel__tablewrap">
								<table class="sentinel__table sentinel__table--guard">
									<thead><tr>
										<th><?php esc_html_e( 'O que é', 'sentinel' ); ?></th>
										<th><?php esc_html_e( 'Para que serve', 'sentinel' ); ?></th>
										<th><?php esc_html_e( 'Recomendado', 'sentinel' ); ?></th>
										<th><?php esc_html_e( 'Seu valor', 'sentinel' ); ?></th>
									</tr></thead>
									<tbody>
										<tr>
											<td><b><?php esc_html_e( 'Páginas por minuto', 'sentinel' ); ?></b></td>
											<td class="sentinel__hint"><?php esc_html_e( 'Quantas páginas uma pessoa pode abrir em 1 minuto. Lendo com calma, dá 1 a 3.', 'sentinel' ); ?></td>
											<td><span class="sentinel__rec">120</span></td>
											<td><input type="number" min="10" max="3000" class="small-text" data-k="general" name="sentinel[guard_general_per_min]" value="<?php echo esc_attr( $settings['guard_general_per_min'] ); ?>"> <button type="button" class="button-link sentinel__userec" data-rec="general"><?php esc_html_e( 'usar 120', 'sentinel' ); ?></button></td>
										</tr>
										<tr>
											<td><b><?php esc_html_e( 'Buscas por minuto', 'sentinel' ); ?></b><br><span class="sentinel__hint"><?php esc_html_e( 'a mais importante', 'sentinel' ); ?></span></td>
											<td class="sentinel__hint"><?php esc_html_e( 'A busca é a parte mais cara do site. Uma pessoa faz 1 ou 2 por minuto; um robô faz centenas.', 'sentinel' ); ?></td>
											<td><span class="sentinel__rec">20</span></td>
											<td><input type="number" min="2" max="600" class="small-text" data-k="search" name="sentinel[guard_search_per_min]" value="<?php echo esc_attr( $settings['guard_search_per_min'] ); ?>"> <button type="button" class="button-link sentinel__userec" data-rec="search"><?php esc_html_e( 'usar 20', 'sentinel' ); ?></button></td>
										</tr>
										<tr>
											<td><b><?php esc_html_e( 'Login por minuto', 'sentinel' ); ?></b></td>
											<td class="sentinel__hint"><?php esc_html_e( 'Tentativas de entrar no painel a partir do mesmo computador. Errar a senha 2–3 vezes é normal.', 'sentinel' ); ?></td>
											<td><span class="sentinel__rec">6</span></td>
											<td><input type="number" min="2" max="120" class="small-text" data-k="login" name="sentinel[guard_login_per_min]" value="<?php echo esc_attr( $settings['guard_login_per_min'] ); ?>"> <button type="button" class="button-link sentinel__userec" data-rec="login"><?php esc_html_e( 'usar 6', 'sentinel' ); ?></button></td>
										</tr>
										<tr>
											<td><b><?php esc_html_e( 'Login por conta (10 min)', 'sentinel' ); ?></b></td>
											<td class="sentinel__hint"><?php esc_html_e( 'Protege uma conta específica mesmo que o ataque venha de vários lugares ao mesmo tempo.', 'sentinel' ); ?></td>
											<td><span class="sentinel__rec">5</span></td>
											<td><input type="number" min="1" max="100" class="small-text" data-k="user" name="sentinel[guard_login_user_per_10min]" value="<?php echo esc_attr( $settings['guard_login_user_per_10min'] ); ?>"> <button type="button" class="button-link sentinel__userec" data-rec="user"><?php esc_html_e( 'usar 5', 'sentinel' ); ?></button></td>
										</tr>
										<tr>
											<td><b><?php esc_html_e( 'Painel e recursos', 'sentinel' ); ?></b></td>
											<td class="sentinel__hint"><?php esc_html_e( 'Pedidos do painel e de partes do site que se atualizam sozinhas (admin-ajax).', 'sentinel' ); ?></td>
											<td><span class="sentinel__rec">60</span></td>
											<td><input type="number" min="5" max="3000" class="small-text" data-k="ajax" name="sentinel[guard_ajax_per_min]" value="<?php echo esc_attr( $settings['guard_ajax_per_min'] ); ?>"> <button type="button" class="button-link sentinel__userec" data-rec="ajax"><?php esc_html_e( 'usar 60', 'sentinel' ); ?></button></td>
										</tr>
										<tr>
											<td><b><?php esc_html_e( 'API do WordPress', 'sentinel' ); ?></b></td>
											<td class="sentinel__hint"><?php esc_html_e( 'Usada pelo editor de blocos e por aplicativos conectados (REST).', 'sentinel' ); ?></td>
											<td><span class="sentinel__rec">60</span></td>
											<td><input type="number" min="5" max="3000" class="small-text" data-k="rest" name="sentinel[guard_rest_per_min]" value="<?php echo esc_attr( $settings['guard_rest_per_min'] ); ?>"> <button type="button" class="button-link sentinel__userec" data-rec="rest"><?php esc_html_e( 'usar 60', 'sentinel' ); ?></button></td>
										</tr>
										<tr>
											<td><b><?php esc_html_e( 'XML-RPC', 'sentinel' ); ?></b></td>
											<td class="sentinel__hint"><?php esc_html_e( 'Porta antiga do WordPress usada por ferramentas de ataque. A maioria dos sites não precisa.', 'sentinel' ); ?></td>
											<td><span class="sentinel__rec"><?php esc_html_e( 'desligado', 'sentinel' ); ?></span></td>
											<td><span class="sentinel__hint"><?php esc_html_e( 'controlado em Higiene, abaixo', 'sentinel' ); ?></span></td>
										</tr>
									</tbody>
								</table>
							</div>

							<h4 class="sentinel__h4"><?php esc_html_e( 'Bloqueio e exceções', 'sentinel' ); ?></h4>
							<p class="sentinel__hint"><?php esc_html_e( 'Depois de alguns minutos seguidos no limite, o endereço fica bloqueado. Se insistir, o tempo dobra (15 min → 30 min → 1 h…) até 6 h, e expira sozinho.', 'sentinel' ); ?></p>
							<p>
								<label><?php esc_html_e( 'Bloquear após', 'sentinel' ); ?>
									<input type="number" min="1" max="20" class="small-text" data-k="ban_after" name="sentinel[guard_ban_after]" value="<?php echo esc_attr( $settings['guard_ban_after'] ); ?>">
									<?php esc_html_e( 'minutos no limite, por', 'sentinel' ); ?>
								</label>
								<label>
									<input type="number" min="1" max="360" class="small-text" name="sentinel[guard_ban_ttl_min]" value="<?php echo esc_attr( max( 1, (int) round( (int) $settings['guard_ban_ttl'] / 60 ) ) ); ?>">
									<?php esc_html_e( 'minutos', 'sentinel' ); ?>
								</label>
							</p>
							<p>
								<label for="s-guard-allow"><?php esc_html_e( 'Endereços que nunca são bloqueados', 'sentinel' ); ?></label><br>
								<textarea id="s-guard-allow" class="regular-text" rows="2" name="sentinel[guard_ips_allow]" placeholder="ex.: 203.0.113.10, 198.51.100.0/24"><?php echo esc_textarea( $settings['guard_ips_allow'] ); ?></textarea>
							</p>
							<p class="sentinel__hint"><?php esc_html_e( 'Use para o IP do seu escritório ou de um serviço de monitoramento (descubra o seu em um site de “qual é meu IP”). Loopback, o próprio servidor e a sonda já são liberados.', 'sentinel' ); ?></p>
							<p>
								<label><input type="checkbox" name="sentinel[guard_trust_proxy]" value="1" <?php checked( ! empty( $settings['guard_trust_proxy'] ) ); ?>> <?php esc_html_e( 'Estou atrás de Cloudflare ou proxy', 'sentinel' ); ?></label>
							</p>
							<p class="sentinel__hint"><?php esc_html_e( 'Só marque nesse caso: sem proxy, alguém pode se passar por outro endereço.', 'sentinel' ); ?></p>
						</div>
					</details>

					<h3 class="sentinel__h3"><?php esc_html_e( 'Higiene do site', 'sentinel' ); ?></h3>
					<p class="sentinel__sub"><?php esc_html_e( 'Ajustes pequenos que reduzem trabalho do servidor e fecham portas usadas por atacantes.', 'sentinel' ); ?></p>

					<label class="sentinel__check">
						<input type="checkbox" name="sentinel[hygiene_heartbeat]" value="1" <?php checked( ! empty( $settings['hygiene_heartbeat'] ) ); ?>>
						<span><b><?php esc_html_e( 'Reduzir o “batimento” do painel', 'sentinel' ); ?></b><br>
						<span class="sentinel__hint"><?php esc_html_e( 'O painel pergunta ao servidor “tem novidade?” a cada 15 segundos. Passamos para 60 — o salvamento automático continua funcionando.', 'sentinel' ); ?></span></span>
					</label>

					<label class="sentinel__check">
						<input type="checkbox" name="sentinel[hygiene_block_enumeration]" value="1" <?php checked( ! empty( $settings['hygiene_block_enumeration'] ) ); ?>>
						<span><b><?php esc_html_e( 'Esconder a lista de usuários', 'sentinel' ); ?></b><br>
						<span class="sentinel__hint"><?php esc_html_e( 'Impede descobrir os nomes de usuário do site, que é o primeiro passo de um ataque de senha.', 'sentinel' ); ?></span></span>
					</label>

					<label class="sentinel__check">
						<input type="checkbox" name="sentinel[hygiene_block_scans]" value="1" <?php checked( ! empty( $settings['hygiene_block_scans'] ) ); ?>>
						<span><b><?php esc_html_e( 'Bloquear arquivos de backup e configuração', 'sentinel' ); ?></b><br>
						<span class="sentinel__hint"><?php esc_html_e( 'Responde “não existe” para .env, .git e backups do wp-config.', 'sentinel' ); ?></span></span>
					</label>

					<label class="sentinel__check">
						<input type="checkbox" name="sentinel[hygiene_block_xmlrpc]" value="1" <?php checked( ! empty( $settings['hygiene_block_xmlrpc'] ) ); ?>>
						<span><b><?php esc_html_e( 'Desligar XML-RPC', 'sentinel' ); ?></b><br>
						<span class="sentinel__hint"><?php esc_html_e( 'Porta antiga do WordPress usada por ferramentas de ataque. A maioria dos sites não precisa dela.', 'sentinel' ); ?></span></span>
					</label>

					<?php submit_button( __( 'Salvar guardião', 'sentinel' ) ); ?>
				</form>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="sentinel__tokenform sentinel__guardclean">
					<?php wp_nonce_field( 'sentinel_clean' ); ?>
					<input type="hidden" name="action" value="sentinel_clean">
					<button class="button button-small"><?php esc_html_e( 'Limpar dados temporários vencidos', 'sentinel' ); ?></button>
					<span class="sentinel__hint"><?php esc_html_e( 'Só apaga o que já venceu — não mexe em transient ativo.', 'sentinel' ); ?></span>
				</form>
			</div>

			<div class="sentinel__card">
				<h2><?php esc_html_e( 'Se algo der errado', 'sentinel' ); ?></h2>
				<p class="sentinel__sub"><?php esc_html_e( 'Se você for bloqueado por engano, espere 15 minutos ou use um destes caminhos:', 'sentinel' ); ?></p>
				<ul class="sentinel__list">
					<li><b><?php esc_html_e( 'Painel:', 'sentinel' ); ?></b> <?php esc_html_e( 'o botão “Desligar por 1 hora”, no cartão acima.', 'sentinel' ); ?></li>
					<li><b><?php esc_html_e( 'FTP:', 'sentinel' ); ?></b> <?php esc_html_e( 'crie o arquivo', 'sentinel' ); ?> <code>wp-content/sentinel/guard/off.json</code>.</li>
					<li><b>wp-config.php:</b> <code>define( 'SENTINEL_GUARD_OFF', true );</code></li>
				</ul>
			</div>

			<div class="sentinel__card">
				<h2>Configurações</h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( 'sentinel_save' ); ?>
					<input type="hidden" name="action" value="sentinel_save">
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="s-email"><?php esc_html_e( 'E-mail de alerta', 'sentinel' ); ?></label></th>
							<td><input id="s-email" type="email" class="regular-text" name="sentinel[alert_email]" value="<?php echo esc_attr( $settings['alert_email'] ); ?>"></td>
						</tr>
						<tr>
							<th scope="row"><label for="s-slow"><?php esc_html_e( 'Limite de requisição lenta (s)', 'sentinel' ); ?></label></th>
							<td><input id="s-slow" type="number" step="0.5" min="1" max="60" name="sentinel[slow_threshold]" value="<?php echo esc_attr( $settings['slow_threshold'] ); ?>"></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Capturar requisições lentas', 'sentinel' ); ?></th>
							<td><label><input type="checkbox" name="sentinel[slow_log]" value="1" <?php checked( ! empty( $settings['slow_log'] ) ); ?>> <?php esc_html_e( 'Registrar acima do limite (máx. 30/h)', 'sentinel' ); ?></label></td>
						</tr>
						<tr>
							<th scope="row"><label for="s-timeout"><?php esc_html_e( 'Timeout da sonda (s)', 'sentinel' ); ?></label></th>
							<td><input id="s-timeout" type="number" min="5" max="60" name="sentinel[http_timeout]" value="<?php echo esc_attr( $settings['http_timeout'] ); ?>"></td>
						</tr>
						<tr>
							<th scope="row"><label for="s-ret"><?php esc_html_e( 'Retenção (dias)', 'sentinel' ); ?></label></th>
							<td><input id="s-ret" type="number" min="7" max="365" name="sentinel[retention_days]" value="<?php echo esc_attr( $settings['retention_days'] ); ?>"></td>
						</tr>
					</table>
					<?php submit_button( __( 'Salvar', 'sentinel' ) ); ?>
				</form>
			</div>

			<p class="sentinel__credit">
				Sentinel <?php echo esc_html( SENTINEL_VERSION ); ?> ·
				© <?php echo esc_html( gmdate( 'Y' ) ); ?> TuringTec LTDA ·
				<?php esc_html_e( 'desenvolvimento: Thalisson André', 'sentinel' ); ?>
			</p>

		</div>
		<?php
	}

	/* --------------------------------------------------------------------
	 * Componentes
	 * ------------------------------------------------------------------ */

	/** Rótulo humano para as classes do guardião. */
	private static function guard_label( $class ) {
		$map = array(
			'general'         => __( 'Geral (páginas)', 'sentinel' ),
			'search'          => __( 'Busca (?s=)', 'sentinel' ),
			'login'           => __( 'Login (IP)', 'sentinel' ),
			'login_user'      => __( 'Login (conta)', 'sentinel' ),
			'xmlrpc'          => __( 'XML-RPC', 'sentinel' ),
			'xmlrpc_off'      => __( 'XML-RPC (desligado)', 'sentinel' ),
			'rest'            => __( 'REST API', 'sentinel' ),
			'ajax'            => __( 'admin-ajax', 'sentinel' ),
			'scan'            => __( 'Varredura de arquivos', 'sentinel' ),
			'enum_author'     => __( 'Enumeração (?author=)', 'sentinel' ),
			'enum_rest_users' => __( 'Enumeração (REST users)', 'sentinel' ),
			'banido'          => __( 'Banido (403)', 'sentinel' ),
		);
		return isset( $map[ $class ] ) ? $map[ $class ] : $class;
	}

	private static function label( $level ) {
		$map = array(
			'ok'   => __( 'Normal', 'sentinel' ),
			'warn' => __( 'Degradado', 'sentinel' ),
			'bad'  => __( 'Crítico', 'sentinel' ),
		);
		return isset( $map[ $level ] ) ? $map[ $level ] : $level;
	}

	private static function kpi( $value, $label, $foot = '' ) {
		echo '<div class="sentinel__kpi"><b>' . esc_html( $value ) . '</b><small>' . esc_html( $label ) . '</small>';
		if ( $foot ) {
			echo '<span>' . esc_html( $foot ) . '</span>';
		}
		echo '</div>';
	}

	private static function ok_ratio( $cycles ) {
		if ( ! $cycles ) {
			return '—';
		}
		$ok = 0;
		foreach ( $cycles as $row ) {
			$code = isset( $row['http']['home']['code'] ) ? (int) $row['http']['home']['code'] : 0;
			if ( $code && $code < 500 ) {
				$ok++;
			}
		}
		return sprintf( '%d/%d', $ok, count( $cycles ) );
	}

	private static function uptime( $seconds ) {
		$seconds = (int) $seconds;
		if ( ! $seconds ) {
			return '—';
		}
		$d = floor( $seconds / 86400 );
		$h = floor( ( $seconds % 86400 ) / 3600 );
		$m = floor( ( $seconds % 3600 ) / 60 );
		return ( $d ? $d . 'd ' : '' ) . $h . 'h ' . $m . 'm';
	}

	private static function sparkline( $cycles ) {
		if ( count( $cycles ) < 2 ) {
			return '<p class="sentinel__sub">Sem histórico suficiente. Clique em "Medir agora" e volte em alguns minutos.</p>';
		}

		$w     = 720;
		$h     = 130;
		$vals  = array();
		foreach ( $cycles as $row ) {
			$vals[] = isset( $row['http']['home']['ttfb'] ) ? (float) $row['http']['home']['ttfb'] : 0;
		}
		// A escala sempre inclui a linha de atenção (3 s): sem isso, num dia bom
		// a linha fica fora do gráfico e o painel perde a referência visual.
		$raw_max = max( max( $vals ), 0.1 );
		$max     = max( $raw_max, 3.6 );
		$step    = $w / max( 1, count( $vals ) - 1 );

		$pts  = array();
		$dots = '';
		foreach ( $vals as $i => $v ) {
			$x  = round( $i * $step, 1 );
			$y  = round( $h - ( $v / $max ) * ( $h - 14 ) - 5, 1 );
			$pts[] = $x . ',' . $y;
			$lvl = isset( $cycles[ $i ]['verdict']['level'] ) ? $cycles[ $i ]['verdict']['level'] : 'ok';
			if ( 'bad' === $lvl ) {
				$dots .= '<circle cx="' . $x . '" cy="' . $y . '" r="2.6" fill="#ef4444"><title>' . esc_attr( gmdate( 'd/m H:i', (int) $cycles[ $i ]['ts'] ) . ' · ' . $v . 's' ) . '</title></circle>';
			}
		}

		$limitY = round( $h - ( 3.0 / $max ) * ( $h - 14 ) - 5, 1 );
		$poly   = implode( ' ', $pts );

		return '<svg viewBox="0 0 ' . $w . ' ' . $h . '" preserveAspectRatio="none" class="sentinel__chart" role="img" aria-label="' . esc_attr( sprintf( 'Histórico de TTFB: máximo de %s segundos em %d ciclos', number_format( $raw_max, 1, ',', '.' ), count( $vals ) ) ) . '">'
			. '<line x1="0" y1="' . $limitY . '" x2="' . $w . '" y2="' . $limitY . '" stroke="#ef4444" stroke-opacity=".5" stroke-dasharray="5 5" stroke-width="1"/>'
			. '<polygon points="0,' . $h . ' ' . $poly . ' ' . $w . ',' . $h . '" fill="#06b6d433"/>'
			. '<polyline points="' . $poly . '" fill="none" stroke="#06b6d4" stroke-width="2" stroke-linejoin="round"/>'
			. $dots
			. '</svg>'
			. '<div class="sentinel__chart-caption sentinel__sub">'
			. esc_html( sprintf( 'máx. %s s · %d ciclos', number_format( $raw_max, 1, ',', '.' ), count( $vals ) ) )
			. ' · <span style="color:#ef4444">— — </span>'
			. esc_html__( 'limite de 3 s (atenção)', 'sentinel' )
			. '</div>';
	}

	private static function incidents_table( $cycles ) {
		$incidents = array();
		$open      = null;

		foreach ( $cycles as $row ) {
			$lvl = isset( $row['verdict']['level'] ) ? $row['verdict']['level'] : 'ok';
			if ( 'ok' === $lvl ) {
				if ( $open ) {
					$incidents[] = $open;
					$open = null;
				}
				continue;
			}
			$ttfb = isset( $row['http']['home']['ttfb'] ) ? (float) $row['http']['home']['ttfb'] : 0;

			if ( ! $open ) {
				$open = array(
					'start'   => (int) $row['ts'],
					'end'     => (int) $row['ts'],
					'level'   => $lvl,
					'max'     => $ttfb,
					'reasons' => isset( $row['verdict']['reasons'] ) ? $row['verdict']['reasons'] : array(),
					'count'   => 1,
				);
			} else {
				$open['end'] = (int) $row['ts'];
				$open['max'] = max( $open['max'], $ttfb );
				$open['count']++;
				if ( 'bad' === $lvl ) {
					$open['level'] = 'bad';
				}
			}
		}
		if ( $open ) {
			$incidents[] = $open;
		}

		if ( ! $incidents ) {
			return '<p class="sentinel__sub">Nenhum incidente registrado no período.</p>';
		}

		$html  = '<div class="sentinel__tablewrap"><table class="sentinel__table"><thead><tr><th>Início</th><th>Duração</th><th>Nível</th><th>TTFB máx.</th><th>Ciclos</th><th>Motivo</th></tr></thead><tbody>';
		foreach ( array_slice( array_reverse( $incidents ), 0, 12 ) as $inc ) {
			$duration = max( 0, $inc['end'] - $inc['start'] );
			$html    .= '<tr>'
				. '<td>' . esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i', $inc['start'] ), 'd/m H:i' ) ) . '</td>'
				. '<td>' . esc_html( $duration ? round( $duration / 60 ) . ' min' : '<1 min' ) . '</td>'
				. '<td><span class="sentinel__tag sentinel__tag--' . esc_attr( $inc['level'] ) . '">' . esc_html( self::label( $inc['level'] ) ) . '</span></td>'
				. '<td>' . esc_html( number_format( $inc['max'], 1, ',', '.' ) ) . ' s</td>'
				. '<td>' . esc_html( $inc['count'] ) . '</td>'
				. '<td>' . esc_html( Sentinel_Probe::redact_error( implode( ' · ', array_slice( $inc['reasons'], 0, 2 ) ) ) ) . '</td>'
				. '</tr>';
		}
		$html .= '</tbody></table></div>';
		return $html;
	}
}
