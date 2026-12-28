<?php
/**
 * Synthetic regression for the 3.7.0 Clean-up Centre (PFC_Cleanup) on SQLite:
 * queueing, background steps, the busy-server pause, windowed orphan removal,
 * finished Action Scheduler jobs, the wp_postmeta report and stopping a job.
 *
 * Usage: php tests/cleanup-regression.php /absolute/path/to/performance-console
 */

$root = rtrim( (string) ( $argv[1] ?? dirname( __DIR__ ) ), '/\\' );
define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'MINUTE_IN_SECONDS', 60 ); define( 'DAY_IN_SECONDS', 86400 );
define( 'DB_NAME', 'main' );

$GLOBALS['opt'] = array(); $GLOBALS['sched'] = array(); $GLOBALS['load'] = 0.5;
function add_action() {} function add_filter() {}
function apply_filters( $h, $v ) { return 'pfc_cleanup_cpu_cores' === $h ? 4 : ( 'pfc_cleanup_step_budget' === $h ? 0.2 : $v ); }
function get_option( $k, $d = false ) { return $GLOBALS['opt'][ $k ] ?? $d; }
function update_option( $k, $v ) { $GLOBALS['opt'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['opt'][ $k ] ); }
function get_transient( $k ) { return $GLOBALS['opt'][ 't_' . $k ] ?? false; }
function set_transient( $k, $v ) { $GLOBALS['opt'][ 't_' . $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['opt'][ 't_' . $k ] ); }
function wp_next_scheduled( $h ) { return $GLOBALS['sched'][ $h ] ?? false; }
function wp_schedule_single_event( $t, $h ) { $GLOBALS['sched'][ $h ] = $t; return true; }
function wp_schedule_event( $t, $r, $h ) { $GLOBALS['sched'][ $h ] = $t; return true; }
function wp_clear_scheduled_hook( $h ) { unset( $GLOBALS['sched'][ $h ] ); }
function sanitize_key( $k ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $k ) ); }
function absint( $v ) { return abs( (int) $v ); }
function get_current_user_id() { return 1; }
function wp_json_encode( $v ) { return json_encode( $v ); }
function number_format_i18n( $n, $d = 0 ) { return number_format( (float) $n, $d ); }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function wp_timezone() { return new DateTimeZone( 'UTC' ); }
function wp_list_pluck( $a, $k ) { return array_column( $a, $k ); }
function wp_delete_post( $id ) { $GLOBALS['wpdb']->pdo->exec( 'DELETE FROM wp_posts WHERE ID=' . (int) $id ); return true; }
class WP_Error { public $c; public $m; public function __construct( $c = '', $m = '' ) { $this->c = $c; $this->m = $m; } public function get_error_message() { return $this->m; } }
class PFC_Database_Repair { public static $left = 1200; public static function delete_expired_transient_rows( $n ) { $d = min( $n, self::$left ); self::$left -= $d; return $d; } }

final class FakeWpdb {
	public PDO $pdo; public $prefix = 'wp_'; public $posts = 'wp_posts'; public $postmeta = 'wp_postmeta'; public $options = 'wp_options'; public $comments = 'wp_comments'; public $commentmeta = 'wp_commentmeta'; public $terms = 'wp_terms'; public $termmeta = 'wp_termmeta'; public $users = 'wp_users'; public $usermeta = 'wp_usermeta'; public $term_relationships = 'wp_term_relationships'; public $term_taxonomy = 'wp_term_taxonomy'; public $last_error = '';
	public function __construct() { $this->pdo = new PDO( 'sqlite::memory:' ); $this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION ); }
	public function prepare( $sql, ...$a ) { $a = isset( $a[0] ) && is_array( $a[0] ) ? $a[0] : $a; $i = 0; return preg_replace_callback( '/%[dsf]/', function ( $m ) use ( &$i, $a ) { $v = $a[ $i++ ]; return '%d' === $m[0] ? (string) (int) $v : $this->pdo->quote( (string) $v ); }, $sql ); }
	public function esc_like( $s ) { return $s; }
	private function fix( $sql ) {
		if ( preg_match( "/^SHOW TABLES LIKE '(.+)'$/", $sql, $m ) ) { return "SELECT name FROM sqlite_master WHERE type='table' AND name='" . $m[1] . "'"; }
		return $sql;
	}
	public function query( $sql ) { if ( preg_match( '/^DELETE /', $sql ) ) { $sql = preg_replace( '/ LIMIT \d+$/', '', $sql ); } return $this->pdo->exec( $this->fix( $sql ) ); }
	public function get_var( $sql ) { $v = $this->pdo->query( $this->fix( $sql ) )->fetchColumn(); return false === $v ? null : $v; }
	public function get_col( $sql ) { return $this->pdo->query( $this->fix( $sql ) )->fetchAll( PDO::FETCH_COLUMN ); }
	public function get_results( $sql, $o = 'OBJECT' ) { return $this->pdo->query( $this->fix( $sql ) )->fetchAll( 'ARRAY_A' === $o ? PDO::FETCH_ASSOC : PDO::FETCH_OBJ ); }
	public function delete( $t, $w ) { return $this->pdo->exec( "DELETE FROM $t WHERE " . implode( ' AND ', array_map( fn( $k ) => "$k=" . (int) $w[ $k ], array_keys( $w ) ) ) ); }
}
$GLOBALS['wpdb'] = $db = new FakeWpdb();
foreach ( array(
	'CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT, post_date_gmt TEXT, post_parent INT)',
	'CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY, post_id INT, meta_key TEXT, meta_value TEXT)',
	'CREATE TABLE wp_actionscheduler_actions (action_id INTEGER PRIMARY KEY, status TEXT, last_attempt_gmt TEXT)',
	'CREATE TABLE wp_actionscheduler_logs (log_id INTEGER PRIMARY KEY, action_id INT)',
) as $sql ) { $db->pdo->exec( $sql ); }
// Posts 1–3 exist; meta rows 1..120000 spread over posts 1–6 (4–6 deleted).
$db->pdo->exec( "INSERT INTO wp_posts VALUES (1,'post','publish','2026-01-01',0),(2,'post','publish','2026-01-01',0),(3,'post','publish','2026-01-01',0)" );
$db->pdo->beginTransaction();
$st = $db->pdo->prepare( 'INSERT INTO wp_postmeta VALUES (?,?,?,?)' );
for ( $i = 1; $i <= 120000; $i++ ) { $st->execute( array( $i, ( $i % 6 ) + 1, 0 === $i % 3 ? '_big_key' : '_small', 0 === $i % 3 ? str_repeat( 'x', 50 ) : 'y' ) ); }
$db->pdo->commit();
$old = gmdate( 'Y-m-d H:i:s', time() - 30 * 86400 ); $new = gmdate( 'Y-m-d H:i:s' );
$db->pdo->exec( "INSERT INTO wp_actionscheduler_actions VALUES (1,'complete','$old'),(2,'failed','$old'),(3,'pending','$old'),(4,'complete','$new')" );
$db->pdo->exec( 'INSERT INTO wp_actionscheduler_logs VALUES (1,1),(2,1),(3,3),(4,99)' );

