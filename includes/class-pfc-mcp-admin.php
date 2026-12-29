<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class PFC_MCP_Admin {
    const FLAGS = array( 'enabled' => 'PFC_MCP_ENABLED', 'scans' => 'PFC_MCP_ALLOW_SCANS', 'writes' => 'PFC_MCP_ALLOW_WRITES' );
    const LEVELS = array( 'read' => 'Diagnostics', 'scan' => 'Diagnostics + scans', 'write' => 'Scans + Heartbeat changes', 'blocked' => 'Blocked' );
    const APP = '381564db-f630-4ac7-b278-fe261939b48c';

    public static function init() {
        add_action( 'admin_menu', static function () {
            $hook = add_options_page( 'Performance Console MCP server', 'Performance MCP', 'manage_options', 'pfc-mcp', array( __CLASS__, 'page' ) );
            add_action( 'load-' . $hook, static function () {
                wp_enqueue_style( 'pfc-mcp', PFC_URL . 'assets/css/mcp.css', array(), PFC_VERSION );
                wp_enqueue_style( 'pfc-mcp-activity', PFC_URL . 'assets/css/mcp-activity.css', array( 'pfc-mcp' ), PFC_VERSION );
                wp_enqueue_script( 'pfc-mcp-activity', PFC_URL . 'assets/js/mcp-activity.js', array( 'pfc-mcp' ), PFC_VERSION, true );
                wp_enqueue_script( 'pfc-mcp', PFC_URL . 'assets/js/mcp.js', array(), PFC_VERSION, true );
            } );
        }, 30 );
        add_action( 'wp_ajax_pfc_mcp_admin', array( __CLASS__, 'save' ) );
    }

    private static function field( $key ) {
        return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
    }

    private static function fail( $message ) {
        wp_send_json_error( $message, 400 );
    }

    private static function can_issue( $user ) {
        if ( ! current_user_can( 'create_app_password', $user->ID ) || ! current_user_can( 'edit_user', $user->ID ) || ! wp_is_application_passwords_available_for_user( $user ) ) { return false; }
        if ( get_current_user_id() === $user->ID ) { return true; }
        return ! is_multisite() && current_user_can( 'create_users' ) && get_user_meta( $user->ID, '_pfc_agent', true )
            && array( 'subscriber' ) === $user->roles && array( 'subscriber' => true ) === $user->caps;
    }

    public static function save() {
        if ( 'POST' !== $_SERVER['REQUEST_METHOD'] || ! current_user_can( 'manage_options' ) ) { wp_send_json_error( 'Access denied.', 403 ); }
        check_ajax_referer( 'pfc_mcp_admin', 'token' );
        nocache_headers();
        $op = self::field( 'op' );
        if ( 'settings' === $op ) {
            $settings = (array) get_option( 'pfc_mcp_settings', array() );
            $details = array();
            foreach ( self::FLAGS as $key => $constant ) {
                if ( defined( $constant ) ) { continue; }
                $settings[ $key ] = '1' === self::field( $key );
                $details[] = $key . ( $settings[ $key ] ? ' on' : ' off' );
            }
            if ( ! $details ) { self::fail( 'All settings are controlled by WordPress configuration.' ); }
            update_option( 'pfc_mcp_settings', $settings, false );
            if ( get_option( 'pfc_mcp_settings' ) !== $settings ) { self::fail( 'Settings could not be saved.' ); }
            PFC_MCP_Access::log( 'Server settings', 'success', implode( ', ', $details ) );
            wp_send_json_success();
        }
        if ( ! current_user_can( 'promote_users' ) ) { wp_send_json_error( 'User management permission required.', 403 ); }
        $level = self::field( 'level' );
        $login = self::field( 'login' );
        $uid = absint( self::field( 'uid' ) );
        $users = (array) get_option( 'pfc_mcp_users', array() );
        if ( in_array( $op, array( 'create', 'grant', 'update' ), true ) && ! isset( self::LEVELS[ $level ] ) ) { self::fail( 'Choose a permission level.' ); }
        if ( 'create' === $op ) {
            if ( is_multisite() || ! current_user_can( 'create_users' ) || ! get_role( 'subscriber' ) ) { self::fail( 'Create the account in WordPress Users first.' ); }
            if ( ! validate_username( $login ) || '' === $login || ! is_email( self::field( 'email' ) ) ) { self::fail( 'Enter a valid username and email address.' ); }
            $uid = wp_insert_user( array( 'user_login' => $login, 'user_email' => self::field( 'email' ), 'role' => 'subscriber', 'user_pass' => wp_generate_password( 48 ) ) );
            if ( is_wp_error( $uid ) ) { self::fail( wp_strip_all_tags( $uid->get_error_message() ) ); }
            update_user_meta( $uid, '_pfc_agent', 1 );
        } elseif ( 'grant' === $op ) {
            $existing = get_user_by( 'login', $login );
            if ( ! $existing ) { self::fail( 'No matching WordPress username.' ); }
            $uid = $existing->ID;
        }
        $user = $uid ? get_userdata( $uid ) : false;
        if ( ! $user || ! current_user_can( 'edit_user', $uid ) || ( is_multisite() && ! is_user_member_of_blog( $uid ) ) ) { self::fail( 'You cannot manage this account.' ); }
        $target = 'User #' . $uid;
        if ( in_array( $op, array( 'create', 'grant', 'update' ), true ) ) {
            $users[ $uid ] = $level;
            update_option( 'pfc_mcp_users', $users, false );
            if ( get_option( 'pfc_mcp_users' ) !== $users ) { self::fail( 'Access could not be saved. Check the WordPress account before retrying.' ); }
            PFC_MCP_Access::log( 'create' === $op ? 'Agent created' : 'Access changed', 'success', $target . ' / ' . self::LEVELS[ $level ] );
            wp_send_json_success();
        }
        if ( 'issue_token' === $op ) {
            $token = PFC_MCP_Tokens::issue( $uid );
            if ( ! $token ) { self::fail( 'Could not issue a key. Verify HTTPS, access level and the limit of 20 keys per account.' ); }
            PFC_MCP_Access::log( 'Credential issued', 'success', $target );
            wp_send_json_success( array( 'login' => $user->user_login, 'password' => $token ) );
        }
        if ( 'revoke_token' === $op ) {
            if ( ! PFC_MCP_Tokens::revoke( $uid, self::field( 'uuid' ) ) ) { self::fail( 'Key not found.' ); }
            PFC_MCP_Access::log( 'Credential revoked', 'success', $target );
            wp_send_json_success();
        }
        if ( 'issue' === $op && self::can_issue( $user ) && 'blocked' !== PFC_MCP_Access::level( $uid ) ) {
            $result = WP_Application_Passwords::create_new_application_password( $uid, array( 'app_id' => self::APP, 'name' => 'Performance Console ' . wp_generate_password( 8, false ) ) );
            if ( is_wp_error( $result ) ) { self::fail( 'Credential creation failed.' ); }
            PFC_MCP_Access::log( 'Credential issued', 'success', $target );
            wp_send_json_success( array( 'login' => $user->user_login, 'password' => $result[0] ) );
        }
        if ( 'revoke' === $op ) {
            $uuid = self::field( 'uuid' );
            $item = WP_Application_Passwords::get_user_application_password( $uid, $uuid );
            if ( ! $item || self::APP !== ( $item['app_id'] ?? '' ) || ! current_user_can( 'delete_app_password', $uid, $uuid ) ) { self::fail( 'Credential unavailable.' ); }
            if ( true !== WP_Application_Passwords::delete_application_password( $uid, $uuid ) ) { self::fail( 'Could not revoke credential.' ); }
            PFC_MCP_Access::log( 'Credential revoked', 'success', $target );
            wp_send_json_success();
        }
        self::fail( 'This action is unavailable for the selected account.' );
    }

    private static function levels( $current = 'read' ) {
        echo '<select aria-label="Access level" name="level">';
        foreach ( self::LEVELS as $key => $name ) {
            echo '<option value="' . esc_attr( $key ) . '" ' . selected( $key, $current, false ) . '>' . esc_html( $name ) . '</option>';
        }
        echo '</select>';
    }

    public static function page() {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Access denied.' ); }
        $users = (array) get_option( 'pfc_mcp_users', array() );
        $events = PFC_MCP_Access::history();
        $active = PFC_MCP_Access::flag( 'enabled' );
        $url = rest_url( 'pfc/v1/mcp' );
        $manage = current_user_can( 'promote_users' );
        require PFC_DIR . 'includes/mcp-page.php';
    }
}
