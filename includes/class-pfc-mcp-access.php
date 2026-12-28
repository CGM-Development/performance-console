<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class PFC_MCP_Access {
    public static function init() {}

    public static function flag( $key ) {
        $constants = array( 'enabled' => 'PFC_MCP_ENABLED', 'scans' => 'PFC_MCP_ALLOW_SCANS', 'writes' => 'PFC_MCP_ALLOW_WRITES' );
        if ( ! isset( $constants[ $key ] ) ) { return false; }
        $constant = $constants[ $key ];
        if ( defined( $constant ) ) { return true === constant( $constant ); }
        $settings = get_option( 'pfc_mcp_settings', array() );
        return is_array( $settings ) && true === ( $settings[ $key ] ?? false );
    }

    public static function level( $uid ) {
        $uid = (int) $uid;
        if ( $uid < 1 || ( is_multisite() && ! is_user_member_of_blog( $uid, get_current_blog_id() ) ) ) { return 'blocked'; }
        $users = get_option( 'pfc_mcp_users', array() );
        if ( is_array( $users ) && array_key_exists( $uid, $users ) ) {
            return in_array( $users[ $uid ], array( 'read', 'scan', 'write', 'blocked' ), true ) ? $users[ $uid ] : 'blocked';
        }
        if ( defined( 'PFC_MCP_ENABLED' ) && true === PFC_MCP_ENABLED && ( user_can( $uid, 'manage_options' ) || user_can( $uid, 'pfc_mcp_read' ) ) ) {
            return user_can( $uid, 'manage_options' ) ? 'write' : 'read';
        }
        return 'blocked';
    }

    private static function table() {
        global $wpdb;
        return $wpdb->prefix . 'pfc_mcp_activity';
    }

    private static function ensure_table() {
        if ( '1' === (string) get_option( 'pfc_mcp_activity_schema', '' ) ) { return; }
        global $wpdb;
        $table = self::table();
        $collate = $wpdb->get_charset_collate();
        $result = $wpdb->query( "CREATE TABLE IF NOT EXISTS {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            time bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            event varchar(64) NOT NULL,
            outcome varchar(16) NOT NULL,
            detail varchar(128) NOT NULL,
            PRIMARY KEY (id)
        ) {$collate}" );
        if ( false !== $result ) { update_option( 'pfc_mcp_activity_schema', '1', false ); }
    }

    public static function log( $event, $outcome, $detail = '' ) {
        $events = array( 'permission', 'initialize', 'ping', 'tools/list', 'pfc_diagnostics', 'pfc_issues', 'pfc_scan', 'pfc_lever_preview', 'pfc_lever_apply', 'notification', 'Server settings', 'Agent created', 'Access changed', 'Credential issued', 'Credential revoked', 'unknown' );
        $event = in_array( $event, $events, true ) ? $event : 'unknown';
        $outcome = in_array( $outcome, array( 'success', 'denied', 'error' ), true ) ? $outcome : 'error';
        if ( in_array( $event, array( 'Agent created', 'Access changed' ), true ) && is_string( $detail ) && preg_match( '~^User #[0-9]+ / (Diagnostics|Diagnostics \+ scans|Scans \+ Heartbeat changes|Blocked)$~D', $detail ) ) {
            // Keep the validated account identifier and permission label.
        } elseif ( 'Server settings' === $event && is_string( $detail ) && preg_match( '/^(enabled|scans|writes) (on|off)(, (enabled|scans|writes) (on|off))*$/D', $detail ) ) {
            // Keep only known setting names and states.
        } elseif ( in_array( $event, array( 'Credential issued', 'Credential revoked' ), true ) && is_string( $detail ) && preg_match( '/^User #[0-9]+$/D', $detail ) ) {
            // Credential values are never recorded.
        } else {
            $detail = is_numeric( $detail ) && (int) $detail > 0 ? 'change_id=' . (int) $detail : '';
        }
        self::ensure_table();
        global $wpdb;
        $table = self::table();
        $ok = $wpdb->insert( $table, array( 'time' => time(), 'user_id' => get_current_user_id(), 'event' => $event, 'outcome' => $outcome, 'detail' => $detail ), array( '%d', '%d', '%s', '%s', '%s' ) );
        if ( $ok ) {
            $wpdb->query( "DELETE FROM {$table} WHERE id < (SELECT cutoff FROM (SELECT id AS cutoff FROM {$table} ORDER BY id DESC LIMIT 1 OFFSET 199) AS recent)" );
        }
    }

    public static function history() {
        global $wpdb;
        self::ensure_table();
        $rows = $wpdb->get_results( 'SELECT time,user_id,event,outcome,detail FROM ' . self::table() . ' ORDER BY id DESC LIMIT 200', ARRAY_A );
        $out = array();
        foreach ( (array) $rows as $row ) {
            $out[] = array( 'time' => (int) $row['time'], 'user' => (int) $row['user_id'], 'event' => $row['event'], 'outcome' => $row['outcome'], 'detail' => $row['detail'] );
        }
        return $out;
    }
}
