<?php
/**
 * Slow admin page profiler (3.7.0).
 *
 * Arms a one-shot, signed capture for the current administrator's next visit to
 * one admin address (for example wp-admin/edit.php?post_type=game). That single
 * request is then traced like a Deep Route profile: database time by plugin and
 * call site, outbound HTTP, time per WordPress and admin hook, and the slowest
 * callbacks. Nothing is replayed or changed; the cookie clears itself after use
 * or after ten minutes.
 *
 * @package Performance_Console
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

final class PFC_Page_Capture {

	const COOKIE = 'pfc_capture_page';
	const LIST   = 'pfc_page_captures';

	public static function init() {
		add_action( 'admin_post_pfc_page_capture', array( __CLASS__, 'post' ) );
	}

	/** Admin hooks timed during a page capture (in addition to the front-end set). */
	public static function admin_hooks() {
		return array(
			'admin_init', 'current_screen', 'admin_menu', 'admin_enqueue_scripts', 'admin_print_styles', 'admin_print_scripts',
			'admin_head', 'in_admin_header', 'admin_notices', 'all_admin_notices', 'network_admin_notices', 'admin_footer',
			'admin_print_footer_scripts', 'restrict_manage_posts', 'manage_posts_extra_tablenav', 'pre_get_posts', 'parse_query',
			'posts_clauses', 'posts_results', 'the_posts', 'admin_bar_menu', 'wp_before_admin_bar_render', 'load-edit.php', 'load-post.php',
			'load-upload.php', 'load-edit-tags.php', 'load-index.php', 'admin_action_edit',
		);
	}

	/** Same normalization as the MU bootstrap: lower-case path plus sorted query. */
	public static function request_key( $uri ) {
		$uri   = (string) $uri;
		$path  = strtolower( (string) strtok( $uri, '?' ) );
		$query = array();
		parse_str( (string) parse_url( $uri, PHP_URL_QUERY ), $query );
		unset( $query['pfc_page_capture'], $query['_wpnonce'] );
		ksort( $query );
		return md5( $path . '?' . http_build_query( $query ) );
	}

	/**
	 * Arm a capture for the given admin address.
	 *
	 * @return array|WP_Error
	 */
	public static function arm( $url ) {
		$url   = esc_url_raw( trim( (string) $url ) );
		$admin = wp_parse_url( admin_url() );
		$p     = wp_parse_url( $url );
		if ( ! $p || empty( $p['path'] ) || ( ! empty( $p['host'] ) && strtolower( $p['host'] ) !== strtolower( (string) ( $admin['host'] ?? '' ) ) ) || 0 !== strpos( $p['path'], (string) ( $admin['path'] ?? '/wp-admin/' ) ) ) {
			return new WP_Error( 'pfc_page_capture_url', 'Enter an address inside wp-admin on this site, such as ' . admin_url( 'edit.php?post_type=post' ) . '.' );
		}
		if ( preg_match( '#/(admin-ajax|admin-post|async-upload)\.php$#', $p['path'] ) ) {
			return new WP_Error( 'pfc_page_capture_url', 'Pick a page you open in the browser, not an AJAX or form endpoint.' );
		}
		$secret = (string) get_option( 'pfc_secret', '' );
		if ( '' === $secret ) {
			$secret = wp_generate_password( 64, true, true );
			update_option( 'pfc_secret', $secret, false );
		}
		$uri     = $p['path'] . ( empty( $p['query'] ) ? '' : '?' . $p['query'] );
		$expires = time() + 10 * MINUTE_IN_SECONDS;
		$id      = wp_generate_uuid4();
		$payload = get_current_user_id() . '|' . $expires . '|' . $id . '|' . self::request_key( $uri );
		$value   = $payload . '|' . hash_hmac( 'sha256', $payload, $secret );
		$options = array( 'expires' => $expires, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax' );
		if ( defined( 'COOKIE_DOMAIN' ) && COOKIE_DOMAIN ) { $options['domain'] = COOKIE_DOMAIN; }
		if ( headers_sent() || ! setcookie( self::COOKIE, $value, $options ) ) {
			return new WP_Error( 'pfc_page_capture_cookie', 'The capture cookie could not be set.' );
		}
		$list = (array) get_option( self::LIST, array() );
		array_unshift( $list, array( 'id' => $id, 'url' => $uri, 'at' => time(), 'user' => get_current_user_id() ) );
		update_option( self::LIST, array_slice( $list, 0, 10 ), false );
		return array( 'id' => $id, 'url' => home_url( $uri ) );
	}

	public static function post() {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Not allowed.', 403 ); }
		check_admin_referer( 'pfc_page_capture' );
		$armed = self::arm( wp_unslash( $_POST['page_url'] ?? '' ) );
		if ( is_wp_error( $armed ) ) {
			set_transient( 'pfc_page_capture_notice_' . get_current_user_id(), $armed->get_error_message(), 5 * MINUTE_IN_SECONDS );
			wp_safe_redirect( admin_url( 'options-general.php?page=pfc&view=profiling#admin-page-profiling' ) );
			exit;
		}
		// Go straight to the page: this visit is the one that is measured.
		wp_safe_redirect( $armed['url'] );
		exit;
	}

	/** The run recorded for a capture, if it happened. */
	public static function run_for( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . PFC_Utils::table( 'runs' ) . ' WHERE probe_id = %s ORDER BY id DESC LIMIT 1', (string) $id ) );
	}

	/** Compact findings of one captured run, for the screen and MCP. */
	public static function summary( $run ) {
		if ( ! $run ) { return null; }
		$p   = json_decode( (string) $run->payload, true );
		$p   = is_array( $p ) ? $p : array();
		$by  = array();
		foreach ( (array) ( $p['sql_callsites'] ?? array() ) as $row ) {
			$c = (string) ( $row['component'] ?? 'core:wordpress' );
			$by[ $c ] = ( $by[ $c ] ?? 0 ) + (float) ( $row['total_ms'] ?? 0 );
		}
		arsort( $by );
		$hooks = (array) ( $p['hook_ms'] ?? array() );
		arsort( $hooks );
		$calls = array_slice( (array) ( $p['callback_profile']['rows'] ?? array() ), 0, 12 );
		$sql   = array_slice( (array) ( $p['sql_callsites'] ?? array() ), 0, 10 );
		return array(
			'created_at' => (string) $run->created_at,
			'php_ms'     => (float) $run->php_ms,
			'db_ms'      => (float) $run->db_ms,
			'queries'    => (int) $run->query_count,
			'http_ms'    => (float) $run->http_ms,
			'http'       => array_slice( (array) ( $p['http'] ?? array() ), 0, 10 ),
			'db_by_component' => array_slice( array_map( static function ( $v ) { return round( $v, 1 ); }, $by ), 0, 10, true ),
			'hooks'      => array_slice( array_map( static function ( $v ) { return round( (float) $v, 1 ); }, $hooks ), 0, 12, true ),
			'callbacks'  => array_map( static function ( $r ) { return array( 'hook' => (string) ( $r['hook'] ?? '' ), 'callback' => (string) ( $r['callback'] ?? '' ), 'component' => (string) ( $r['component'] ?? '' ), 'self_ms' => (float) ( $r['self_ms'] ?? 0 ), 'calls' => (int) ( $r['calls'] ?? 0 ) ); }, $calls ),
			'sql'        => array_map( static function ( $r ) { $site = (array) ( $r['sites'][0] ?? array() ); return array( 'component' => (string) ( $r['component'] ?? '' ), 'count' => (int) ( $r['count'] ?? 0 ), 'total_ms' => (float) ( $r['total_ms'] ?? 0 ), 'where' => trim( (string) ( $site['callable'] ?? '' ) . ' ' . ( ! empty( $site['hook'] ) ? '(' . $site['hook'] . ')' : '' ) ) ); }, $sql ),
		);
	}

	public static function captures() {
		$out = array();
		foreach ( (array) get_option( self::LIST, array() ) as $c ) {
			$out[] = $c + array( 'result' => self::summary( self::run_for( $c['id'] ) ) );
		}
		return $out;
	}

	public static function render() {
		$notice = get_transient( 'pfc_page_capture_notice_' . get_current_user_id() );
		delete_transient( 'pfc_page_capture_notice_' . get_current_user_id() );
		$caps   = self::captures();
		?>
		<section class="pfc-panel" id="admin-page-profiling">
			<h2>Slow admin page</h2>
			<p>Measure one visit to a slow wp-admin page and see which plugin, hook, query or outbound request takes the time. Enter the address, press Profile, and the page opens: that visit is the one measured.</p>
			<?php if ( $notice ) : ?><div class="notice notice-error"><p><?php echo esc_html( (string) $notice ); ?></p></div><?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="pfc_page_capture"><?php wp_nonce_field( 'pfc_page_capture' ); ?>
				<input type="url" name="page_url" size="70" required value="<?php echo esc_attr( admin_url( 'edit.php?post_type=post' ) ); ?>">
				<button class="button button-primary">Profile this page</button>
			</form>
			<?php foreach ( array_slice( $caps, 0, 3 ) as $c ) : $r = $c['result']; ?>
				<h3><code><?php echo esc_html( $c['url'] ); ?></code> <small><?php echo esc_html( human_time_diff( (int) $c['at'] ) ); ?> ago</small></h3>
				<?php if ( ! $r ) : ?><p>Not measured yet: open the page within ten minutes of pressing Profile.</p><?php continue; endif; ?>
				<p><strong><?php echo esc_html( number_format_i18n( $r['php_ms'] / 1000, 1 ) ); ?> s</strong> in total · database <?php echo esc_html( number_format_i18n( $r['db_ms'] / 1000, 1 ) ); ?> s in <?php echo esc_html( number_format_i18n( $r['queries'] ) ); ?> queries · outbound HTTP <?php echo esc_html( number_format_i18n( $r['http_ms'] / 1000, 1 ) ); ?> s</p>
				<div class="pfc-grid" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:12px">
					<table class="widefat striped"><thead><tr><th>Database time by plugin</th><th>ms</th></tr></thead><tbody><?php foreach ( $r['db_by_component'] as $k => $v ) : ?><tr><td><?php echo esc_html( $k ); ?></td><td><?php echo esc_html( number_format_i18n( $v, 1 ) ); ?></td></tr><?php endforeach; ?></tbody></table>
					<table class="widefat striped"><thead><tr><th>Slowest hooks</th><th>ms</th></tr></thead><tbody><?php foreach ( $r['hooks'] as $k => $v ) : ?><tr><td><?php echo esc_html( $k ); ?></td><td><?php echo esc_html( number_format_i18n( $v, 1 ) ); ?></td></tr><?php endforeach; ?></tbody></table>
				</div>
				<?php if ( $r['callbacks'] ) : ?><table class="widefat striped"><thead><tr><th>Slowest callbacks</th><th>Hook</th><th>Plugin</th><th>ms (self)</th></tr></thead><tbody><?php foreach ( $r['callbacks'] as $cb ) : ?><tr><td><code><?php echo esc_html( $cb['callback'] ); ?></code></td><td><?php echo esc_html( $cb['hook'] ); ?></td><td><?php echo esc_html( $cb['component'] ); ?></td><td><?php echo esc_html( number_format_i18n( $cb['self_ms'], 1 ) ); ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?>
				<?php if ( $r['sql'] ) : ?><table class="widefat striped"><thead><tr><th>Slowest queries (by call site)</th><th>Plugin</th><th>Count</th><th>ms</th></tr></thead><tbody><?php foreach ( $r['sql'] as $q ) : ?><tr><td><code><?php echo esc_html( $q['where'] ); ?></code></td><td><?php echo esc_html( $q['component'] ); ?></td><td><?php echo esc_html( (string) $q['count'] ); ?></td><td><?php echo esc_html( number_format_i18n( $q['total_ms'], 1 ) ); ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?>
				<?php if ( $r['http'] ) : ?><table class="widefat striped"><thead><tr><th>Outbound requests</th><th>ms</th></tr></thead><tbody><?php foreach ( $r['http'] as $h ) : ?><tr><td><?php echo esc_html( ( (string) ( $h['component']['type'] ?? '' ) ) . ':' . ( (string) ( $h['component']['slug'] ?? '' ) ) . ' → ' . ( is_scalar( $h['target_group'] ?? null ) ? (string) $h['target_group'] : (string) ( $h['target_type'] ?? '' ) ) . ( ! empty( $h['failed'] ) ? ' (failed)' : '' ) ); ?></td><td><?php echo esc_html( number_format_i18n( (float) ( $h['ms'] ?? 0 ), 1 ) ); ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?>
			<?php endforeach; ?>
		</section>
		<?php
	}
}
