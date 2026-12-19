<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

trait FreedomOfAssembly_V14_Recovery {
    public function protect_public_page() {
        if ( ! $this->is_event_page() && ! $this->is_unsubscribe_page() ) { return; }
        $this->public_no_cache();
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Documented LiteSpeed Cache interoperability action; not a plugin-owned hook.
        do_action( 'litespeed_control_set_nocache', 'Freedom of Assembly public registration' );
    }

    private function public_no_cache() {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard cache-plugin interoperability constant.
        if ( ! defined( 'DONOTCACHEPAGE' ) ) { define( 'DONOTCACHEPAGE', true ); }
        if ( ! headers_sent() ) {
            nocache_headers();
            header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0', true );
            header( 'Referrer-Policy: no-referrer', true );
        }
    }

    private function public_action_name() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called even when a nonce has failed; only an allowlisted action label is returned for bounded diagnostics.
        $action = isset( $_POST['action'] ) && is_string( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
        return in_array( $action, array( 'freedomofassembly_lookup_invitee', 'freedomofassembly_manage_invitee', 'freedomofassembly_submit_rsvp', 'freedomofassembly_submit_referral', 'freedomofassembly_refresh_public_nonce', 'freedomofassembly_report_public_failure' ), true ) ? $action : 'unknown';
    }

    private function verify_public_nonce() {
        $this->public_no_cache();
        // Explicit rejection BEFORE any lookup, write, or email. Only this response permits a replay.
        if ( false === check_ajax_referer( 'freedomofassembly_public_rsvp', 'nonce', false ) ) {
            $ref = $this->record_public_failure( 'nonce_rejected', $this->public_action_name() );
            wp_send_json_error( array( 'code' => 'freedomofassembly_nonce_expired', 'message' => 'Your page security check expired. Please retry.', 'reference' => $ref ), 403 );
        }
    }

    private function public_session_expired() {
        $ref = $this->record_public_failure( 'session_expired', $this->public_action_name() );
        wp_send_json_error( array( 'code' => 'freedomofassembly_session_expired', 'message' => 'Your registration session expired. Please reopen registration and check your response.', 'reference' => $ref ), 409 );
    }

