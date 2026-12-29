<?php if ( ! defined( 'ABSPATH' ) ) { exit; } ?>
<div class="wrap pcm" data-token="<?php echo esc_attr( wp_create_nonce( 'pfc_mcp_admin' ) ); ?>">
<header class="pcm-head">
<div class="pcm-bar"><div class="pcm-logo"><span class="dashicons dashicons-networking" aria-hidden="true"></span></div>
<div><a class="pcm-back" href="<?php echo esc_url( admin_url( 'options-general.php?page=pfc' ) ); ?>">Performance Console</a>
<h1>MCP server</h1></div>
<span class="pcm-badge <?php echo $active ? 'on' : ''; ?>"><?php echo $active ? 'Enabled' : 'Disabled'; ?></span></div>
<nav aria-label="MCP sections">
<?php foreach ( array( 'server' => array('admin-settings','Server'), 'users' => array('groups','Users & credentials'), 'connect' => array('admin-links','Connect'), 'activity' => array('list-view','Activity') ) as $id => $tab ) : ?>
<a href="#<?php echo esc_attr( $id ); ?>"><span class="dashicons dashicons-<?php echo esc_attr( $tab[0] ); ?>" aria-hidden="true"></span><?php echo esc_html( $tab[1] ); ?></a>
<?php endforeach; ?>
</nav></header>
<p id="pcm-notice" role="status" hidden></p>
<section id="server" hidden>
<div class="pcm-grid">
<form class="pcm-card" data-op="settings">
<h2>Server permissions</h2>
<p>These settings limit what agents can do across this site.</p>
<?php foreach ( array(
    'enabled' => array( 'Enable MCP', 'Let authorized users read diagnostics and view open issues.' ),
    'scans' => array( 'Allow fresh scans', 'Run standard checks and save findings. Limited to one scan every five minutes.' ),
    'writes' => array( 'Allow Heartbeat changes', 'Agents can change the polling interval without human approval.' ),
) as $key => $copy ) : ?>
<label class="pcm-setting"><span><strong><?php echo esc_html( $copy[0] ); ?></strong><small><?php echo esc_html( $copy[1] ); ?></small>
<?php if ( defined( self::FLAGS[ $key ] ) ) : ?><small>Locked by <code><?php echo esc_html( self::FLAGS[ $key ] ); ?></code></small><?php endif; ?></span>
<span class="pcm-switch"><input type="checkbox" role="switch" value="1" name="<?php echo esc_attr( $key ); ?>" <?php checked( PFC_MCP_Access::flag( $key ) ); disabled( defined( self::FLAGS[ $key ] ) ); ?>><span aria-hidden="true"></span></span></label>
<?php endforeach; ?>
<?php if ( count( array_filter( self::FLAGS, 'defined' ) ) < 3 ) : ?><button class="primary">Save settings</button><?php endif; ?>
</form>
<aside class="pcm-card"><h2>Connection checklist</h2>
<?php foreach ( array(
    array( $active, 'Server enabled', 'server' ),
    array( wp_is_application_passwords_available(), 'Application Passwords supported', 'connect' ),
    array( (bool) array_diff( $users, array( 'blocked' ) ), 'User access granted', 'users' ),
) as $step ) : ?>
<a class="pcm-step" href="#<?php echo esc_attr( $step[2] ); ?>"><span class="<?php echo $step[0] ? 'done' : ''; ?>"><?php echo $step[0] ? '✓' : '○'; ?></span><?php echo esc_html( $step[1] ); ?></a>
<?php endforeach; ?>
<p>Give each agent its own Subscriber account. Start with diagnostics only.</p>
<div class="pcm-actions"><a class="pcm-link" href="#users">Manage users</a><a href="#connect">Test connection →</a></div>
<?php if ( array_filter( self::FLAGS, 'defined' ) ) : ?><p>To unlock a setting, remove its definition from wp-config.php. Review user access before changing how MCP is enabled.</p><?php endif; ?>
</aside></div></section>
<section id="users" hidden>
<div class="pcm-card">
<div class="pcm-title"><h2>Managed accounts</h2>
<?php if ( $manage ) : ?><button type="button" class="primary" id="pcm-add"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span>Add user</button><?php endif; ?></div>
<p>Access applies to this server. Blocking a user leaves their other WordPress API permissions intact.</p>
<?php if ( count( $users ) > 4 ) : ?><input id="pcm-filter" type="search" placeholder="Find a username or user ID" aria-label="Filter managed accounts"><?php endif; ?>
<?php if ( defined( 'PFC_MCP_ENABLED' ) && PFC_MCP_ENABLED === true ) : ?>
<p class="pcm-card">Legacy access is active. Administrators and users with pfc_mcp_read can also connect unless explicitly blocked. Add a username below to override that access.</p>
<?php endif; ?>
<?php if ( $manage ) : ?>
<dialog id="pcm-add-user" aria-labelledby="pcm-add-title">
<div class="pcm-title"><h2 id="pcm-add-title">Add user</h2><button type="button" aria-label="Close" id="pcm-cancel">×</button></div>
<?php $can_create = ! is_multisite() && current_user_can( 'create_users' ); if ( $can_create ) : ?>
<div class="pcm-choice"><button type="button" data-mode="grant" aria-pressed="true">Existing user</button><button type="button" data-mode="create" aria-pressed="false">New agent account</button></div>
<?php endif; ?>
<form data-op="grant"><p>Enter a WordPress username to grant or update access.</p>
<label>Username<input required name="login" autocomplete="off"></label><label>Access level<?php self::levels(); ?></label><button class="primary">Save user access</button></form>
<?php if ( $can_create ) : ?>
<form data-op="create" hidden><p>Creates a WordPress Subscriber with a random password. No email is sent.</p>
<label>Username<input required name="login" autocomplete="off"></label><label>Email<input required name="email" type="email"></label><label>Access level<?php self::levels(); ?></label><button class="primary">Create account</button></form>
<?php endif; ?><p id="pcm-form-error" role="alert" hidden></p></dialog>
<?php endif; ?>
<p class="pcm-empty" id="pcm-none" hidden>No matching accounts.</p>
<?php if ( ! $users ) : ?><div class="pcm-empty"><strong>No managed accounts yet</strong><p>Add an existing user or create a dedicated account for an agent.</p></div><?php endif; ?>
<?php foreach ( $users as $uid => $level ) :
    $account = get_userdata( $uid );
    if ( ! $account ) { continue; }
    $editable = $manage && current_user_can( 'edit_user', $uid );
