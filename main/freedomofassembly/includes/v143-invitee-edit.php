<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Individual record corrections. No schema changes; use the existing invitee and response fields. */
trait FreedomOfAssembly_V143_Invitee_Edit {
    private function invitee_edit_snapshot( $invitee ) {
        $keys = array( 'first_name', 'last_name', 'organization', 'updated_first_name', 'updated_last_name', 'updated_organization', 'email', 'email_normalized', 'invited_by', 'invited_by_details', 'multiple_host_flag', 'data_change_flag', 'rsvp_status', 'response_at', 'internal_note', 'active', 'invitation_queued', 'invitation_sent', 'manage_token', 'unsubscribe_token', 'additional_answers', 'updated_at' );
        $snapshot = array( 'id' => (int) $invitee->id, 'event_id' => (int) $invitee->event_id );
        foreach ( $keys as $key ) { $snapshot[$key] = $invitee->$key ?? null; }
        return $snapshot;
    }

    private function invitee_edit_revision( $invitee ) {
        return hash_hmac( 'sha256', wp_json_encode( $this->invitee_edit_snapshot( $invitee ) ), wp_salt( 'nonce' ) );
    }

    private function invitee_effective_field( $invitee, $field ) {
        $updated = $invitee->{'updated_' . $field} ?? null;
        return null !== $updated && '' !== $updated ? (string) $updated : (string) $invitee->$field;
    }

    // Show labels without email as well as detailed contacts; only replace on explicit request.
    private function invitee_host_editor_lines( $invitee ) {
        $labels = json_decode( (string) $invitee->invited_by, true );
        if ( ! is_array( $labels ) ) { $labels = array(); }
        $details = $this->invited_by_details( $invitee );
        $lines = array(); $used = array();
        foreach ( $labels as $label ) {
            if ( ! is_string( $label ) || '' === trim( $label ) ) { continue; }
            $matched = false;
            foreach ( $details as $i => $detail ) {
                if ( isset( $used[$i] ) || 0 !== strcasecmp( trim( $label ), trim( $detail['name'] ) ) ) { continue; }
                $lines[] = $label . ' | ' . $detail['email']; $used[$i] = true; $matched = true;
            }
            if ( ! $matched ) { $lines[] = $label; }
        }
        foreach ( $details as $i => $detail ) {
            if ( ! isset( $used[$i] ) ) { $lines[] = $detail['name'] . ' | ' . $detail['email']; }
        }
        return implode( "\n", $lines );
    }

    private function render_invitee_edit_fields( $invitee ) {
        ?>
        <input type="hidden" name="edit_revision" value="<?php echo esc_attr( $this->invitee_edit_revision( $invitee ) ); ?>">
        <fieldset class="freedomofassembly-edit-contact"><legend><strong>Guest details</strong></legend>
            <label>First name<input type="text" name="edit_first_name" maxlength="190" value="<?php echo esc_attr( $this->invitee_effective_field( $invitee, 'first_name' ) ); ?>"></label>
            <label>Last name<input type="text" name="edit_last_name" maxlength="190" value="<?php echo esc_attr( $this->invitee_effective_field( $invitee, 'last_name' ) ); ?>"></label>
            <label>Organization<input type="text" name="edit_organization" maxlength="255" value="<?php echo esc_attr( $this->invitee_effective_field( $invitee, 'organization' ) ); ?>"></label>
            <label>Email address<input type="email" name="edit_email" maxlength="190" value="<?php echo esc_attr( $invitee->email ); ?>"></label>
            <label class="freedomofassembly-checkbox-label"><input type="checkbox" name="confirm_email_change" value="1"> Confirm this is a corrected address for the same guest (required only when changing the address).</label>
            <p class="description">Changing the email invalidates this guest’s previous personalized RSVP and unsubscribe links. Their response and delivery history stay on this record. Queued or globally unsubscribed addresses cannot be changed here.</p>
        </fieldset>
        <fieldset class="freedomofassembly-edit-contact"><legend><strong>Invited By</strong></legend>
            <label>Inviters — one per line, Name | email (email optional)<textarea name="edit_hosts" rows="4"><?php echo esc_textarea( $this->invitee_host_editor_lines( $invitee ) ); ?></textarea></label>
            <label class="freedomofassembly-checkbox-label"><input type="checkbox" name="replace_hosts" value="1"> Replace the inviter list with the entries above.</label>
            <p class="description">Leave unchecked to preserve existing inviter relationships. To remove all inviters, clear the list and check Replace. Verify any new email addresses; these contacts may receive event notifications.</p>
        </fieldset>
        <?php
    }

