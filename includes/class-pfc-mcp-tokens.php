<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Site-local, MCP-only credentials. Only a digest of each random secret is stored. */
final class PFC_MCP_Tokens {
    private static $binding = '';
    public static function binding() { return self::$binding; }
    private static function table() {
        global $wpdb;
        return $wpdb->prefix . 'pfc_mcp_tokens';
    }
    public static function available_transport() {
        if ( is_ssl() ) { return true; }
        $host = wp_parse_url( home_url(), PHP_URL_HOST );
        return 'local' === wp_get_environment_type() && in_array( $host, array( 'localhost', '127.0.0.1', '[::1]' ), true );
    }
    private static function ensure() {
        if ( get_option( 'pfc_mcp_tokens_schema' ) === '1' ) { return true; }
        global $wpdb;
        $table = self::table();
        $collate = $wpdb->get_charset_collate();
        if ( false === $wpdb->query( "CREATE TABLE IF NOT EXISTS {$table} (
            id char(32) NOT NULL PRIMARY KEY,
            user_id bigint unsigned NOT NULL,
            digest char(64) NOT NULL,
            created bigint unsigned NOT NULL,
            expires bigint unsigned NOT NULL,
            last_used bigint unsigned NOT NULL DEFAULT 0,
            KEY user_id (user_id)
        ) {$collate}" ) ) { return false; }
        update_option( 'pfc_mcp_tokens_schema', '1', false );
        return true;
    }
    public static function issue( $uid ) {
        if ( ! self::available_transport() || ! get_userdata( $uid ) || 'blocked' === PFC_MCP_Access::level( $uid ) || ! self::ensure() ) { return false; }
        global $wpdb;
        $table = self::table();
        if ( (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE user_id=%d", $uid ) ) >= 20 ) { return false; }
        try { $id = bin2hex( random_bytes( 16 ) ); $secret = bin2hex( random_bytes( 32 ) ); } catch ( Exception $e ) { return false; }
        $now = time();
        $ok = $wpdb->insert( $table, array( 'id' => $id, 'user_id' => $uid, 'digest' => hash( 'sha256', $secret ), 'created' => $now, 'expires' => $now + 90 * DAY_IN_SECONDS ), array( '%s', '%d', '%s', '%d', '%d' ) );
        return $ok ? 'pfc_' . $id . '.' . $secret : false;
    }
    public static function list_for( $uid ) {
        if ( '1' !== get_option( 'pfc_mcp_tokens_schema' ) ) { return array(); }
        global $wpdb;
        $table = self::table();
        return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id,created,expires,last_used FROM {$table} WHERE user_id=%d ORDER BY created DESC", $uid ), ARRAY_A );
    }
    public static function revoke( $uid, $id ) {
        if ( ! preg_match( '/^[a-f0-9]{32}$/D', $id ) || '1' !== get_option( 'pfc_mcp_tokens_schema' ) ) { return false; }
        global $wpdb;
        return 1 === $wpdb->delete( self::table(), array( 'id' => $id, 'user_id' => $uid ), array( '%s', '%d' ) );
    }
    public static function authenticate( $request ) {
        self::$binding = '';
        if ( '/pfc/v1/mcp' !== $request->get_route() || ! self::available_transport() || '1' !== get_option( 'pfc_mcp_tokens_schema' ) ) { return 0; }
        if ( ! preg_match( '/^Bearer pfc_([a-f0-9]{32})\.([a-f0-9]{64})$/iD', $request->get_header( 'authorization' ), $m ) ) { return 0; }
        global $wpdb;
        $table = self::table();
        $row = $wpdb->get_row( $wpdb->prepare( "SELECT user_id,digest,expires,last_used FROM {$table} WHERE id=%s", $m[1] ), ARRAY_A );
        if ( ! $row || (int) $row['expires'] <= time() || ! hash_equals( $row['digest'], hash( 'sha256', $m[2] ) ) ) { return 0; }
        $uid = (int) $row['user_id'];
        if ( ! get_userdata( $uid ) || 'blocked' === PFC_MCP_Access::level( $uid ) ) { return 0; }
        if ( (int) $row['last_used'] < time() - 60 ) {
            $wpdb->update( $table, array( 'last_used' => time() ), array( 'id' => $m[1] ), array( '%d' ), array( '%s' ) );
        }
        self::$binding = 'bearer:' . $m[1];
        return $uid;
    }
}
