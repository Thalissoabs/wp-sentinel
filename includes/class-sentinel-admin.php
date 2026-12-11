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
				'probed'  => array( 'success', __( 'Medição executada agora.', 'sentinel' ) ),
				'saved'   => array( 'success', __( 'Configurações salvas.', 'sentinel' ) ),
				'token'   => array( 'success', __( 'Novo token gerado. Atualize o cron ou a URL que o utiliza.', 'sentinel' ) ),
				'skipped' => array( 'warning', __( 'O último ciclo tem menos de 60 segundos — aguarde para medir de novo.', 'sentinel' ) ),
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