?>
<div class="pcm-user"><div class="pcm-row"><div class="pcm-person"><span class="dashicons dashicons-admin-users" aria-hidden="true"></span><div><strong><?php echo esc_html( $account->user_login ); ?></strong><small>User #<?php echo (int) $uid; ?></small></div></div>
<?php if ( $editable ) : ?>
<form data-op="update" data-uid="<?php echo (int) $uid; ?>"><label><span class="screen-reader-text">Access level</span><?php self::levels( $level ); ?></label><button>Update access</button></form>
<?php if ( 'blocked' !== $level && PFC_MCP_Tokens::available_transport() ) : ?>
<form data-op="issue_token" data-uid="<?php echo (int) $uid; ?>"><button class="primary">Generate MCP key</button></form>
<?php endif; ?>
<?php if ( 'blocked' !== $level && self::can_issue( $account ) ) : ?>
<form data-op="issue" data-uid="<?php echo (int) $uid; ?>"><button>Generate password</button></form>
<?php elseif ( 'blocked' !== $level ) : ?><small>Generate a password from the user's own WordPress profile.</small><?php endif; ?>
<?php else : echo esc_html( self::LEVELS[ $level ] ?? 'Blocked' ); endif; ?></div>
<?php if ( $editable ) : foreach ( WP_Application_Passwords::get_user_application_passwords( $uid ) as $item ) :
    if ( self::APP !== ( $item['app_id'] ?? '' ) ) { continue; } ?>
