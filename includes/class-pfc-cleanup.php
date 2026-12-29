<?php
/**
 * Clean-up Centre (3.7.0): removes data that slows a large WordPress site down,
 * in the background, in small steps, and never while the server is overloaded.
 *
 * Safe tasks only remove data nothing needs (expired caches, rows whose owner is
 * gone, finished background jobs). "Review" tasks remove data a person might want
 * (old revisions, the trash) and run only when chosen. "Backup" tasks (dropping a
 * leftover table, deleting a metadata key) first export what they remove to a
 * verified Performance Console backup, and stop if that fails.
 *
 * Every job is resumable: state lives in one small option, each step works for a
 * few seconds and reschedules itself through WP-Cron, and a "server busy" check
 * (load average against CPU cores) makes it wait instead of adding load.
 *
 * @package Performance_Console
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

final class PFC_Cleanup {

	const JOBS     = 'pfc_cleanup_jobs';
	const SETTINGS = 'pfc_cleanup_settings';
	const RESULTS  = 'pfc_cleanup_results';
	const REPORT   = 'pfc_meta_report';
	const TICK     = 'pfc_cleanup_tick';
	const DAILY    = 'pfc_cleanup_daily';
	const LOCK     = 'pfc_cleanup_lock';
	const WINDOW   = 50000;   // Primary-key window scanned per step on large tables.
	const BUDGET   = 8.0;     // Seconds of work per background step.

	public static function init() {
		add_action( self::TICK, array( __CLASS__, 'tick' ) );
		add_action( self::DAILY, array( __CLASS__, 'daily' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_action( 'admin_post_pfc_cleanup', array( __CLASS__, 'post' ) );
		add_action( 'init', array( __CLASS__, 'ensure_schedule' ), 40 );
	}

	// ------------------------------------------------------------------
	// Settings
	// ------------------------------------------------------------------

	public static function defaults() {
		return array(
			'daily'          => false, // Run every safe task once a day.
			'hour'           => 4,     // Local hour for the daily run (quiet time).
			'busy_factor'    => 1.5,   // Wait while load average > CPU cores × this.
			'keep_revisions' => 10,    // "Old revisions" keeps this many per post.
			'trash_days'     => 30,    // "Old trash" removes items trashed longer ago.
			'job_days'       => 7,     // Finished background jobs older than this are removed.
			'include_review' => false, // Daily run also does old revisions and old trash.
		);
	}

	public static function settings() {
		return array_merge( self::defaults(), (array) get_option( self::SETTINGS, array() ) );
	}

	public static function save_settings( array $in ) {
		$s = self::settings();
		$s['daily']          = ! empty( $in['daily'] );
		$s['include_review'] = ! empty( $in['include_review'] );
		$s['hour']           = max( 0, min( 23, (int) ( $in['hour'] ?? $s['hour'] ) ) );
		$s['busy_factor']    = max( 0.5, min( 4.0, (float) ( $in['busy_factor'] ?? $s['busy_factor'] ) ) );
		$s['keep_revisions'] = max( 1, min( 100, (int) ( $in['keep_revisions'] ?? $s['keep_revisions'] ) ) );
		$s['trash_days']     = max( 1, min( 365, (int) ( $in['trash_days'] ?? $s['trash_days'] ) ) );
		$s['job_days']       = max( 1, min( 90, (int) ( $in['job_days'] ?? $s['job_days'] ) ) );
		update_option( self::SETTINGS, $s, false );
		wp_clear_scheduled_hook( self::DAILY );
		self::ensure_schedule();
		return $s;
	}

	public static function ensure_schedule() {
		$s = self::settings();
		if ( ! $s['daily'] ) {
			if ( wp_next_scheduled( self::DAILY ) ) { wp_clear_scheduled_hook( self::DAILY ); }
			return;
		}
		if ( ! wp_next_scheduled( self::DAILY ) ) {
			$tz   = wp_timezone();
			$next = new DateTime( 'today ' . sprintf( '%02d:17', (int) $s['hour'] ), $tz );
			if ( $next->getTimestamp() <= time() ) { $next->modify( '+1 day' ); }
			wp_schedule_event( $next->getTimestamp(), 'daily', self::DAILY );
		}
	}

	// ------------------------------------------------------------------
	// Tasks
	// ------------------------------------------------------------------

	/** Every task: label, what it removes, safety (safe | review | backup). */
	public static function tasks() {
		$s = self::settings();
		return array(
			'expired_transients'       => array( 'Expired temporary data', 'Cached values whose expiry date has passed. WordPress stops removing these while an object cache such as Redis is active.', 'safe' ),
			'orphan_transient_timeouts'=> array( 'Leftover expiry dates', 'Expiry records of temporary data that no longer exists.', 'safe' ),
			'action_scheduler_done'    => array( 'Finished background jobs', 'Completed, cancelled and failed Action Scheduler jobs older than ' . (int) $s['job_days'] . ' days, and their log entries.', 'safe' ),
			'action_scheduler_logs'    => array( 'Leftover job logs', 'Log entries of background jobs that no longer exist.', 'safe' ),
			'orphan_postmeta'          => array( 'Post metadata without a post', 'Metadata rows whose post was deleted.', 'safe' ),
			'orphan_commentmeta'       => array( 'Comment metadata without a comment', 'Metadata rows whose comment was deleted.', 'safe' ),
			'orphan_termmeta'          => array( 'Term metadata without a term', 'Metadata rows whose category or tag was deleted.', 'safe' ),
			'orphan_usermeta'          => array( 'User metadata without a user', 'Metadata rows whose user was deleted.', 'safe' ),
			'orphan_relationships'     => array( 'Category links without a category', 'Links from posts to categories or tags that no longer exist.', 'safe' ),
			'stale_edit_locks'         => array( 'Old editing locks', 'The "someone is editing this post" markers older than a day.', 'safe' ),
			'auto_drafts'              => array( 'Abandoned auto-drafts', 'Empty drafts WordPress creates when an editor is opened, older than 7 days.', 'safe' ),
			'old_spam_comments'        => array( 'Old spam and trashed comments', 'Comments marked spam or trashed more than ' . (int) $s['trash_days'] . ' days ago.', 'safe' ),
			'oembed_cache'             => array( 'Embed caches', 'Stored copies of YouTube, X and other embeds. They are fetched again when a page is next viewed.', 'review' ),
			'old_revisions'            => array( 'Old revisions', 'Revisions beyond the newest ' . (int) $s['keep_revisions'] . ' of each post.', 'review' ),
			'old_trash'                => array( 'Old trash', 'Posts, pages and other content in the trash for more than ' . (int) $s['trash_days'] . ' days.', 'review' ),
		);
	}

	public static function safe_tasks( $include_review = false ) {
		$out = array();
		foreach ( self::tasks() as $id => $t ) {
			if ( 'safe' === $t[2] || ( $include_review && 'review' === $t[2] ) ) { $out[] = $id; }
		}
		return $out;
	}

	// ------------------------------------------------------------------
	// Jobs
	// ------------------------------------------------------------------

	public static function jobs() {
		return (array) get_option( self::JOBS, array() );
	}

	private static function save_jobs( array $jobs ) {
		update_option( self::JOBS, $jobs, false );
	}

	/**
	 * Queue one or more tasks. Extra arguments carry the target of backup tasks.
	 *
	 * @return array|WP_Error queued job IDs
	 */
	public static function queue( array $tasks, array $args = array() ) {
		$known = self::tasks();
		$jobs  = self::jobs();
		$ids   = array();
		foreach ( $tasks as $task ) {
			$task = sanitize_key( (string) $task );
			if ( ! isset( $known[ $task ] ) && ! in_array( $task, array( 'meta_report', 'drop_table', 'delete_meta_key' ), true ) ) {
				return new WP_Error( 'pfc_cleanup_task', 'Unknown clean-up task: ' . $task );
			}
			foreach ( $jobs as $job ) {
				if ( $job['task'] === $task && in_array( $job['status'], array( 'queued', 'running', 'waiting' ), true ) && ( $job['args'] ?? array() ) == $args ) {
					continue 2; // Already queued.
				}
			}
			$id          = substr( md5( $task . wp_json_encode( $args ) . microtime( true ) ), 0, 10 );
			$jobs[ $id ] = array( 'id' => $id, 'task' => $task, 'args' => $args, 'status' => 'queued', 'cursor' => 0, 'phase' => '', 'removed' => 0, 'steps' => 0, 'message' => '', 'queued_at' => time(), 'updated_at' => time(), 'user' => get_current_user_id() );
			$ids[]       = $id;
		}
		$jobs = self::trim_jobs( $jobs );
		self::save_jobs( $jobs );
		self::kick( 2 );
		return $ids;
	}

	/** Stop queued/running jobs (one, or all). */
	public static function stop( $id = '' ) {
		$jobs = self::jobs();
		foreach ( $jobs as $key => $job ) {
			if ( ( '' === $id || $key === $id ) && in_array( $job['status'], array( 'queued', 'running', 'waiting' ), true ) ) {
				$jobs[ $key ]['status']     = 'stopped';
				$jobs[ $key ]['updated_at'] = time();
			}
		}
		self::save_jobs( $jobs );
	}

	/** Keep the 30 most recent finished jobs. */
	private static function trim_jobs( array $jobs ) {
		$done = array_filter( $jobs, static function ( $j ) { return ! in_array( $j['status'], array( 'queued', 'running', 'waiting' ), true ); } );
		if ( count( $done ) > 30 ) {
			uasort( $done, static function ( $a, $b ) { return $a['updated_at'] <=> $b['updated_at']; } );
			foreach ( array_slice( array_keys( $done ), 0, count( $done ) - 30 ) as $old ) { unset( $jobs[ $old ] ); }
		}
		return $jobs;
	}

	private static function kick( $delay = 5 ) {
		if ( ! wp_next_scheduled( self::TICK ) ) {
			wp_schedule_single_event( time() + max( 1, (int) $delay ), self::TICK );
		}
	}

	/** Whether the server is too busy to take on clean-up work right now. */
	public static function server_busy() {
		if ( ! function_exists( 'sys_getloadavg' ) ) { return false; }
		$load  = @sys_getloadavg(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$cores = self::cores();
		if ( ! is_array( $load ) || ! $cores ) { return false; }
		return (float) $load[0] > $cores * (float) self::settings()['busy_factor'];
	}

	public static function load() {
		$load = function_exists( 'sys_getloadavg' ) ? @sys_getloadavg() : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return array( 'load' => is_array( $load ) ? round( (float) $load[0], 2 ) : null, 'cores' => self::cores(), 'limit' => self::cores() ? round( self::cores() * (float) self::settings()['busy_factor'], 1 ) : null );
	}

	private static function cores() {
		static $cores = null;
		if ( null !== $cores ) { return $cores; }
		$cores = 0;
		if ( is_readable( '/proc/cpuinfo' ) ) {
			$info  = (string) @file_get_contents( '/proc/cpuinfo' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents,WordPress.PHP.NoSilencedErrors.Discouraged
			$cores = preg_match_all( '/^processor\s*:/m', $info );
		}
		$cores = (int) apply_filters( 'pfc_cleanup_cpu_cores', $cores );
		return $cores;
	}

	/** One background step: works on the oldest unfinished job for up to BUDGET seconds. */
	public static function tick() {
		if ( get_transient( self::LOCK ) ) { return; }
		set_transient( self::LOCK, 1, 3 * MINUTE_IN_SECONDS );
		if ( class_exists( 'PFC_REST' ) ) { PFC_REST::load_diagnostics(); } // Repair and backup classes load on demand.
		$more = false;
		try {
			$jobs = self::jobs();
			uasort( $jobs, static function ( $a, $b ) { return $a['queued_at'] <=> $b['queued_at']; } );
			$id = '';
			foreach ( $jobs as $key => $job ) {
				if ( in_array( $job['status'], array( 'queued', 'running', 'waiting' ), true ) ) { $id = $key; break; }
			}
			if ( '' === $id ) { return; }
			if ( self::server_busy() ) {
				$jobs[ $id ]['status']     = 'waiting';
				$jobs[ $id ]['message']    = 'Waiting: the server is busy (load ' . self::load()['load'] . ', limit ' . self::load()['limit'] . ').';
				$jobs[ $id ]['updated_at'] = time();
				self::save_jobs( $jobs );
				wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::TICK );
				return;
			}
			$job           = $jobs[ $id ];
			$job['status'] = 'running';
			$started       = microtime( true );
			$budget        = (float) apply_filters( 'pfc_cleanup_step_budget', self::BUDGET );
			do {
				$result = self::step( $job );
				if ( is_wp_error( $result ) ) {
					$job['status']  = 'failed';
					$job['message'] = $result->get_error_message();
					break;
				}
				$job['removed'] += (int) ( $result['removed'] ?? 0 );
				++$job['steps'];
				if ( ! empty( $result['message'] ) ) { $job['message'] = (string) $result['message']; }
				if ( ! empty( $result['done'] ) ) {
					$job['status'] = 'done';
					self::remember_result( $job );
					break;
				}
			} while ( microtime( true ) - $started < $budget );
			$job['updated_at'] = time();
			// Re-read: the person may have stopped it while this step ran.
			$latest = self::jobs();
			if ( isset( $latest[ $id ] ) && 'stopped' === $latest[ $id ]['status'] ) { $job['status'] = 'stopped'; }
			$latest[ $id ] = $job;
			self::save_jobs( self::trim_jobs( $latest ) );
			foreach ( $latest as $j ) {
				if ( in_array( $j['status'], array( 'queued', 'running', 'waiting' ), true ) ) { $more = true; break; }
			}
		} finally {
			delete_transient( self::LOCK );
		}
		if ( $more ) {
			wp_schedule_single_event( time() + 3, self::TICK );
		}
	}

	/** Run every queued job to the end in this process (WP-CLI). */
	public static function drain( $echo = null ) {
		$guard = 0;
		do {
			delete_transient( self::LOCK );
			self::tick();
			$active = array_filter( self::jobs(), static function ( $j ) { return in_array( $j['status'], array( 'queued', 'running' ), true ); } );
			if ( $echo ) { foreach ( $active as $j ) { call_user_func( $echo, $j ); } }
			if ( array_filter( self::jobs(), static function ( $j ) { return 'waiting' === $j['status']; } ) ) { sleep( 30 ); }
		} while ( ( $active || array_filter( self::jobs(), static function ( $j ) { return 'waiting' === $j['status']; } ) ) && ++$guard < 100000 );
	}

	private static function remember_result( array $job ) {
		$results                 = (array) get_option( self::RESULTS, array() );
		$results[ $job['task'] ] = array( 'removed' => (int) $job['removed'], 'at' => time(), 'message' => (string) $job['message'] );
		update_option( self::RESULTS, $results, false );
	}

	public static function daily() {
		$s = self::settings();
		self::queue( self::safe_tasks( (bool) $s['include_review'] ) );
	}

	// ------------------------------------------------------------------
	// Steps
	// ------------------------------------------------------------------

	/**
	 * One small unit of work for a job. Updates $job['cursor'] / $job['phase'].
	 *
	 * @return array|WP_Error {removed:int, done:bool, message?:string}
	 */
	private static function step( array &$job ) {
		global $wpdb;
		$s = self::settings();
		switch ( $job['task'] ) {
			case 'expired_transients':
				$n = (int) PFC_Database_Repair::delete_expired_transient_rows( 500 );
				return array( 'removed' => $n, 'done' => $n < 500 );

			case 'orphan_transient_timeouts':
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$ids = $wpdb->get_col( "SELECT t.option_id FROM {$wpdb->options} t LEFT JOIN {$wpdb->options} v ON v.option_name = CONCAT('_transient_', SUBSTRING(t.option_name, 20)) WHERE t.option_name LIKE '\\_transient\\_timeout\\_%' AND v.option_id IS NULL LIMIT 500" );
				$n   = self::delete_ids( $wpdb->options, 'option_id', $ids );
				return array( 'removed' => $n, 'done' => count( $ids ) < 500 );

			case 'action_scheduler_done':
				$actions = $wpdb->prefix . 'actionscheduler_actions';
				$logs    = $wpdb->prefix . 'actionscheduler_logs';
				if ( ! self::table_exists( $actions ) ) { return array( 'removed' => 0, 'done' => true, 'message' => 'Action Scheduler is not installed.' ); }
				$cutoff = gmdate( 'Y-m-d H:i:s', time() - (int) $s['job_days'] * DAY_IN_SECONDS );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$ids = array_map( 'absint', (array) $wpdb->get_col( $wpdb->prepare( "SELECT action_id FROM {$actions} WHERE status IN ('complete','canceled','failed') AND last_attempt_gmt < %s LIMIT 1000", $cutoff ) ) );
				if ( $ids && self::table_exists( $logs ) ) {
					$wpdb->query( "DELETE FROM {$logs} WHERE action_id IN (" . implode( ',', $ids ) . ')' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				}
				$n = self::delete_ids( $actions, 'action_id', $ids );
				return array( 'removed' => $n, 'done' => count( $ids ) < 1000 );

			case 'action_scheduler_logs':
				$actions = $wpdb->prefix . 'actionscheduler_actions';
				$logs    = $wpdb->prefix . 'actionscheduler_logs';
				if ( ! self::table_exists( $logs ) ) { return array( 'removed' => 0, 'done' => true ); }
				return self::window_orphans( $job, $logs, 'log_id', "SELECT l.log_id FROM {$logs} l LEFT JOIN {$actions} a ON a.action_id = l.action_id WHERE l.log_id > %d AND l.log_id <= %d AND a.action_id IS NULL" );

			case 'orphan_postmeta':
				return self::window_orphans( $job, $wpdb->postmeta, 'meta_id', "SELECT m.meta_id FROM {$wpdb->postmeta} m LEFT JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_id > %d AND m.meta_id <= %d AND p.ID IS NULL" );
			case 'orphan_commentmeta':
				return self::window_orphans( $job, $wpdb->commentmeta, 'meta_id', "SELECT m.meta_id FROM {$wpdb->commentmeta} m LEFT JOIN {$wpdb->comments} c ON c.comment_ID = m.comment_id WHERE m.meta_id > %d AND m.meta_id <= %d AND c.comment_ID IS NULL" );
			case 'orphan_termmeta':
				return self::window_orphans( $job, $wpdb->termmeta, 'meta_id', "SELECT m.meta_id FROM {$wpdb->termmeta} m LEFT JOIN {$wpdb->terms} t ON t.term_id = m.term_id WHERE m.meta_id > %d AND m.meta_id <= %d AND t.term_id IS NULL" );
			case 'orphan_usermeta':
				return self::window_orphans( $job, $wpdb->usermeta, 'umeta_id', "SELECT m.umeta_id FROM {$wpdb->usermeta} m LEFT JOIN {$wpdb->users} u ON u.ID = m.user_id WHERE m.umeta_id > %d AND m.umeta_id <= %d AND u.ID IS NULL" );

			case 'orphan_relationships':
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$rows = (array) $wpdb->get_results( "SELECT r.object_id, r.term_taxonomy_id FROM {$wpdb->term_relationships} r LEFT JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = r.term_taxonomy_id WHERE tt.term_taxonomy_id IS NULL LIMIT 1000", ARRAY_A );
				$n    = 0;
				foreach ( $rows as $r ) {
					$n += (int) $wpdb->delete( $wpdb->term_relationships, array( 'object_id' => (int) $r['object_id'], 'term_taxonomy_id' => (int) $r['term_taxonomy_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				}
				return array( 'removed' => $n, 'done' => count( $rows ) < 1000 );

			case 'stale_edit_locks':
				$cutoff = time() - DAY_IN_SECONDS;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$n = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = '_edit_lock' AND CAST(SUBSTRING_INDEX(meta_value, ':', 1) AS UNSIGNED) < %d LIMIT 5000", $cutoff ) );
				return array( 'removed' => $n, 'done' => $n < 5000 );

			case 'auto_drafts':
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$ids = array_map( 'absint', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'auto-draft' AND post_date_gmt < %s LIMIT 100", gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ) ) ) );
				foreach ( $ids as $id ) { wp_delete_post( $id, true ); }
				return array( 'removed' => count( $ids ), 'done' => count( $ids ) < 100 );

			case 'old_spam_comments':
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$ids = array_map( 'absint', (array) $wpdb->get_col( $wpdb->prepare( "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_approved IN ('spam','trash') AND comment_date_gmt < %s LIMIT 200", gmdate( 'Y-m-d H:i:s', time() - (int) $s['trash_days'] * DAY_IN_SECONDS ) ) ) );
				foreach ( $ids as $id ) { wp_delete_comment( $id, true ); }
				return array( 'removed' => count( $ids ), 'done' => count( $ids ) < 200 );

			case 'oembed_cache':
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$n = (int) $wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_oembed\\_%' LIMIT 5000" );
				if ( $n < 5000 ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$ids = array_map( 'absint', (array) $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'oembed_cache' LIMIT 200" ) );
					foreach ( $ids as $id ) { wp_delete_post( $id, true ); }
					return array( 'removed' => $n + count( $ids ), 'done' => count( $ids ) < 200 );
				}
				return array( 'removed' => $n, 'done' => false );

			case 'old_revisions':
				$keep = (int) $s['keep_revisions'];
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$parents = (array) $wpdb->get_col( $wpdb->prepare( "SELECT post_parent FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_parent > %d GROUP BY post_parent HAVING COUNT(*) > %d ORDER BY post_parent LIMIT 25", (int) $job['cursor'], $keep ) );
				$n       = 0;
				foreach ( $parents as $parent ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$old = array_map( 'absint', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'revision' AND post_parent = %d ORDER BY post_date_gmt DESC, ID DESC LIMIT 100000 OFFSET %d", (int) $parent, $keep ) ) );
					foreach ( $old as $rev ) { $n += wp_delete_post_revision( $rev ) ? 1 : 0; }
					$job['cursor'] = (int) $parent;
				}
				return array( 'removed' => $n, 'done' => count( $parents ) < 25 );

			case 'old_trash':
				$cutoff = time() - (int) $s['trash_days'] * DAY_IN_SECONDS;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$ids = array_map( 'absint', (array) $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wp_trash_meta_time' WHERE p.post_status = 'trash' AND CAST(m.meta_value AS UNSIGNED) < %d LIMIT 50", $cutoff ) ) );
				foreach ( $ids as $id ) { wp_delete_post( $id, true ); }
				return array( 'removed' => count( $ids ), 'done' => count( $ids ) < 50 );

			case 'meta_report':
				return self::report_step( $job );

			case 'drop_table':
				return self::drop_table_step( $job );

			case 'delete_meta_key':
				return self::delete_key_step( $job );
		}
		return new WP_Error( 'pfc_cleanup_task', 'Unknown clean-up task.' );
	}

	/**
	 * Delete orphans from a big table by primary-key windows: each step scans a
	 * fixed range of IDs, so the cost never grows with the table.
	 */
	private static function window_orphans( array &$job, $table, $pk, $sql ) {
		global $wpdb;
		if ( empty( $job['phase'] ) ) {
			$job['phase'] = 'scan';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$job['max'] = (int) $wpdb->get_var( "SELECT MAX({$pk}) FROM {$table}" );
		}
		$from = (int) $job['cursor'];
		$to   = $from + self::WINDOW;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared
		$ids           = array_map( 'absint', (array) $wpdb->get_col( $wpdb->prepare( $sql, $from, $to ) ) );
		$n             = self::delete_ids( $table, $pk, $ids );
		$job['cursor'] = $to;
		$max           = max( 1, (int) ( $job['max'] ?? 0 ) );
		return array( 'removed' => $n, 'done' => $to >= $max, 'message' => sprintf( 'Checked %s%% of %s.', number_format_i18n( min( 100, 100 * $to / $max ), 0 ), $table ) );
	}

	private static function delete_ids( $table, $pk, array $ids ) {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
		$n   = 0;
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$n += (int) $wpdb->query( "DELETE FROM {$table} WHERE {$pk} IN (" . implode( ',', $chunk ) . ')' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return $n;
	}

	private static function table_exists( $table ) {
		global $wpdb;
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	// ------------------------------------------------------------------
	// What fills wp_postmeta: a read-only report, built in windows
	// ------------------------------------------------------------------

	private static function report_step( array &$job ) {
		global $wpdb;
		$report = (array) get_option( self::REPORT, array() );
		if ( empty( $job['phase'] ) ) {
			$job['phase'] = 'scan';
			$job['max']   = (int) $wpdb->get_var( "SELECT MAX(meta_id) FROM {$wpdb->postmeta}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$report       = array( 'started' => time(), 'finished' => 0, 'keys' => array(), 'rows' => 0, 'bytes' => 0, 'max_id' => $job['max'] );
		}
		$from = (int) $job['cursor'];
		$to   = $from + 200000;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, COUNT(*) n, SUM(LENGTH(meta_value)) b FROM {$wpdb->postmeta} WHERE meta_id > %d AND meta_id <= %d GROUP BY meta_key", $from, $to ), ARRAY_A );
		foreach ( $rows as $r ) {
			$k = (string) $r['meta_key'];
			if ( ! isset( $report['keys'][ $k ] ) ) { $report['keys'][ $k ] = array( 0, 0, 0 ); }
			$report['keys'][ $k ][0] += (int) $r['n'];
			$report['keys'][ $k ][1] += (int) $r['b'];
			// Rows in the newest tenth of IDs: what is being added now.
			if ( $from >= 0.9 * max( 1, (int) $job['max'] ) ) { $report['keys'][ $k ][2] += (int) $r['n']; }
			$report['rows']  += (int) $r['n'];
			$report['bytes'] += (int) $r['b'];
		}
		if ( count( $report['keys'] ) > 5000 ) {
			uasort( $report['keys'], static function ( $a, $b ) { return $b[1] <=> $a[1]; } );
			$report['keys'] = array_slice( $report['keys'], 0, 3000, true );
		}
		$job['cursor'] = $to;
		$done          = $to >= max( 1, (int) $job['max'] );
		if ( $done ) {
			uasort( $report['keys'], static function ( $a, $b ) { return $b[1] <=> $a[1]; } );
			$report['keys']     = array_slice( $report['keys'], 0, 300, true );
			$report['finished'] = time();
		}
		update_option( self::REPORT, $report, false );
		return array( 'removed' => 0, 'done' => $done, 'message' => sprintf( 'Read %s%% of wp_postmeta.', number_format_i18n( min( 100, 100 * $to / max( 1, (int) $job['max'] ) ), 0 ) ) );
	}

	/** Report rows with owner and whether that owner is active. */
	public static function report_rows( $limit = 60 ) {
		$report = (array) get_option( self::REPORT, array() );
		$out    = array();
		foreach ( array_slice( (array) ( $report['keys'] ?? array() ), 0, $limit, true ) as $key => $v ) {
			$owner = class_exists( 'PFC_Growth' ) ? PFC_Growth::owner( (string) $key ) : array( 'label' => '', 'active' => null );
			$label = (string) ( $owner['label'] ?? '' );
			if ( '' === $label ) { $label = self::guess_owner( (string) $key ); }
			$out[] = array( 'key' => (string) $key, 'rows' => (int) $v[0], 'bytes' => (int) $v[1], 'recent_rows' => (int) $v[2], 'owner' => $label, 'owner_active' => $owner['active'] ?? null );
		}
		return array( 'started' => (int) ( $report['started'] ?? 0 ), 'finished' => (int) ( $report['finished'] ?? 0 ), 'rows' => (int) ( $report['rows'] ?? 0 ), 'bytes' => (int) ( $report['bytes'] ?? 0 ), 'keys' => $out );
	}

	private static function guess_owner( $key ) {
		$map = array(
			'_wp_attachment_metadata' => 'WordPress (image sizes)', '_wp_attached_file' => 'WordPress', '_wp_' => 'WordPress', '_edit_' => 'WordPress', '_oembed_' => 'WordPress (embed cache)', '_thumbnail_id' => 'WordPress',
			'_cgm_image_renamer_' => 'CGM Image Renamer', '_cgm_nexus' => 'CGM Nexus', '_cgm_metadata' => 'CGM Nexus (imports)', '_cgm_game_linker' => 'CGM Nexus', '_cgm_catalog' => 'CGM Nexus', '_cgm_' => 'CGM plugins', 'cgm_' => 'CGM plugins',
			'_keystone' => 'Keystone SEO', 'keystone' => 'Keystone SEO', '_bricks' => 'Bricks', '_elementor' => 'Elementor', 'rank_math' => 'Rank Math', '_yoast' => 'Yoast SEO', '_aioseo' => 'All in One SEO', 'surerank' => 'SureRank', '_surerank' => 'SureRank', '_wpcode' => 'WPCode', '_typesense' => 'Typesense', 'cm_typesense' => 'Typesense', '_aawp' => 'AAWP', '_ad_commander' => 'Ad Commander',
		);
		foreach ( $map as $prefix => $label ) {
			if ( 0 === strpos( $key, $prefix ) ) { return $label; }
		}
		return '';
	}

	// ------------------------------------------------------------------
	// Backup tasks: export first, verify, then remove
	// ------------------------------------------------------------------

	/** Tables of plugins that are not active (from the growth check), largest first. */
	public static function leftover_tables() {
		global $wpdb;
		$out   = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT TABLE_NAME t, DATA_LENGTH + INDEX_LENGTH s, TABLE_ROWS r FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME LIKE %s ORDER BY s DESC', DB_NAME, $wpdb->esc_like( $wpdb->prefix ) . '%' ), ARRAY_A );
		$core  = array_map( static function ( $t ) use ( $wpdb ) { return $wpdb->prefix . $t; }, array( 'posts', 'postmeta', 'options', 'users', 'usermeta', 'terms', 'termmeta', 'term_taxonomy', 'term_relationships', 'comments', 'commentmeta', 'links' ) );
		foreach ( $rows as $r ) {
			$name = (string) $r['t'];
			if ( in_array( $name, $core, true ) || false !== strpos( $name, 'pfc_' ) ) { continue; }
			$owner = class_exists( 'PFC_Growth' ) ? PFC_Growth::owner( $name, true ) : array( 'label' => '', 'active' => null );
			if ( false === ( $owner['active'] ?? null ) ) {
				$out[] = array( 'table' => $name, 'bytes' => (int) $r['s'], 'rows' => (int) $r['r'], 'owner' => (string) $owner['label'] );
			}
		}
		return $out;
	}

	/** Phases: backup (export just this table) → verify → drop. */
	private static function drop_table_step( array &$job ) {
		global $wpdb;
		$table = (string) ( $job['args']['table'] ?? '' );
		$valid = wp_list_pluck( self::leftover_tables(), 'table' );
		if ( ! in_array( $table, $valid, true ) && empty( $job['args']['backup_id'] ) ) {
			return new WP_Error( 'pfc_drop_table', 'Only tables of inactive plugins can be removed here.' );
		}
		if ( empty( $job['args']['backup_id'] ) ) {
			$backup = PFC_Database_Backup::create( 'table', $table );
			if ( is_wp_error( $backup ) ) { return $backup; }
			$job['args']['backup_id'] = (int) $backup['id'];
			return array( 'removed' => 0, 'done' => false, 'message' => 'Exporting ' . $table . ' to a private backup first.' );
		}
		$id     = (int) $job['args']['backup_id'];
		$backup = PFC_Database_Backup::get( $id );
		if ( is_wp_error( $backup ) ) { return $backup; }
		if ( 'running' === $backup['status'] ) {
			$backup = PFC_Database_Backup::step( $id );
			if ( is_wp_error( $backup ) ) { return $backup; }
			return array( 'removed' => 0, 'done' => false, 'message' => 'Exporting ' . $table . ': ' . number_format_i18n( (int) $backup['row_count'] ) . ' rows so far.' );
		}
		if ( 'ready_verify' === $backup['status'] ) {
			$verified = PFC_Database_Backup::verify( $id );
			if ( is_wp_error( $verified ) ) { return $verified; }
			return array( 'removed' => 0, 'done' => false, 'message' => 'Backup verified. Removing ' . $table . '.' );
		}
		if ( 'verified' !== $backup['status'] || ! PFC_Database_Backup::is_verified_recent( $id, PFC_Database_Backup::VERIFIED_MAX_AGE, true, true ) ) {
			return new WP_Error( 'pfc_drop_table_backup', 'The backup of ' . $table . ' could not be verified, so the table was kept.' );
		}
		$rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE `{$table}`" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange
		if ( self::table_exists( $table ) ) { return new WP_Error( 'pfc_drop_table', 'MySQL did not remove ' . $table . ': ' . $wpdb->last_error ); }
		return array( 'removed' => $rows, 'done' => true, 'message' => 'Removed ' . $table . '. Its backup is #' . $id . ' under Database → Database Backups.' );
	}

	/** Phases: backup (full WordPress export) → verify → delete rows of one metadata key in batches. */
	private static function delete_key_step( array &$job ) {
		global $wpdb;
		$key = (string) ( $job['args']['key'] ?? '' );
		if ( '' === $key || in_array( $key, array( '_wp_attached_file', '_wp_attachment_metadata', '_thumbnail_id', '_wp_page_template', '_wp_old_slug' ), true ) ) {
			return new WP_Error( 'pfc_delete_key', 'That metadata key is protected.' );
		}
		if ( empty( $job['args']['backup_id'] ) ) {
			$backup = PFC_Database_Backup::create( 'wordpress' );
			if ( is_wp_error( $backup ) ) { return $backup; }
			$job['args']['backup_id'] = (int) $backup['id'];
			return array( 'removed' => 0, 'done' => false, 'message' => 'Making a full WordPress backup first.' );
		}
		$id     = (int) $job['args']['backup_id'];
		$backup = PFC_Database_Backup::get( $id );
		if ( is_wp_error( $backup ) ) { return $backup; }
		if ( 'running' === $backup['status'] ) {
			$backup = PFC_Database_Backup::step( $id );
			return is_wp_error( $backup ) ? $backup : array( 'removed' => 0, 'done' => false, 'message' => 'Backing up: ' . number_format_i18n( (int) $backup['row_count'] ) . ' rows.' );
		}
		if ( 'ready_verify' === $backup['status'] ) {
			$verified = PFC_Database_Backup::verify( $id );
			return is_wp_error( $verified ) ? $verified : array( 'removed' => 0, 'done' => false, 'message' => 'Backup verified.' );
		}
		if ( 'verified' !== $backup['status'] ) {
			return new WP_Error( 'pfc_delete_key_backup', 'The backup could not be verified, so nothing was deleted.' );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$n = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE meta_key = %s LIMIT 5000", $key ) );
		return array( 'removed' => $n, 'done' => $n < 5000, 'message' => 'Deleting ' . $key . ' rows (backup #' . $id . ').' );
	}

	// ------------------------------------------------------------------
	// REST, admin forms
	// ------------------------------------------------------------------

	public static function routes() {
		$perm = static function () { return current_user_can( 'manage_options' ); };
		register_rest_route( 'pfc/v1', '/cleanup', array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'rest_status' ), 'permission_callback' => $perm ) );
		register_rest_route( 'pfc/v1', '/cleanup/start', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_start' ), 'permission_callback' => $perm ) );
		register_rest_route( 'pfc/v1', '/cleanup/stop', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_stop' ), 'permission_callback' => $perm ) );
	}

	public static function status() {
		$jobs = array_values( self::jobs() );
		usort( $jobs, static function ( $a, $b ) { return $b['queued_at'] <=> $a['queued_at']; } );
		$tasks = self::tasks();
		foreach ( $jobs as &$j ) {
			$j['label'] = $tasks[ $j['task'] ][0] ?? ( 'meta_report' === $j['task'] ? 'What fills wp_postmeta' : ( 'drop_table' === $j['task'] ? 'Remove table ' . ( $j['args']['table'] ?? '' ) : 'Delete metadata ' . ( $j['args']['key'] ?? '' ) ) );
			unset( $j['user'] );
		}
		unset( $j );
		return array( 'jobs' => array_slice( $jobs, 0, 30 ), 'load' => self::load(), 'busy' => self::server_busy(), 'results' => (array) get_option( self::RESULTS, array() ), 'settings' => self::settings() );
	}

	public static function rest_status() { return rest_ensure_response( self::status() ); }

	public static function rest_start( WP_REST_Request $r ) {
		$task = sanitize_key( (string) $r['task'] );
		if ( 'all_safe' === $task ) {
			$q = self::queue( self::safe_tasks() );
		} elseif ( in_array( $task, array( 'drop_table', 'delete_meta_key' ), true ) ) {
			return new WP_Error( 'pfc_cleanup_admin_only', 'Removing tables and metadata keys is started from Performance → Clean up, with a typed confirmation.', array( 'status' => 403 ) );
		} else {
			$q = self::queue( array( $task ) );
		}
		return is_wp_error( $q ) ? $q : rest_ensure_response( array( 'queued' => $q ) + self::status() );
	}

	public static function rest_stop( WP_REST_Request $r ) {
		self::stop( sanitize_key( (string) $r['id'] ) );
		return rest_ensure_response( self::status() );
	}

	/** One admin-post handler for the Clean up screen. */
	public static function post() {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Not allowed.', 403 ); }
		check_admin_referer( 'pfc_cleanup' );
		$do     = sanitize_key( wp_unslash( $_POST['do'] ?? '' ) );
		$notice = array( 'ok' => true, 'message' => '' );
		switch ( $do ) {
			case 'run':
				$task = sanitize_key( wp_unslash( $_POST['task'] ?? '' ) );
				$meta = self::tasks()[ $task ] ?? null;
				if ( $meta && 'review' === $meta[2] && empty( $_POST['confirm'] ) ) {
					$notice = array( 'ok' => false, 'message' => 'Tick the confirmation to run "' . $meta[0] . '".' );
					break;
				}
				$q      = self::queue( array( $task ) );
				$notice = is_wp_error( $q ) ? array( 'ok' => false, 'message' => $q->get_error_message() ) : array( 'ok' => true, 'message' => 'Started. It runs in the background; this page updates by itself.' );
				break;
			case 'all_safe':
				self::queue( self::safe_tasks() );
				$notice['message'] = 'Every safe task is queued. They run one after another in the background, pausing whenever the server is busy.';
				break;
			case 'report':
				self::queue( array( 'meta_report' ) );
				$notice['message'] = 'Reading wp_postmeta in the background. The table below fills in when it finishes.';
				break;
			case 'stop':
				self::stop( sanitize_key( wp_unslash( $_POST['id'] ?? '' ) ) );
				$notice['message'] = 'Stopped.';
				break;
			case 'settings':
				self::save_settings( wp_unslash( $_POST ) );
				$notice['message'] = 'Settings saved.';
				break;
			case 'drop_table':
				$table = sanitize_text_field( wp_unslash( $_POST['table'] ?? '' ) );
				if ( $table !== sanitize_text_field( wp_unslash( $_POST['typed'] ?? '' ) ) || ! in_array( $table, wp_list_pluck( self::leftover_tables(), 'table' ), true ) ) {
					$notice = array( 'ok' => false, 'message' => 'Type the table name exactly to remove it. Only tables of inactive plugins can be removed.' );
					break;
				}
				self::queue( array( 'drop_table' ), array( 'table' => $table ) );
				$notice['message'] = $table . ' is being exported to a private backup; it is removed only after the backup is verified.';
				break;
			case 'delete_meta_key':
				$key      = sanitize_text_field( wp_unslash( $_POST['key'] ?? '' ) );
				$inactive = array();
				foreach ( self::report_rows( 300 )['keys'] as $row ) {
					if ( false === $row['owner_active'] ) { $inactive[] = $row['key']; }
				}
				if ( '' === $key || $key !== sanitize_text_field( wp_unslash( $_POST['typed'] ?? '' ) ) || ! in_array( $key, $inactive, true ) ) {
					$notice = array( 'ok' => false, 'message' => 'Type the metadata key exactly to delete it. Only keys of plugins that are not active can be deleted here.' );
					break;
				}
				self::queue( array( 'delete_meta_key' ), array( 'key' => $key ) );
				$notice['message'] = 'A full backup is made and verified first; then every "' . $key . '" row is deleted in batches.';
				break;
		}
		set_transient( 'pfc_cleanup_notice_' . get_current_user_id(), $notice, 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( admin_url( 'options-general.php?page=pfc&view=cleanup' ) );
		exit;
	}

	// ------------------------------------------------------------------
	// Screen
	// ------------------------------------------------------------------

	public static function render() {
		$status  = self::status();
		$s       = $status['settings'];
		$notice  = get_transient( 'pfc_cleanup_notice_' . get_current_user_id() );
		delete_transient( 'pfc_cleanup_notice_' . get_current_user_id() );
		$results = $status['results'];
		$form    = static function ( $do, $fields, $button, $class = 'button' ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
			echo '<input type="hidden" name="action" value="pfc_cleanup"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
			wp_nonce_field( 'pfc_cleanup' );
			echo $fields; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts below.
			echo '<button class="' . esc_attr( $class ) . '">' . esc_html( $button ) . '</button></form>';
		};
		?>
		<section class="pfc-panel" id="cleanup">
			<h2>Clean up</h2>
			<p>Removes data that slows a large site down, in the background and in small steps. Work pauses by itself while the server is busy (now: load <?php echo esc_html( (string) ( $status['load']['load'] ?? '?' ) ); ?>, limit <?php echo esc_html( (string) ( $status['load']['limit'] ?? '?' ) ); ?>).</p>
			<?php if ( is_array( $notice ) && '' !== $notice['message'] ) : ?><div class="notice <?php echo $notice['ok'] ? 'notice-success' : 'notice-error'; ?>"><p><?php echo esc_html( $notice['message'] ); ?></p></div><?php endif; ?>
			<p><?php $form( 'all_safe', '', 'Clean everything that is safe', 'button button-primary' ); ?> <?php $form( 'stop', '', 'Stop all' ); ?></p>

			<h3>Running and recent</h3>
			<table class="widefat striped" id="pfc-cleanup-jobs"><thead><tr><th>Task</th><th>Status</th><th>Removed</th><th>Progress</th></tr></thead><tbody>
			<?php foreach ( array_slice( $status['jobs'], 0, 15 ) as $j ) : ?>
				<tr><td><?php echo esc_html( $j['label'] ); ?></td><td><?php echo esc_html( $j['status'] ); ?></td><td><?php echo esc_html( number_format_i18n( (int) $j['removed'] ) ); ?></td><td><?php echo esc_html( (string) $j['message'] ); ?></td></tr>
			<?php endforeach; ?>
			<?php if ( ! $status['jobs'] ) : ?><tr><td colspan="4">Nothing has run yet.</td></tr><?php endif; ?>
			</tbody></table>

			<h3>Tasks</h3>
			<table class="widefat striped"><thead><tr><th>Task</th><th>What it removes</th><th>Safety</th><th>Last run</th><th></th></tr></thead><tbody>
			<?php foreach ( self::tasks() as $id => $t ) : $last = $results[ $id ] ?? null; ?>
				<tr><td><strong><?php echo esc_html( $t[0] ); ?></strong></td><td><?php echo esc_html( $t[1] ); ?></td><td><?php echo 'safe' === $t[2] ? 'Safe' : 'Check first'; ?></td>
				<td><?php echo $last ? esc_html( number_format_i18n( (int) $last['removed'] ) . ' removed, ' . human_time_diff( (int) $last['at'] ) . ' ago' ) : '—'; ?></td>
				<td><?php $form( 'run', '<input type="hidden" name="task" value="' . esc_attr( $id ) . '">' . ( 'review' === $t[2] ? '<label><input type="checkbox" name="confirm" value="1"> I checked </label>' : '' ), 'Run' ); ?></td></tr>
			<?php endforeach; ?>
			</tbody></table>

			<h3>What fills wp_postmeta</h3>
			<?php $report = self::report_rows(); ?>
			<p>Reads the table in the background (read-only) and lists the metadata keys taking the most space, who writes them, and how many rows are recent. <?php $form( 'report', '', $report['started'] ? 'Read it again' : 'Read wp_postmeta' ); ?></p>
			<?php if ( $report['finished'] ) : ?>
				<p><?php echo esc_html( number_format_i18n( $report['rows'] ) . ' rows, ' . size_format( $report['bytes'] ) . ' of values, read ' . human_time_diff( $report['finished'] ) . ' ago.' ); ?></p>
				<table class="widefat striped"><thead><tr><th>Key</th><th>Written by</th><th>Rows</th><th>Size</th><th>Recent rows</th><th></th></tr></thead><tbody>
				<?php foreach ( $report['keys'] as $k ) : ?>
					<tr><td><code><?php echo esc_html( $k['key'] ); ?></code></td><td><?php echo esc_html( $k['owner'] . ( false === $k['owner_active'] ? ' (not active)' : '' ) ); ?></td><td><?php echo esc_html( number_format_i18n( $k['rows'] ) ); ?></td><td><?php echo esc_html( size_format( $k['bytes'] ) ); ?></td><td><?php echo esc_html( number_format_i18n( $k['recent_rows'] ) ); ?></td>
					<td><?php if ( false === $k['owner_active'] ) { $form( 'delete_meta_key', '<input type="hidden" name="key" value="' . esc_attr( $k['key'] ) . '"><input name="typed" placeholder="type the key" size="18"> ', 'Back up and delete', 'button button-link-delete' ); } ?></td></tr>
				<?php endforeach; ?>
				</tbody></table>
				<p class="description">"Back up and delete" appears only for keys of plugins that are not active. It makes and verifies a full WordPress backup first.</p>
			<?php endif; ?>

			<h3>Tables of inactive plugins</h3>
			<?php $left = self::leftover_tables(); ?>
			<?php if ( $left ) : ?>
				<table class="widefat striped"><thead><tr><th>Table</th><th>Plugin</th><th>Size</th><th></th></tr></thead><tbody>
				<?php foreach ( $left as $t ) : ?>
					<tr><td><code><?php echo esc_html( $t['table'] ); ?></code></td><td><?php echo esc_html( $t['owner'] ); ?></td><td><?php echo esc_html( size_format( $t['bytes'] ) ); ?></td>
					<td><?php $form( 'drop_table', '<input type="hidden" name="table" value="' . esc_attr( $t['table'] ) . '"><input name="typed" placeholder="type the table name" size="24"> ', 'Back up and remove', 'button button-link-delete' ); ?></td></tr>
				<?php endforeach; ?>
				</tbody></table>
				<p class="description">The table is exported to a private, verified backup (Database → Database Backups) before it is removed.</p>
			<?php else : ?><p>None found.</p><?php endif; ?>

			<h3>Give the space back</h3>
			<p>Deleting rows frees space inside MySQL but does not shrink its files. After a large clean-up, rebuild the tables listed under <a href="<?php echo esc_url( admin_url( 'options-general.php?page=pfc&view=database#database-repair-centre' ) ); ?>">Database → Database Repair Centre</a>, at a quiet time.</p>

			<h3>Settings</h3>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="pfc-form-stack">
				<input type="hidden" name="action" value="pfc_cleanup"><input type="hidden" name="do" value="settings"><?php wp_nonce_field( 'pfc_cleanup' ); ?>
				<label><input type="checkbox" name="daily" value="1" <?php checked( $s['daily'] ); ?>> Run every safe task once a day, at</label> <input type="number" name="hour" min="0" max="23" value="<?php echo esc_attr( (string) $s['hour'] ); ?>"> h (site time)
				<br><label><input type="checkbox" name="include_review" value="1" <?php checked( $s['include_review'] ); ?>> Include old revisions and old trash in the daily run</label>
				<br><label>Keep <input type="number" name="keep_revisions" min="1" max="100" value="<?php echo esc_attr( (string) $s['keep_revisions'] ); ?>"> revisions per post</label>
				<br><label>Old trash and spam: older than <input type="number" name="trash_days" min="1" max="365" value="<?php echo esc_attr( (string) $s['trash_days'] ); ?>"> days</label>
				<br><label>Finished background jobs: older than <input type="number" name="job_days" min="1" max="90" value="<?php echo esc_attr( (string) $s['job_days'] ); ?>"> days</label>
				<br><label>Pause while load is above CPU cores × <input type="number" step="0.1" name="busy_factor" min="0.5" max="4" value="<?php echo esc_attr( (string) $s['busy_factor'] ); ?>"></label>
				<br><button class="button button-primary">Save settings</button>
			</form>
		</section>
		<script>
		( function () {
			var body = document.querySelector( '#pfc-cleanup-jobs tbody' );
			if ( ! body || ! window.fetch ) { return; }
			var nonce = <?php echo wp_json_encode( wp_create_nonce( 'wp_rest' ) ); ?>;
			var url = <?php echo wp_json_encode( esc_url_raw( rest_url( 'pfc/v1/cleanup' ) ) ); ?>;
			var esc = function ( s ) { var d = document.createElement( 'div' ); d.textContent = String( s == null ? '' : s ); return d.innerHTML; };
			var poll = function () {
				fetch( url, { credentials: 'same-origin', headers: { 'X-WP-Nonce': nonce } } ).then( function ( r ) { return r.json(); } ).then( function ( d ) {
					if ( ! d || ! d.jobs ) { return; }
					body.innerHTML = d.jobs.slice( 0, 15 ).map( function ( j ) { return '<tr><td>' + esc( j.label ) + '</td><td>' + esc( j.status ) + '</td><td>' + esc( Number( j.removed ).toLocaleString() ) + '</td><td>' + esc( j.message ) + '</td></tr>'; } ).join( '' ) || '<tr><td colspan="4">Nothing has run yet.</td></tr>';
					var active = d.jobs.some( function ( j ) { return [ 'queued', 'running', 'waiting' ].indexOf( j.status ) >= 0; } );
					setTimeout( poll, active ? 4000 : 30000 );
				} ).catch( function () { setTimeout( poll, 30000 ); } );
			};
			setTimeout( poll, 3000 );
		} )();
		</script>
		<?php
	}
}