    private function recovery_rate_limit( $kind, $limit ) {
        $ip = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : 'unknown';
        if(!filter_var($ip,FILTER_VALIDATE_IP))$ip='unknown';
        $key = 'freedomofassembly14_' . $kind . '_' . substr( hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) ), 0, 32 );
        $count = (int) get_transient( $key );
        if ( $count >= $limit ) { return false; }
        set_transient( $key, $count + 1, 5 * MINUTE_IN_SECONDS );
        return true;
    }

    public function ajax_refresh_public_nonce() {
        $this->public_no_cache();
        if ( 'POST' !== ( isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '' ) || ! $this->recovery_rate_limit( 'refresh', 60 ) ) {
            wp_send_json_error( array( 'message' => 'Please wait a few minutes and try again.' ), 429 );
        }
        // Public nonce only: this confers no invitee/session access.
        wp_send_json_success( array( 'nonce' => wp_create_nonce( 'freedomofassembly_public_rsvp' ) ) );
    }

    public function ajax_report_public_failure() {
        $this->public_no_cache();
        if ( 'POST' !== ( isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '' ) || ! $this->recovery_rate_limit( 'report', 10 ) ) {
            wp_send_json_error( array(), 429 );
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Failure diagnostics deliberately accept expired nonces; POST-only, rate-limited and restricted to allowlisted diagnostic codes, no guest data or business action.
        $code = isset( $_POST['failure'] ) && is_string( $_POST['failure'] ) ? sanitize_key( wp_unslash( $_POST['failure'] ) ) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Failure diagnostics deliberately accept expired nonces; POST-only, rate-limited and restricted to allowlisted diagnostic codes, no guest data or business action.
        $action = isset( $_POST['request_action'] ) && is_string( $_POST['request_action'] ) ? sanitize_key( wp_unslash( $_POST['request_action'] ) ) : '';
        if ( ! in_array( $code, array( 'network', 'http_403', 'http_429', 'http_5xx', 'invalid_response', 'refresh_failed' ), true ) || ! in_array( $action, array( 'freedomofassembly_lookup_invitee', 'freedomofassembly_manage_invitee', 'freedomofassembly_submit_rsvp', 'freedomofassembly_submit_referral' ), true ) ) {
            wp_send_json_error( array(), 400 );
        }
        wp_send_json_success( array( 'reference' => $this->record_public_failure( $code, $action ) ) );
    }

    private function recent_diagnostics() {
        $rows = get_option( self::DIAGNOSTICS_OPTION, array() );
        if ( ! is_array( $rows ) ) { return array(); }
        $cutoff = time() - 30 * DAY_IN_SECONDS;
        return array_values( array_filter( $rows, static function( $row ) use ( $cutoff ) { return is_array( $row ) && (int) ( $row['time'] ?? 0 ) >= $cutoff; } ) );
    }

    private function record_public_failure( $code, $action ) {
        // Bounded best-effort diagnostics; not an audit trail. No request bodies, addresses, IPs, tokens, or URLs.
        if ( ! $this->recovery_rate_limit( 'diagnostics', 20 ) ) { return ''; }
        $reference = 'Freedom of Assembly-' . strtoupper( substr( str_replace( '-', '', wp_generate_uuid4() ), 0, 12 ) );
        $rows = $this->recent_diagnostics();
        // Bound global write volume as well as retained storage.
        $recent = 0;
        foreach ( $rows as $row ) { if ( (int) $row['time'] >= time() - 60 ) { ++$recent; } }
        if ( $recent >= 30 ) { return ''; }
        $rows[] = array( 'time' => time(), 'reference' => $reference, 'code' => $code, 'action' => $action );
        $saved = update_option( self::DIAGNOSTICS_OPTION, array_slice( $rows, -500 ), false );
        // The bounded administrator diagnostic record is the sole retained diagnostic.
        return $saved ? $reference : '';
    }

    public function schedule_diagnostic_cleanup() {
        if ( ! wp_next_scheduled( 'gatherflow_v14_cleanup_diagnostics' ) ) { wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'gatherflow_v14_cleanup_diagnostics' ); }
    }

    public function cleanup_diagnostics() {
        $mail = array_values(array_filter(get_option('gatherflow_mail_activity',array()),static function($r){return ($r['time']??0)>time()-30*DAY_IN_SECONDS;}));
        update_option('gatherflow_mail_activity',$mail,false);
        $rows = $this->recent_diagnostics();
        if ( $rows ) { update_option( self::DIAGNOSTICS_OPTION, array_slice( $rows, -500 ), false ); }
        else { delete_option( self::DIAGNOSTICS_OPTION ); }
    }

    public static function deactivate_v14() { wp_clear_scheduled_hook( 'gatherflow_v14_cleanup_diagnostics' ); }

    public function admin_diagnostics() {
        $this->require_admin();
        $rows = array_reverse( $this->recent_diagnostics() );
        echo '<div class="wrap"><h1>Registration Diagnostics</h1><p>Recent technical failures (UTC). Up to 500 entries, retained for 30 days. This is best-effort logging; blocked network requests may never reach WordPress. No guest email addresses or tokens are recorded.</p><p>WordPress logging is also used when WP_DEBUG and WP_DEBUG_LOG are enabled. Protect and rotate the host log separately.</p><table class="widefat striped"><thead><tr><th>Time (UTC)</th><th>Support reference</th><th>Request</th><th>Failure</th></tr></thead><tbody>';
        foreach ( $rows as $row ) {
            echo '<tr><td>' . esc_html( gmdate( 'Y-m-d H:i:s', (int) $row['time'] ) ) . '</td><td>' . esc_html( $row['reference'] ) . '</td><td>' . esc_html( $row['action'] ) . '</td><td>' . esc_html( $row['code'] ) . '</td></tr>';
        }
        if ( ! $rows ) { echo '<tr><td colspan="4">No recent diagnostic records.</td></tr>'; }
        echo '</tbody></table></div>';
    }

    public function admin_user_guide() {
        if ( ! current_user_can( self::VIEW_CAPABILITY ) ) { wp_die( 'You do not have permission to view this guide.' ); }
        // PHP guide files are not directly accessible over HTTP. Server-side allowlist uses existing capabilities.
        $admin = current_user_can( self::CAPABILITY );
        $coordinator = current_user_can( self::ATTENDEE_CAPABILITY );
        $allowed = $admin ? array( 'administrator' => 'Administrator Guide', 'coordinator' => 'Coordinator Guide', 'contributor' => 'Contributor Guide' ) : array( ( $coordinator ? 'coordinator' : 'contributor' ) => 'User Guide' );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only guide selection.
        $guide = isset( $_GET['guide'] ) && is_string( $_GET['guide'] ) ? sanitize_key( wp_unslash( $_GET['guide'] ) ) : '';
        if ( ! isset( $allowed[$guide] ) ) { $guide = key( $allowed ); }
        $guide_event_id = $this->active_event_id();
        $guide_event = $guide_event_id ? $this->get_event( $guide_event_id ) : null;
        echo '<div class="wrap freedomofassembly-user-guide"><h1>' . esc_html( $allowed[$guide] ) . '</h1><p>Freedom of Assembly v' . esc_html( self::VERSION ) . ' · Use your browser’s Print command to print or save this guide as PDF.</p>';
        if ( $guide_event ) { echo '<p class="freedomofassembly-guide-event">Current event: <strong>' . esc_html( $guide_event->title ) . '</strong>. Links to event screens retain this selection. To switch events, use the Current event selector on Invitees.</p>'; }
        if ( $admin ) {
            echo '<nav aria-label="User guides">';
            foreach ( $allowed as $key => $label ) { echo '<a class="button" style="margin-right:8px" href="' . esc_url( add_query_arg( array( 'page' => 'freedomofassembly-help', 'guide' => $key, 'event_id' => $guide_event_id ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( $label ) . '</a>'; }
            echo '</nav>';
        }
        echo '<div class="foa-guide-search-panel"><label for="foa-guide-search"><strong>Search this guide</strong></label><p><input type="search" id="foa-guide-search" placeholder="e.g. Event Hub, capacity, sponsors"></p><div id="foa-guide-results" aria-live="polite"></div></div>';
        require __DIR__ . '/guide-' . $guide . '.php';
        echo '</div>';
    }
}