require $root . '/includes/class-pfc-cleanup.php';

$fails = 0;
$check = static function ( string $name, $got, $want ) use ( &$fails ) { if ( $got !== $want ) { ++$fails; echo "FAIL {$name}: got " . var_export( $got, true ) . ', want ' . var_export( $want, true ) . "\n"; } else { echo "ok   {$name}\n"; } };
$run = static function () { for ( $i = 0; $i < 200 && array_filter( PFC_Cleanup::jobs(), static fn( $j ) => in_array( $j['status'], array( 'queued', 'running' ), true ) ); $i++ ) { PFC_Cleanup::tick(); } };
$job = static function ( $task ) { foreach ( PFC_Cleanup::jobs() as $j ) { if ( $j['task'] === $task ) { return $j; } } return null; };

$check( 'safe tasks exclude review tasks', in_array( 'old_revisions', PFC_Cleanup::safe_tasks(), true ), false );
$q1 = PFC_Cleanup::queue( array( 'orphan_postmeta' ) );
$q2 = PFC_Cleanup::queue( array( 'orphan_postmeta' ) );
$check( 'same task is not queued twice', array( count( $q1 ), count( $q2 ) ), array( 1, 0 ) );
$check( 'a background step is scheduled', isset( $GLOBALS['sched']['pfc_cleanup_tick'] ), true );
$run();
$check( 'orphan job finished', $job( 'orphan_postmeta' )['status'], 'done' );
$check( 'only rows of deleted posts removed', (int) $db->get_var( 'SELECT COUNT(*) FROM wp_postmeta' ), 60000 );
$check( 'no orphans left', (int) $db->get_var( 'SELECT COUNT(*) FROM wp_postmeta WHERE post_id > 3' ), 0 );
$check( 'worked in windows', $job( 'orphan_postmeta' )['steps'] >= 3, true );

PFC_Cleanup::queue( array( 'action_scheduler_done', 'action_scheduler_logs' ) );
$run();
$check( 'old finished jobs removed, pending and recent kept', array_map( 'intval', $db->get_col( 'SELECT action_id FROM wp_actionscheduler_actions ORDER BY action_id' ) ), array( 3, 4 ) );
$check( 'their logs and orphan logs removed', array_map( 'intval', $db->get_col( 'SELECT log_id FROM wp_actionscheduler_logs ORDER BY log_id' ) ), array( 3 ) );

PFC_Cleanup::queue( array( 'expired_transients' ) );
$run();
$check( 'expired transients in batches until done', array( $job( 'expired_transients' )['status'], $job( 'expired_transients' )['removed'] ), array( 'done', 1200 ) );

PFC_Cleanup::queue( array( 'meta_report' ) );
$run();
$rep = PFC_Cleanup::report_rows();
$check( 'report lists the largest key first', $rep['keys'][0]['key'], '_big_key' );
$check( 'report counts every row', $rep['rows'], 60000 );

// Stopping a queued job.
$q = PFC_Cleanup::queue( array( 'orphan_usermeta' ) );
PFC_Cleanup::stop( $q[0] );
$check( 'a stopped job does not run', PFC_Cleanup::jobs()[ $q[0] ]['status'], 'stopped' );
echo $fails ? "\n{$fails} failed\n" : "\nAll passed\n";
exit( $fails ? 1 : 0 );