    private function invitee_edit_text( $key ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only used after handle_update_invitee() checks the invitee-specific admin nonce.
        if ( ! isset( $_POST[$key] ) || ! is_string( $_POST[$key] ) ) { return null; }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only used after handle_update_invitee() checks the invitee-specific admin nonce. The caller validates each field, including exact email validation; this helper only returns the unslashed string.
        return wp_unslash( $_POST[$key] );
    }

    private function invitee_edit_fits( $value, $limit ) {
        // Count Unicode code points without requiring the mbstring extension.
        $count = preg_match_all( '/./us', $value, $matches );
        return false !== $count && $count <= $limit;
    }

    private function parse_invitee_host_editor( $raw, $invitee ) {
        if ( ! is_string( $raw ) || strlen( $raw ) > 20000 ) { return new WP_Error( 'invalid_hosts', 'The inviter list is too long or invalid.' ); }
        $labels = array(); $details = array(); $seen_emails = array();
        $old = $this->invited_by_details( $invitee );
        $lines = preg_split( '/\r\n|\r|\n/', $raw );
        foreach ( $lines as $line ) {
            if ( '' === trim( $line ) ) { continue; }
            $parts = explode( '|', $line );
            if ( count( $parts ) > 2 ) { return new WP_Error( 'invalid_hosts', 'Use one inviter per line in the format Name | email.' ); }
            $name = sanitize_text_field( trim( $parts[0] ) );
            $email_raw = trim( $parts[1] ?? '' );
            $email = '' === $email_raw ? '' : $this->normalize_email( $email_raw );
            if ( '' === $name || ! $this->invitee_edit_fits( $name, 255 ) || ( '' !== $email_raw && ( ! $email || strlen( $email ) > 190 ) ) ) { return new WP_Error( 'invalid_hosts', 'Each inviter needs a name and, if provided, a valid email address.' ); }
            if ( $email && isset( $seen_emails[$email] ) ) { return new WP_Error( 'duplicate_host', 'The same inviter email is listed more than once. Please remove the duplicate.' ); }
            if ( ! in_array( $name, $labels, true ) ) { $labels[] = $name; }
            if ( $email ) {
                $seen_emails[$email] = true; $user_id = 0;
                foreach ( $old as $detail ) {
                    if ( 0 === strcasecmp( $email, $detail['email'] ) ) { $user_id = absint( $detail['user_id'] ); break; }
                }
                $details[] = array( 'name' => $name, 'email' => $email, 'user_id' => $user_id );
            }
        }
        if ( count( $labels ) > 100 ) { return new WP_Error( 'invalid_hosts', 'A maximum of 100 inviter names is supported by this editor.' ); }
        return array( 'invited_by' => wp_json_encode( $labels ), 'invited_by_details' => wp_json_encode( $details ), 'multiple_host_flag' => max( count( $labels ), count( $details ) ) > 1 ? 1 : 0 );
    }

    private function invitee_edit_redirect( $event_id, $message, $error = false ) {
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-invitees', array( 'event_id' => $event_id, 'freedomofassembly_message' => $message, 'freedomofassembly_error' => $error ? 1 : 0 ) ) );
        exit;
    }

