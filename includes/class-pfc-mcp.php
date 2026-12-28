<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Stateless MCP transport for redacted diagnostics and a reversible Heartbeat lever. */
final class PFC_MCP {
    private static $app_user = 0;
    private static $bearer_request = null;
    private static $allowed_request = null;
    private static $previous_user = null;
    private const VERSIONS = array( '2025-03-26', '2025-06-18', '2025-11-25' );

    public static function init() {
        add_action( 'application_password_did_authenticate', array( __CLASS__, 'authenticated' ), 10, 2 );
        add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
        add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'after_callbacks' ), 1, 3 );
        add_filter( 'rest_post_dispatch', array( __CLASS__, 'restore_user' ), 9999, 3 );
        add_filter( 'rest_pre_serve_request', array( __CLASS__, 'empty_response' ), 10, 4 );
    }

    public static function after_callbacks( $response, $handler, $request ) {
        if ( self::$bearer_request === $request && null !== self::$previous_user ) {
            wp_set_current_user( self::$previous_user );
            self::$previous_user = null;
            self::$bearer_request = null;
        }
        return $response;
    }

    public static function restore_user( $response, $server, $request ) {
        if ( '/pfc/v1/mcp' === $request->get_route() && $response instanceof WP_REST_Response ) {
            $data = $response->get_data();
            if ( is_array( $data ) && 'rest_invalid_json' === ( $data['code'] ?? '' ) ) {
                $response = self::error( null, -32700, 'Parse error.', 400 );
            }
            $response->header( 'Cache-Control', 'no-store, private' );
            $response->header( 'Allow', 'POST' );
        }
        if ( self::$bearer_request === $request && null !== self::$previous_user ) {
            wp_set_current_user( self::$previous_user );
            self::$previous_user = null;
            self::$bearer_request = null;
        }
        if ( self::$allowed_request === $request ) { self::$allowed_request = null; }
        return $response;
    }

    public static function authenticated( $user, $item ) {
        self::$app_user = (int) $user->ID;
    }

    public static function routes() {
        register_rest_route( 'pfc/v1', '/mcp', array(
            array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'handle' ), 'permission_callback' => array( __CLASS__, 'permission' ) ),
            array( 'methods' => 'GET,HEAD,DELETE', 'callback' => array( __CLASS__, 'no_stream' ), 'permission_callback' => array( __CLASS__, 'permission' ) ),
        ) );
    }

    private static function denied( $code, $message, $status ) {
        static $logged = false;
        if ( ( self::$app_user || self::$bearer_request ) && ! $logged ) {
            PFC_MCP_Access::log( 'permission', 'denied' );
            $logged = true;
        }
        return new WP_Error( $code, $message, array( 'status' => $status ) );
    }

    public static function permission( $request ) {
        if ( '/pfc/v1/mcp' !== $request->get_route() ) { return new WP_Error( 'pfc_mcp_route', 'Invalid route.', array( 'status' => 403 ) ); }
        if ( doing_filter( 'rest_post_dispatch' ) ) {
            return self::$allowed_request === $request ? true : new WP_Error( 'pfc_mcp_auth', 'Access denied.', array( 'status' => 401 ) );
        }
        if ( ! PFC_MCP_Access::flag( 'enabled' ) ) {
            return self::denied( 'pfc_mcp_disabled', 'MCP is disabled.', 404 );
        }
        $origin = $request->get_header( 'origin' );
        if ( null !== $origin ) {
            $a = wp_parse_url( $origin );
            $b = wp_parse_url( rest_url() );
            $port = static function ( $p ) { return isset( $p['port'] ) ? (int) $p['port'] : ( 'https' === strtolower( $p['scheme'] ?? '' ) ? 443 : 80 ); };
            if ( ! is_array( $a ) || ! is_array( $b ) || isset( $a['user'] ) || isset( $a['pass'] ) || isset( $a['query'] ) || isset( $a['fragment'] ) || ! empty( $a['path'] ) || strtolower( $a['scheme'] ?? '' ) !== strtolower( $b['scheme'] ?? '' ) || strtolower( $a['host'] ?? '' ) !== strtolower( $b['host'] ?? '' ) || $port( $a ) !== $port( $b ) ) {
                return self::denied( 'pfc_mcp_origin', 'Origin rejected.', 403 );
            }
        }
        if ( $request->get_header( 'x-http-method-override' ) ) { return self::denied( 'pfc_mcp_transport', 'Method overrides are unsupported.', 400 ); }
        foreach ( array( '_jsonp', '_envelope', '_method' ) as $key ) {
            if ( null !== $request->get_param( $key ) ) { return self::denied( 'pfc_mcp_transport', 'REST overrides are unsupported.', 400 ); }
        }
        $authorization = (string) $request->get_header( 'authorization' );
        if ( preg_match( '/^Bearer(?:\s|$)/i', $authorization ) ) {
            if ( self::$bearer_request !== $request ) {
                $uid = class_exists( 'PFC_MCP_Tokens' ) ? (int) PFC_MCP_Tokens::authenticate( $request ) : 0;
                if ( ! $uid ) { return self::denied( 'pfc_mcp_auth', 'Invalid bearer credential.', 401 ); }
                self::$previous_user = get_current_user_id();
                self::$bearer_request = $request;
                wp_set_current_user( $uid );
            }
            $auth_user = get_current_user_id();
        } else {
            $auth_user = self::$app_user;
        }
        if ( ! $auth_user || $auth_user !== get_current_user_id() || 'blocked' === PFC_MCP_Access::level( $auth_user ) ) {
            return self::denied( 'pfc_mcp_auth', 'An authorized credential is required.', 401 );
        }
        self::$allowed_request = $request;
        return true;
    }

    public static function no_stream() {
        $r = new WP_REST_Response( null, 405 );
        $r->header( 'Allow', 'POST' );
        $r->header( 'Cache-Control', 'no-store, private' );
        return $r;
    }

    public static function empty_response( $served, $result, $request, $server ) {
        if ( '/pfc/v1/mcp' === $request->get_route() && ! headers_sent() ) { header( 'Cache-Control: no-store, private' ); }
        if ( '/pfc/v1/mcp' === $request->get_route() && in_array( $result->get_status(), array( 202, 405 ), true ) ) { return true; }
        return $served;
    }

    private static function response( $data, $status = 200 ) {
        $r = new WP_REST_Response( $data, $status );
        $r->header( 'Cache-Control', 'no-store, private' );
        return $r;
    }

    private static function error( $id, $code, $message, $status = 200 ) {
        return self::response( array( 'jsonrpc' => '2.0', 'id' => $id, 'error' => array( 'code' => $code, 'message' => $message ) ), $status );
    }

    private static function writes() {
        return PFC_MCP_Access::flag( 'writes' ) && 'write' === PFC_MCP_Access::level( get_current_user_id() );
    }

    private static function scans() {
        return PFC_MCP_Access::flag( 'scans' ) && in_array( PFC_MCP_Access::level( get_current_user_id() ), array( 'scan', 'write' ), true );
    }

    private static function redact_issue( $issue ) {
                    $guidance = array(
                        'cron' => 'Verify cron spawning and review overdue jobs.',
                        'jobs' => 'Review overdue and failed scheduled jobs.',
                        'database' => 'Review database health in Performance Console.',
                        'cache' => 'Verify cache configuration and hit rates.',
                        'frontend' => 'Review frontend performance measurements.',
                        'system' => 'Review server configuration and error logs.',
                        'errors' => 'Review recent error logs securely.',
                        'filesystem' => 'Review filesystem permissions and available space.',
                        'hooks' => 'Profile expensive hooks before changing callbacks.',
                        'http' => 'Review slow outbound requests and their owners.',
                        'plugin' => 'Review the affected plugin in Performance Console.',
                        'regression' => 'Compare recent changes with the baseline.',
                        'request' => 'Profile the affected request.',
                        'save' => 'Review save request profiling.',
                        'server' => 'Review server resource configuration.',
                        'wordpress' => 'Review WordPress configuration.',
                        'action_scheduler' => 'Review failed and overdue scheduled actions.',
                    );
                    $safe_titles = array(
                        'Action Scheduler has a large failed queue',
                        'Action Scheduler has many past-due actions',
                        'Action Scheduler log table is very large',
                        'Active plugin requires a newer PHP version',
                        'Active plugin requires a newer WordPress version',
                        'Aria page-cache hit rate is low',
                        'Auto-increment column is approaching its numeric limit',
                        'Autoloaded options are elevated',
                        'Autoloaded options are oversized',
                        'Core database index appears to be missing',
                        'Cron hook has many repeated scheduled instances',
                        'Cron schedule option is abnormally large',
                        'Database connection capacity has been close to exhaustion',
                        'Database connections are being aborted frequently',
                        'Database integrity check reported a problem',
                        'Database reports a damaged table',
                        'Database sessions are waiting on locks',
                        'Database tables use several collations',
                        'Database time dominates a request',
                        'Database time is elevated on a request',
                        'Deep query timing is blocked by configuration',
                        'Duplicate frontend resource URLs detected',
                        'Extremely high query count on a request',
                        'Fatal PHP error during sampled request',
                        'Few below-the-fold images explicitly use lazy loading',
                        'Filesystem is low on free space',
                        'Frontend diagnostic request failed',
                        'Frontend route has elevated response time',
                        'Frontend route responds slowly to a local HTTP probe',
                        'HTML document is unusually large',
                        'HTML has a very large DOM estimate',
                        'High query count on a request',
                        'Hook has an unusually high callback count',
                        'InnoDB blocker/waiter relationship detected',
                        'InnoDB buffer pool hit rate is low',
                        'InnoDB currently has row-lock waits',
                        'InnoDB lock waits are active',
                        'InnoDB purge history is very large',
                        'InnoDB reports a recent deadlock',
                        'InnoDB reports a recent foreign-key error',
                        'Large WP-Cron backlog',
                        'Large amount of inline CSS',
                        'Large amount of inline JavaScript',
                        'Large autoloaded option has not been observed in sampled requests',
                        'Large database tables have no primary key',
                        'Large number of expired transients',
                        'Large number of stylesheet requests',
                        'Large table is not using InnoDB',
                        'Long-running InnoDB transaction is open',
                        'Long-running database query is active',
                        'MEMORY table is approaching max_heap_table_size',
                        'Many MySQL temporary tables are spilling to disk',
                        'Many images do not declare width and height',
                        'Many potentially render-blocking scripts are in the document head',
                        'Many third-party resources are loaded',
                        'MyISAM key-cache hit rate is low',
                        'MySQL is performing joins without usable indexes',
                        'MySQL is recording many slow queries',
                        'No persistent object cache is active',
                        'OPcache has restarted or is pending a restart',
                        'OPcache memory is nearly full',
                        'OPcache script table is nearly full',
                        'Object cache round-trip is slow',
                        'Object-cache hit rate is low on the scan request',
                        'Outbound HTTP calls add substantial request latency',
                        'PHP OPcache is disabled',
                        'PHP/WordPress error log is very large',
                        'PHP/WordPress errors may be displayed in production',
                        'Persistent object cache failed a set/get round-trip',
                        'Plugin appears to own a large autoload footprint',
                        'Plugin appears to own a very large database footprint',
                        'Plugin loads a very large PHP file graph',
                        'Plugin registers an unusually large number of callbacks',
                        'Request is close to its PHP memory limit',
                        'Request performance regression detected',
                        'Required WordPress table is missing',
                        'Rewrite rules option is extremely large',
                        'SAVEQUERIES is enabled globally',
                        'Slow PHP request',
                        'Slow WordPress save',
                        'Table has exact duplicate indexes',
                        'Table has substantial reclaimable/fragmented space',
                        'Table-level lock contention is elevated',
                        'Very frequent WP-Cron recurrence',
                        'Very high frontend asset/request count',
                        'Very slow PHP request',
                        'WP-Cron contains severely overdue events',
                        'WP_CACHE is enabled without an advanced-cache.php drop-in',
                        'WordPress Recovery Mode has paused a plugin',
                        'WordPress Site Health could not confirm effective page caching',
                        'WordPress core database column definition does not match core',
                        'WordPress core database column is missing',
                        'WordPress core index definition does not match core',
                        'object-cache.php exists but WordPress is not using an external object cache',
                    );
                        $area = sanitize_key( $issue['area'] ?? '' );
                        $severity = sanitize_key( $issue['severity'] ?? '' );
                        return array(
                            'id' => (int) ( $issue['id'] ?? 0 ),
                            'area' => isset( $guidance[ $area ] ) ? $area : 'other',
                            'severity' => in_array( $severity, array( 'critical', 'high', 'warning', 'info', 'low', 'medium' ), true ) ? $severity : 'unknown',
                            'guidance' => $guidance[ $area ] ?? 'Review the issue in Performance Console.',
                            'title' => in_array( $issue['title'] ?? '', $safe_titles, true ) ? $issue['title'] : null,
                            'incident_key' => hash_hmac( 'sha256', (string) ( ! empty( $issue['incident_key'] ) ? $issue['incident_key'] : 'row-' . (int) $issue['id'] ), wp_salt( 'auth' ) ),
                            'occurrences' => (int) ( $issue['occurrences'] ?? 0 ),
                            'evidence_count' => (int) ( $issue['evidence_count'] ?? 0 ),
                        );
    }

    private static function tools() {
        $empty = array( 'type' => 'object', 'properties' => (object) array(), 'additionalProperties' => false );
        $preview = array( 'type' => 'object', 'properties' => array(
            'enabled' => array( 'type' => 'boolean' ),
            'interval' => array( 'type' => 'integer', 'minimum' => 15, 'maximum' => 120 ),
        ), 'required' => array( 'enabled', 'interval' ), 'additionalProperties' => false );
        $apply = array( 'type' => 'object', 'properties' => array(
            'token' => array( 'type' => 'string' ),
            'confirmed' => array( 'type' => 'boolean', 'const' => true ),
        ), 'required' => array( 'token', 'confirmed' ), 'additionalProperties' => false );
        $tools = array( array( 'name' => 'pfc_diagnostics', 'description' => 'Read redacted current health and cached findings.', 'inputSchema' => $empty ) );
        $tools[] = array( 'name' => 'pfc_issues', 'description' => 'Page through redacted open issues.', 'inputSchema' => array(
            'type' => 'object', 'properties' => array( 'cursor' => array( 'type' => 'integer', 'minimum' => 1 ) ), 'additionalProperties' => false,
        ) );
        if ( self::scans() ) {
            $tools[] = array( 'name' => 'pfc_scan', 'description' => 'Run a production-safe scan subject to a cooldown.', 'inputSchema' => $empty );
        }
        // 3.7.0 Clean-up Centre and Slow admin page.
        $tools[] = array( 'name' => 'pfc_cleanup_status', 'description' => 'Clean-up tasks with their safety, running and recent clean-up jobs, server load, and the wp_postmeta report (largest metadata keys and who writes them).', 'inputSchema' => $empty );
        $tools[] = array( 'name' => 'pfc_page_profiles', 'description' => 'Results of recent Slow admin page captures (armed in Performance → Profiling): time by plugin, hook, callback, query and outbound request.', 'inputSchema' => $empty );
        if ( self::scans() ) {
            $tools[] = array( 'name' => 'pfc_meta_report_start', 'description' => 'Start the read-only background report of what fills wp_postmeta. Read it with pfc_cleanup_status when it finishes.', 'inputSchema' => $empty );
        }
        if ( self::writes() ) {
            $tools[] = array( 'name' => 'pfc_cleanup_start', 'description' => 'Queue background clean-up. task: "all_safe" or one task ID from pfc_cleanup_status. Tasks marked "review" (old revisions, old trash, embed caches) need confirmed: true after the user agreed. Removing tables or metadata keys is only possible in wp-admin.', 'inputSchema' => array(
                'type' => 'object', 'properties' => array( 'task' => array( 'type' => 'string' ), 'confirmed' => array( 'type' => 'boolean' ) ), 'required' => array( 'task' ), 'additionalProperties' => false,
            ) );
            $tools[] = array( 'name' => 'pfc_cleanup_stop', 'description' => 'Stop queued and running clean-up jobs.', 'inputSchema' => $empty );
            $tools[] = array( 'name' => 'pfc_lever_preview', 'description' => 'Preview a reversible Heartbeat setting change.', 'inputSchema' => $preview );
            $tools[] = array( 'name' => 'pfc_lever_apply', 'description' => 'Apply a confirmed, unexpired Heartbeat preview.', 'inputSchema' => $apply );
        }
        return $tools;
    }

    private static function binding() {
        $credential = self::$bearer_request
            ? 'bearer:' . (string) PFC_MCP_Tokens::binding()
            : ( self::$app_user
            ? 'app:' . ( function_exists( 'rest_get_authenticated_app_password' ) ? (string) rest_get_authenticated_app_password() : '' )
            : '');
        return array( 'purpose' => 'pfc-heartbeat-preview-v1', 'blog' => get_current_blog_id(), 'site' => hash( 'sha256', home_url( '/' ) ), 'app' => hash( 'sha256', $credential ) );
    }

    public static function handle( $request ) {
        $body = $request->get_body();
        if ( strlen( $body ) > 16384 ) { return self::dispatch( $request ); }
        $obj = json_decode( $body );
        if ( is_array( $obj ) ) { return self::dispatch( $request ); }
        $event = 'unknown';
        if ( is_object( $obj ) && ! property_exists( $obj, 'id' ) ) { $event = 'notification'; }
        if ( is_object( $obj ) && property_exists( $obj, 'id' ) ) {
            $method = $obj->method ?? '';
            if ( in_array( $method, array( 'initialize', 'ping', 'tools/list' ), true ) ) { $event = $method; }
            if ( 'tools/call' === $method && in_array( $obj->params->name ?? '', array( 'pfc_diagnostics', 'pfc_issues', 'pfc_scan', 'pfc_lever_preview', 'pfc_lever_apply', 'pfc_cleanup_status', 'pfc_page_profiles', 'pfc_meta_report_start', 'pfc_cleanup_start', 'pfc_cleanup_stop' ), true ) ) { $event = $obj->params->name; }
        }
        $response = self::dispatch( $request );
        $data = $response->get_data();
        $outcome = isset( $data['error'] ) || $response->get_status() >= 400 ? 'error' : 'success';
        if ( ( 'pfc_scan' === $event && ! self::scans() ) || ( in_array( $event, array( 'pfc_lever_preview', 'pfc_lever_apply' ), true ) && ! self::writes() ) ) { $outcome = 'denied'; }
        $change_id = 0;
        if ( 'pfc_lever_apply' === $event && 'success' === $outcome ) {
            $content = json_decode( $data['result']['content'][0]['text'] ?? '', true );
            $change_id = (int) ( $content['change_id'] ?? 0 );
        }
        PFC_MCP_Access::log( $event, $outcome, $change_id );
        return $response;
    }

    private static function dispatch( $request ) {
        $type = strtolower( trim( explode( ';', (string) $request->get_header( 'content-type' ) )[0] ) );
        if ( 'application/json' !== $type ) { return self::error( null, -32600, 'JSON content type required.', 415 ); }
        $body = $request->get_body();
        if ( strlen( $body ) > 16384 ) { return self::error( null, -32600, 'Request too large.', 413 ); }
        $obj = json_decode( $body );
        if ( JSON_ERROR_NONE !== json_last_error() ) { return self::error( null, -32700, 'Parse error.', 400 ); }
        if ( is_array( $obj ) ) {
            $protocol = $request->get_header( 'mcp-protocol-version' );
            if ( ! $obj || count( $obj ) > 8 || ( $protocol && '2025-03-26' !== $protocol ) ) {
                return self::error( null, -32600, 'Invalid batch.', 400 );
            }
            foreach ( $obj as $item ) {
                if ( ! is_object( $item ) || ( $item->method ?? '' ) === 'initialize' ) { return self::error( null, -32600, 'Invalid batch.', 400 ); }
            }
            $results = array();
            foreach ( $obj as $item ) {
                $part = clone $request;
                $part->set_body( wp_json_encode( $item ) );
                $response = self::handle( $part );
                if ( 202 !== $response->get_status() ) { $results[] = $response->get_data(); }
            }
            return $results ? self::response( $results ) : self::response( null, 202 );
        }
        if ( ! is_object( $obj ) || '2.0' !== ( $obj->jsonrpc ?? '' ) || ! isset( $obj->method ) || ! is_string( $obj->method ) || ( property_exists( $obj, 'id' ) && ! is_string( $obj->id ) && ! is_int( $obj->id ) ) ) {
            return self::error( null, -32600, 'Invalid request.', 400 );
        }
        $protocol = $request->get_header( 'mcp-protocol-version' );
        if ( 'initialize' !== $obj->method && $protocol && ! in_array( $protocol, self::VERSIONS, true ) ) { return self::error( $obj->id ?? null, -32600, 'Unsupported protocol version.', 400 ); }
        $id = $obj->id ?? null;
        if ( ! property_exists( $obj, 'id' ) ) { return self::response( null, 202 ); }
        $params = $obj->params ?? (object) array();
        if ( ! is_object( $params ) ) { return self::error( $id, -32602, 'Invalid parameters.' ); }
        switch ( $obj->method ) {
            case 'initialize':
                if ( ! isset( $params->protocolVersion ) || ! is_string( $params->protocolVersion ) || '' === trim( $params->protocolVersion ) ) {
                    return self::error( $id, -32602, 'A protocol version is required.' );
                }
                $version = $params->protocolVersion ?? '';
                $version = in_array( $version, self::VERSIONS, true ) ? $version : '2025-11-25';
                $result = array( 'protocolVersion' => $version, 'capabilities' => array( 'tools' => (object) array() ), 'serverInfo' => array( 'name' => 'performance-console', 'version' => PFC_VERSION ) );
                break;
            case 'ping': $result = (object) array(); break;
            case 'tools/list': $result = array( 'tools' => self::tools() ); break;
            case 'tools/call':
                $name = $params->name ?? '';
                $args = $params->arguments ?? (object) array();
                if ( ! is_object( $args ) ) { return self::error( $id, -32602, 'Invalid arguments.' ); }
                $args = (array) $args;
                if ( 'pfc_scan' === $name && ! $args && self::scans() ) {
                    $lock = 'pfc_mcp_scan_lock';
                    if ( ! add_option( $lock, time(), '', false ) ) {
                        $last = (int) get_option( $lock );
                        if ( $last > time() - 300 || ! delete_option( $lock ) || ! add_option( $lock, time(), '', false ) ) {
                            return self::error( $id, -32602, 'Scan cooldown active. Retry after five minutes.' );
                        }
                    }
                    PFC_REST::load_diagnostics();
                    PFC_Scanner::scan( false, false );
                    $name = 'pfc_diagnostics';
                }
                if ( 'pfc_issues' === $name ) {
                    if ( count( $args ) > 1 || ( $args && ( ! isset( $args['cursor'] ) || ! is_int( $args['cursor'] ) || $args['cursor'] < 1 ) ) ) {
                        return self::error( $id, -32602, 'Invalid cursor.' );
                    }
                    global $wpdb;
                    $table = PFC_Utils::table( 'issues' );
                    $sql = isset( $args['cursor'] )
                        ? $wpdb->prepare( "SELECT id,area,severity,title,incident_key,occurrence_count FROM {$table} WHERE status=%s AND id<%d ORDER BY id DESC LIMIT 26", 'open', $args['cursor'] )
                        : $wpdb->prepare( "SELECT id,area,severity,title,incident_key,occurrence_count FROM {$table} WHERE status=%s ORDER BY id DESC LIMIT 26", 'open' );
                    $rows = $wpdb->get_results( $sql, ARRAY_A );
                    if ( $wpdb->last_error || ! is_array( $rows ) ) { return self::error( $id, -32603, 'Issue lookup failed.' ); }
                    $more = count( $rows ) > 25;
                    $rows = array_slice( $rows, 0, 25 );
                    $data = array( 'issues' => array(), 'next_cursor' => $more ? (int) $rows[24]['id'] : null );
                    foreach ( $rows as $row ) {
                        $row['occurrences'] = (int) ( $row['occurrence_count'] ?? 0 );
                        $row['evidence_count'] = 1;
                        $data['issues'][] = self::redact_issue( $row );
                    }
                } elseif ( 'pfc_diagnostics' === $name && ! $args ) {
                    require_once PFC_DIR . 'includes/class-pfc-scanner.php';
                    $scan = PFC_Scanner::cached_scan();
                    $summary = array( 'available' => ! empty( $scan ), 'cached_scan_metrics' => array() );
                    foreach ( array( 'autoload_bytes' => $scan['autoload']['total_bytes'] ?? null, 'cron_events' => $scan['cron']['events'] ?? null ) as $key => $value ) {
                        if ( is_numeric( $value ) ) { $summary['cached_scan_metrics'][ $key ] = (int) $value; }
                    }
                    $summary['heartbeat'] = PFC_Runtime_Levers::state()['heartbeat'];
                    $summary['cached_scan_generated_at'] = isset( $scan['generated_at'] ) ? sanitize_text_field( $scan['generated_at'] ) : null;
                    PFC_REST::load_diagnostics();
                    $jobs = PFC_Job_Health::inspect( false, false );
                    foreach ( array( 'events', 'overdue', 'severely_overdue' ) as $key ) {
                        $summary['cron'][ $key ] = (int) ( $jobs['cron'][ $key ] ?? 0 );
                    }
                    foreach ( array( 'available', 'bounded', 'pending', 'failed', 'in_progress', 'past_due', 'sample_pending', 'sample_failed' ) as $key ) {
                        if ( isset( $jobs['action_scheduler'][ $key ] ) ) { $summary['action_scheduler'][ $key ] = $jobs['action_scheduler'][ $key ]; }
                    }
                    $summary['action_scheduler']['query_error'] = ! empty( $jobs['action_scheduler']['query_error'] );
                    global $wpdb;
                    $values = function_exists( 'wp_autoload_values_to_autoload' ) ? wp_autoload_values_to_autoload() : array( 'yes' );
                    if ( ! is_array( $values ) || ! $values ) { $values = array( 'yes' ); }
                    $placeholders = implode( ',', array_fill( 0, count( $values ), '%s' ) );
                    $sql = $wpdb->prepare( "SELECT COUNT(*) option_count, COALESCE(SUM(LENGTH(option_value)),0) bytes FROM {$wpdb->options} WHERE autoload IN ({$placeholders})", $values );
                    $row = $wpdb->get_row( $sql, ARRAY_A );
                    $summary['autoload'] = $wpdb->last_error || ! is_array( $row ) ? null : PFC_Autoload_Budget::status( $row['bytes'], $row['option_count'] );
                    global $wp_version;
                    $summary['runtime'] = array( 'php' => PHP_VERSION, 'wordpress' => (string) $wp_version, 'persistent_cache' => (bool) wp_using_ext_object_cache(), 'debug' => defined( 'WP_DEBUG' ) && WP_DEBUG );
                    $summary['cached_error_groups'] = count( (array) ( $scan['system']['errors']['findings'] ?? array() ) );
                    $summary['issues'] = array();
                    foreach ( PFC_Utils::incidents( array( 'open' ), 20 ) as $issue ) {
                        $summary['issues'][] = self::redact_issue( $issue );
                    }
                    $summary['growth'] = PFC_Growth::summary();
                    $data = $summary;
                } elseif ( 'pfc_cleanup_status' === $name && ! $args ) {
                    $data = PFC_Cleanup::status();
                    $data['tasks'] = array();
                    foreach ( PFC_Cleanup::tasks() as $task_id => $t ) { $data['tasks'][] = array( 'id' => $task_id, 'label' => $t[0], 'removes' => $t[1], 'safety' => $t[2] ); }
                    $data['postmeta_report'] = PFC_Cleanup::report_rows( 40 );
                    $data['leftover_tables'] = PFC_Cleanup::leftover_tables();
                } elseif ( 'pfc_page_profiles' === $name && ! $args ) {
                    $data = array( 'captures' => PFC_Page_Capture::captures() );
                } elseif ( self::scans() && 'pfc_meta_report_start' === $name && ! $args ) {
                    $queued = PFC_Cleanup::queue( array( 'meta_report' ) );
                    if ( is_wp_error( $queued ) ) { return self::error( $id, -32603, $queued->get_error_message() ); }
                    $data = array( 'queued' => $queued, 'note' => 'Runs in the background; read the result with pfc_cleanup_status.' );
                } elseif ( self::writes() && 'pfc_cleanup_start' === $name ) {
                    $task  = sanitize_key( (string) ( $args['task'] ?? '' ) );
                    $tasks = PFC_Cleanup::tasks();
                    if ( 'all_safe' === $task ) {
                        $queued = PFC_Cleanup::queue( PFC_Cleanup::safe_tasks() );
                    } elseif ( isset( $tasks[ $task ] ) && ( 'safe' === $tasks[ $task ][2] || true === ( $args['confirmed'] ?? false ) ) ) {
                        $queued = PFC_Cleanup::queue( array( $task ) );
                    } else {
                        return self::error( $id, -32602, isset( $tasks[ $task ] ) ? 'This task removes data a person may want: ask the user, then send confirmed: true.' : 'Unknown clean-up task.' );
                    }
                    if ( is_wp_error( $queued ) ) { return self::error( $id, -32603, $queued->get_error_message() ); }
                    $data = array( 'queued' => $queued ) + PFC_Cleanup::status();
                } elseif ( self::writes() && 'pfc_cleanup_stop' === $name && ! $args ) {
                    PFC_Cleanup::stop();
                    $data = PFC_Cleanup::status();
                } elseif ( self::writes() && 'pfc_lever_preview' === $name ) {
                    if ( count( $args ) !== 2 || ! isset( $args['enabled'], $args['interval'] ) || ! is_bool( $args['enabled'] ) || ! is_int( $args['interval'] ) || $args['interval'] < 15 || $args['interval'] > 120 ) { return self::error( $id, -32602, 'Invalid heartbeat settings.' ); }
                    $before = PFC_Runtime_Levers::state();
                    $after = $before;
                    $after['heartbeat'] = array( 'enabled' => $args['enabled'], 'interval' => $args['interval'] );
                    $payload = base64_encode( wp_json_encode( array( 'before' => $before, 'after' => $after, 'user' => get_current_user_id(), 'binding' => self::binding(), 'expires' => time() + 300 ) ) );
                    $data = array( 'before' => $before['heartbeat'], 'after' => $after['heartbeat'], 'side_effects' => 'When enabled, sets the Heartbeat interval and disables Heartbeat for logged-out visitors. Saving flushes caches.', 'token' => $payload . '.' . hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) ) );
                } elseif ( self::writes() && 'pfc_lever_apply' === $name ) {
                    if ( count( $args ) !== 2 || true !== ( $args['confirmed'] ?? false ) || ! is_string( $args['token'] ?? null ) ) { return self::error( $id, -32602, 'Confirmation and token required.' ); }
                    $parts = explode( '.', $args['token'] );
                    if ( 2 !== count( $parts ) || ! hash_equals( hash_hmac( 'sha256', $parts[0], wp_salt( 'auth' ) ), $parts[1] ) ) { return self::error( $id, -32602, 'Invalid preview.' ); }
                    $p = json_decode( base64_decode( $parts[0], true ), true );
                    if ( ! is_array( $p ) || ( $p['user'] ?? 0 ) !== get_current_user_id() || ( $p['binding'] ?? null ) !== self::binding() || ( $p['expires'] ?? 0 ) < time() || ( $p['before'] ?? null ) !== PFC_Runtime_Levers::state() || ! isset( $p['after'] ) ) { return self::error( $id, -32602, 'Preview expired or state changed.' ); }
                    $saved = PFC_Runtime_Levers::save( $p['after'], true );
                    if ( is_wp_error( $saved ) ) { return self::error( $id, -32603, 'Change failed.' ); }
                    if ( PFC_Runtime_Levers::state() !== $p['after'] || ( ! empty( $saved['changed'] ) && empty( $saved['change_id'] ) ) ) { return self::error( $id, -32603, 'Change or audit could not be verified. Review the admin console.' ); }
                    $data = array( 'ok' => (bool) $saved['ok'], 'changed' => (bool) $saved['changed'], 'change_id' => (int) $saved['change_id'], 'heartbeat' => $saved['state']['heartbeat'] );
                } else { return self::error( $id, -32602, 'Unknown tool or invalid arguments.' ); }
                $result = array( 'content' => array( array( 'type' => 'text', 'text' => wp_json_encode( $data ) ) ), 'isError' => false );
                break;
            default: return self::error( $id, -32601, 'Method not found.' );
        }
        return self::response( array( 'jsonrpc' => '2.0', 'id' => $id, 'result' => $result ) );
    }
}
