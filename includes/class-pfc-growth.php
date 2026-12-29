<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Growth watch: notices what makes the database grow before it becomes a problem.
 *
 * Three kinds of evidence, all bounded:
 *  - one row per table per day (size and unused space), so growth can be measured instead of guessed;
 *  - a sampled count of option writes per plugin, because a value that is rewritten all day is what
 *    leaves gigabytes of unused space behind in a table that looks small;
 *  - the state of the object cache, open transactions, backups and disk space at each check.
 *
 * Nothing here changes site data unless an administrator switched on daily clean-up. Option values are
 * never stored, shown or sent anywhere: only names and sizes.
 */
final class PFC_Growth {
    const HOOK       = 'pfc_growth_watch';
    const STATE      = 'pfc_growth_state';
    const SETTINGS   = 'pfc_growth_settings';
    const KEEP_DAYS  = 120;
    const SAMPLE     = 20;  // One in this many ordinary requests is counted...
    const HEAVY      = 20;  // ...and every request that writes at least this many options.
    const MB         = 1048576;
    const GB         = 1073741824;

    /** @var array<string,array{writes:int,component:string}> */
    private static $writes = array();
    private static $total  = 0;

    /* ── Set-up ─────────────────────────────────────────────────────────── */

    public static function init() {
        add_action( 'added_option', array( __CLASS__, 'saw_write' ), 10, 1 );
        add_action( 'updated_option', array( __CLASS__, 'saw_write' ), 10, 1 );
        add_action( 'deleted_option', array( __CLASS__, 'saw_write' ), 10, 1 );
        add_action( 'shutdown', array( __CLASS__, 'store_writes' ), 50 );
        add_action( self::HOOK, array( __CLASS__, 'scheduled' ) );
        add_action( 'init', array( __CLASS__, 'schedule' ) );
        add_filter( 'site_status_tests', array( __CLASS__, 'site_health' ) );
        if ( is_admin() ) { add_action( 'admin_post_pfc_growth', array( __CLASS__, 'post' ) ); }
    }