    // Session binding leaves the legacy integer token value intact for rollback compatibility.
    // A rotated manage token supplies a persistent generation marker for corrected addresses.
    private function invitee_session_fingerprint( $invitee ) {
        $manage = (string) ( $invitee->manage_token ?? '' );
        $generation = 0 === strpos( $manage, 'v143_' ) ? $manage : '';
        return hash( 'sha256', (int) $invitee->event_id . '|' . $invitee->email_normalized . '|' . $generation );
    }

    private function issue_bound_invitee_session( $invitee ) {
        $token = 'v020_' . wp_generate_password( 32, false, false );
        set_transient( 'gatherflow_invitee_binding_' . $token, $this->invitee_session_fingerprint( $invitee ), 30 * MINUTE_IN_SECONDS );
        set_transient( 'gatherflow_invitee_token_' . $token, (int) $invitee->id, 30 * MINUTE_IN_SECONDS );
        return $token;
    }

    private function invitee_session_matches( $token, $invitee ) {
        if (strpos($token,'v020_') !== 0) return false;
        $binding = get_transient( 'gatherflow_invitee_binding_' . $token );
        if ( is_string( $binding ) && '' !== $binding ) { return hash_equals( $this->invitee_session_fingerprint( $invitee ), $binding ); }
        // Pre-upgrade sessions remain valid for uncorrected records only.
        return false;
    }

