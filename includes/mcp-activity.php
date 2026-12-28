<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
$pcm_actor_ids = array_values( array_unique( array_filter( array_map( 'absint', array_column( (array) $events, 'user' ) ) ) ) );
if ( $pcm_actor_ids ) { cache_users( $pcm_actor_ids ); }
?>
<section id="activity" hidden aria-labelledby="pcm-activity-title">
    <div class="pcm-card">
        <div class="pcm-activity-head">
            <div><h2 id="pcm-activity-title">Activity log</h2><p>Latest 200 server and agent events. Times shown in <?php echo esc_html( wp_timezone_string() ); ?>.</p></div>
            <a class="pcm-activity-refresh" href="#activity" id="pcm-activity-refresh">Refresh activity</a>
        </div>
        <div class="pcm-activity-filters">
            <label>Search activity <input type="search" id="pcm-activity-search" placeholder="Event, actor or detail"></label>
            <label>Result <select id="pcm-activity-result"><option value="">All results</option><option value="success">Success</option><option value="denied">Denied</option><option value="error">Error</option></select></label>
        </div>
        <div class="pcm-activity-scroll">
            <table class="pcm-activity-table">
                <thead><tr><th scope="col">Time</th><th scope="col">Actor</th><th scope="col">Event</th><th scope="col">Result</th><th scope="col">Details</th></tr></thead>
                <tbody>
                <?php foreach ( (array) $events as $event ) :
                    $result = in_array( $event['outcome'] ?? '', array( 'success', 'denied', 'error' ), true ) ? $event['outcome'] : 'unknown';
                    $uid = (int) ( $event['user'] ?? 0 );
                    $actor = $uid ? get_userdata( $uid ) : false;
                    $time = (int) ( $event['time'] ?? 0 );
                    $detail = (string) ( $event['detail'] ?? '' );
                    if ( preg_match( '/^change_id=([0-9]+)$/D', $detail, $match ) ) { $detail = 'Change #' . $match[1]; }
                    $raw_event = (string) ( $event['event'] ?? '' );
                    $labels = array(
                        'pfc_diagnostics' => 'Read diagnostics', 'pfc_issues' => 'Read issues',
                        'pfc_scan' => 'Run scan', 'pfc_lever_preview' => 'Preview Heartbeat change',
                        'pfc_lever_apply' => 'Apply Heartbeat change', 'tools/list' => 'List tools',
                        'initialize' => 'Initialize connection', 'ping' => 'Connection ping',
                        'permission' => 'Access check', 'notification' => 'Notification',
                    );
                    $label = $labels[ $raw_event ] ?? $raw_event;
                    $actor_name = $actor ? ( $actor->display_name === $actor->user_login ? $actor->user_login : $actor->display_name . ' (' . $actor->user_login . ')' ) : ( $uid ? 'User #' . $uid : 'System' );
                ?>
                    <tr data-result="<?php echo esc_attr( $result ); ?>">
                        <td><?php echo esc_html( $time ? wp_date( 'M j, Y H:i', $time ) : 'Unknown time' ); ?></td>
                        <td><?php echo esc_html( $actor_name ); ?></td>
                        <td title="<?php echo esc_attr( $raw_event ); ?>" data-event="<?php echo esc_attr( $raw_event ); ?>"><?php echo esc_html( $label ); ?></td>
                        <td><span class="pcm-activity-badge pcm-activity-<?php echo esc_attr( $result ); ?>"><?php echo esc_html( ucfirst( $result ) ); ?></span></td>
                        <td><?php echo esc_html( $detail ); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p id="pcm-activity-empty" hidden>No activity matches your filters.</p>
        <?php if ( empty( $events ) ) : ?><p class="pcm-activity-initial-empty">No activity has been recorded yet.</p><?php endif; ?>
        <div class="pcm-activity-pages">
            <span id="pcm-activity-count" role="status" aria-live="polite"></span>
            <div><button type="button" id="pcm-activity-prev">Previous</button> <button type="button" id="pcm-activity-next">Next</button></div>
        </div>
    </div>
</section>