<form class="pcm-credential" data-op="revoke" data-uid="<?php echo (int) $uid; ?>"><input type="hidden" name="uuid" value="<?php echo esc_attr( $item['uuid'] ); ?>">
<span class="dashicons dashicons-admin-network" aria-hidden="true"></span><div><strong><?php echo esc_html( $item['name'] ); ?></strong><small>Created <?php echo esc_html( wp_date( 'Y-m-d H:i', $item['created'] ) ); ?> · Last used <?php echo esc_html( $item['last_used'] ? wp_date( 'Y-m-d', $item['last_used'] ) : 'not recorded' ); ?></small></div><button class="danger">Revoke</button></form>
<?php endforeach; endif; ?>
<?php if ( $editable ) : foreach ( PFC_MCP_Tokens::list_for( $uid ) as $item ) : ?>
<form class="pcm-credential" data-op="revoke_token" data-uid="<?php echo (int) $uid; ?>"><input type="hidden" name="uuid" value="<?php echo esc_attr( $item['id'] ); ?>">
<span class="dashicons dashicons-admin-network" aria-hidden="true"></span><div><strong>MCP API key · <?php echo esc_html( substr( $item['id'], 0, 8 ) ); ?></strong><small>Expires <?php echo esc_html( wp_date( 'Y-m-d', (int) $item['expires'] ) ); ?> · Last used <?php echo esc_html( $item['last_used'] ? wp_date( 'Y-m-d H:i', (int) $item['last_used'] ) : 'Never' ); ?></small></div><button class="danger">Revoke key</button></form>
<?php endforeach; endif; ?></div>
<?php endforeach; ?></div></section>
<section id="connect" hidden><div class="pcm-grid"><div class="pcm-card"><h2>Connection details</h2>
<p>Use the endpoint below with your agent’s WordPress username and Application Password.</p>
<label for="pcm-url">MCP endpoint</label><div class="pcm-copy"><input id="pcm-url" readonly value="<?php echo esc_attr( $url ); ?>"><button type="button" data-copy="pcm-url">Copy endpoint</button></div>
<dl><dt>Transport</dt><dd>Streamable HTTP</dd><dt>Authentication</dt><dd>Bearer or HTTP Basic</dd><dt>Protocol version</dt><dd>Negotiated at connection</dd></dl>
<details open><summary>Claude setup</summary><p>Generate an MCP key under Users &amp; credentials. In Claude custom connectors choose API key, then Authorization: Bearer. Paste the key without a prefix.</p>
<p>For Claude Code, save this in .mcp.json and set CGM_MCP_TOKEN in your environment.</p>
<textarea readonly id="pcm-claude" rows="10"><?php echo esc_textarea( wp_json_encode( array( 'mcpServers' => array( 'performance-console' => array( 'type' => 'http', 'url' => $url, 'headers' => array( 'Authorization' => 'Bearer ${CGM_MCP_TOKEN}' ) ) ) ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); ?></textarea><button type="button" data-copy="pcm-claude">Copy Claude Code JSON</button> <button type="button" id="pcm-claude-download">Download .mcp.json</button></details>
<details><summary>Codex configuration</summary><p>Extract the agent kit outside the web root. Set the three environment variables below and adjust the bridge path before adding this to config.toml.</p>
<textarea readonly id="pcm-config" rows="7">[mcp_servers.performance_console]
command = "python"
args = ['C:\Tools\pfc\pfc_bridge.py']
env_vars = ["PFC_MCP_URL", "PFC_MCP_USER", "PFC_MCP_APP_PASSWORD"]
tool_timeout_sec = 100</textarea><button type="button" data-copy="pcm-config">Copy configuration</button> <button type="button" id="pcm-download">Download TOML</button></details></div>
<form class="pcm-card" id="pcm-test" autocomplete="off"><h2>Test connection</h2>
<p>Verify credentials and see which tools this account can use. This test only reads the tool list.</p>
<label>Authentication<select name="method"><option value="bearer">MCP API key</option><option value="basic">Application Password</option></select></label><label id="pcm-account-label">Username<input name="account" autocomplete="off"></label><label><span id="pcm-test-label">MCP API key</span><input required type="password" name="secret" autocomplete="new-password"></label>
<button class="primary">Test connection</button><p role="status" id="pcm-result"></p></form></div></section>
<?php require PFC_DIR . 'includes/mcp-activity.php'; ?>
<dialog id="pcm-dialog"><h2 id="pcm-secret-title">Credential created</h2><p id="pcm-who"></p><p>Save this now. It will only be displayed once.</p><input id="pcm-key" aria-label="Application Password" readonly><button data-copy="pcm-key">Copy credential</button> <button class="primary" id="pcm-close">Done</button></dialog>
</div>