    public function handle_update_invitee() {
        $event_id = absint( $_POST['event_id'] ?? 0 );
        $invitee_id = absint( $_POST['invitee_id'] ?? 0 );
        $this->require_attendee_access( $event_id );
        check_admin_referer( 'freedomofassembly_update_invitee_' . $invitee_id );
        if ( ! $event_id || ! $invitee_id ) { wp_die( 'Invalid event or invitee.' ); }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
        $invitee = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d AND event_id = %d AND active = 1", $this->invitees_table, $invitee_id, $event_id ) );
        if ( ! $invitee ) { $this->invitee_edit_redirect( $event_id, 'Invitee record not found.', true ); }
        $revision = $this->invitee_edit_text( 'edit_revision' );
        if ( ! is_string( $revision ) || ! hash_equals( $this->invitee_edit_revision( $invitee ), $revision ) ) { $this->invitee_edit_redirect( $event_id, 'This record changed or the form is out of date. Reopen Manage and review the current information before saving.', true ); }
        $status = $this->invitee_edit_text( 'rsvp_status' );
        if ( ! in_array( $status, array( 'attending', 'not_attending', 'no_response' ), true ) ) { $this->invitee_edit_redirect( $event_id, 'Select a valid RSVP status.', true ); }
        $send_confirmation = 'attending' === $status && ! empty( $_POST['send_confirmation'] );
        $status_changed = $status !== $invitee->rsvp_status;
        $now = current_time( 'mysql' ); $data = array(); $prior = array(); $effective = array();
        $contact_changed = false;
        foreach ( array( 'first_name' => 190, 'last_name' => 190, 'organization' => 255 ) as $field => $limit ) {
            $old = $this->invitee_effective_field( $invitee, $field );
            $raw = $this->invitee_edit_text( 'edit_' . $field );
            if ( null === $raw ) { $this->invitee_edit_redirect( $event_id, 'Guest details are missing. Reopen Manage and try again.', true ); }
            $value = sanitize_text_field( $raw );
            if ( ! $this->invitee_edit_fits( $value, $limit ) ) { $this->invitee_edit_redirect( $event_id, 'A guest detail exceeds its maximum length.', true ); }
            if ( $value !== $old ) {
                // Existing public views fall back to original values for blank corrections.
                if ( '' === $value ) { $this->invitee_edit_redirect( $event_id, 'Existing names or organization cannot be cleared in this editor. Enter a corrected value.', true ); }
                $data['updated_' . $field] = $value === (string) $invitee->$field ? null : $value;
                $prior[] = $field . ': ' . $old; $contact_changed = true;
            }
            $effective[$field] = $value;
        }
        if ( $contact_changed ) {
            $data['data_change_flag'] = ( $effective['first_name'] !== (string) $invitee->first_name || $effective['last_name'] !== (string) $invitee->last_name || $effective['organization'] !== (string) $invitee->organization ) ? 1 : 0;
        }
        $email_raw = $this->invitee_edit_text( 'edit_email' );
        $email = $this->normalize_email( $email_raw );
        if ( ! $email || ( strlen( $email ) > 190 && $email !== $invitee->email_normalized ) ) { $this->invitee_edit_redirect( $event_id, 'Enter a valid email address of at most 190 characters.', true ); }
        $email_changed = $email !== $invitee->email_normalized;
        if ( $email_changed ) {
            if ( empty( $_POST['confirm_email_change'] ) ) { $this->invitee_edit_redirect( $event_id, 'Confirm that the corrected address belongs to the same guest before saving.', true ); }
            if ( (int) $invitee->invitation_queued ) { $this->invitee_edit_redirect( $event_id, 'This invitation is queued. Resolve the queue before correcting its address.', true ); }
            // Fail closed on suppression query errors; never use a correction to bypass an opt-out.
            $old_suppression = $this->suppression_record( $invitee->email ); $old_error = $wpdb->last_error;
            $new_suppression = $this->suppression_record( $email );
            if ( $old_suppression || $new_suppression || $old_error || $wpdb->last_error ) { $this->invitee_edit_redirect( $event_id, 'The address cannot be corrected here because of suppression status or a verification error. Ask an Event Administrator for assistance.', true ); }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
            $duplicate = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE event_id = %d AND email_normalized = %s AND id <> %d LIMIT 1", $this->invitees_table, $event_id, $email, $invitee_id ) );
            if ( $duplicate || $wpdb->last_error ) { $this->invitee_edit_redirect( $event_id, 'The corrected email is already associated with another record in this event, or could not be checked. No changes were made.', true ); }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
            $pending = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE event_id = %d AND email_normalized = %s AND status IN ('pending','approved','invited','invite_failed') AND id <> %d LIMIT 1", $this->referrals_table, $event_id, $email, (int) ( $invitee->referral_id ?? 0 ) ) );
            if ( $pending || $wpdb->last_error ) { $this->invitee_edit_redirect( $event_id, 'The corrected address is associated with another referral, or could not be checked. Resolve that referral before editing.', true ); }
            $data['email'] = $email; $data['email_normalized'] = $email;
            // Personalized links sent to the old mailbox must not authorize the corrected address.
            $data['manage_token'] = 'v143_' . wp_generate_password( 43, false, false );
            $data['unsubscribe_token'] = null;
            $prior[] = 'email: ' . $invitee->email;
        }
        if ( ! empty( $_POST['replace_hosts'] ) ) {
            $hosts = $this->parse_invitee_host_editor( $this->invitee_edit_text( 'edit_hosts' ), $invitee );
            if ( is_wp_error( $hosts ) ) { $this->invitee_edit_redirect( $event_id, $hosts->get_error_message(), true ); }
            $host_changed = false;
            foreach ( $hosts as $key => $value ) {
                if ( (string) $value !== (string) $invitee->$key ) { $data[$key] = $value; $host_changed = true; }
            }
            if ( $host_changed ) { $prior[] = 'Invited By: ' . str_replace( "\n", '; ', $this->invitee_host_editor_lines( $invitee ) ); }
        }
        if ( $status_changed ) {
            $data['rsvp_status'] = $status;
            $data['response_at'] = 'no_response' === $status ? null : $now;
        }
        $note_raw = $this->invitee_edit_text( 'internal_note' );
        if ( null === $note_raw ) { $this->invitee_edit_redirect( $event_id, 'The internal note field is missing.', true ); }
        $note = sanitize_textarea_field( $note_raw );
        if ( $prior ) {
            $note = trim( $note . "\n\n" . '[' . $now . ' — user #' . get_current_user_id() . '] Previous guest details: ' . implode( ' | ', $prior ) );
        }
        if ( strlen( $note ) > 60000 ) { $this->invitee_edit_redirect( $event_id, 'The internal note is too long. Shorten it before saving.', true ); }
        if ( $note !== (string) $invitee->internal_note ) { $data['internal_note'] = $note; }
        if ( ! $data && ! $send_confirmation ) { $this->invitee_edit_redirect( $event_id, 'No changes were needed.' ); }
        $capacity_event=$this->get_event($event_id);
        $prior_full=$this->foa_open_rsvp($capacity_event) && $this->event_capacity_reached($capacity_event);
        // Conditional write protects a response or record changed by another user since Manage was opened.
        if ( $data ) {
            $data['updated_at'] = $now;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
            $saved = $wpdb->update( $this->invitees_table, $data, $this->invitee_edit_snapshot( $invitee ) );
            if ( false === $saved ) { $this->invitee_edit_redirect( $event_id, 'The database rejected the update. No confirmation email was sent. Reload and verify the record.', true ); }
            if ( 0 === $saved ) { $this->invitee_edit_redirect( $event_id, 'The record changed while you were editing. Reopen Manage and review it before trying again. No confirmation email was sent.', true ); }
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
        $fresh = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d AND event_id = %d AND active = 1", $this->invitees_table, $invitee_id, $event_id ) );
        if ( ! $fresh || $fresh->rsvp_status !== $status || $fresh->email_normalized !== $email ) { $this->invitee_edit_redirect( $event_id, 'The record changed or could not be reloaded. Verify the current record before sending any confirmation.', true ); }
        $response_id = 0;
        if ( $status_changed ) {
            $this->foa_capacity_alert($capacity_event,$prior_full);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
            $history = $wpdb->insert( $this->responses_table, array( 'event_id' => $event_id, 'invitee_id' => $invitee_id, 'rsvp_status' => $status, 'submitted_first_name' => $this->invitee_effective_field( $fresh, 'first_name' ), 'submitted_last_name' => $this->invitee_effective_field( $fresh, 'last_name' ), 'submitted_organization' => $this->invitee_effective_field( $fresh, 'organization' ), 'source' => 'admin', 'confirmation_email_sent' => 0, 'additional_answers' => $fresh->additional_answers, 'created_at' => $now ) );
            if ( false === $history ) { $this->invitee_edit_redirect( $event_id, 'The guest record was saved, but response history could not be recorded. Verify the record before sending a confirmation.', true ); }
            $response_id = (int) $wpdb->insert_id;
        }
        if ( $send_confirmation ) {
            $event = $this->get_event( $event_id );
            $sent = $event && $this->send_confirmation_email( $event, $fresh, $this->invitee_effective_field( $fresh, 'first_name' ), $this->invitee_effective_field( $fresh, 'last_name' ), $this->invitee_effective_field( $fresh, 'organization' ) );
            if ( $sent && $response_id ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
                $logged = $wpdb->update( $this->responses_table, array( 'confirmation_email_sent' => 1 ), array( 'id' => $response_id, 'event_id' => $event_id, 'invitee_id' => $invitee_id ) );
                if ( false === $logged ) { $this->invitee_edit_redirect( $event_id, 'Record saved and confirmation sent, but its history flag could not be updated. Do not resend automatically.', true ); }
            }
            $this->invitee_edit_redirect( $event_id, $sent ? 'Invitee record saved and confirmation submitted to the mail service.' : ( 'disabled' === $this->alpha_mail_mode() ? 'Invitee record saved. Email notifications are disabled.' : 'Invitee record saved, but the confirmation email could not be sent.' ), ! $sent && 'disabled' !== $this->alpha_mail_mode() );
        }
        $this->invitee_edit_redirect( $event_id, 'Invitee record updated. No attendee confirmation was sent.' );
    }
}