    public static function schedule() {
        if ( ! wp_next_scheduled( self::HOOK ) ) { wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'hourly', self::HOOK ); }
    }

    public static function unschedule() { wp_clear_scheduled_hook( self::HOOK ); }

    public static function install() {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();
        $history = PFC_Utils::table( 'table_history' );
        $writes  = PFC_Utils::table( 'option_writes' );
        dbDelta( "CREATE TABLE {$history} (
            day date NOT NULL,
            table_name varchar(64) NOT NULL,
            row_estimate bigint unsigned NOT NULL DEFAULT 0,
            used_bytes bigint unsigned NOT NULL DEFAULT 0,
            free_bytes bigint unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (day,table_name),
            KEY table_day (table_name,day)
        ) {$charset};" );
        dbDelta( "CREATE TABLE {$writes} (
            day date NOT NULL,
            family_hash char(32) NOT NULL,
            family varchar(150) NOT NULL DEFAULT '',
            component varchar(100) NOT NULL DEFAULT '',
            writes bigint unsigned NOT NULL DEFAULT 0,
            bytes bigint unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (day,family_hash)
        ) {$charset};" );
    }

    public static function settings() {
        $saved = get_option( self::SETTINGS, array() );
        return array_merge( array( 'email' => false, 'email_to' => '', 'clean' => false ), is_array( $saved ) ? $saved : array() );
    }

    public static function state() {
        $state = get_option( self::STATE, array() );
        return array_merge( array( 'checked_at' => 0, 'cache_last' => 0, 'warnings' => array(), 'disk' => array(), 'options' => array(), 'tables' => array(), 'jobs' => array(), 'emailed' => array(), 'cleaned' => array() ), is_array( $state ) ? $state : array() );
    }

    /* ── Who writes options, and how often ──────────────────────────────── */

    /** One option was added, changed or deleted in the database. Cheap: a counter, and one short trace per name. */
    public static function saw_write( $option ) {
        $option = (string) $option;
        if ( 0 === strpos( $option, 'pfc_' ) || false !== strpos( $option, '_transient_pfc_' ) || false !== strpos( $option, '_transient_timeout_pfc_' ) ) { return; }
        self::$total++;
        if ( isset( self::$writes[ $option ] ) ) { self::$writes[ $option ]['writes']++; return; }
        if ( count( self::$writes ) >= 200 ) { return; }
        $component = PFC_Utils::component_from_trace( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 20 ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
        self::$writes[ $option ] = array( 'writes' => 1, 'component' => $component['type'] . ':' . $component['slug'] );
    }

    public static function store_writes() {
        global $wpdb;
        if ( ! self::$writes ) { return; }
        $seen = self::$writes; $total = self::$total;
        self::$writes = array(); self::$total = 0;
        // Busy requests are always counted. The rest are sampled and scaled up, so the totals stay fair.
        $weight = $total >= self::HEAVY ? 1 : self::SAMPLE;
        if ( $weight > 1 && 1 !== mt_rand( 1, self::SAMPLE ) ) { return; }
        $names = array_slice( array_keys( $seen ), 0, 200 );
        $old   = $wpdb->suppress_errors( true );
        $sizes = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, LENGTH(option_value) AS bytes FROM {$wpdb->options} WHERE option_name IN (" . implode( ',', array_fill( 0, count( $names ), '%s' ) ) . ')', $names ), OBJECT_K ); // phpcs:ignore WordPress.DB.PreparedSQL
        $rows = array();
        foreach ( $seen as $name => $item ) {
            $family = self::family( $name );
            $key    = md5( $family . '|' . $item['component'] );
            if ( ! isset( $rows[ $key ] ) ) { $rows[ $key ] = array( $family, $item['component'], 0, 0 ); }
            $rows[ $key ][2] += $item['writes'] * $weight;
            $rows[ $key ][3] += $item['writes'] * $weight * (int) ( isset( $sizes[ $name ] ) ? $sizes[ $name ]->bytes : 0 );
        }
        $values = array();
        foreach ( $rows as $key => $row ) { $values[] = $wpdb->prepare( '(%s,%s,%s,%s,%d,%d)', gmdate( 'Y-m-d' ), $key, $row[0], substr( $row[1], 0, 100 ), $row[2], $row[3] ); }
        $wpdb->query( 'INSERT INTO ' . PFC_Utils::table( 'option_writes' ) . ' (day,family_hash,family,component,writes,bytes) VALUES ' . implode( ',', $values ) . ' ON DUPLICATE KEY UPDATE writes=writes+VALUES(writes),bytes=bytes+VALUES(bytes)' ); // phpcs:ignore WordPress.DB.PreparedSQL
        $wpdb->suppress_errors( $old );
    }

    /** Group names that only differ in an ID or hash: "_transient_feed_3f9a…" and "_transient_feed_77bc…" are one family. */
    public static function family( $name ) {
        $name = preg_replace( '/^_(site_)?transient_timeout_/', '_$1transient_', (string) $name );
        $name = preg_replace_callback( '/[0-9a-f]{8,}/i', static function ( $m ) { return preg_match( '/\d/', $m[0] ) ? '*' : $m[0]; }, $name );
        $name = preg_replace( '/\d{2,}/', '*', $name );
        return substr( (string) $name, 0, 150 );
    }

    /* ── Checks ─────────────────────────────────────────────────────────── */

    public static function scheduled() {
        PFC_REST::load_diagnostics();
        self::check();
        self::maybe_clean();
    }

    /**
     * Look at everything and keep the outcome. Table sizes are read once a day, or when $fresh asks for it.
     *
     * @param bool $fresh  Read table sizes now.
     * @param bool $inside A scan is already collecting incidents.
     */
    public static function check( $fresh = false, $inside = false ) {
        global $wpdb;
        $state = self::state();
        $today = gmdate( 'Y-m-d' );
        $history = PFC_Utils::table( 'table_history' );
        $old = $wpdb->suppress_errors( true );
        if ( $fresh || ! $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$history} WHERE day=%s LIMIT 1", $today ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL
            self::snapshot( $today );
            $state['options'] = self::options_inventory();
            $state['jobs']    = self::finished_jobs();
            $free = function_exists( 'disk_free_space' ) ? @disk_free_space( ABSPATH ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
            $all  = function_exists( 'disk_total_space' ) ? @disk_total_space( ABSPATH ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
            if ( $free && $all ) { $state['disk'][ $today ] = array( (int) $free, (int) $all ); $state['disk'] = array_slice( $state['disk'], -self::KEEP_DAYS, null, true ); }
        }
        $state['tables'] = self::growth_rows();
        $cache_now = (bool) wp_using_ext_object_cache();
        $evidence = array(
            'tables'      => $state['tables'],
            'options'     => $state['options'],
            'writers'     => self::writers(),
            'jobs'        => $state['jobs'],
            'cache_now'   => $cache_now,
            // After two weeks without one it was a decision, not a fault.
            'cache_seen'  => $state['cache_last'] > time() - 14 * DAY_IN_SECONDS,
            'transaction' => self::oldest_transaction(),
            'backup'      => self::stuck_backup(),
            'disk'        => $state['disk'],
        );
        $warnings = self::warnings( $evidence );
        $wpdb->suppress_errors( $old );

        self::publish( $warnings, (array) $state['warnings'], $inside );
        // Keep what the screen shows, not hundreds of tiny tables.
        $state['tables'] = array_slice( array_values( array_filter( $state['tables'], static function ( $t ) { return $t['used'] + $t['free'] >= 10 * PFC_Growth::MB || abs( $t['used_change'] + $t['free_change'] ) >= 5 * PFC_Growth::MB; } ) ), 0, 80 );
        $state['warnings']   = $warnings;
        if ( $cache_now ) { $state['cache_last'] = time(); }
        $state['checked_at'] = time();
        $state = self::maybe_email( $state );
        update_option( self::STATE, $state, false );
        return $state;
    }

    /** Record each table's size and unused space for this day. */
    private static function snapshot( $day ) {
        global $wpdb;
        // MySQL 8 may answer from day-old statistics. Ask for current ones, for this connection only.
        $expiry = $wpdb->get_var( 'SELECT @@SESSION.information_schema_stats_expiry' );
        if ( null !== $expiry ) { $wpdb->query( 'SET SESSION information_schema_stats_expiry=0' ); }
        $rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT TABLE_NAME AS name, TABLE_ROWS AS row_estimate, DATA_LENGTH+INDEX_LENGTH AS used, DATA_FREE AS free FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' AND TABLE_NAME LIKE %s", $wpdb->esc_like( $wpdb->base_prefix ) . '%' ), ARRAY_A );
        if ( null !== $expiry ) { $wpdb->query( 'SET SESSION information_schema_stats_expiry=' . absint( $expiry ) ); }
        $rows = self::without_shared_space( $rows );
        $table = PFC_Utils::table( 'table_history' );
        $values = array();
        foreach ( $rows as $row ) {
            if ( (int) $row['used'] + (int) $row['free'] < self::MB ) { continue; }
            $values[] = $wpdb->prepare( '(%s,%s,%d,%d,%d)', $day, substr( $row['name'], 0, 64 ), $row['row_estimate'], $row['used'], $row['free'] );
        }
        if ( ! $values ) { return; }
        // A table that became tiny gets no row, so clear the day first instead of leaving its old size.
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE day=%s", $day ) ); // phpcs:ignore WordPress.DB.PreparedSQL
        foreach ( array_chunk( $values, 200 ) as $chunk ) {
            $wpdb->query( "REPLACE INTO {$table} (day,table_name,row_estimate,used_bytes,free_bytes) VALUES " . implode( ',', $chunk ) ); // phpcs:ignore WordPress.DB.PreparedSQL
        }
        $cut = gmdate( 'Y-m-d', time() - self::KEEP_DAYS * DAY_IN_SECONDS );
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE day < %s LIMIT 5000", $cut ) ); // phpcs:ignore WordPress.DB.PreparedSQL
        $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . PFC_Utils::table( 'option_writes' ) . ' WHERE day < %s LIMIT 5000', gmdate( 'Y-m-d', time() - 30 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
    }

    /** Tables kept in one shared file all report the free space of that file. It belongs to none of them. */
    public static function without_shared_space( array $rows ) {
        $same = array();
        foreach ( $rows as $row ) { if ( (int) $row['free'] >= 64 * self::MB ) { $same[ (int) $row['free'] ] = ( $same[ (int) $row['free'] ] ?? 0 ) + 1; } }
        foreach ( $rows as $i => $row ) { if ( ( $same[ (int) $row['free'] ] ?? 0 ) >= 3 ) { $rows[ $i ]['free'] = 0; } }
        return $rows;
    }

    /** Latest size of each table next to its size about a week earlier. */
    private static function growth_rows() {
        global $wpdb;
        $table = PFC_Utils::table( 'table_history' );
        $latest = (string) $wpdb->get_var( "SELECT MAX(day) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL
        if ( ! $latest ) { return array(); }
        $before = (string) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(day) FROM {$table} WHERE day <= %s", gmdate( 'Y-m-d', strtotime( $latest . ' UTC' ) - 7 * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
        if ( ! $before ) { $before = (string) $wpdb->get_var( "SELECT MIN(day) FROM {$table}" ); } // phpcs:ignore WordPress.DB.PreparedSQL
        $days = (int) round( ( strtotime( $latest . ' UTC' ) - strtotime( $before . ' UTC' ) ) / DAY_IN_SECONDS );
        $rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT n.table_name AS name, n.row_estimate, n.used_bytes AS used, n.free_bytes AS free, o.used_bytes AS used_before, o.free_bytes AS free_before FROM {$table} n LEFT JOIN {$table} o ON o.table_name=n.table_name AND o.day=%s WHERE n.day=%s ORDER BY n.used_bytes+n.free_bytes DESC LIMIT 400", $before, $latest ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
        $out = array();
        foreach ( $rows as $row ) {
            $owner = self::owner( $row['name'], true );
            $out[] = array(
                'name' => $row['name'], 'rows' => (int) $row['row_estimate'], 'used' => (int) $row['used'], 'free' => (int) $row['free'],
                'days' => $days,
                // A table that did not exist yet grew from nothing.
                'used_change' => $days ? (int) $row['used'] - (int) $row['used_before'] : 0,
                'free_change' => $days ? (int) $row['free'] - (int) $row['free_before'] : 0,
                'owner' => $owner['label'], 'owner_active' => $owner['active'],
            );
        }
        return $out;
    }

    /** What is in the options table: names and sizes only. */
    private static function options_inventory() {
        global $wpdb;
        $total = $wpdb->get_row( "SELECT COUNT(*) AS n, COALESCE(SUM(LENGTH(option_value)),0) AS bytes FROM {$wpdb->options}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
        $like  = $wpdb->esc_like( '_transient_' ) . '%';
        $temp  = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, COALESCE(SUM(LENGTH(option_value)),0) AS bytes FROM {$wpdb->options} WHERE option_name LIKE %s", $like ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
        $late  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d", $wpdb->esc_like( '_transient_timeout_' ) . '%', time() ) ); // phpcs:ignore WordPress.DB.PreparedSQL
        $rows  = (array) $wpdb->get_results( "SELECT option_name AS name, LENGTH(option_value) AS bytes, autoload FROM {$wpdb->options} ORDER BY bytes DESC LIMIT 25", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
        $largest = array();
        foreach ( $rows as $row ) {
            if ( (int) $row['bytes'] < 102400 && count( $largest ) >= 10 ) { break; }
            $owner = self::owner( $row['name'] );
            $largest[] = array( 'name' => $row['name'], 'bytes' => (int) $row['bytes'], 'autoload' => in_array( $row['autoload'], array( 'yes', 'on', 'auto-on', 'auto' ), true ), 'owner' => $owner['label'], 'owner_active' => $owner['active'] );
        }
        return array( 'count' => (int) ( $total['n'] ?? 0 ), 'bytes' => (int) ( $total['bytes'] ?? 0 ), 'temporary' => (int) ( $temp['n'] ?? 0 ), 'temporary_bytes' => (int) ( $temp['bytes'] ?? 0 ), 'expired' => $late, 'largest' => $largest );
    }

    /** Option families by writes per day, over the last complete day and today. */
    public static function writers( $limit = 15 ) {
        global $wpdb;
        $table = PFC_Utils::table( 'option_writes' );
        $rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT family, component, SUM(writes) AS writes, SUM(bytes) AS bytes FROM {$table} WHERE day >= %s GROUP BY family, component ORDER BY bytes DESC, writes DESC LIMIT %d", gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ), $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
        // Two calendar days cover between one and two real days; divide by the time that really passed.
        $since = strtotime( gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ) . ' UTC' );
        $first = $wpdb->get_var( "SELECT MIN(day) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL
        if ( $first ) { $since = max( $since, strtotime( $first . ' UTC' ) ); }
        $days = max( 0.25, ( time() - $since ) / DAY_IN_SECONDS );
        foreach ( $rows as $i => $row ) {
            $rows[ $i ]['writes'] = (int) round( $row['writes'] / $days );
            $rows[ $i ]['bytes']  = (int) round( $row['bytes'] / $days );
            $rows[ $i ]['owner']  = self::component_label( $row['component'], $row['family'] );
        }
        return $rows;
    }

    /** Which background tasks fill the shared task list. Only looked up when that list is large. */
    private static function finished_jobs() {
        global $wpdb;
        $table = $wpdb->prefix . 'actionscheduler_actions';
        if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { return array(); }
        $count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE status IN ('complete','failed','canceled')" ); // phpcs:ignore WordPress.DB.PreparedSQL
        if ( $count < 100000 ) { return array( 'finished' => $count, 'top' => array() ); }
        $top = (array) $wpdb->get_results( "SELECT hook, COUNT(*) AS n FROM {$table} WHERE status IN ('complete','failed','canceled') GROUP BY hook ORDER BY n DESC LIMIT 3", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
        return array( 'finished' => $count, 'top' => array_map( static function ( $r ) { return array( 'hook' => (string) $r['hook'], 'count' => (int) $r['n'] ); }, $top ) );
    }

    private static function oldest_transaction() {
        if ( ! class_exists( 'PFC_Database_Repair' ) ) { return 0; }
        $snapshot = PFC_Database_Repair::transaction_manager_snapshot();
        $oldest = 0;
        foreach ( (array) ( $snapshot['transactions'] ?? array() ) as $trx ) {
            if ( empty( $trx['is_current_connection'] ) ) { $oldest = max( $oldest, (int) ( $trx['age_seconds'] ?? 0 ) ); }
        }
        return $oldest;
    }

    private static function stuck_backup() {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, updated_at, tables_done, table_count FROM ' . PFC_Utils::table( 'backups' ) . " WHERE status='running' AND updated_at < %s ORDER BY id DESC LIMIT 1", gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL
        return $row ? $row : array();
    }

    /* ── Rules ──────────────────────────────────────────────────────────── */

    /**
     * Turn evidence into warnings. Pure, so every rule can be tested without a database.
     *
     * @return array<string,array{severity:string,title:string,message:string,impact:string,todo:string,component:string}>
     */
    public static function warnings( array $e ) {
        $out = array();
        $growing = 0;
        foreach ( (array) ( $e['tables'] ?? array() ) as $t ) {
            $name = (string) $t['name'];
            $days = max( 1, (int) $t['days'] );
            $used_day = $t['used_change'] / $days;
            $free_day = $t['free_change'] / $days;
            if ( $t['days'] ) { $growing += max( 0, $used_day + $free_day ); }

            if ( $t['free'] >= 256 * self::MB && $t['free'] >= $t['used'] ) {
                $still = $t['days'] >= 3 && $free_day >= 10 * self::MB;
                $out[ 'space:' . $name ] = array(
                    'severity' => $still || $t['free'] >= 5 * self::GB ? 'high' : 'warning',
                    'title'    => 'Unused space is building up in ' . $name,
                    'message'  => $name . ' holds ' . self::size( $t['used'] ) . ' of data and ' . self::size( $t['free'] ) . ' of empty space.' . ( $still ? ' The empty space is still growing, by about ' . self::size( $free_day ) . ' a day.' : ( $t['days'] >= 3 ? ' It is not growing now, so whatever caused it has stopped.' : '' ) ),
                    'impact'   => self::size( $t['free'] ) . ' of disk space',
                    'todo'     => $still ? 'Find what keeps rewriting this table first (see "What writes to wp_options" when it is that table), then rebuild it once.' : 'Rebuild the table once, under Database Repair Centre.',
                    'component' => $t['owner'],
                );
            }
            if ( $t['days'] >= 3 && $used_day >= 20 * self::MB && $used_day * 30 >= 0.3 * max( 1, $t['used'] ) ) {
                $out[ 'growth:' . $name ] = array(
                    'severity' => $used_day >= 250 * self::MB ? 'high' : 'warning',
                    'title'    => $name . ' is growing quickly',
                    'message'  => $name . ' grew by ' . self::size( $t['used_change'] ) . ' in ' . $t['days'] . ' days. At this pace it goes from ' . self::size( $t['used'] ) . ' to ' . self::size( $t['used'] + 30 * $used_day ) . ' in a month.',
                    'impact'   => self::size( $used_day ) . ' a day',
                    'todo'     => $t['owner'] ? 'Check the clean-up or history settings of ' . $t['owner'] . '.' : 'Find which plugin owns this table and check its clean-up settings.',
                    'component' => $t['owner'],
                );
            }
            if ( false === $t['owner_active'] && $t['used'] >= 100 * self::MB ) {
                $out[ 'leftover:' . $name ] = array(
                    'severity' => 'warning',
                    'title'    => $name . ' belongs to a plugin that is not active',
                    'message'  => $name . ' takes ' . self::size( $t['used'] ) . '. It looks like data of ' . $t['owner'] . ', which is not active on this site.',
                    'impact'   => self::size( $t['used'] ) . ' in the database and every backup',
                    'todo'     => 'Check that no other plugin reads this table, and back it up, before you remove it. Performance Console does not remove it.',
                    'component' => $t['owner'],
                );
            }
        }

        $o = (array) ( $e['options'] ?? array() );
        if ( ! empty( $e['cache_seen'] ) && empty( $e['cache_now'] ) ) {
            $out['cache-lost'] = array(
                'severity' => 'high',
                'title'    => 'The object cache has stopped working',
                'message'  => 'This site used a persistent object cache (such as Redis) before, but not now. Temporary data that used to stay in memory is written to the options table instead, which makes that table grow quickly.',
                'impact'   => 'Slower pages and a growing options table',
                'todo'     => 'Check that the cache server runs and that object-cache.php is in place.',
                'component' => '',
            );
        }
        if ( ! empty( $e['cache_now'] ) && ( $o['expired'] ?? 0 ) >= 200 ) {
            $out['stranded'] = array(
                'severity' => 'warning',
                'title'    => 'Expired temporary data is stuck in the options table',
                'message'  => number_format_i18n( $o['expired'] ) . ' expired entries were left from a time without an object cache. WordPress does not clean these up while an object cache is active.',
                'impact'   => self::size( $o['temporary_bytes'] ?? 0 ) . ' of temporary data',
                'todo'     => 'Use Delete Expired Transients, or switch on daily clean-up below.',
                'component' => 'wordpress',
            );
        } elseif ( ( $o['temporary'] ?? 0 ) >= 10000 ) {
            $out['temporary'] = array(
                'severity' => 'warning',
                'title'    => 'A lot of temporary data is in the options table',
                'message'  => number_format_i18n( $o['temporary'] ) . ' of the ' . number_format_i18n( $o['count'] ?? 0 ) . ' options are temporary.',
                'impact'   => self::size( $o['temporary_bytes'] ?? 0 ),
                'todo'     => 'A persistent object cache keeps these out of the database. "What writes to wp_options" shows which plugin makes them.',
                'component' => '',
            );
        }
        foreach ( (array) ( $o['largest'] ?? array() ) as $row ) {
            if ( $row['bytes'] < 10 * self::MB ) { continue; }
            $out[ 'option:' . $row['name'] ] = array(
                'severity' => $row['autoload'] ? 'high' : 'warning',
                'title'    => 'The option ' . $row['name'] . ' is very large',
                'message'  => $row['name'] . ' is ' . self::size( $row['bytes'] ) . ( $row['autoload'] ? ' and is loaded on every page.' : '. Each change writes all of it again.' ),
                'impact'   => self::size( $row['bytes'] ),
                'todo'     => ( $row['owner'] ? 'It appears to belong to ' . $row['owner'] . '. ' : '' ) . 'Data this size should have its own table. Do not delete it without knowing what it does.',
                'component' => $row['owner'],
            );
        }
        foreach ( (array) ( $e['writers'] ?? array() ) as $w ) {
            if ( $w['bytes'] < self::GB && $w['writes'] < 50000 ) { continue; }
            $out[ 'writer:' . md5( $w['family'] . '|' . $w['component'] ) ] = array(
                'severity' => $w['bytes'] >= 5 * self::GB ? 'high' : 'warning',
                'title'    => 'The option ' . $w['family'] . ' is rewritten constantly',
                'message'  => ( $w['owner'] ? $w['owner'] : 'Something' ) . ' writes ' . $w['family'] . ' about ' . number_format_i18n( $w['writes'] ) . ' times a day, ' . self::size( $w['bytes'] ) . ' in all. This is estimated from a sample of requests.',
                'impact'   => self::size( $w['bytes'] ) . ' written a day',
                'todo'     => 'This is how a small table collects gigabytes of empty space. The plugin should write less often, or use its own table.',
                'component' => $w['owner'],
            );
        }

        $jobs = (array) ( $e['jobs'] ?? array() );
        if ( ( $jobs['finished'] ?? 0 ) >= 100000 ) {
            $top = array_map( static function ( $j ) { return $j['hook'] . ' (' . number_format_i18n( $j['count'] ) . ')'; }, (array) ( $jobs['top'] ?? array() ) );
            $out['jobs'] = array(
                'severity' => $jobs['finished'] >= 1000000 ? 'high' : 'warning',
                'title'    => 'Finished background tasks are piling up',
                'message'  => number_format_i18n( $jobs['finished'] ) . ' finished tasks are still stored.' . ( $top ? ' Most are ' . implode( ', ', $top ) . '.' : '' ),
                'impact'   => 'Slower background work',
                'todo'     => 'Ask why the plugin behind the first name starts so many tasks. Finished tasks can be removed safely.',
                'component' => isset( $jobs['top'][0] ) ? self::owner( $jobs['top'][0]['hook'] )['label'] : '',
            );
        }
        if ( ( $e['transaction'] ?? 0 ) >= 60 ) {
            $out['transaction'] = array(
                'severity' => $e['transaction'] >= 300 ? 'high' : 'warning',
                'title'    => 'A database transaction stays open too long',
                'message'  => 'One transaction had been open for ' . number_format_i18n( $e['transaction'] ) . ' seconds at the last check. While it is open the database cannot reuse the space of changed rows, so busy tables grow.',
                'impact'   => 'Growing tables and blocked maintenance',
                'todo'     => 'The InnoDB Transaction Manager shows the query while it runs.',
                'component' => '',
            );
        }
        if ( ! empty( $e['backup'] ) ) {
            $out['backup'] = array(
                'severity' => 'warning',
                'title'    => 'A database backup never finished',
                'message'  => 'Backup #' . (int) $e['backup']['id'] . ' stopped at table ' . (int) $e['backup']['tables_done'] . ' of ' . (int) $e['backup']['table_count'] . '. It cannot be used to restore the site.',
                'impact'   => 'No usable recent backup from this screen',
                'todo'     => 'Resume it or delete it under Database Backups.',
                'component' => 'performance-console',
            );
        }
        $disk = (array) ( $e['disk'] ?? array() );
        if ( $disk ) {
            list( $free, $all ) = array_values( end( $disk ) );
            $left = self::days_until_full( $disk );
            if ( $free < 0.1 * $all || ( null !== $left && $left < 30 ) ) {
                $out['disk'] = array(
                    'severity' => $free < 0.05 * $all || ( null !== $left && $left < 10 ) ? 'critical' : 'high',
                    'title'    => 'The disk is filling up',
                    'message'  => self::size( $free ) . ' of ' . self::size( $all ) . ' is free.' . ( null !== $left && $left < 365 ? ' At the present pace it is full in about ' . $left . ' days.' : '' ) . ( $growing >= self::MB ? ' The database accounts for about ' . self::size( $growing ) . ' a day.' : '' ),
                    'impact'   => 'A full disk stops the database and the site',
                    'todo'     => 'Remove old backups and rebuild tables with a lot of empty space. A rebuild needs room for a copy of the data first.',
                    'component' => '',
                );
            }
        }
        $rank = array( 'critical' => 0, 'high' => 1, 'warning' => 2 );
        uasort( $out, static function ( $a, $b ) use ( $rank ) { return $rank[ $a['severity'] ] <=> $rank[ $b['severity'] ]; } );
        return $out;
    }

    /** Days until the disk is full at the average pace of the last two weeks, or null when it is not filling. */
    public static function days_until_full( array $disk ) {
        $disk = array_slice( $disk, -15, null, true );
        if ( count( $disk ) < 4 ) { return null; }
        $days  = array_keys( $disk );
        $first = reset( $disk ); $last = end( $disk );
        $span  = ( strtotime( end( $days ) . ' UTC' ) - strtotime( $days[0] . ' UTC' ) ) / DAY_IN_SECONDS;
        $pace  = $span > 0 ? ( $first[0] - $last[0] ) / $span : 0;
        return $pace > 0 ? (int) floor( $last[0] / $pace ) : null;
    }

    private static function size( $bytes ) { return size_format( max( 0, (int) $bytes ), $bytes >= self::GB ? 1 : 0 ) ?: '0 B'; }

    /* ── Owners ─────────────────────────────────────────────────────────── */

    /** Names that do not resemble the plugin they belong to: prefix => (label, plugin folders). */
    private static function known_owners() {
        return array(
            'actionscheduler'  => array( 'Action Scheduler', array() ),
            'cgm_ir'           => array( 'CGM Image Renamer', array( 'cgm-image-renamer' ) ),
            'cgm_image_renamer'=> array( 'CGM Image Renamer', array( 'cgm-image-renamer' ) ),
            'cm_typesense'     => array( 'CGM Typesense', array( 'search-with-typesense' ) ),
            'cgm_feed'         => array( 'CGM Feed Manager', array( 'cgm-feed-manager' ) ),
            'cgm_mcfg'         => array( 'CGM Feed Manager', array( 'cgm-feed-manager' ) ),
            'cgm_metadata'     => array( 'CGM Nexus', array( 'cgm-nexus' ) ),
            'cgm_entit'        => array( 'CGM Nexus', array( 'cgm-nexus' ) ),
            'cgm_content_enti' => array( 'CGM Nexus', array( 'cgm-nexus' ) ),
            'cgm_media_assets' => array( 'CGM Nexus', array( 'cgm-nexus' ) ),
            'cgm_article_stats'=> array( 'CGM Nexus', array( 'cgm-nexus' ) ),
            'cgm_igdb'         => array( 'CGM Nexus', array( 'cgm-nexus' ) ),
            'cgm_jobs'         => array( 'CGM Nexus', array( 'cgm-nexus' ) ),
            'cgm_outbox'       => array( 'CGM Nexus', array( 'cgm-nexus' ) ),
            'cgm_gl'           => array( 'CGM Nexus', array( 'cgm-nexus' ) ),
            'nx_'              => array( 'CGM Nexus', array( 'cgm-nexus' ) ),
            'pfc'              => array( 'Performance Console', array( 'performance-console' ) ),
            'popularposts'     => array( 'WordPress Popular Posts', array( 'wordpress-popular-posts' ) ),
            'wpp_'             => array( 'WordPress Popular Posts', array( 'wordpress-popular-posts' ) ),
            'redirection'      => array( 'Redirection', array( 'redirection' ) ),
            'rank_math'        => array( 'Rank Math', array( 'seo-by-rank-math', 'seo-by-rank-math-pro' ) ),
            'yoast'            => array( 'Yoast SEO', array( 'wordpress-seo', 'wordpress-seo-premium' ) ),
            'wpseo'            => array( 'Yoast SEO', array( 'wordpress-seo', 'wordpress-seo-premium' ) ),
            'wsal'             => array( 'WP Activity Log', array( 'wp-security-audit-log', 'wp-security-audit-log-premium' ) ),
            'mclean'           => array( 'Media Cleaner', array( 'media-cleaner', 'media-cleaner-pro' ) ),
            'sb2'              => array( 'SEOBooster', array( 'seo-booster', 'seobooster', 'seo-booster-premium' ) ),
            'post_smtp'        => array( 'Post SMTP', array( 'post-smtp' ) ),
            'fsmpt'            => array( 'FluentSMTP', array( 'fluent-smtp' ) ),
            'wpcb_'            => array( 'WPCodeBox', array( 'wpcodebox2', 'wpcodebox' ) ),
            'woocommerce'      => array( 'WooCommerce', array( 'woocommerce' ) ),
            'wc_'              => array( 'WooCommerce', array( 'woocommerce' ) ),
            'yarpp'            => array( 'YARPP', array( 'yet-another-related-posts-plugin' ) ),
            'wordfence'        => array( 'Wordfence', array( 'wordfence' ) ),
            'bricks'           => array( 'Bricks', array() ),
            'elementor'        => array( 'Elementor', array( 'elementor', 'elementor-pro' ) ),
            'fs_accounts'      => array( 'Freemius (used by several plugins)', array() ),
        );
    }

    private static function core_names() {
        return array( 'posts', 'postmeta', 'options', 'users', 'usermeta', 'terms', 'termmeta', 'term_taxonomy', 'term_relationships', 'comments', 'commentmeta', 'links', 'cron', 'rewrite_rules', 'user_roles', 'active_plugins', 'recently_edited', 'uninstall_plugins', 'update_plugins', 'update_themes', 'update_core', 'can_compress_scripts', 'theme_roots', 'wp_user_roles' );
    }

    /**
     * Which plugin a table or option most likely belongs to, judged by its name.
     *
     * @return array{label:string,active:?bool} active is null when it is unknown or does not apply.
     */
    public static function owner( $name, $is_table = false, $active = null ) {
        global $wpdb;
        $name = strtolower( (string) $name );
        if ( $is_table && isset( $wpdb->base_prefix ) && 0 === strpos( $name, strtolower( $wpdb->base_prefix ) ) ) { $name = substr( $name, strlen( $wpdb->base_prefix ) ); }
        $name = preg_replace( '/^_(site_)?transient_(timeout_)?/', '', $name );
        $name = ltrim( $name, '_' );
        if ( in_array( $name, self::core_names(), true ) || 0 === strpos( $name, 'theme_mods_' ) || 0 === strpos( $name, 'widget_' ) || 0 === strpos( $name, 'wp_' ) ) { return array( 'label' => 'WordPress', 'active' => null ); }
        $active = null === $active ? self::active_slugs() : $active;
        foreach ( self::known_owners() as $prefix => $owner ) {
            if ( 0 !== strpos( $name, $prefix ) ) { continue; }
            return array( 'label' => $owner[0], 'active' => $owner[1] ? (bool) array_intersect( $owner[1], $active ) : null );
        }
        $best = '';
        foreach ( $active as $slug ) {
            $key = str_replace( '-', '_', $slug );
            if ( strlen( $key ) >= 4 && 0 === strpos( str_replace( '-', '_', $name ), $key ) && strlen( $slug ) > strlen( $best ) ) { $best = $slug; }
        }
        return $best ? array( 'label' => self::slug_label( $best ), 'active' => true ) : array( 'label' => '', 'active' => null );
    }

    private static function active_slugs() {
        static $slugs = null;
        if ( null !== $slugs ) { return $slugs; }
        $plugins = (array) get_option( 'active_plugins', array() );
        if ( is_multisite() ) { $plugins = array_merge( $plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) ); }
        $slugs = array_values( array_unique( array_map( static function ( $file ) { return strtolower( false !== strpos( $file, '/' ) ? dirname( $file ) : basename( $file, '.php' ) ); }, array_map( 'strval', $plugins ) ) ) );
        return $slugs;
    }

    private static function slug_label( $slug ) { return preg_replace_callback( '/\b(Cgm|Seo|Mcp|Wp|Smtp|Aawp)\b/', static function ( $m ) { return strtoupper( $m[0] ); }, ucwords( str_replace( array( '-', '_' ), ' ', (string) $slug ) ) ); }

    private static function component_label( $component, $family ) {
        list( $type, $slug ) = array_pad( explode( ':', (string) $component, 2 ), 2, '' );
        if ( 'core' !== $type && '' !== $slug ) { return self::slug_label( $slug ); }
        $guess = self::owner( $family );
        return $guess['label'] ? $guess['label'] : 'WordPress';
    }

    /* ── Telling people ─────────────────────────────────────────────────── */

    private static function incident_name( $key ) { return 'growth|' . $key; }

    /** Open an incident for each warning, and close the ones that are gone. */
    private static function publish( array $now, array $before, $inside ) {
        if ( ! $inside ) { PFC_Utils::begin_issue_collection( 'scan' ); }
        foreach ( $now as $key => $w ) {
            PFC_Utils::issue( 'database', $w['severity'], $w['title'], esc_html( $w['message'] ), $w['impact'], esc_html( $w['todo'] ), '', array( 'incident' => self::incident_name( $key ), 'component' => $w['component'], 'confidence' => 80 ) );
        }
        if ( ! $inside ) { PFC_Utils::end_issue_collection(); }
        foreach ( array_diff_key( $before, $now ) as $key => $w ) {
            PFC_Utils::set_incident_status( md5( sanitize_text_field( self::incident_name( $key ) ) ), 'resolved' );
        }
    }

    private static function maybe_email( array $state ) {
        $settings = self::settings();
        $current  = array_keys( $state['warnings'] );
        // Forget what has been solved, so it is reported again if it comes back.
        $state['emailed'] = array_values( array_intersect( (array) $state['emailed'], $current ) );
        if ( ! $settings['email'] ) { return $state; }
        $new = array_diff( $current, $state['emailed'] );
        if ( ! $new ) { return $state; }
        $to    = is_email( $settings['email_to'] ) ? $settings['email_to'] : get_option( 'admin_email' );
        $lines = array();
        foreach ( $new as $key ) { $w = $state['warnings'][ $key ]; $lines[] = $w['title'] . "\n" . $w['message'] . "\nWhat to do: " . $w['todo']; }
        $body = implode( "\n\n", $lines ) . "\n\n" . admin_url( 'options-general.php?page=pfc&view=database#growth-watch' );
        /* translators: %s: site name */
        if ( wp_mail( $to, sprintf( __( 'Early warning for %s', 'performance-console' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ), $body ) ) { $state['emailed'] = $current; }
        return $state;
    }

    /** Daily clean-up of expired temporary data, when switched on. WordPress skips these rows while an object cache is active. */
    private static function maybe_clean() {
        if ( ! self::settings()['clean'] ) { return; }
        $state = self::state();
        if ( ( $state['cleaned']['day'] ?? '' ) === gmdate( 'Y-m-d' ) ) { return; }
        $deleted = 0;
        $until   = microtime( true ) + 15;
        do {
            $result = PFC_Database_Repair::delete_expired_transient_rows( 500 );
            $deleted += $result;
        } while ( $result >= 500 && microtime( true ) < $until );
        $state['cleaned'] = array( 'day' => $result >= 500 ? '' : gmdate( 'Y-m-d' ), 'at' => time(), 'deleted' => $deleted );
        update_option( self::STATE, $state, false );
    }

    public static function site_health( $tests ) {
        $tests['direct']['pfc_growth'] = array( 'label' => 'Database growth', 'test' => array( __CLASS__, 'site_health_result' ) );
        return $tests;
    }

    public static function site_health_result() {
        $state  = self::state();
        $worst  = $state['warnings'] ? reset( $state['warnings'] ) : null;
        $result = array( 'label' => 'The database is not growing out of hand', 'status' => 'good', 'badge' => array( 'label' => 'Performance', 'color' => 'blue' ), 'description' => '<p>Performance Console checks table sizes every day.</p>', 'actions' => '', 'test' => 'pfc_growth' );
        if ( $worst ) {
            $result['label']       = $worst['title'];
            $result['status']      = in_array( $worst['severity'], array( 'critical', 'high' ), true ) ? 'critical' : 'recommended';
            $result['description'] = '<p>' . esc_html( $worst['message'] ) . ' ' . esc_html( $worst['todo'] ) . '</p>';
            $result['actions']     = '<a href="' . esc_url( admin_url( 'options-general.php?page=pfc&view=database#growth-watch' ) ) . '">Open Performance Console</a>';
        }
        return $result;
    }

    /** Names of tables and sizes only, for the AI connection. */
    public static function summary() {
        $state = self::state();
        $rows  = array_slice( $state['tables'], 0, 10 );
        return array(
            'checked_at' => $state['checked_at'] ? gmdate( 'c', $state['checked_at'] ) : null,
            'warnings'   => array_map( static function ( $key, $w ) { return array( 'type' => explode( ':', $key )[0], 'severity' => $w['severity'], 'title' => 0 === strpos( $key, 'option:' ) || 0 === strpos( $key, 'writer:' ) ? null : $w['title'] ); }, array_keys( $state['warnings'] ), $state['warnings'] ),
            'tables'     => array_map( static function ( $t ) { return array( 'name' => $t['name'], 'used_bytes' => $t['used'], 'unused_bytes' => $t['free'], 'change_bytes' => $t['used_change'] + $t['free_change'], 'days' => $t['days'] ); }, $rows ),
            'options'    => array_intersect_key( $state['options'], array_flip( array( 'count', 'bytes', 'temporary', 'temporary_bytes', 'expired' ) ) ),
        );
    }

    /* ── Screen ─────────────────────────────────────────────────────────── */

    public static function post() {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Permission denied.', '', array( 'response' => 403 ) ); }
        check_admin_referer( 'pfc_growth' );
        if ( isset( $_POST['save'] ) ) {
            $email = sanitize_email( wp_unslash( $_POST['email_to'] ?? '' ) );
            update_option( self::SETTINGS, array( 'email' => ! empty( $_POST['email'] ), 'email_to' => $email, 'clean' => ! empty( $_POST['clean'] ) ), false );
            $done = 'saved';
        } else {
            PFC_REST::load_diagnostics();
            self::check( true );
            $done = 'checked';
        }
        wp_safe_redirect( admin_url( 'options-general.php?page=pfc&view=database&growth=' . $done . '#growth-watch' ) );
        exit;
    }

    private static function change( $bytes ) { return ( $bytes < 0 ? '−' : '+' ) . self::size( abs( $bytes ) ); }

    public static function render() {
        $state = self::state(); $settings = self::settings();
        $notice = sanitize_key( wp_unslash( $_GET['growth'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $label = array( 'critical' => 'Act now', 'high' => 'Act soon', 'warning' => 'Keep an eye on it' );
        $o = $state['options'];
        $tables = $state['tables'];
        usort( $tables, static function ( $a, $b ) { return max( $b['used_change'] + $b['free_change'], $b['free'] ) <=> max( $a['used_change'] + $a['free_change'], $a['free'] ); } );
        $days = $tables ? (int) $tables[0]['days'] : 0;
        ?>
        <h2 id="growth-watch">Early warnings</h2>
        <div class="pfc-box pfc-growth">
            <?php if ( 'saved' === $notice ): ?><div class="notice notice-success inline" role="status"><p>Settings saved.</p></div><?php endif; ?>
            <?php if ( 'checked' === $notice ): ?><div class="notice notice-success inline" role="status"><p>Check finished.</p></div><?php endif; ?>
            <div class="pfc-growth__head">
                <p><?php echo $state['checked_at'] ? 'Checked ' . esc_html( human_time_diff( $state['checked_at'] ) ) . ' ago. Quick checks run every hour and table sizes are read once a day.' : 'The first check runs within five minutes.'; ?></p>
                <form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post"><input type="hidden" name="action" value="pfc_growth"><?php wp_nonce_field( 'pfc_growth' ); ?><button class="button">Check now</button></form>
            </div>
            <?php if ( $state['checked_at'] && ! $state['warnings'] ): ?><p class="pfc-good"><strong>Nothing is heading for trouble.</strong></p><?php endif; ?>
            <?php if ( $state['warnings'] ): ?><ul class="pfc-growth__list"><?php foreach ( $state['warnings'] as $w ): ?>
                <li class="is-<?php echo esc_attr( $w['severity'] ); ?>"><strong class="pfc-<?php echo esc_attr( $w['severity'] ); ?>"><?php echo esc_html( $label[ $w['severity'] ] ); ?></strong><div><h3><?php echo esc_html( $w['title'] ); ?></h3><p><?php echo esc_html( $w['message'] ); ?></p><p><strong>What to do:</strong> <?php echo esc_html( $w['todo'] ); ?></p></div></li>
            <?php endforeach; ?></ul><?php endif; ?>

            <?php if ( $tables ): ?><details<?php echo $state['warnings'] ? '' : ' open'; ?>><summary>Which tables grow</summary><div>
                <?php if ( $days < 3 ): ?><p class="description">Sizes have been recorded since <?php echo $days ? esc_html( $days . ( 1 === $days ? ' day ago' : ' days ago' ) ) : 'today'; ?>. Growth is judged after three days.</p><?php endif; ?>
                <table class="widefat striped pfc-responsive-table"><thead><tr><th>Table</th><th>Data</th><th>Unused space</th><th><?php echo $days ? esc_html( 'Change in ' . $days . ( 1 === $days ? ' day' : ' days' ) ) : 'Change'; ?></th><th>Belongs to</th></tr></thead><tbody>
                <?php foreach ( array_slice( $tables, 0, 15 ) as $t ): ?><tr><td data-label="Table"><code><?php echo esc_html( $t['name'] ); ?></code></td><td data-label="Data"><?php echo esc_html( self::size( $t['used'] ) ); ?></td><td data-label="Unused space"><?php echo esc_html( self::size( $t['free'] ) ); ?></td><td data-label="Change"><?php echo $t['days'] ? esc_html( self::change( $t['used_change'] + $t['free_change'] ) ) : '—'; ?></td><td data-label="Belongs to"><?php echo esc_html( $t['owner'] ? $t['owner'] : 'Unknown' ); ?><?php if ( false === $t['owner_active'] ): ?> <small>(not active)</small><?php endif; ?></td></tr><?php endforeach; ?>
                </tbody></table></div></details><?php endif; ?>

            <?php if ( ! empty( $o['largest'] ) ): ?><details><summary>What is in wp_options</summary><div>
                <p><?php echo esc_html( number_format_i18n( $o['count'] ) . ' options, ' . self::size( $o['bytes'] ) . '. ' . number_format_i18n( $o['temporary'] ) . ' are temporary (' . self::size( $o['temporary_bytes'] ) . '), of which ' . number_format_i18n( $o['expired'] ) . ' have expired.' ); ?></p>
                <table class="widefat striped pfc-responsive-table"><thead><tr><th>Largest options</th><th>Size</th><th>Loaded on every page</th><th>Belongs to</th></tr></thead><tbody>
                <?php foreach ( $o['largest'] as $row ): ?><tr><td data-label="Option"><code><?php echo esc_html( $row['name'] ); ?></code></td><td data-label="Size"><?php echo esc_html( self::size( $row['bytes'] ) ); ?></td><td data-label="Loaded on every page"><?php echo $row['autoload'] ? 'Yes' : 'No'; ?></td><td data-label="Belongs to"><?php echo esc_html( $row['owner'] ? $row['owner'] : 'Unknown' ); ?><?php if ( false === $row['owner_active'] ): ?> <small>(not active)</small><?php endif; ?></td></tr><?php endforeach; ?>
                </tbody></table><p class="description">Only names and sizes are read, never the values. Owners are judged by name, so check before you remove anything.</p></div></details><?php endif; ?>

            <details><summary>What writes to wp_options</summary><div>
                <?php $writers = self::writers(); if ( ! $writers ): ?><p>Nothing recorded yet. A sample of requests is counted from now on.</p><?php else: ?>
                <table class="widefat striped pfc-responsive-table"><thead><tr><th>Option</th><th>Written by</th><th>Writes a day</th><th>Data written a day</th></tr></thead><tbody>
                <?php foreach ( $writers as $row ): ?><tr><td data-label="Option"><code><?php echo esc_html( $row['family'] ); ?></code></td><td data-label="Written by"><?php echo esc_html( $row['owner'] ); ?></td><td data-label="Writes a day"><?php echo esc_html( number_format_i18n( $row['writes'] ) ); ?></td><td data-label="Data written a day"><?php echo esc_html( self::size( $row['bytes'] ) ); ?></td></tr><?php endforeach; ?>
                </tbody></table><p class="description">Estimated from a sample. A <code>*</code> stands for an ID, so similar names are counted together. Plugins that write to the table directly, without WordPress functions, are not seen.</p><?php endif; ?></div></details>

            <details<?php echo 'saved' === $notice ? ' open' : ''; ?>><summary>Settings</summary><div><form class="pfc-form-stack" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post"><input type="hidden" name="action" value="pfc_growth"><input type="hidden" name="save" value="1"><?php wp_nonce_field( 'pfc_growth' ); ?>
                <label class="pfc-growth__check"><input type="checkbox" name="email" value="1"<?php checked( $settings['email'] ); ?>> <span>Email me when a new warning appears</span></label>
                <label>Send to<input type="email" name="email_to" value="<?php echo esc_attr( $settings['email_to'] ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>"></label>
                <label class="pfc-growth__check"><input type="checkbox" name="clean" value="1"<?php checked( $settings['clean'] ); ?>> <span>Remove expired temporary data from wp_options every day. WordPress stops doing this while an object cache such as Redis is active.</span></label>
                <?php if ( ! empty( $state['cleaned']['at'] ) ): ?><p class="description">Last clean-up: <?php echo esc_html( human_time_diff( $state['cleaned']['at'] ) ); ?> ago, <?php echo esc_html( number_format_i18n( $state['cleaned']['deleted'] ) ); ?> entries removed.</p><?php endif; ?>
                <button class="button button-primary">Save settings</button></form></div></details>
        </div>
        <?php
    }
}
