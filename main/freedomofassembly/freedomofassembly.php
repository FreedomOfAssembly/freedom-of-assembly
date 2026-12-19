<?php
/**
 * Plugin Name: Freedom of Assembly
 * Description: Free event invitations, RSVP management, registration, complimentary tickets and attendance.
 * Version: 1.0.1
 * Plugin URI: https://freedom-of-assembly.com/
 * Author: Freedom of Assembly
 * Author URI: https://freedom-of-assembly.com/
 * Contact: events@freedom-of-assembly.com
 * Requires at least: 6.4
 * Requires PHP: 8.2
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: freedomofassembly
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Avoid loading both versions during an upgrade.
if(class_exists('FreedomOfAssembly_Plugin',false) || class_exists('GatherFlow_Plugin',false) || in_array('gatherflow/gatherflow.php',(array)get_option('active_plugins',[]),true)){
    register_activation_hook(__FILE__,static function(){wp_die('Deactivate the earlier Freedom of Assembly plugin before activating this version.');});
    add_action('admin_notices',static function(){echo '<div class="notice notice-error"><p>Deactivate the earlier Freedom of Assembly plugin to complete the upgrade.</p></div>';});
    return;
}
require_once __DIR__ . '/includes/v14-recovery.php';
require_once __DIR__ . '/includes/v143-invitee-edit.php';

require_once __DIR__ . '/includes/v020-foundation.php';
require_once __DIR__ . '/includes/v031-hub.php';
require_once __DIR__ . '/includes/v032-sponsors.php';
require_once __DIR__ . '/includes/v034-workspace.php';
require_once __DIR__ . '/includes/v040-workflow.php';
require_once __DIR__.'/includes/demo-api.php';
require_once __DIR__.'/includes/v045-recurring.php';
require_once __DIR__.'/includes/admission.php';
require_once __DIR__.'/includes/setup-defaults.php';
require_once __DIR__.'/includes/waitlist.php';
require_once __DIR__.'/includes/safety.php';
require_once __DIR__.'/includes/records.php';
require_once __DIR__.'/includes/snapshot.php';
require_once __DIR__.'/includes/csv.php';
require_once __DIR__.'/includes/navigation.php';
final class FreedomOfAssembly_Plugin {
    use FOA_Navigation;
    use FOA_Csv;
    use FOA_Safety,FOA_Records,FOA_Snapshot;
    use FOA_Waitlist;
    use FOA_Setup_Defaults;
    use FOA_Admission;
    use FOA_Recurring;
    use FOA_Demo_API;

    use FreedomOfAssembly_Workspace;
    use FreedomOfAssembly_Workflow;
    use FreedomOfAssembly_Hub;
    use FreedomOfAssembly_Sponsors;
    use FreedomOfAssembly_Foundation;
    use FreedomOfAssembly_V14_Recovery;
    use FreedomOfAssembly_V143_Invitee_Edit;
    const VERSION = '1.0.1';
    const DB_VERSION = '1.3.13'; // No schema changes in 1.4.
    const DIAGNOSTICS_OPTION = 'gatherflow_public_diagnostics_v14';
    const FROM_NAME = 'Freedom of Assembly';
    const FROM_EMAIL = '';
    const CRON_HOOK = 'gatherflow_process_invitation_queue';
    const CAPABILITY = 'manage_freedomofassembly_events';
    const ATTENDEE_CAPABILITY = 'manage_freedomofassembly_event_attendees';
    const VIEW_CAPABILITY = 'view_freedomofassembly_event_attendees';
    const ADD_CAPABILITY = 'add_freedomofassembly_event_attendees';
    const EXPORT_CAPABILITY = 'export_freedomofassembly_event_attendees';
    const REMINDER_CAPABILITY = 'send_freedomofassembly_event_reminders';
    const USER_ACCESS_CAPABILITY = 'manage_freedomofassembly_event_users';
    const USER_META_EVENT_ACCESS = '_gatherflow_events_access';
    const USER_META_COORDINATOR_EVENTS = '_gatherflow_events_coordinator_event_ids';
    const USER_META_ACTIVE_EVENT = '_gatherflow_events_active_event_id';
    const OPTION_ACTIVE_EVENT = 'gatherflow_active_event_id';
    const OPTION_DB_VERSION = 'gatherflow_db_version';
    const OPTION_UPGRADE_PENDING = 'gatherflow_upgrade_pending';
    const OPTION_UPGRADE_ERROR = 'gatherflow_upgrade_error';
    const OPTION_UPGRADE_LOCK = 'gatherflow_upgrade_lock';
    const OPTION_CUSTOM_PRESETS = 'gatherflow_events_custom_presets';
    const OPTION_LEGAL_SETTINGS = 'gatherflow_events_legal_settings';
    const OPTION_UNSUBSCRIBE_PAGE = 'gatherflow_events_unsubscribe_page_id';
    const OPTION_COORDINATOR_ASSIGNMENTS_MIGRATED = 'gatherflow_events_coordinator_assignments_migrated_1206';

    private static $instance = null;
    private $events_table;
    private $invitees_table;
    private $responses_table;
    private $suppressions_table;
    private $reminders_table;
    private $referrals_table;

    public static function instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        global $wpdb;
        $this->safety_hooks();
        $this->foa_navigation_hooks();
        // Support previously issued email links, saved bookmarks and embedded shortcodes.
        foreach(['manage','unsubscribe','subscribe_verify','verify','unsubscribed','unsubscribe_error'] as $name){
            // Translate legacy query aliases only; downstream nonce/token validation remains mandatory.
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This is request routing, not authorization.
            if(isset($_GET['gatherflow_'.$name]) && is_string($_GET['gatherflow_'.$name]) && !isset($_GET['freedomofassembly_'.$name])) {
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Normalize the old URL parameter; no data is changed.
                $_GET['freedomofassembly_'.$name]=wp_slash(sanitize_text_field(wp_unslash($_GET['gatherflow_'.$name])));
            }
        }
        foreach(['event_ics'=>'download_ics','one_click_unsubscribe'=>'handle_one_click_unsubscribe'] as $old=>$cb){
            add_action('admin_post_gatherflow_'.$old,[$this,$cb]);
            add_action('admin_post_nopriv_gatherflow_'.$old,[$this,$cb]);
        }
        add_action('admin_init',static function(){
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect from an old admin bookmark.
            $page=isset($_GET['page']) && is_string($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : '';
            $method=isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
            if(preg_match('/^gatherflow(-[a-z0-9-]+)?$/D',$page) && $method==='GET'){
                $args=['page'=>'freedomofassembly'.substr($page,10)];
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only the destination URL is constructed.
                if(isset($_GET['event_id']) && is_string($_GET['event_id']))$args['event_id']=absint(wp_unslash($_GET['event_id']));
                wp_safe_redirect(add_query_arg($args,admin_url('admin.php')));exit;
            }
        },1);
        $this->events_table    = $wpdb->prefix . 'gatherflow_events';
        $this->invitees_table  = $wpdb->prefix . 'gatherflow_invitees';
        $this->responses_table = $wpdb->prefix . 'gatherflow_responses';
        $this->suppressions_table = $wpdb->prefix . 'gatherflow_email_suppressions';
        $this->reminders_table = $wpdb->prefix . 'gatherflow_event_reminders';
        $this->referrals_table = $wpdb->prefix . 'gatherflow_event_referrals';

        add_action('admin_post_foa_pass',[$this,'foa_pass']);
        add_action('admin_post_nopriv_foa_pass',[$this,'foa_pass']);
        add_action('admin_post_foa_door',[$this,'foa_door']);
        add_action('admin_post_nopriv_foa_door',[$this,'foa_door']);
        register_activation_hook( __FILE__, array( __CLASS__, 'activate' ) );

        // Database upgrades are intentionally deferred to admin_init. Running a
        // structural migration on every public request can take the entire site
        // down if a host handles a schema change differently than expected.
        add_filter( 'user_has_cap', array( $this, 'filter_freedomofassembly_event_capabilities' ), 10, 4 );
        add_action( 'admin_init', array( $this, 'maybe_upgrade' ), 5 );
        add_action( 'admin_notices', array( $this, 'upgrade_admin_notice' ) );
        add_action('admin_notices', function() {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin notice selection.
            $page = isset($_GET['page']) && is_string($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
            if (!current_user_can(self::CAPABILITY) || !in_array($page,['freedomofassembly','freedomofassembly-emails'],true)) return;
            $mode = $this->alpha_mail_mode();
            if ($mode==='live') return;
            echo '<div class="notice notice-info"><p>Event email is '.esc_html($mode==='test'?'in controlled test mode (use synthetic guest data).':'disabled.').' <a href="'.esc_url(admin_url('admin.php?page=freedomofassembly-mail-safety')).'">Review Mail Safety settings</a>.</p></div>';
        });
        add_action( 'init', array( $this, 'register_shortcode' ) );
        add_action( 'admin_menu', array( $this, 'register_admin_menu' ) );
        add_action('admin_menu',array($this,'foa_group_menu'),100);
        add_action('admin_notices',array($this,'foa_workspace_nav'));
        add_action('wp_ajax_foa_pick_starter',array($this,'foa_pick_starter'));
        add_action('admin_post_foa_apply_visual',array($this,'foa_apply_visual'));
        add_action('admin_post_foa_wait_confirm',[$this,'wl_confirm']);
        add_action('admin_post_nopriv_foa_wait_confirm',[$this,'wl_confirm']);
        add_action('foa_wait_tick',[$this,'wl_tick']);
        add_action('admin_post_foa_onboarding',array($this,'foa_onboarding_save'));
        add_action('admin_post_foa_preview_event',array($this,'foa_preview_event'));
        add_action('admin_post_foa_event_media',array($this,'foa_event_media_save'));
        add_action('template_redirect',array($this,'foa_redirect_old_event_url'),1);
        add_action('admin_post_foa_sponsors',array($this,'foa_sponsor_save'));
        add_action('admin_post_foa_hub',array($this,'foa_hub_save'));
        add_action( 'admin_post_freedomofassembly_foundation', array( $this, 'foundation_save' ) );
        add_action( 'admin_post_freedomofassembly_alpha_settings', array( $this, 'save_alpha_settings' ) );
        add_action( 'admin_menu', array( $this, 'limit_restricted_admin_menu' ), 999 );
        add_action( 'load-post.php', array( $this, 'redirect_restricted_event_page_editor' ) );
        add_filter( 'login_redirect', array( $this, 'restricted_login_redirect' ), 10, 3 );
        add_action( 'admin_enqueue_scripts', array( $this, 'admin_assets' ) );
        add_action( 'admin_footer', array( $this, 'render_admin_release_footer' ) );
        add_action( 'user_new_form', array( $this, 'render_new_user_event_access_field' ) );
        add_action( 'edit_user_profile', array( $this, 'render_edit_user_event_access_field' ) );
        add_action( 'show_user_profile', array( $this, 'render_edit_user_event_access_field' ) );
        add_action( 'user_register', array( $this, 'save_native_user_event_access' ) );
        add_action( 'edit_user_profile_update', array( $this, 'save_native_user_event_access' ) );
        add_action( 'personal_options_update', array( $this, 'save_native_user_event_access' ) );
        add_action( 'wp_enqueue_scripts', array( $this, 'front_assets' ) );
        add_filter('template_include',array($this,'foa_dedicated_template'),99);
        add_action( 'template_redirect', array( $this, 'protect_public_page' ), 0 );
        add_action( 'init', array( $this, 'schedule_diagnostic_cleanup' ) );
        add_action( 'gatherflow_v14_cleanup_diagnostics', array( $this, 'cleanup_diagnostics' ) );
        register_deactivation_hook(__FILE__,static function(){wp_clear_scheduled_hook('foa_retention_daily');});
        register_deactivation_hook( __FILE__, array( __CLASS__, 'deactivate_v14' ) );
        foreach ( array( 'freedomofassembly_refresh_public_nonce' => 'ajax_refresh_public_nonce', 'freedomofassembly_report_public_failure' => 'ajax_report_public_failure' ) as $action => $method ) {
            add_action( 'wp_ajax_' . $action, array( $this, $method ) );
            add_action( 'wp_ajax_nopriv_' . $action, array( $this, $method ) );
        }
        add_filter( 'body_class', array( $this, 'body_class' ) );
        add_filter( 'wp_robots', array( $this, 'robots' ) );

        add_action( 'wp_ajax_nopriv_freedomofassembly_lookup_invitee', array( $this, 'ajax_lookup_invitee' ) );
        add_action( 'wp_ajax_freedomofassembly_lookup_invitee', array( $this, 'ajax_lookup_invitee' ) );
        add_action( 'wp_ajax_nopriv_freedomofassembly_manage_invitee', array( $this, 'ajax_manage_invitee' ) );
        add_action( 'wp_ajax_freedomofassembly_manage_invitee', array( $this, 'ajax_manage_invitee' ) );
        add_action( 'wp_ajax_nopriv_freedomofassembly_submit_rsvp', array( $this, 'ajax_submit_rsvp' ) );
        add_action( 'wp_ajax_freedomofassembly_submit_rsvp', array( $this, 'ajax_submit_rsvp' ) );
        add_action( 'wp_ajax_nopriv_freedomofassembly_submit_referral', array( $this, 'ajax_submit_referral' ) );
        add_action( 'wp_ajax_freedomofassembly_submit_referral', array( $this, 'ajax_submit_referral' ) );
        add_action( 'wp_ajax_freedomofassembly_refresh_event_preview', array( $this, 'ajax_refresh_event_preview' ) );

        add_action( 'admin_post_nopriv_freedomofassembly_event_ics', array( $this, 'download_ics' ) );
        add_action( 'admin_post_freedomofassembly_event_ics', array( $this, 'download_ics' ) );
        add_action( 'admin_post_nopriv_freedomofassembly_process_unsubscribe', array( $this, 'handle_process_unsubscribe' ) );
        add_action( 'admin_post_freedomofassembly_process_unsubscribe', array( $this, 'handle_process_unsubscribe' ) );
        add_action( 'admin_post_nopriv_freedomofassembly_one_click_unsubscribe', array( $this, 'handle_one_click_unsubscribe' ) );
        add_action( 'admin_post_freedomofassembly_one_click_unsubscribe', array( $this, 'handle_one_click_unsubscribe' ) );

        add_action( 'admin_post_freedomofassembly_save_event', array( $this, 'handle_save_event' ) );
        add_action( 'admin_post_freedomofassembly_duplicate_event', array( $this, 'handle_duplicate_event' ) );
        add_action( 'admin_post_freedomofassembly_add_event', array( $this, 'handle_add_event' ) );
        add_action( 'admin_post_freedomofassembly_create_preset', array( $this, 'handle_create_preset' ) );
        add_action( 'admin_post_freedomofassembly_duplicate_preset', array( $this, 'handle_duplicate_preset' ) );
        add_action( 'admin_post_freedomofassembly_update_preset', array( $this, 'handle_update_preset' ) );
        add_action( 'admin_post_freedomofassembly_save_preset_settings', array( $this, 'handle_save_preset_settings' ) );
        add_action( 'admin_post_freedomofassembly_preset_status', array( $this, 'handle_preset_status' ) );
        add_action( 'admin_post_freedomofassembly_delete_preset', array( $this, 'handle_delete_preset' ) );
        add_action( 'admin_post_freedomofassembly_event_status', array( $this, 'handle_event_status' ) );
        add_action( 'admin_post_freedomofassembly_purge_event', array( $this, 'handle_purge_event' ) );
        add_action( 'admin_post_freedomofassembly_delete_event', array( $this, 'handle_delete_event' ) );
        add_action( 'admin_post_freedomofassembly_create_event_page', array( $this, 'handle_create_event_page' ) );
        add_action( 'admin_post_freedomofassembly_add_invitee', array( $this, 'handle_add_invitee' ) );
        add_action( 'admin_post_freedomofassembly_update_invitee', array( $this, 'handle_update_invitee' ) );
        add_action( 'admin_post_freedomofassembly_review_nomination', array( $this, 'handle_review_nomination' ) );
        add_action( 'admin_post_freedomofassembly_import_csv', array( $this, 'handle_import_csv' ) );
        add_action( 'admin_post_freedomofassembly_import_outlook_status', array( $this, 'handle_import_outlook_status' ) );
        add_action( 'admin_post_freedomofassembly_bulk_update_invitees', array( $this, 'handle_bulk_update_invitees' ) );
        add_action( 'admin_post_freedomofassembly_save_email_settings', array( $this, 'handle_save_email_settings' ) );
        add_action( 'admin_post_freedomofassembly_save_legal_settings', array( $this, 'handle_save_legal_settings' ) );
        add_action( 'admin_post_freedomofassembly_add_suppression', array( $this, 'handle_add_suppression' ) );
        add_action( 'admin_post_freedomofassembly_restore_suppression', array( $this, 'handle_restore_suppression' ) );
        add_action( 'admin_post_freedomofassembly_export_suppressions', array( $this, 'handle_export_suppressions' ) );
        add_action( 'admin_post_freedomofassembly_save_registration_fields', array( $this, 'handle_save_registration_fields' ) );
        add_action( 'admin_post_freedomofassembly_send_test_email', array( $this, 'handle_send_test_email' ) );
        add_action( 'admin_post_freedomofassembly_send_invitation', array( $this, 'handle_send_invitation' ) );
        add_action( 'admin_post_freedomofassembly_bulk_invitee_action', array( $this, 'handle_bulk_invitee_action' ) );
        add_action( 'admin_post_freedomofassembly_export_mail_merge', array( $this, 'handle_export_mail_merge' ) );
        add_action( 'admin_post_freedomofassembly_download_mail_merge_template', array( $this, 'handle_download_mail_merge_template' ) );
        add_action( 'admin_post_freedomofassembly_download_reminder_mail_merge_template', array( $this, 'handle_download_reminder_mail_merge_template' ) );
        add_action( 'admin_post_freedomofassembly_export_csv', array( $this, 'handle_export_csv' ) );
        add_action( 'admin_post_freedomofassembly_export_invitees', array( $this, 'handle_export_invitees' ) );
        add_action( 'admin_post_freedomofassembly_export_reminder_mail_merge', array( $this, 'handle_export_reminder_mail_merge' ) );
        add_action( 'admin_post_freedomofassembly_mark_reminders_external', array( $this, 'handle_mark_reminders_external' ) );
        add_action( 'wp_ajax_freedomofassembly_send_reminder_one', array( $this, 'ajax_send_reminder_one' ) );
        add_action( 'admin_post_freedomofassembly_preview_event_users', array( $this, 'handle_preview_event_users' ) );
        add_action( 'admin_post_freedomofassembly_import_event_users', array( $this, 'handle_import_event_users' ) );
        add_action( 'admin_post_freedomofassembly_add_event_user', array( $this, 'handle_add_event_user' ) );
        add_action( 'admin_post_freedomofassembly_update_event_user', array( $this, 'handle_update_event_user' ) );
        add_action( 'admin_post_freedomofassembly_download_sample_csv', array( $this, 'handle_download_sample_csv' ) );
        add_action( 'admin_post_freedomofassembly_queue_invitations', array( $this, 'handle_queue_invitations' ) );
        add_action( 'admin_post_freedomofassembly_pause_invitation_queue', array( $this, 'handle_pause_invitation_queue' ) );
        add_action( 'admin_post_freedomofassembly_resume_invitation_queue', array( $this, 'handle_resume_invitation_queue' ) );
        add_action( 'admin_post_freedomofassembly_clear_invitation_queue', array( $this, 'handle_clear_invitation_queue' ) );
        add_action( 'admin_post_freedomofassembly_run_invitation_batch', array( $this, 'handle_run_invitation_batch' ) );
        add_action( self::CRON_HOOK, array( $this, 'process_invitation_queue' ), 10, 1 );
    }

    public static function activate() {
        $plugin = self::instance();
        add_role('freedomofassembly_checkin','Freedom of Assembly Check-in',['read'=>true]);
        $plugin->grant_capabilities();

        // Keep activation deliberately conservative. Existing installations
        // are upgraded during admin_init, where failures can be contained and
        // reported without causing a public-facing critical error.
        $installed = (string) get_option( self::OPTION_DB_VERSION, '' );
        if ( version_compare( $installed, self::DB_VERSION, '>=' ) && ! get_option( self::OPTION_UPGRADE_PENDING, false ) ) { return; }
        update_option( self::OPTION_UPGRADE_PENDING, 1, false );
        delete_option( self::OPTION_UPGRADE_ERROR );
        if ( '' !== $installed ) {
            return;
        }

        // Fresh installs still need a usable initial event. Any unexpected
        // exception is stored for the dashboard rather than allowed to abort
        // plugin activation.
        try {
            $plugin->create_tables();
            $plugin->ensure_reminder_schema();
            $plugin->ensure_email_post_button_columns();
            $plugin->ensure_multi_event_columns();
            $plugin->ensure_visual_background_columns();
            $event_id = $plugin->create_default_event();
            if ( $event_id ) {
                update_option( self::OPTION_ACTIVE_EVENT, $event_id );
                $plugin->create_or_update_event_page( $event_id, true );
            }
            $plugin->ensure_legal_settings_defaults();
            $plugin->ensure_unsubscribe_page();
            $plugin->ensure_email_defaults();
            $plugin->ensure_reminder_defaults();
            update_option( self::OPTION_DB_VERSION, self::DB_VERSION );
            delete_option( self::OPTION_UPGRADE_PENDING );
        } catch ( Throwable $e ) {
            $plugin->record_upgrade_error( $e );
        }
    }

    public function maybe_upgrade() {
        $installed = (string) get_option( self::OPTION_DB_VERSION, '' );
        $pending   = (bool) get_option( self::OPTION_UPGRADE_PENDING, false );
        if ( ! $pending && version_compare( $installed, self::DB_VERSION, '>=' ) ) {
            return;
        }

        // Avoid overlapping migrations when two admin requests arrive at the
        // same time. The lock expires automatically after five minutes.
        $lock = (int) get_option( self::OPTION_UPGRADE_LOCK, 0 );
        if ( $lock && ( time() - $lock ) < 300 ) {
            return;
        }
        update_option( self::OPTION_UPGRADE_LOCK, time(), false );

        try {
            $this->create_tables();
            $this->ensure_reminder_schema();
            $this->ensure_email_post_button_columns();
            $this->ensure_email_banner_columns();
            $this->ensure_multi_event_columns();
            $this->ensure_visual_background_columns();
            $this->grant_capabilities();
            $this->migrate_legacy_event_roles();
            $this->migrate_multi_event_state_safely();
            $this->migrate_coordinator_event_assignments();
            $this->migrate_event_pages_to_footer_template();
            $this->ensure_legal_settings_defaults();
            $this->ensure_unsubscribe_page();
            $this->ensure_email_defaults();
            $this->ensure_reminder_defaults();

            update_option( self::OPTION_DB_VERSION, self::DB_VERSION );
            delete_option( self::OPTION_UPGRADE_PENDING );
            delete_option( self::OPTION_UPGRADE_ERROR );
        } catch ( Throwable $e ) {
            $this->record_upgrade_error( $e );
        }

        delete_option( self::OPTION_UPGRADE_LOCK );
    }

    /**
     * Perform only the data repairs required for the multi-event model. Page
     * creation and page-template updates are intentionally excluded from an
     * automatic upgrade; those operations remain available from Event Settings.
     */
    private function migrate_multi_event_state_safely() {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $event_ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i ORDER BY id ASC", $this->events_table ) );
        if ( empty( $event_ids ) ) {
            $event_id = $this->create_default_event();
            if ( $event_id ) {
                $event_ids = array( $event_id );
            }
        }

        if ( ! empty( $event_ids ) ) {
            $active_id = absint( get_option( self::OPTION_ACTIVE_EVENT, 0 ) );
            if ( ! $active_id || ! in_array( $active_id, array_map( 'intval', $event_ids ), true ) ) {
                update_option( self::OPTION_ACTIVE_EVENT, (int) end( $event_ids ) );
            }
        }

        // Normalize only empty or legacy statuses. Do not alter a deliberate
        // archived/published state or touch the associated WordPress page.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'draft' WHERE status IS NULL OR status = ''", $this->events_table ) );
    }

    private function record_upgrade_error( $error ) {
        $message = is_object( $error ) && method_exists( $error, 'getMessage' ) ? $error->getMessage() : 'Unknown upgrade error.';
        $file    = is_object( $error ) && method_exists( $error, 'getFile' ) ? $error->getFile() : '';
        $line    = is_object( $error ) && method_exists( $error, 'getLine' ) ? (int) $error->getLine() : 0;
        $detail  = trim( $message . ( $file ? ' in ' . $file : '' ) . ( $line ? ' on line ' . $line : '' ) );

        update_option( self::OPTION_UPGRADE_ERROR, $detail, false );
        update_option( self::OPTION_UPGRADE_PENDING, 1, false );
        // Persisted above for the site administrator; do not emit database error details into the server log.
    }

    public function upgrade_admin_notice() {
        if ( ! current_user_can( self::CAPABILITY ) ) {
            return;
        }
        $error = (string) get_option( self::OPTION_UPGRADE_ERROR, '' );
        if ( '' === $error ) {
            return;
        }
        echo '<div class="notice notice-error"><p><strong>Freedom of Assembly could not complete its database upgrade.</strong></p><p>' . esc_html( $error ) . '</p><p>The plugin remains active so the error can be corrected without taking down the website.</p></div>';
    }

    private function create_tables() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $charset_collate = $wpdb->get_charset_collate();

        $events_sql = "CREATE TABLE {$this->events_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            title varchar(255) NOT NULL,
            slug varchar(200) NOT NULL,
            page_id bigint(20) unsigned NOT NULL DEFAULT 0,
            event_date date NOT NULL,
            start_time time NOT NULL,
            end_time time NOT NULL,
            timezone varchar(64) NOT NULL DEFAULT 'UTC',
            venue varchar(255) NOT NULL,
            address text NOT NULL,
            maps_url text NULL,
            maps_embed_url text NULL,
            description longtext NULL,
            capacity int(11) NOT NULL DEFAULT 1000,
            guest_referral_mode varchar(20) NOT NULL DEFAULT 'neither',
            referral_reason_enabled tinyint(1) NOT NULL DEFAULT 1,
            referral_reason_required tinyint(1) NOT NULL DEFAULT 0,
            referral_reason_question varchar(255) NOT NULL DEFAULT '',
            registration_open datetime NULL,
            registration_close datetime NULL,
            registration_not_open_message text NULL,
            registration_closed_message text NULL,
            gatherflow_logo_id bigint(20) unsigned NOT NULL DEFAULT 0,
            lr_logo_id bigint(20) unsigned NOT NULL DEFAULT 0,
            hero_image_ids longtext NULL,
            overlay_color varchar(7) NOT NULL DEFAULT '#061c2b',
            overlay_opacity decimal(3,2) NOT NULL DEFAULT 0.62,
            hero_text_color varchar(7) NOT NULL DEFAULT '#ffffff',
            heading_color varchar(7) NOT NULL DEFAULT '#061c2b',
            body_text_color varchar(7) NOT NULL DEFAULT '#263746',
            accent_color varchar(7) NOT NULL DEFAULT '#00aacc',
            details_background_color varchar(7) NOT NULL DEFAULT '#f6f2eb',
            card_background_color varchar(7) NOT NULL DEFAULT '#ffffff',
            rsvp_background_color varchar(7) NOT NULL DEFAULT '#061c2b',
            rsvp_text_color varchar(7) NOT NULL DEFAULT '#ffffff',
            footer_background_color varchar(7) NOT NULL DEFAULT '#eef1f3',
            footer_text_color varchar(7) NOT NULL DEFAULT '#5e6c76',
            slide_interval int(11) NOT NULL DEFAULT 6500,
            transition_duration int(11) NOT NULL DEFAULT 1600,
            hero_eyebrow varchar(255) NULL,
            hero_heading varchar(255) NULL,
            hero_subheading text NULL,
            hero_eyebrow_color varchar(7) NULL,
            hero_eyebrow_font_size int(11) NOT NULL DEFAULT 12,
            hero_eyebrow_font_weight int(11) NOT NULL DEFAULT 700,
            hero_title_color varchar(7) NULL,
            hero_title_font_size int(11) NOT NULL DEFAULT 94,
            hero_title_mobile_size int(11) NOT NULL DEFAULT 52,
            hero_title_font_weight int(11) NOT NULL DEFAULT 400,
            details_eyebrow varchar(255) NULL,
            details_heading varchar(255) NULL,
            rsvp_kicker varchar(255) NULL,
            rsvp_heading varchar(255) NULL,
            rsvp_intro text NULL,
            rsvp_kicker_color varchar(7) NULL,
            rsvp_kicker_font_size int(11) NOT NULL DEFAULT 12,
            rsvp_kicker_font_weight int(11) NOT NULL DEFAULT 700,
            rsvp_heading_color varchar(7) NULL,
            rsvp_heading_font_size int(11) NOT NULL DEFAULT 60,
            rsvp_intro_color varchar(7) NULL,
            rsvp_intro_font_size int(11) NOT NULL DEFAULT 18,
            page_heading_font varchar(30) NOT NULL DEFAULT 'serif',
            page_body_font varchar(30) NOT NULL DEFAULT 'sans',
            post_rsvp_content longtext NULL,
            unrecognized_message text NULL,
            confirmation_message text NULL,
            decline_message text NULL,
            invitation_subject varchar(255) NULL,
            invitation_heading varchar(255) NULL,
            invitation_greeting_mode varchar(30) NOT NULL DEFAULT 'first_name',
            invitation_greeting varchar(255) NULL,
            invitation_body longtext NULL,
            invitation_post_rsvp longtext NULL,
            confirmation_subject varchar(255) NULL,
            confirmation_heading varchar(255) NULL,
            confirmation_greeting_mode varchar(30) NOT NULL DEFAULT 'none',
            confirmation_greeting varchar(255) NULL,
            confirmation_body longtext NULL,
            confirmation_instructions longtext NULL,
            confirmation_post_rsvp longtext NULL,
            reminder_subject varchar(255) NULL,
            reminder_heading varchar(255) NULL,
            reminder_body longtext NULL,
            reminder_button_text varchar(100) NULL,
            email_logo_id bigint(20) unsigned NOT NULL DEFAULT 0,
            email_banner_id bigint(20) unsigned NOT NULL DEFAULT 0,
            invitation_banner_id bigint(20) unsigned NOT NULL DEFAULT 0,
            confirmation_banner_id bigint(20) unsigned NOT NULL DEFAULT 0,
            reminder_banner_id bigint(20) unsigned NOT NULL DEFAULT 0,
            email_outer_background_color varchar(7) NOT NULL DEFAULT '#f2f4f6',
            email_card_background_color varchar(7) NOT NULL DEFAULT '#ffffff',
            email_header_background_color varchar(7) NOT NULL DEFAULT '#061c2b',
            email_header_text_color varchar(7) NOT NULL DEFAULT '#ffffff',
            email_heading_color varchar(7) NOT NULL DEFAULT '#061c2b',
            email_body_text_color varchar(7) NOT NULL DEFAULT '#263746',
            email_button_background_color varchar(7) NOT NULL DEFAULT '#00aacc',
            email_button_hover_color varchar(7) NOT NULL DEFAULT '#008fa8',
            email_button_text_color varchar(7) NOT NULL DEFAULT '#ffffff',
            email_divider_color varchar(7) NOT NULL DEFAULT '#d9e1e5',
            email_footer_background_color varchar(7) NOT NULL DEFAULT '#eef1f3',
            email_footer_text_color varchar(7) NOT NULL DEFAULT '#576672',
            email_heading_font varchar(30) NOT NULL DEFAULT 'sans',
            email_body_font varchar(30) NOT NULL DEFAULT 'sans',
            email_button_font varchar(30) NOT NULL DEFAULT 'sans',
            email_logo_max_width int(11) NOT NULL DEFAULT 250,
            email_banner_alt_text varchar(255) NULL,
            invitation_banner_alt_text varchar(255) NULL,
            confirmation_banner_alt_text varchar(255) NULL,
            reminder_banner_alt_text varchar(255) NULL,
            invitation_button_text varchar(100) NOT NULL DEFAULT 'RSVP',
            confirmation_button_text varchar(100) NOT NULL DEFAULT 'View event website',
            registration_access varchar(30) NOT NULL DEFAULT 'invitation_only',
            response_mode varchar(30) NOT NULL DEFAULT 'rsvp',
            response_prompt varchar(255) NULL,
            positive_response_label varchar(255) NULL,
            negative_response_label varchar(255) NULL,
            response_submit_label varchar(100) NULL,
            privacy_acknowledgment_enabled tinyint(1) NOT NULL DEFAULT 1,
            privacy_acknowledgment_text text NULL,
            hero_action_label varchar(100) NULL,
            show_calendar_links tinyint(1) NOT NULL DEFAULT 1,
            notification_to varchar(255) NULL,
            notification_cc text NULL,
            notification_bcc text NULL,
            date_display_mode varchar(20) NOT NULL DEFAULT 'exact',
            custom_date_text varchar(255) NULL,
            time_display_mode varchar(20) NOT NULL DEFAULT 'exact',
            custom_time_text varchar(255) NULL,
            email_signoff longtext NULL,
            email_legal_footer longtext NULL,
            privacy_url text NULL,
            reply_to_email varchar(255) NULL,
            reply_to_name varchar(255) NULL,
            batch_size int(11) NOT NULL DEFAULT 20,
            batch_interval_minutes int(11) NOT NULL DEFAULT 10,
            batch_daily_limit int(11) NOT NULL DEFAULT 300,
            invitation_queue_status varchar(20) NOT NULL DEFAULT 'idle',
            invitation_queue_started_at datetime NULL,
            additional_fields_enabled tinyint(1) NOT NULL DEFAULT 0,
            registration_fields longtext NULL,
            legal_footer longtext NULL,
            status varchar(20) NOT NULL DEFAULT 'draft',
            duplicated_from bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY slug (slug),
            KEY status (status)
        ) $charset_collate;";

        $invitees_sql = "CREATE TABLE {$this->invitees_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            event_id bigint(20) unsigned NOT NULL,
            first_name varchar(190) NOT NULL DEFAULT '',
            last_name varchar(190) NOT NULL DEFAULT '',
            organization varchar(255) NOT NULL DEFAULT '',
            email varchar(255) NOT NULL,
            email_normalized varchar(255) NOT NULL,
            updated_first_name varchar(190) NULL,
            updated_last_name varchar(190) NULL,
            updated_organization varchar(255) NULL,
            invited_by longtext NULL,
            invited_by_details longtext NULL,
            invitation_source varchar(30) NOT NULL DEFAULT 'direct',
            referral_id bigint(20) unsigned NOT NULL DEFAULT 0,
            referral_source_invitee_id bigint(20) unsigned NOT NULL DEFAULT 0,
            referred_by_name varchar(255) NULL,
            referred_by_email varchar(255) NULL,
            rsvp_status varchar(20) NOT NULL DEFAULT 'no_response',
            response_at datetime NULL,
            invitation_sent tinyint(1) NOT NULL DEFAULT 0,
            invitation_sent_at datetime NULL,
            invitation_sent_method varchar(30) NULL,
            invitation_queued tinyint(1) NOT NULL DEFAULT 0,
            invitation_attempts int(11) NOT NULL DEFAULT 0,
            invitation_last_attempt_at datetime NULL,
            invitation_last_error text NULL,
            reminder_sent_at datetime NULL,
            reminder_count int(11) NOT NULL DEFAULT 0,
            reminder_sent_method varchar(30) NULL,
            reminder_last_status varchar(30) NULL,
            reminder_last_error text NULL,
            multiple_host_flag tinyint(1) NOT NULL DEFAULT 0,
            data_change_flag tinyint(1) NOT NULL DEFAULT 0,
            conflict_flag tinyint(1) NOT NULL DEFAULT 0,
            internal_note text NULL,
            active tinyint(1) NOT NULL DEFAULT 1,
            additional_answers longtext NULL,
            manage_token varchar(64) NULL,
            unsubscribe_token varchar(64) NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY event_email (event_id,email_normalized(190)),
            KEY event_status (event_id,rsvp_status),
            KEY event_active (event_id,active),
            KEY event_queue (event_id,invitation_queued,invitation_sent),
            KEY event_reminder (event_id,reminder_sent_at),
            KEY manage_token (manage_token),
            KEY unsubscribe_token (unsubscribe_token)
        ) $charset_collate;";

        $responses_sql = "CREATE TABLE {$this->responses_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            event_id bigint(20) unsigned NOT NULL,
            invitee_id bigint(20) unsigned NOT NULL,
            rsvp_status varchar(20) NOT NULL,
            submitted_first_name varchar(190) NULL,
            submitted_last_name varchar(190) NULL,
            submitted_organization varchar(255) NULL,
            source varchar(20) NOT NULL DEFAULT 'public',
            confirmation_email_sent tinyint(1) NOT NULL DEFAULT 0,
            additional_answers longtext NULL,
            manage_token varchar(64) NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY invitee_created (invitee_id,created_at),
            KEY event_created (event_id,created_at)
        ) $charset_collate;";


        $suppressions_sql = "CREATE TABLE {$this->suppressions_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            email varchar(255) NOT NULL,
            email_normalized varchar(255) NOT NULL,
            source_event_id bigint(20) unsigned NOT NULL DEFAULT 0,
            source_invitee_id bigint(20) unsigned NOT NULL DEFAULT 0,
            method varchar(40) NOT NULL DEFAULT 'recipient_link',
            reason_code varchar(60) NULL,
            reason_text text NULL,
            active tinyint(1) NOT NULL DEFAULT 1,
            unsubscribed_at datetime NOT NULL,
            restored_at datetime NULL,
            restored_by bigint(20) unsigned NOT NULL DEFAULT 0,
            restore_note text NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY email_normalized (email_normalized(190)),
            KEY active_unsubscribed (active,unsubscribed_at),
            KEY source_event (source_event_id)
        ) $charset_collate;";

        $reminders_sql = "CREATE TABLE {$this->reminders_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            event_id bigint(20) unsigned NOT NULL,
            invitee_id bigint(20) unsigned NOT NULL,
            email varchar(255) NOT NULL,
            method varchar(30) NOT NULL DEFAULT 'wordpress',
            status varchar(30) NOT NULL DEFAULT '',
            subject text NULL,
            error_message text NULL,
            sent_by bigint(20) unsigned NOT NULL DEFAULT 0,
            sent_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY event_invitee (event_id,invitee_id),
            KEY event_sent (event_id,sent_at),
            KEY email (email(190))
        ) $charset_collate;";

        $referrals_sql = "CREATE TABLE {$this->referrals_table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            event_id bigint(20) unsigned NOT NULL,
            source_invitee_id bigint(20) unsigned NOT NULL,
            referral_type varchar(20) NOT NULL DEFAULT 'nominate',
            first_name varchar(190) NOT NULL,
            last_name varchar(190) NOT NULL,
            organization varchar(255) NOT NULL DEFAULT '',
            email varchar(255) NOT NULL,
            email_normalized varchar(255) NOT NULL,
            referred_by_name varchar(255) NOT NULL DEFAULT '',
            referred_by_email varchar(255) NOT NULL DEFAULT '',
            source_contact_name varchar(255) NOT NULL DEFAULT '',
            source_contact_email varchar(255) NOT NULL DEFAULT '',
            source_contact_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            business_purpose_acknowledged tinyint(1) NOT NULL DEFAULT 0,
            referral_reason text NULL,
            status varchar(30) NOT NULL DEFAULT 'pending',
            reviewed_by bigint(20) unsigned NOT NULL DEFAULT 0,
            reviewed_at datetime NULL,
            review_note text NULL,
            created_invitee_id bigint(20) unsigned NOT NULL DEFAULT 0,
            invitation_email_sent tinyint(1) NOT NULL DEFAULT 0,
            invitation_email_sent_at datetime NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY event_status (event_id,status),
            KEY event_email (event_id,email_normalized(190)),
            KEY source_invitee (source_invitee_id),
            KEY source_contact_user (source_contact_user_id)
        ) $charset_collate;";

        dbDelta( $events_sql );
        dbDelta( $invitees_sql );
        dbDelta( $responses_sql );
        dbDelta( $suppressions_sql );
        dbDelta( $reminders_sql );
        dbDelta( $referrals_sql );
    }

    private function ensure_email_defaults() {
        global $wpdb;
        $default_signoff = "Sincerely,\nThe team at the event organizer";
        $legal_settings = $this->legal_settings();
        $default_legal = $legal_settings['email_disclaimer'];
        $default_privacy = $legal_settings['privacy_url'];
        $default_reply_to = '';
        $default_reply_name = 'Freedom of Assembly';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET email_signoff = %s WHERE email_signoff IS NULL OR email_signoff = ''", $this->events_table, $default_signoff ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET email_legal_footer = %s WHERE email_legal_footer IS NULL OR email_legal_footer = ''", $this->events_table, $default_legal ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET privacy_url = %s WHERE privacy_url IS NULL OR privacy_url = ''", $this->events_table, $default_privacy ) );
        $default_privacy_acknowledgment = 'By submitting this form, you acknowledge that the event organizer will use the information provided to administer this event in accordance with our Privacy Notice.';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET privacy_acknowledgment_text = %s WHERE privacy_acknowledgment_text IS NULL OR privacy_acknowledgment_text = ''", $this->events_table, $default_privacy_acknowledgment ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET privacy_acknowledgment_enabled = 1 WHERE privacy_acknowledgment_enabled IS NULL", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET reply_to_email = %s WHERE reply_to_email IS NULL OR reply_to_email = '' OR reply_to_email = 'legacy@example.invalid'", $this->events_table, $default_reply_to ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET notification_to = %s WHERE notification_to = %s", $this->events_table, '', 'legacy@example.invalid' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET reply_to_name = %s WHERE reply_to_name IS NULL OR reply_to_name = ''", $this->events_table, $default_reply_name ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET invitation_button_text = 'RSVP' WHERE invitation_button_text IS NULL OR invitation_button_text = ''", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET confirmation_button_text = 'View or change RSVP' WHERE confirmation_button_text IS NULL OR confirmation_button_text = '' OR confirmation_button_text = 'View event website'", $this->events_table ) );
        $default_confirmation_instructions = 'Add the event to your calendar below. Should your plans change, use the View or change RSVP link or contact us at {reply_to_email}.';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET confirmation_instructions = %s WHERE confirmation_instructions IS NULL OR confirmation_instructions = ''", $this->events_table, $default_confirmation_instructions ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET registration_not_open_message = 'Registration for this event is not yet open.' WHERE registration_not_open_message IS NULL OR registration_not_open_message = ''", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET registration_closed_message = 'Registration for this event has closed. Please contact the event team if you need assistance.' WHERE registration_closed_message IS NULL OR registration_closed_message = ''", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET email_logo_max_width = 250 WHERE email_logo_max_width IS NULL OR email_logo_max_width < 80", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET email_button_hover_color = '#008fa8' WHERE email_button_hover_color IS NULL OR email_button_hover_color = ''", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET email_divider_color = '#d9e1e5' WHERE email_divider_color IS NULL OR email_divider_color = ''", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET details_eyebrow = 'Event details' WHERE details_eyebrow IS NULL", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET details_heading = 'Join us' WHERE details_heading IS NULL", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET rsvp_kicker = 'Space is limited' WHERE rsvp_kicker IS NULL", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET rsvp_heading = 'Please confirm your attendance' WHERE rsvp_heading IS NULL", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET rsvp_intro = 'Use the email address to which your invitation was sent.' WHERE rsvp_intro IS NULL", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET hero_eyebrow_font_size = 12 WHERE hero_eyebrow_font_size IS NULL OR hero_eyebrow_font_size < 8", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET hero_eyebrow_font_weight = 700 WHERE hero_eyebrow_font_weight IS NULL OR hero_eyebrow_font_weight < 100", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET hero_title_font_size = 94 WHERE hero_title_font_size IS NULL OR hero_title_font_size < 30", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET hero_title_mobile_size = 52 WHERE hero_title_mobile_size IS NULL OR hero_title_mobile_size < 24", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET hero_title_font_weight = 400 WHERE hero_title_font_weight IS NULL OR hero_title_font_weight < 100", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET rsvp_kicker_font_size = 12 WHERE rsvp_kicker_font_size IS NULL OR rsvp_kicker_font_size < 8", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET rsvp_kicker_font_weight = 700 WHERE rsvp_kicker_font_weight IS NULL OR rsvp_kicker_font_weight < 100", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET rsvp_heading_font_size = 60 WHERE rsvp_heading_font_size IS NULL OR rsvp_heading_font_size < 24", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET rsvp_intro_font_size = 18 WHERE rsvp_intro_font_size IS NULL OR rsvp_intro_font_size < 10", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET page_heading_font = 'serif' WHERE page_heading_font IS NULL OR page_heading_font = ''", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET page_body_font = 'sans' WHERE page_body_font IS NULL OR page_body_font = ''", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET email_heading_font = 'sans' WHERE email_heading_font IS NULL OR email_heading_font = ''", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET email_body_font = 'sans' WHERE email_body_font IS NULL OR email_body_font = ''", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET email_button_font = 'sans' WHERE email_button_font IS NULL OR email_button_font = ''", $this->events_table ) );
    }

    private function ensure_reminder_schema() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $event_columns = $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM %i", $this->events_table ), 0 );
        $event_columns = is_array( $event_columns ) ? $event_columns : array();
        if ( ! in_array( 'reminder_subject', $event_columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN reminder_subject varchar(255) NULL", $this->events_table ) );
        }
        if ( ! in_array( 'reminder_heading', $event_columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN reminder_heading varchar(255) NULL", $this->events_table ) );
        }
        if ( ! in_array( 'reminder_body', $event_columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN reminder_body longtext NULL", $this->events_table ) );
        }
        if ( ! in_array( 'reminder_button_text', $event_columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN reminder_button_text varchar(100) NULL", $this->events_table ) );
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $invitee_columns = $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM %i", $this->invitees_table ), 0 );
        $invitee_columns = is_array( $invitee_columns ) ? $invitee_columns : array();
        if ( ! in_array( 'reminder_sent_at', $invitee_columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN reminder_sent_at datetime NULL", $this->invitees_table ) );
        }
        if ( ! in_array( 'reminder_count', $invitee_columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN reminder_count int(11) NOT NULL DEFAULT 0", $this->invitees_table ) );
        }
        if ( ! in_array( 'reminder_sent_method', $invitee_columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN reminder_sent_method varchar(30) NULL", $this->invitees_table ) );
        }
        if ( ! in_array( 'reminder_last_status', $invitee_columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN reminder_last_status varchar(30) NULL", $this->invitees_table ) );
        }
        if ( ! in_array( 'reminder_last_error', $invitee_columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN reminder_last_error text NULL", $this->invitees_table ) );
        }
    }

    private function ensure_reminder_defaults() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET reminder_subject = %s WHERE reminder_subject IS NULL OR reminder_subject = ''", $this->events_table, 'Reminder: {event_name} — {event_date}' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET reminder_heading = %s WHERE reminder_heading IS NULL OR reminder_heading = ''", $this->events_table, 'A reminder about {event_name}' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET reminder_body = %s WHERE reminder_body IS NULL OR reminder_body = ''", $this->events_table, 'We look forward to seeing you at {event_name}. Event details are included below. Please use the link provided if you need to review or change your RSVP.' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET reminder_button_text = %s WHERE reminder_button_text IS NULL OR reminder_button_text = ''", $this->events_table, 'View or change RSVP' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET reply_to_email = %s WHERE reply_to_email = %s", $this->events_table, '', 'legacy@example.invalid' ) );

        $presets = get_option( self::OPTION_CUSTOM_PRESETS, array() );
        if ( is_array( $presets ) ) {
            $changed = false;
            foreach ( $presets as &$preset ) {
                if ( empty( $preset['settings'] ) || ! is_array( $preset['settings'] ) ) { continue; }
                $settings =& $preset['settings'];
                if ( empty( $settings['reminder_subject'] ) ) { $settings['reminder_subject'] = 'Reminder: {event_name} — {event_date}'; $changed = true; }
                if ( empty( $settings['reminder_heading'] ) ) { $settings['reminder_heading'] = 'A reminder about {event_name}'; $changed = true; }
                if ( empty( $settings['reminder_body'] ) ) { $settings['reminder_body'] = 'We look forward to seeing you at {event_name}. Event details are included below. Please use the link provided if you need to review or change your RSVP.'; $changed = true; }
                if ( empty( $settings['reminder_button_text'] ) ) { $settings['reminder_button_text'] = 'View or change RSVP'; $changed = true; }
                if ( ! empty( $settings['reply_to_email'] ) && 'legacy@example.invalid' === strtolower( trim( $settings['reply_to_email'] ) ) ) { $settings['reply_to_email'] = ''; $changed = true; }
                if ( ! empty( $settings['notification_to'] ) && 'legacy@example.invalid' === strtolower( trim( $settings['notification_to'] ) ) ) { $settings['notification_to'] = ''; $changed = true; }
                unset( $settings );
            }
            unset( $preset );
            if ( $changed ) { update_option( self::OPTION_CUSTOM_PRESETS, $presets, false ); }
        }
    }

    /**
     * Ensure the two post-button email fields exist even if dbDelta did not
     * add them during an in-place plugin replacement. Some hosts cache or
     * defer schema changes, so the email settings screen also calls this
     * guard before saving.
     */
    private function ensure_email_post_button_columns() {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $columns = $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM %i", $this->events_table ), 0 );
        if ( ! is_array( $columns ) ) {
            $columns = array();
        }

        if ( ! in_array( 'invitation_post_rsvp', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD invitation_post_rsvp longtext NULL AFTER invitation_body", $this->events_table ) );
        }

        if ( ! in_array( 'registration_access', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD registration_access varchar(30) NOT NULL DEFAULT 'invitation_only'", $this->events_table ) );
        }
        if ( ! in_array( 'response_mode', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD response_mode varchar(30) NOT NULL DEFAULT 'rsvp'", $this->events_table ) );
        }
        if ( ! in_array( 'response_prompt', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD response_prompt varchar(255) NULL", $this->events_table ) );
        }
        if ( ! in_array( 'positive_response_label', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD positive_response_label varchar(255) NULL", $this->events_table ) );
        }
        if ( ! in_array( 'negative_response_label', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD negative_response_label varchar(255) NULL", $this->events_table ) );
        }
        if ( ! in_array( 'response_submit_label', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD response_submit_label varchar(100) NULL", $this->events_table ) );
        }
        if ( ! in_array( 'privacy_acknowledgment_enabled', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD privacy_acknowledgment_enabled tinyint(1) NOT NULL DEFAULT 1", $this->events_table ) );
        }
        if ( ! in_array( 'privacy_acknowledgment_text', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD privacy_acknowledgment_text text NULL", $this->events_table ) );
        }
        if ( ! in_array( 'hero_action_label', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD hero_action_label varchar(100) NULL", $this->events_table ) );
        }
        if ( ! in_array( 'show_calendar_links', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD show_calendar_links tinyint(1) NOT NULL DEFAULT 1", $this->events_table ) );
        }
        if ( ! in_array( 'notification_to', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD notification_to varchar(255) NULL", $this->events_table ) );
        }
        if ( ! in_array( 'notification_cc', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD notification_cc text NULL", $this->events_table ) );
        }
        if ( ! in_array( 'notification_bcc', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD notification_bcc text NULL", $this->events_table ) );
        }
        if ( ! in_array( 'date_display_mode', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD date_display_mode varchar(20) NOT NULL DEFAULT 'exact'", $this->events_table ) );
        }
        if ( ! in_array( 'custom_date_text', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD custom_date_text varchar(255) NULL", $this->events_table ) );
        }
        if ( ! in_array( 'time_display_mode', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD time_display_mode varchar(20) NOT NULL DEFAULT 'exact'", $this->events_table ) );
        }
        if ( ! in_array( 'custom_time_text', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD custom_time_text varchar(255) NULL", $this->events_table ) );
        }
        if ( ! in_array( 'confirmation_post_rsvp', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD confirmation_post_rsvp longtext NULL AFTER confirmation_body", $this->events_table ) );
        }
    }

    /**
     * Add the type-specific email-banner fields and migrate the legacy shared
     * banner into each email type. The legacy fields remain as a compatibility
     * fallback for older event rows and custom presets.
     */
    private function ensure_email_banner_columns() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $columns = $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM %i", $this->events_table ), 0 );
        $columns = is_array( $columns ) ? $columns : array();
        if ( ! in_array( 'invitation_banner_id', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN invitation_banner_id bigint(20) unsigned NOT NULL DEFAULT 0", $this->events_table ) );
        }
        if ( ! in_array( 'confirmation_banner_id', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN confirmation_banner_id bigint(20) unsigned NOT NULL DEFAULT 0", $this->events_table ) );
        }
        if ( ! in_array( 'reminder_banner_id', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN reminder_banner_id bigint(20) unsigned NOT NULL DEFAULT 0", $this->events_table ) );
        }
        if ( ! in_array( 'invitation_banner_alt_text', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN invitation_banner_alt_text varchar(255) NULL", $this->events_table ) );
        }
        if ( ! in_array( 'confirmation_banner_alt_text', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN confirmation_banner_alt_text varchar(255) NULL", $this->events_table ) );
        }
        if ( ! in_array( 'reminder_banner_alt_text', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN reminder_banner_alt_text varchar(255) NULL", $this->events_table ) );
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET invitation_banner_id = email_banner_id WHERE invitation_banner_id = 0 AND email_banner_id > 0", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET confirmation_banner_id = email_banner_id WHERE confirmation_banner_id = 0 AND email_banner_id > 0", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET reminder_banner_id = email_banner_id WHERE reminder_banner_id = 0 AND email_banner_id > 0", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET invitation_banner_alt_text = email_banner_alt_text WHERE (invitation_banner_alt_text IS NULL OR invitation_banner_alt_text = '') AND email_banner_alt_text IS NOT NULL AND email_banner_alt_text <> ''", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET confirmation_banner_alt_text = email_banner_alt_text WHERE (confirmation_banner_alt_text IS NULL OR confirmation_banner_alt_text = '') AND email_banner_alt_text IS NOT NULL AND email_banner_alt_text <> ''", $this->events_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET reminder_banner_alt_text = email_banner_alt_text WHERE (reminder_banner_alt_text IS NULL OR reminder_banner_alt_text = '') AND email_banner_alt_text IS NOT NULL AND email_banner_alt_text <> ''", $this->events_table ) );

        $presets = get_option( self::OPTION_CUSTOM_PRESETS, array() );
        if ( is_array( $presets ) ) {
            $changed = false;
            foreach ( $presets as &$preset ) {
                if ( empty( $preset['settings'] ) || ! is_array( $preset['settings'] ) ) { continue; }
                $settings =& $preset['settings'];
                foreach ( array( 'invitation', 'confirmation', 'reminder' ) as $type ) {
                    $id_key = $type . '_banner_id';
                    $alt_key = $type . '_banner_alt_text';
                    if ( ! isset( $settings[ $id_key ] ) ) { $settings[ $id_key ] = absint( $settings['email_banner_id'] ?? 0 ); $changed = true; }
                    if ( ! isset( $settings[ $alt_key ] ) ) { $settings[ $alt_key ] = (string) ( $settings['email_banner_alt_text'] ?? '' ); $changed = true; }
                }
                unset( $settings );
            }
            unset( $preset );
            if ( $changed ) { update_option( self::OPTION_CUSTOM_PRESETS, $presets, false ); }
        }
    }

    /**
     * Add columns introduced by the multi-event and secure-returning-attendee
     * release on hosts where dbDelta does not immediately alter existing tables.
     */
    private function ensure_multi_event_columns() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $event_columns = $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM %i", $this->events_table ), 0 );
        $event_columns = is_array( $event_columns ) ? $event_columns : array();
        // Fixed schema declarations; every table identifier is passed through %i.
        if ( ! in_array( 'registration_not_open_message', $event_columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD registration_not_open_message text NULL AFTER registration_close", $this->events_table ) );
        }
        if ( ! in_array( 'registration_closed_message', $event_columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD registration_closed_message text NULL AFTER registration_not_open_message", $this->events_table ) );
        }
        if ( ! in_array( 'confirmation_instructions', $event_columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD confirmation_instructions longtext NULL AFTER confirmation_body", $this->events_table ) );
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $invitee_columns = $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM %i", $this->invitees_table ), 0 );
        $invitee_columns = is_array( $invitee_columns ) ? $invitee_columns : array();
        if ( ! in_array( 'manage_token', $invitee_columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD manage_token varchar(64) NULL AFTER additional_answers", $this->invitees_table ) );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD KEY manage_token (manage_token)", $this->invitees_table ) );
        }
        if ( ! in_array( 'unsubscribe_token', $invitee_columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD unsubscribe_token varchar(64) NULL AFTER manage_token", $this->invitees_table ) );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD KEY unsubscribe_token (unsubscribe_token)", $this->invitees_table ) );
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $response_columns = $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM %i", $this->responses_table ), 0 );
        $response_columns = is_array( $response_columns ) ? $response_columns : array();
        if ( ! in_array( 'manage_token', $response_columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD manage_token varchar(64) NULL AFTER additional_answers", $this->responses_table ) );
        }
    }

    /**
     * Preserve the existing sample event while bringing older installations
     * into the multi-event model. Existing event, invitee, response, email,
     * registration-field, image and branding data remain in their current
     * rows; this method only repairs page links, status metadata and the
     * active-event pointer.
     */
    private function migrate_multi_event_state() {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $event_ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i ORDER BY id ASC", $this->events_table ) );
        if ( empty( $event_ids ) ) {
            $event_id = $this->create_default_event();
            if ( $event_id ) {
                $event_ids = array( $event_id );
            }
        }

        foreach ( $event_ids as $event_id ) {
            $event = $this->get_event( (int) $event_id );
            if ( ! $event ) {
                continue;
            }

            $page_id = (int) $event->page_id;
            if ( ! $page_id || ! get_post( $page_id ) ) {
                $page_id = $this->create_or_update_event_page( (int) $event->id, true );
                $event   = $this->get_event( (int) $event->id );
            } else {
                $this->create_or_update_event_page( (int) $event->id, false );
            }

            $status = in_array( (string) $event->status, array( 'draft', 'published', 'archived' ), true ) ? (string) $event->status : 'draft';
            $post   = $page_id ? get_post( $page_id ) : null;

            // Preserve an explicit archive. Otherwise mirror an already
            // published WordPress page so the upgrade does not unpublish it.
            if ( 'archived' !== $status && $post && 'publish' === $post->post_status ) {
                $status = 'published';
            }

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
            $wpdb->update(
                $this->events_table,
                array( 'status' => $status, 'updated_at' => current_time( 'mysql' ) ),
                array( 'id' => (int) $event->id ),
                array( '%s', '%s' ),
                array( '%d' )
            );
        }

        $active_id = absint( get_option( self::OPTION_ACTIVE_EVENT, 0 ) );
        if ( ! $active_id || ! $this->get_event( $active_id ) ) {
            $active_id = ! empty( $event_ids ) ? (int) end( $event_ids ) : 0;
            if ( $active_id ) {
                update_option( self::OPTION_ACTIVE_EVENT, $active_id );
            }
        }
    }

    /**
     * Freedom of Assembly access is a separate permission layer. WordPress roles remain
     * unchanged; plugin capabilities are supplied dynamically from either an
     * explicit Freedom of Assembly assignment or the agreed default role alignment.
     */
    private function grant_capabilities() {
        $all_caps = array( self::CAPABILITY, self::ATTENDEE_CAPABILITY, self::VIEW_CAPABILITY, self::ADD_CAPABILITY, self::EXPORT_CAPABILITY, self::REMINDER_CAPABILITY, self::USER_ACCESS_CAPABILITY );
        $admin = get_role( 'administrator' );
        if ( $admin ) {
            foreach ( $all_caps as $cap ) { $admin->add_cap( $cap ); }
        }

        // Earlier builds used Freedom of Assembly as principal WordPress roles. Keep
        // those definitions neutral until the protected upgrade migrates any
        // assigned users to separate access metadata.
        foreach ( array( 'gatherflow_event_admin', 'gatherflow_events_coordinator', 'gatherflow_event_contributor' ) as $legacy_slug ) {
            $legacy = get_role( $legacy_slug );
            if ( $legacy ) {
                foreach ( $all_caps as $cap ) { $legacy->remove_cap( $cap ); }
            }
        }
    }

    private function event_access_labels() {
        return array(
            'event_admin'       => 'Event Admin',
            'events_coordinator'=> 'Events Coordinator',
            'event_contributor' => 'Event Contributor',
            'none'              => 'None',
        );
    }

    private function native_event_access_value( $user = null ) {
        if ( $user instanceof WP_User ) {
            if ( in_array( 'administrator', (array) $user->roles, true ) ) {
                return 'inherit';
            }
            $explicit = (string) get_user_meta( $user->ID, self::USER_META_EVENT_ACCESS, true );
            if ( in_array( $explicit, array( 'event_admin', 'events_coordinator', 'event_contributor', 'none' ), true ) ) {
                return $explicit;
            }
        }
        return 'inherit';
    }

    private function render_native_event_access_control( $user = null ) {
        $selected = $this->native_event_access_value( $user );
        $is_administrator = $user instanceof WP_User && in_array( 'administrator', (array) $user->roles, true );
        wp_nonce_field( 'freedomofassembly_save_native_user_access', 'freedomofassembly_event_access_nonce' );
        if ( $is_administrator ) {
            echo '<select disabled><option>Event Admin — inherited from WordPress Administrator</option></select>';
            echo '<input type="hidden" name="freedomofassembly_event_access" value="inherit">';
            echo '<p class="description">WordPress Administrators always inherit full Freedom of Assembly access. This does not create or change an additional WordPress role.</p>';
            return;
        }
        $options = array(
            'inherit'            => 'Use WordPress role default',
            'event_admin'        => 'Event Admin',
            'events_coordinator' => 'Events Coordinator',
            'event_contributor'  => 'Event Contributor',
            'none'               => 'None',
        );
        echo '<select name="freedomofassembly_event_access" id="freedomofassembly_event_access">';
        foreach ( $options as $value => $label ) {
            echo '<option value="' . esc_attr( $value ) . '"' . selected( $selected, $value, false ) . '>' . esc_html( $label ) . '</option>';
        }
        echo '</select>';
        echo '<p class="description">Freedom of Assembly access is separate from the user’s main WordPress role. The default mapping is Administrator → Event Admin; Editor/Author → Events Coordinator; Contributor → Event Contributor; Subscriber/No Role → None.</p>';
    }

    public function render_new_user_event_access_field( $operation = '' ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }
        ?>
        <h2>Freedom of Assembly access</h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><label for="freedomofassembly_event_access">Event access</label></th>
                <td><?php $this->render_native_event_access_control(); ?></td>
            </tr>
        </table>
        <?php
    }

    public function render_edit_user_event_access_field( $user ) {
        if ( ! current_user_can( 'manage_options' ) || ! ( $user instanceof WP_User ) ) {
            return;
        }
        ?>
        <h2>Freedom of Assembly access</h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><label for="freedomofassembly_event_access">Event access</label></th>
                <td><?php $this->render_native_event_access_control( $user ); ?></td>
            </tr>
        </table>
        <?php
    }

    public function save_native_user_event_access( $user_id ) {
        $user_id = absint( $user_id );
        if ( ! $user_id || ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_user', $user_id ) ) {
            return;
        }
        if ( empty( $_POST['freedomofassembly_event_access_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['freedomofassembly_event_access_nonce'] ) ), 'freedomofassembly_save_native_user_access' ) ) {
            return;
        }
        $user = get_userdata( $user_id );
        if ( ! $user ) {
            return;
        }
        if ( in_array( 'administrator', (array) $user->roles, true ) ) {
            delete_user_meta( $user_id, self::USER_META_EVENT_ACCESS );
            return;
        }
        $access = isset( $_POST['freedomofassembly_event_access'] ) ? sanitize_key( wp_unslash( $_POST['freedomofassembly_event_access'] ) ) : 'inherit';
        if ( 'inherit' === $access || '' === $access ) {
            delete_user_meta( $user_id, self::USER_META_EVENT_ACCESS );
            return;
        }
        if ( in_array( $access, array( 'event_admin', 'events_coordinator', 'event_contributor', 'none' ), true ) ) {
            update_user_meta( $user_id, self::USER_META_EVENT_ACCESS, $access );
        }
    }

    private function normalize_event_access( $value ) {
        $key = strtolower( preg_replace( '/[^a-z]+/', '', (string) $value ) );
        $map = array(
            'eventadmin'        => 'event_admin',
            'admin'             => 'event_admin',
            'eventscoordinator' => 'events_coordinator',
            'eventcoordinator'  => 'events_coordinator',
            'coordinator'       => 'events_coordinator',
            'eventcontributor'  => 'event_contributor',
            'contributor'       => 'event_contributor',
            'none'              => 'none',
            'noaccess'          => 'none',
            'remove'            => 'none',
        );
        return isset( $map[ $key ] ) ? $map[ $key ] : '';
    }

    private function default_event_access_for_roles( $roles ) {
        $roles = array_values( array_filter( (array) $roles ) );
        if ( in_array( 'administrator', $roles, true ) ) { return 'event_admin'; }
        if ( in_array( 'editor', $roles, true ) || in_array( 'author', $roles, true ) ) { return 'events_coordinator'; }
        if ( in_array( 'contributor', $roles, true ) ) { return 'event_contributor'; }
        // Recognize assignments made by earlier plugin versions until the
        // migration has converted them to separate access metadata.
        if ( in_array( 'gatherflow_event_admin', $roles, true ) ) { return 'event_admin'; }
        if ( in_array( 'gatherflow_events_coordinator', $roles, true ) ) { return 'events_coordinator'; }
        if ( in_array( 'gatherflow_event_contributor', $roles, true ) ) { return 'event_contributor'; }
        return 'none';
    }

    private function event_access_for_user( $user, &$source = null ) {
        if($user instanceof WP_User && in_array('freedomofassembly_checkin',(array)$user->roles,true) && !in_array('administrator',(array)$user->roles,true)){
            $source='check-in only';return 'none';
        }
        if ( ! ( $user instanceof WP_User ) ) { $source = 'none'; return 'none'; }
        if ( in_array( 'administrator', (array) $user->roles, true ) ) {
            $source = 'inherited';
            return 'event_admin';
        }
        $explicit = (string) get_user_meta( $user->ID, self::USER_META_EVENT_ACCESS, true );
        if ( in_array( $explicit, array( 'event_admin', 'events_coordinator', 'event_contributor', 'none' ), true ) ) {
            $source = 'assigned';
            return $explicit;
        }
        $source = 'inherited';
        return $this->default_event_access_for_roles( $user->roles );
    }

    private function coordinator_event_ids( $user = null ) {
        if ( null === $user ) { $user = wp_get_current_user(); }
        if ( is_numeric( $user ) ) { $user = get_userdata( absint( $user ) ); }
        if ( ! ( $user instanceof WP_User ) ) { return array(); }
        $ids = get_user_meta( $user->ID, self::USER_META_COORDINATOR_EVENTS, true );
        if ( ! is_array( $ids ) ) { $ids = array(); }
        $ids = array_values( array_unique( array_filter( array_map( 'absint', $ids ) ) ) );
        return $ids;
    }

    private function set_coordinator_event_ids( $user_id, $event_ids ) {
        $user_id = absint( $user_id );
        if ( ! $user_id ) { return; }
        $event_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $event_ids ) ) ) );
        if ( $event_ids ) {
            update_user_meta( $user_id, self::USER_META_COORDINATOR_EVENTS, $event_ids );
        } else {
            delete_user_meta( $user_id, self::USER_META_COORDINATOR_EVENTS );
        }
    }

    private function user_can_access_event( $user, $event_id ) {
        $event_id = absint( $event_id );
        if ( ! $event_id || ! $this->get_event( $event_id ) ) { return false; }
        if ( ! ( $user instanceof WP_User ) ) { $user = get_userdata( absint( $user ) ); }
        if ( ! ( $user instanceof WP_User ) ) { return false; }
        $access = $this->event_access_for_user( $user );
        if ( 'event_admin' === $access ) { return true; }
        if ( 'events_coordinator' === $access ) {
            return in_array( $event_id, $this->coordinator_event_ids( $user ), true );
        }
        return $access==='event_contributor' && in_array((int)$user->ID,$this->safety_policy($event_id)['contributors'],true);
    }

    private function events_for_user( $user = null ) {
        if ( null === $user ) { $user = wp_get_current_user(); }
        if ( ! ( $user instanceof WP_User ) ) { return array(); }
        $events = $this->get_events();
        if($this->event_access_for_user($user)==='event_contributor')return array_values(array_filter($events,fn($e)=>in_array((int)$user->ID,$this->safety_policy($e->id)['contributors'],true)));
        if ( 'events_coordinator' !== $this->event_access_for_user( $user ) ) {
            return $events;
        }
        $allowed = $this->coordinator_event_ids( $user );
        return array_values( array_filter( $events, static function( $event ) use ( $allowed ) {
            return in_array( (int) $event->id, $allowed, true );
        } ) );
    }

    private function event_id_for_permission_from_request() {
        global $wpdb;
        // Authorization must never depend on request_order or cookies.
        // Reject explicitly malformed or conflicting selectors rather than falling back.
        $event_id = $this->foa_requested_scope_id('event_id');
        if ( null === $event_id ) { return 0; }
        if ( $event_id ) { return $event_id; }
        $invitee_id = $this->foa_requested_scope_id('invitee_id');
        if ( null === $invitee_id ) { return 0; }
        if ( $invitee_id ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read current ownership from the plugin's invitee table for authorization.
            return (int) $wpdb->get_var( $wpdb->prepare( "SELECT event_id FROM %i WHERE id = %d LIMIT 1", $this->invitees_table, $invitee_id ) );
        }
        return $this->active_event_id();
    }

    /**
     * Resolve a scope selector before capability checks. No action is dispatched here.
     * Returns zero when absent, null for malformed or conflicting identifiers.
     */
    private function foa_requested_scope_id( $key ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- Select scope for authorization only; mutation handlers verify their own nonce.
        $present = array_key_exists($key, $_GET) || array_key_exists($key, $_POST);
        if ( !$present ) { return 0; }
        $ids = array();
        $options = array('options'=>array('min_range'=>1));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Scope selection only; actual handler verifies its nonce.
        if ( array_key_exists($key, $_GET) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Scope selector must be a positive integer.
            if ( !is_string($_GET[$key]) && !is_int($_GET[$key]) ) { return null; }
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Validate, rather than rewrite, the requested identifier.
            $ids[] = filter_var(wp_unslash($_GET[$key]), FILTER_VALIDATE_INT, $options);
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Scope selection only; actual handler verifies its nonce.
        if ( array_key_exists($key, $_POST) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Scope selector must be a positive integer.
            if ( !is_string($_POST[$key]) && !is_int($_POST[$key]) ) { return null; }
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Validate, rather than rewrite, the requested identifier.
            $ids[] = filter_var(wp_unslash($_POST[$key]), FILTER_VALIDATE_INT, $options);
        }
        if ( in_array(false, $ids, true) || (count($ids) === 2 && $ids[0] !== $ids[1]) ) { return null; }
        return $ids[0];
    }

    private function allowed_event_roles_for_actor( $actor = null ) {
        if ( null === $actor ) { $actor = wp_get_current_user(); }
        $access = $this->event_access_for_user( $actor );
        if ( 'event_admin' === $access ) {
            return array(
                'event_admin'        => 'Event Admin',
                'events_coordinator' => 'Events Coordinator',
                'event_contributor'  => 'Event Contributor',
            );
        }
        if ( 'events_coordinator' === $access ) {
            return array(
                'events_coordinator' => 'Events Coordinator',
                'event_contributor'  => 'Event Contributor',
            );
        }
        return array();
    }

    private function actor_can_manage_event_user( $target, $actor = null ) {
        if ( null === $actor ) { $actor = wp_get_current_user(); }
        if ( ! ( $target instanceof WP_User ) || ! ( $actor instanceof WP_User ) ) { return false; }
        $actor_access  = $this->event_access_for_user( $actor );
        $target_access = $this->event_access_for_user( $target );
        if ( 'event_admin' === $actor_access ) {
            // Native WordPress Administrators inherit Event Admin access and
            // remain managed through WordPress rather than this plugin screen.
            return ! in_array( 'administrator', (array) $target->roles, true );
        }
        if ( 'events_coordinator' === $actor_access ) {
            return 'event_contributor' === $target_access;
        }
        return false;
    }

    private function coordinator_assignment_choices_for_actor( $actor = null ) {
        if ( null === $actor ) { $actor = wp_get_current_user(); }
        if ( ! ( $actor instanceof WP_User ) ) { return array(); }
        if ( 'event_admin' === $this->event_access_for_user( $actor ) ) {
            return $this->get_events();
        }
        if ( 'events_coordinator' === $this->event_access_for_user( $actor ) ) {
            return $this->events_for_user( $actor );
        }
        return array();
    }

    private function get_coordinator_users() {
        $users = get_users( array( 'fields' => 'all' ) );
        return array_values( array_filter( $users, function( $user ) {
            return 'events_coordinator' === $this->event_access_for_user( $user );
        } ) );
    }

    private function get_coordinators_for_event( $event_id ) {
        $event_id = absint( $event_id );
        return array_values( array_filter( $this->get_coordinator_users(), function( $user ) use ( $event_id ) {
            return in_array( $event_id, $this->coordinator_event_ids( $user ), true );
        } ) );
    }

    private function get_event_admin_users() {
        $users = get_users( array( 'fields' => 'all' ) );
        return array_values( array_filter( $users, function( $user ) {
            return 'event_admin' === $this->event_access_for_user( $user );
        } ) );
    }

    private function set_event_coordinators( $event_id, $coordinator_user_ids ) {
        $event_id = absint( $event_id );
        if ( ! $event_id ) { return; }
        $selected = array_values( array_unique( array_filter( array_map( 'absint', (array) $coordinator_user_ids ) ) ) );
        foreach ( $this->get_coordinator_users() as $user ) {
            $ids = $this->coordinator_event_ids( $user );
            $has = in_array( $event_id, $ids, true );
            $want = in_array( (int) $user->ID, $selected, true );
            if ( $want && ! $has ) {
                $ids[] = $event_id;
            } elseif ( ! $want && $has ) {
                $ids = array_values( array_diff( $ids, array( $event_id ) ) );
            }
            $this->set_coordinator_event_ids( $user->ID, $ids );
        }
    }

    private function migrate_coordinator_event_assignments() {
        if ( get_option( self::OPTION_COORDINATOR_ASSIGNMENTS_MIGRATED, false ) ) { return; }
        $event_ids = array_map( static function( $event ) { return (int) $event->id; }, $this->get_events() );
        if ( $event_ids ) {
            foreach ( $this->get_coordinator_users() as $user ) {
                if ( ! $this->coordinator_event_ids( $user ) ) {
                    // Preserve the access coordinators had before v1.2.06.
                    // Event Admins can then narrow assignments deliberately.
                    $this->set_coordinator_event_ids( $user->ID, $event_ids );
                }
            }
        }
        update_option( self::OPTION_COORDINATOR_ASSIGNMENTS_MIGRATED, 1, false );
    }

    private function render_event_contacts( $event_id ) {
        $coordinators = $this->get_coordinators_for_event( $event_id );
        $admins = $this->get_event_admin_users();
        if ( ! $coordinators && ! $admins ) { return; }
        echo '<section class="freedomofassembly-admin-card freedomofassembly-event-contacts"><h2>Event contacts</h2>';
        echo '<p class="description">For questions or changes outside your access level, contact a coordinator assigned to this event or an Event Admin.</p><ul>';
        foreach ( $coordinators as $user ) {
            $name = trim( (string) $user->display_name ) ?: (string) $user->user_email;
            echo '<li><strong>' . esc_html( $name ) . '</strong> — Events Coordinator · <a href="mailto:' . esc_attr( $user->user_email ) . '">' . esc_html( $user->user_email ) . '</a></li>';
        }
        foreach ( $admins as $user ) {
            $name = trim( (string) $user->display_name ) ?: (string) $user->user_email;
            echo '<li><strong>' . esc_html( $name ) . '</strong> — Event Admin · <a href="mailto:' . esc_attr( $user->user_email ) . '">' . esc_html( $user->user_email ) . '</a></li>';
        }
        echo '</ul></section>';
    }

    /**
     * Build the short attribution code used when an Event Contributor adds an invitee.
     * The code is the contributor's first initial plus up to the first three letters
     * of the last name, uppercased (for example Jamie Example = JLUT; Nora Example = NHU).
     */
    private function contributor_invited_by_code( $user = null ) {
        if ( ! ( $user instanceof WP_User ) ) {
            $user = wp_get_current_user();
        }
        if ( ! ( $user instanceof WP_User ) || ! $user->exists() ) {
            return '';
        }

        $first_name = trim( (string) get_user_meta( $user->ID, 'first_name', true ) );
        $last_name  = trim( (string) get_user_meta( $user->ID, 'last_name', true ) );

        // Use the display name as a practical fallback when profile name fields are blank.
        if ( '' === $first_name || '' === $last_name ) {
            $parts = preg_split( '/\s+/u', trim( (string) $user->display_name ) );
            $parts = array_values( array_filter( (array) $parts, 'strlen' ) );
            if ( '' === $first_name && ! empty( $parts ) ) {
                $first_name = (string) reset( $parts );
            }
            if ( '' === $last_name && count( $parts ) > 1 ) {
                $last_name = (string) end( $parts );
            }
        }

        $first_letters = preg_replace( '/[^\p{L}]/u', '', $first_name );
        $last_letters  = preg_replace( '/[^\p{L}]/u', '', $last_name );
        $slice = static function( $value, $start, $length ) {
            return function_exists( 'mb_substr' ) ? mb_substr( $value, $start, $length, 'UTF-8' ) : substr( $value, $start, $length );
        };
        $upper = static function( $value ) {
            return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $value, 'UTF-8' ) : strtoupper( $value );
        };

        return $upper( $slice( $first_letters, 0, 1 ) . $slice( $last_letters, 0, 3 ) );
    }

    private function event_source_contact_for_user( $user = null ) {
        if ( null === $user ) { $user = wp_get_current_user(); }
        if ( ! ( $user instanceof WP_User ) || ! $user->exists() ) { return array(); }
        $name = trim( (string) $user->display_name );
        if ( '' === $name ) {
            $name = trim( (string) get_user_meta( $user->ID, 'first_name', true ) . ' ' . (string) get_user_meta( $user->ID, 'last_name', true ) );
        }
        if ( '' === $name ) { $name = (string) $user->user_email; }
        return array(
            'name'    => $name,
            'email'   => sanitize_email( $user->user_email ),
            'user_id' => (int) $user->ID,
        );
    }

    private function invited_by_details( $invitee ) {
        $details = array();
        $raw = is_object( $invitee ) ? ( $invitee->invited_by_details ?? '' ) : '';
        $decoded = json_decode( (string) $raw, true );
        if ( is_array( $decoded ) ) {
            foreach ( $decoded as $item ) {
                if ( ! is_array( $item ) ) { continue; }
                $email = sanitize_email( $item['email'] ?? '' );
                $name  = sanitize_text_field( $item['name'] ?? '' );
                $user_id = absint( $item['user_id'] ?? 0 );
                if ( ! is_email( $email ) && $user_id ) {
                    $user = get_userdata( $user_id );
                    if ( $user ) { $email = sanitize_email( $user->user_email ); }
                }
                if ( ! is_email( $email ) ) { continue; }
                if ( '' === $name ) {
                    $user = $user_id ? get_userdata( $user_id ) : get_user_by( 'email', $email );
                    $name = $user ? ( $user->display_name ?: $user->user_email ) : $email;
                }
                $details[] = array( 'name' => $name, 'email' => $email, 'user_id' => $user_id );
            }
        }
        return $details;
    }

    private function resolve_invitee_source_contacts( $invitee ) {
        $contacts = $this->invited_by_details( $invitee );
        if ( ! $contacts ) {
            $labels = json_decode( (string) ( $invitee->invited_by ?? '' ), true );
            if ( ! is_array( $labels ) ) { $labels = array(); }
            $users = get_users( array( 'fields' => 'all' ) );
            foreach ( $labels as $label ) {
                $label = trim( (string) $label );
                if ( '' === $label ) { continue; }
                foreach ( $users as $user ) {
                    if ( ! $this->event_access_for_user( $user ) ) { continue; }
                    $candidates = array_filter( array(
                        trim( (string) $user->display_name ),
                        trim( (string) $user->user_email ),
                        $this->contributor_invited_by_code( $user ),
                        trim( (string) get_user_meta( $user->ID, 'first_name', true ) . ' ' . (string) get_user_meta( $user->ID, 'last_name', true ) ),
                    ) );
                    foreach ( $candidates as $candidate ) {
                        if ( 0 === strcasecmp( $label, $candidate ) && is_email( $user->user_email ) ) {
                            $contacts[] = array( 'name' => $user->display_name ?: $user->user_email, 'email' => sanitize_email( $user->user_email ), 'user_id' => (int) $user->ID );
                            break 2;
                        }
                    }
                }
            }
        }
        $unique = array();
        foreach ( $contacts as $contact ) {
            $email = strtolower( sanitize_email( $contact['email'] ?? '' ) );
            if ( ! is_email( $email ) || isset( $unique[ $email ] ) ) { continue; }
            $unique[ $email ] = array(
                'name'    => sanitize_text_field( $contact['name'] ?? $email ),
                'email'   => $email,
                'user_id' => absint( $contact['user_id'] ?? 0 ),
            );
        }
        return array_values( $unique );
    }

    private function confirmed_attendee_count( $event_id ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Capacity and admission decisions require current guest rows; a cached count could admit too many attendees.
        return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE event_id = %d AND active = 1 AND rsvp_status = 'attending'", $this->invitees_table, absint( $event_id ) ) );
    }

    private function event_capacity_reached( $event ) {
        if ( ! $event || empty( $event->id ) ) { return true; }
        $capacity = max( 1, (int) ( $event->capacity ?? 1 ) );
        $count=$this->confirmed_attendee_count((int)$event->id);
        global $wpdb;
        return !empty($wpdb->last_error) || $count >= $capacity;
    }

    // Capacity applies to open attendance registration, not non-attendance forms.
    private function foa_open_rsvp( $event ) {
        return $event && 'public' === ($event->registration_access ?? '') && 'rsvp' === ($event->response_mode ?? 'rsvp');
    }

    // Serialize website RSVP changes for each event. Fail closed if the database cannot acquire the lock.
    private function foa_event_lock( $event_id ) {
        global $wpdb;
        $name = 'foa_' . substr(hash('sha256', $this->events_table . ':' . (int)$event_id), 0, 48);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Database advisory locks and SQL transactions are connection-scoped operations, not cacheable data.
        return '1' === (string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $name)) ? $name : '';
    }
    private function foa_event_unlock( $name ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Database advisory locks and SQL transactions are connection-scoped operations, not cacheable data.
        if ($name) $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
    }
    private function foa_capacity_threshold( $event ) {
        $percent = max(1, min(99, (int)get_option('foa_capacity_threshold_'.(int)$event->id, 90)));
        $limit = max(1,(int)$event->capacity);
        return $limit > 1 ? min($limit-1,max(1,(int)ceil($limit*$percent/100))) : 1;
    }
    private function foa_capacity_preferences($event_id) {
        return wp_parse_args(get_option('foa_capacity_preferences_'.(int)$event_id,array()),array('approach'=>1,'full'=>1,'reopen'=>0));
    }
    // Independent alert types; a threshold message must never suppress a full-capacity message.
    private function foa_capacity_alert($event, $prior_full = false) {
        if($event)$this->wl_tick($event->id);
        if (!$this->foa_open_rsvp($event) || 'published' !== $event->status) return;
        $lock=$this->foa_event_lock($event->id);
        if (!$lock) return;
        $event=$this->get_event($event->id);
        if (!$this->foa_open_rsvp($event) || 'published' !== $event->status) { $this->foa_event_unlock($lock); return; }
        $count=$this->confirmed_attendee_count($event->id);
        global $wpdb; if($wpdb->last_error){$this->foa_event_unlock($lock);return;}
        $id=(int)$event->id; $limit=max(1,(int)$event->capacity);
        $threshold=$this->foa_capacity_threshold($event); $percent=max(1,min(99,(int)get_option('foa_capacity_threshold_'.$id,90))); $full=$count >= $limit;
        $key='foa_capacity_notice_v2_'.$id;
        $state=get_option($key,array());
        $initial=empty($state); $same_limit=(int)($state['limit']??0)===$limit;
        $previous_full=!empty($state['full']) || $prior_full;
        if ((int)($state['limit']??0)!==$limit) {
            $state=array('limit'=>$limit,'threshold'=>$threshold,'percent'=>$percent,'notices'=>array());
            // Carry forward a successful approach alert from the previous alpha, not a full alert.
            $legacy=get_option('foa_capacity_notice_'.$id,array());
            if($initial && ($legacy['signature']??'')===$limit.':'.$threshold && !empty($legacy['sent'])) $state['notices']['approach']=array('sent'=>true);
        }
        if ((int)$state['threshold']!==$threshold || (int)($state['percent']??$percent)!==$percent) { unset($state['notices']['approach']); $state['threshold']=$threshold; }
        $state['percent']=$percent;
        $state['full']=$full;
        if($same_limit && $previous_full && !$full && empty($state['notices']['approach']['sent'])) $state['notices']['approach']=array('sent'=>true);
        if($previous_full && !$full && empty($state['notices']['reopen']['sent']) && 'open'===$this->registration_state($event)) $state['reopen_pending']=true;
        if($full) $state['reopen_pending']=false;
        $prefs=$this->foa_capacity_preferences($id);
        $type=$full?'full':(!empty($state['reopen_pending']) && !empty($prefs['reopen']) && 'open'===$this->registration_state($event)?'reopen':($count >= $threshold && !$previous_full?'approach':''));
        $notice=$state['notices'][$type]??array();
        if(!$type || empty($prefs[$type]) || !empty($notice['sent']) || (int)($notice['pending']??0)>time()-600 || 'disabled'===$this->alpha_mail_mode()){
            update_option($key,$state,false); $this->foa_event_unlock($lock); return;
        }
        $claim=wp_generate_uuid4(); $state['notices'][$type]=array('claim'=>$claim,'pending'=>time());
        update_option($key,$state,false);
        $this->foa_event_unlock($lock);
        $recipients=array_unique(array_merge($this->event_contact_recipients($id),$this->notification_addresses($event->notification_to??''),$this->notification_addresses($event->notification_cc??'')));
        if(!$recipients) $recipients=$this->notification_addresses(get_option('admin_email',''));
        $url=$this->admin_url_for('freedomofassembly-event',array('event_id'=>$id,'foa_tab'=>'registration'));
        $labels=array('approach'=>'Event capacity approaching: ','full'=>'Event capacity reached — registration full: ','reopen'=>'Event capacity available again: ');
        $body=array(
            'approach'=>'Do nothing to close new attendance registration automatically when the limit is reached. To keep registration open, increase the capacity.',
            'full'=>'New attendance registration is now full. Existing confirmed attendees may still change or cancel their response during the registration window. Increase the capacity to accept more attendees.',
            'reopen'=>'Places have become available again. New attendance registration is open while the registration window remains open.'
        );
        $subject=$labels[$type].wp_strip_all_tags($event->title);
        $message='<p>'.esc_html($event->title).' has '.$count.' confirmed attendees out of '.$limit.' available places.</p><p>'.esc_html($body[$type]).'</p><p><a href="'.esc_url($url).'">Review registration settings</a></p>';
        $sent=false;
        if($recipients){
            if('test'===$this->alpha_mail_mode()) $recipients=array(reset($recipients));
            $sent=$this->alpha_mail(array_values($recipients),$subject,$message,$this->mail_headers($event));
        }
        $lock=$this->foa_event_lock($id);
        if($lock){
            $current=get_option($key,array());
            if(($current['notices'][$type]['claim']??'')===$claim){
                $current['notices'][$type]=array('sent'=>(bool)$sent,'pending'=>0);
                if($type==='reopen' && $sent) $current['reopen_pending']=false;
                if($type==='full' && $sent && empty($current['notices']['approach']['sent'])) $current['notices']['approach']=array('sent'=>true);
                update_option($key,$current,false);
            }
            $this->foa_event_unlock($lock);
        }
    }

    private function referral_public_state( $event ) {
        if ( ! $event || 'invitation_only' !== ( $event->registration_access ?? 'invitation_only' ) ) {
            return array( 'mode' => 'neither', 'available' => false, 'capacityReached' => false, 'reasonEnabled' => false, 'reasonRequired' => false, 'reasonQuestion' => '' );
        }
        $mode = sanitize_key( $event->guest_referral_mode ?? 'neither' );
        if ( ! in_array( $mode, array( 'nominate', 'invite' ), true ) ) {
            return array( 'mode' => 'neither', 'available' => false, 'capacityReached' => false, 'reasonEnabled' => false, 'reasonRequired' => false, 'reasonQuestion' => '' );
        }
        $capacity_reached = $this->event_capacity_reached( $event );
        $reason_enabled = ! isset( $event->referral_reason_enabled ) || (bool) $event->referral_reason_enabled;
        $reason_required = $reason_enabled && ! empty( $event->referral_reason_required );
        $default_question = 'nominate' === $mode ? 'Reason for nominating this person' : 'Reason for inviting this person';
        $reason_question = trim( (string) ( $event->referral_reason_question ?? '' ) );
        return array(
            'mode'            => $mode,
            'available'       => 'nominate' === $mode || ! $capacity_reached,
            'capacityReached' => $capacity_reached,
            'reasonEnabled'   => $reason_enabled,
            'reasonRequired'  => $reason_required,
            'reasonQuestion'  => $reason_question ?: $default_question,
        );
    }

    private function event_contact_recipients( $event_id ) {
        $recipients = array();
        foreach ( array_merge( $this->get_coordinators_for_event( $event_id ), $this->get_event_admin_users() ) as $user ) {
            $email = strtolower( sanitize_email( $user->user_email ) );
            if ( is_email( $email ) ) { $recipients[ $email ] = $email; }
        }
        return array_values( $recipients );
    }

    private function event_contact_summary( $event_id ) {
        $parts = array();
        foreach ( $this->get_coordinators_for_event( $event_id ) as $user ) {
            $parts[] = sprintf( '%s (Coordinator) <%s>', $user->display_name ?: $user->user_email, $user->user_email );
        }
        foreach ( $this->get_event_admin_users() as $user ) {
            $parts[] = sprintf( '%s (Event Admin) <%s>', $user->display_name ?: $user->user_email, $user->user_email );
        }
        return implode( '; ', $parts );
    }

    private function event_access_capabilities( $access ) {
        if ( 'event_admin' === $access ) {
            return array( self::CAPABILITY, self::ATTENDEE_CAPABILITY, self::VIEW_CAPABILITY, self::ADD_CAPABILITY, self::EXPORT_CAPABILITY, self::REMINDER_CAPABILITY, self::USER_ACCESS_CAPABILITY );
        }
        if ( 'events_coordinator' === $access ) {
            $caps=[self::ATTENDEE_CAPABILITY,self::VIEW_CAPABILITY,self::ADD_CAPABILITY,self::REMINDER_CAPABILITY,self::USER_ACCESS_CAPABILITY];
            if(get_option('foa_coord_export',0))$caps[]=self::EXPORT_CAPABILITY;
            return $caps;
        }
        if ( 'event_contributor' === $access ) {
            return [self::VIEW_CAPABILITY,self::ADD_CAPABILITY];
        }
        return array();
    }

    public function filter_freedomofassembly_event_capabilities( $allcaps, $caps, $args, $user ) {
        if ( ! ( $user instanceof WP_User ) ) { return $allcaps; }
        $freedomofassembly_caps = array( self::CAPABILITY, self::ATTENDEE_CAPABILITY, self::VIEW_CAPABILITY, self::ADD_CAPABILITY, self::EXPORT_CAPABILITY, self::REMINDER_CAPABILITY, self::USER_ACCESS_CAPABILITY );
        $granted = $this->event_access_capabilities( $this->event_access_for_user( $user ) );
        foreach ( $freedomofassembly_caps as $cap ) {
            $allcaps[ $cap ] = in_array( $cap, $granted, true );
        }
        return $allcaps;
    }

    private function primary_wordpress_role_label( $user ) {
        if ( ! ( $user instanceof WP_User ) || empty( $user->roles ) ) { return 'No role'; }
        $roles = wp_roles()->roles;
        $labels = array();
        foreach ( $user->roles as $slug ) {
            if ( 0 === strpos( $slug, 'freedomofassembly_event' ) || 'gatherflow_events_coordinator' === $slug ) { continue; }
            $labels[] = isset( $roles[ $slug ]['name'] ) ? translate_user_role( $roles[ $slug ]['name'] ) : ucwords( str_replace( '_', ' ', $slug ) );
        }
        return $labels ? implode( ', ', $labels ) : 'No role';
    }

    private function migrate_legacy_event_roles() {
        $legacy_map = array(
            'gatherflow_event_admin'        => 'event_admin',
            'gatherflow_events_coordinator' => 'events_coordinator',
            'gatherflow_event_contributor'  => 'event_contributor',
        );
        foreach ( $legacy_map as $legacy_role => $event_access ) {
            $users = get_users( array( 'role' => $legacy_role, 'fields' => 'all' ) );
            foreach ( $users as $user ) {
                if ( ! get_user_meta( $user->ID, self::USER_META_EVENT_ACCESS, true ) ) {
                    update_user_meta( $user->ID, self::USER_META_EVENT_ACCESS, $event_access );
                }
                $user->remove_role( $legacy_role );
                if ( empty( $user->roles ) ) { $user->add_role( 'subscriber' ); }
            }
        }
        foreach ( array_keys( $legacy_map ) as $legacy_role ) { remove_role( $legacy_role ); }
    }

    private function ensure_visual_background_columns() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $columns = $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM %i", $this->events_table ), 0 );
        if ( ! in_array( 'hero_background_mode', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN hero_background_mode varchar(20) NOT NULL DEFAULT 'slideshow'", $this->events_table ) );
        }
        if ( ! in_array( 'hero_static_image_id', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN hero_static_image_id bigint(20) unsigned NOT NULL DEFAULT 0", $this->events_table ) );
        }
        if ( ! in_array( 'hero_solid_color', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN hero_solid_color varchar(7) NOT NULL DEFAULT '#061c2b'", $this->events_table ) );
        }
        if ( ! in_array( 'details_background_mode', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN details_background_mode varchar(20) NOT NULL DEFAULT 'color'", $this->events_table ) );
        }
        if ( ! in_array( 'details_background_image_id', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN details_background_image_id bigint(20) unsigned NOT NULL DEFAULT 0", $this->events_table ) );
        }
        if ( ! in_array( 'details_overlay_color', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN details_overlay_color varchar(7) NOT NULL DEFAULT '#061c2b'", $this->events_table ) );
        }
        if ( ! in_array( 'details_overlay_opacity', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN details_overlay_opacity decimal(3,2) NOT NULL DEFAULT 0.15", $this->events_table ) );
        }
        if ( ! in_array( 'rsvp_background_mode', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN rsvp_background_mode varchar(20) NOT NULL DEFAULT 'color'", $this->events_table ) );
        }
        if ( ! in_array( 'rsvp_background_image_id', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN rsvp_background_image_id bigint(20) unsigned NOT NULL DEFAULT 0", $this->events_table ) );
        }
        if ( ! in_array( 'rsvp_overlay_color', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN rsvp_overlay_color varchar(7) NOT NULL DEFAULT '#061c2b'", $this->events_table ) );
        }
        if ( ! in_array( 'rsvp_overlay_opacity', $columns, true ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Plugin-owned schema migration; inspect current column list and add only missing columns.
            $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN rsvp_overlay_opacity decimal(3,2) NOT NULL DEFAULT 0.55", $this->events_table ) );
        }
    }

    private function create_default_event() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current plugin-owned event identity must be checked before creating an event or changing its URL.
        $existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i ORDER BY id ASC LIMIT 1", $this->events_table ) );
        if ( $existing ) {
            return (int) $existing;
        }

        $data = $this->blank_event_data( 'Sample Event', wp_date( 'Y-m-d', time() + 30 * DAY_IN_SECONDS ), '17:00', '20:00', wp_timezone_string() );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Current plugin-owned event identity must be checked before creating an event or changing its URL.
        $wpdb->insert( $this->events_table, $data );
        return (int) $wpdb->insert_id;
    }

    /**
     * Create neutral Freedom of Assembly-branded defaults for a completely new event. The
     * existing sample event is never rewritten with these values.
     */
    private function blank_event_data( $title, $event_date, $start_time = '17:00', $end_time = '20:00', $timezone = 'America/New_York' ) {
        $now = current_time( 'mysql' );
        return array(
            'title'                  => $title,
            'slug'                   => $this->unique_event_slug( sanitize_title( $title ) ),
            'page_id'                => 0,
            'event_date'             => $event_date,
            'start_time'             => substr( $start_time, 0, 5 ) . ':00',
            'end_time'               => substr( $end_time, 0, 5 ) . ':00',
            'timezone'               => $timezone,
            'venue'                  => '',
            'address'                => '',
            'maps_url'               => '',
            'maps_embed_url'         => '',
            'description'            => '',
            'capacity'               => 1000,
            'guest_referral_mode'    => 'neither',
            'referral_reason_enabled' => 1,
            'referral_reason_required'=> 0,
            'referral_reason_question'=> '',
            'registration_open'      => null,
            'registration_close'     => null,
            'registration_not_open_message' => 'Registration for this event is not yet open.',
            'registration_closed_message'   => 'Registration for this event has closed. Please contact the event team if you need assistance.',
            'overlay_color'          => '#061c2b',
            'overlay_opacity'        => 0.62,
            'hero_text_color'        => '#ffffff',
            'heading_color'          => '#061c2b',
            'body_text_color'        => '#263746',
            'accent_color'           => '#00aacc',
            'details_background_color' => '#f6f2eb',
            'card_background_color'  => '#ffffff',
            'rsvp_background_color'  => '#061c2b',
            'rsvp_text_color'        => '#ffffff',
            'footer_background_color'=> '#eef1f3',
            'footer_text_color'      => '#5e6c76',
            'slide_interval'         => 6500,
            'transition_duration'    => 1600,
            'hero_eyebrow'           => '',
            'hero_heading'           => '{event_name}',
            'hero_subheading'        => '',
            'hero_eyebrow_color'     => '#ffffff',
            'hero_eyebrow_font_size' => 12,
            'hero_eyebrow_font_weight'=> 700,
            'hero_title_color'       => '#ffffff',
            'hero_title_font_size'   => 94,
            'hero_title_mobile_size' => 52,
            'hero_title_font_weight' => 400,
            'details_eyebrow'        => '',
            'details_heading'        => 'Event details',
            'rsvp_kicker'            => 'Invitation only',
            'rsvp_heading'           => 'Please confirm your attendance',
            'rsvp_intro'             => 'Use the email address to which your invitation was sent.',
            'rsvp_kicker_color'      => '#ffffff',
            'rsvp_kicker_font_size'  => 12,
            'rsvp_kicker_font_weight'=> 700,
            'rsvp_heading_color'     => '#ffffff',
            'rsvp_heading_font_size' => 60,
            'rsvp_intro_color'       => '#ffffff',
            'rsvp_intro_font_size'   => 18,
            'page_heading_font'      => 'serif',
            'page_body_font'         => 'sans',
            'post_rsvp_content'      => '',
            'unrecognized_message'   => 'We could not find this email address on the invitation list. Please use the email address to which your invitation was sent or contact the event team.',
            'confirmation_message'   => 'We look forward to seeing you.',
            'decline_message'        => 'Thank you for letting us know. We hope to see you at another event soon.',
            'invitation_subject'     => 'Invitation: ' . $title,
            'invitation_heading'     => 'Please join the event organizer',
            'invitation_greeting_mode'=> 'first_name',
            'invitation_greeting'     => '{first_name},',
            'invitation_body'        => 'We hope you will join us for {event_name}.',
            'invitation_post_rsvp'   => 'Attendance is limited. Please RSVP using the email address to which your invitation was sent.',
            'confirmation_subject'   => 'Your attendance is confirmed for ' . $title,
            'confirmation_heading'   => 'Your attendance is confirmed',
            'confirmation_greeting_mode'=> 'none',
            'confirmation_greeting'   => '{first_name},',
            'confirmation_body'      => 'We look forward to welcoming you to {event_name}.',
            'confirmation_instructions' => 'Add the event to your calendar below. Should your plans change, use the View or change RSVP link or contact us at {reply_to_email}.',
            'confirmation_post_rsvp' => '',
            'reminder_subject'       => 'Reminder: {event_name} — {event_date}',
            'reminder_heading'       => 'A reminder about {event_name}',
            'reminder_body'          => 'We look forward to seeing you at {event_name}. Event details are included below. Please use the link provided if you need to review or change your RSVP.',
            'reminder_button_text'   => 'View or change RSVP',
            'email_outer_background_color' => '#f2f4f6',
            'email_card_background_color'  => '#ffffff',
            'email_header_background_color'=> '#061c2b',
            'email_header_text_color'      => '#ffffff',
            'email_heading_color'          => '#061c2b',
            'email_body_text_color'        => '#263746',
            'email_button_background_color'=> '#00aacc',
            'email_button_hover_color'     => '#008fa8',
            'email_button_text_color'      => '#ffffff',
            'email_divider_color'          => '#d9e1e5',
            'email_footer_background_color'=> '#eef1f3',
            'email_footer_text_color'      => '#576672',
            'email_heading_font'           => 'sans',
            'email_body_font'              => 'sans',
            'email_button_font'            => 'sans',
            'email_logo_max_width'         => 250,
            'email_banner_alt_text'        => '',
            'invitation_banner_id'          => 0,
            'confirmation_banner_id'        => 0,
            'reminder_banner_id'            => 0,
            'invitation_banner_alt_text'    => '',
            'confirmation_banner_alt_text'  => '',
            'reminder_banner_alt_text'      => '',
            'invitation_button_text'       => 'RSVP',
            'registration_access'          => 'invitation_only',
            'response_mode'                => 'rsvp',
            'response_prompt'              => 'Are you able to attend?',
            'positive_response_label'      => 'Yes, I will attend.',
            'negative_response_label'      => 'No, I cannot attend.',
            'response_submit_label'        => 'Submit RSVP',
            'hero_action_label'            => 'Confirm your attendance',
            'show_calendar_links'          => 1,
            'notification_to'              => '',
            'notification_cc'              => '',
            'notification_bcc'             => '',
            'date_display_mode'           => 'exact',
            'custom_date_text'            => '',
            'time_display_mode'           => 'exact',
            'custom_time_text'            => '',
            'confirmation_button_text'     => 'View or change RSVP',
            'email_signoff'                => "Sincerely,\nThe team at the event organizer",
            'email_legal_footer'           => 'Please consult the event organizer for information about data handling.',
            'privacy_url'                  => get_privacy_policy_url(),
            'privacy_acknowledgment_enabled' => 1,
            'privacy_acknowledgment_text'    => 'By submitting this form, you acknowledge that the event organizer will use the information provided to administer this event in accordance with our Privacy Notice.',
            'reply_to_email'               => '',
            'reply_to_name'                => 'Freedom of Assembly',
            'batch_size'                   => 20,
            'batch_interval_minutes'       => 10,
            'batch_daily_limit'            => 300,
            'invitation_queue_status'      => 'idle',
            'additional_fields_enabled'    => 0,
            'registration_fields'          => wp_json_encode( array() ),
            'legal_footer'                 => 'Please consult the event organizer for information about data handling.',
            'status'                       => 'draft',
            'duplicated_from'              => 0,
            'created_at'                   => $now,
            'updated_at'                   => $now,
        );
    }

    private function unique_event_slug( $requested, $exclude_event_id = 0 ) {
        global $wpdb;
        $base = sanitize_title( $requested );
        if ( '' === $base ) {
            $base = 'event';
        }
        $slug = $base;
        $i = 2;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current plugin-owned event identity must be checked before creating an event or changing its URL.
        while ( (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE slug = %s AND id <> %d", $this->events_table, $slug, absint( $exclude_event_id ) ) ) > 0 ) {
            $slug = $base . '-' . $i;
            $i++;
        }
        return $slug;
    }

    public function register_shortcode() {
        foreach(['gatherflow_event'=>'shortcode','gatherflow_event_unsubscribe'=>'unsubscribe_shortcode','gatherflow_event_subscribe'=>'subscribe_shortcode'] as $key=>$cb)add_shortcode($key,[$this,$cb]);
        add_shortcode('foa_events',array($this,'foa_hub_shortcode'));
        add_shortcode('foa_calendar',array($this,'foa_calendar_shortcode'));
        add_shortcode('foa_cards',array($this,'foa_cards_shortcode'));
        add_shortcode('foa_list',array($this,'foa_list_shortcode'));
        add_shortcode( 'freedomofassembly_event', array( $this, 'shortcode' ) );
        add_shortcode( 'freedomofassembly_event_unsubscribe', array( $this, 'unsubscribe_shortcode' ) );
        add_shortcode( 'freedomofassembly_event_subscribe', array( $this, 'subscribe_shortcode' ) );
    }

    private function is_event_only_user( $user = null ) {
        if ( null === $user ) { $user = wp_get_current_user(); }
        if ( ! ( $user instanceof WP_User ) ) { return false; }
        $ordinary_roles = array_diff( (array) $user->roles, array( 'subscriber', 'gatherflow_event_admin', 'gatherflow_events_coordinator', 'gatherflow_event_contributor' ) );
        return empty( $ordinary_roles );
    }

    public function register_admin_menu() {
        $top_callback = current_user_can( self::CAPABILITY ) ? array( $this, 'admin_dashboard' ) : array( $this, 'admin_invitees' );
        add_menu_page( 'Freedom of Assembly', 'Freedom of Assembly', self::VIEW_CAPABILITY, 'freedomofassembly', $top_callback, 'data:image/svg+xml;base64,PHN2ZyB3aWR0aD0iMjAiIGhlaWdodD0iMjAiIHhtbG5zPSJodHRwOi8vd3d3LnczLm9yZy8yMDAwL3N2ZyIgdmVyc2lvbj0iMS4xIiB2aWV3Qm94PSIxNzYuMyAxNTcuNyAyODAgMjgwIj4KICA8IS0tIEdlbmVyYXRvcjogQWRvYmUgSWxsdXN0cmF0b3IgMjkuMi4xLCBTVkcgRXhwb3J0IFBsdWctSW4gLiBTVkcgVmVyc2lvbjogMi4xLjAgQnVpbGQgMTE2KSAgLS0+CiAgCiAgPGNpcmNsZSBmaWxsPSJibGFjayIgY3g9IjMxNS45IiBjeT0iMjI4LjQiIHI9IjIzIi8+CiAgPHBhdGggZmlsbD0iYmxhY2siIGQ9Ik0zNjEuOSwzMDAuOWMtNi44LDMuNC0xMy4xLDguMy0xOC42LDE0LjYtLjMuMy0uNi43LS45LDFsLS41LjZjLS45LS41LTEuNy0xLTIuNi0xLjQsMy41LTQuOCw1LjYtMTAuNyw1LjYtMTcuMSwwLTE2LTEzLTI5LTI5LTI5cy0yOSwxMy0yOSwyOSwyLjEsMTIuMyw1LjYsMTcuMWMtMS4xLjUtMi4xLDEuMS0zLjEsMS43bC0uNi0uN2MtLjQtLjQtLjgtLjktMS4yLTEuMy01LjEtNS40LTEwLjgtOS43LTE2LjktMTIuOCwzLjUtNC44LDUuNi0xMC43LDUuNi0xNy4ycy0xLjMtOS43LTMuNS0xMy44YzYuOC0xMC4zLDE1LjctMTgsMjUuOS0yMi4yLDQuNywzLjksMTAuNyw2LjIsMTcuMyw2LjJzMTIuNi0yLjMsMTcuMy02LjJjMTAuMSw0LjIsMTksMTEuOSwyNS44LDIyLjEtMS44LDMuNy0yLjcsNy45LTIuNywxMi4zLDAsNi40LDIuMSwxMi4zLDUuNiwxNy4xWiIvPgogIDxjaXJjbGUgZmlsbD0iYmxhY2siIGN4PSIzMTUuOSIgY3k9IjI5OC41IiByPSIyMyIgdHJhbnNmb3JtPSJ0cmFuc2xhdGUoLTQ3LjIgNTM3LjQpIHJvdGF0ZSgtNzYuNykiLz4KICA8cGF0aCBmaWxsPSJibGFjayIgZD0iTTM2Ni41LDM4OS42aC0xMDEuMWMtMy42LDAtNi40LTMtNi4xLTYuNiwyLjEtMjkuOSwxOC01NC43LDM5LjQtNjMuNSw0LjcsMy45LDEwLjcsNi4yLDE3LjMsNi4yczEyLjYtMi4zLDE3LjMtNi4yYzIxLjQsOC44LDM3LjMsMzMuNiwzOS40LDYzLjUuMiwzLjYtMi42LDYuNi02LjEsNi42WiIvPgogIDxjaXJjbGUgZmlsbD0iYmxhY2siIGN4PSIzODUuMyIgY3k9IjI4My44IiByPSIyMyIvPgogIDxjaXJjbGUgZmlsbD0iYmxhY2siIGN4PSIyNDcuMiIgY3k9IjI4NS40IiByPSIyMyIvPgogIDxwYXRoIGZpbGw9ImJsYWNrIiBkPSJNMjUzLjgsMzc2LjVjMy4xLTIzLjYsMTQuMy00NCwzMC41LTU1LjgtLjQtLjQtLjctLjgtMS4xLTEuMi01LjUtNS44LTExLjgtMTAuMi0xOC43LTEzLjEtMS41LDEuMy0zLjIsMi40LTUsMy4zLTMuNywxLjktNy45LDMtMTIuMywzLTYuNSwwLTEyLjYtMi4zLTE3LjMtNi4yLTEyLDQuOS0yMi4zLDE0LjktMjkuMywyOCw1LDE1LjcsMTMuMSwzMCwyMy42LDQyLjJoMjkuNloiLz4KICA8cGF0aCBmaWxsPSJibGFjayIgZD0iTTQwMi42LDMwNC44Yy00LjcsMy45LTEwLjcsNi4yLTE3LjMsNi4ycy05LjMtMS4yLTEzLjItMy40Yy0xLjQtLjgtMi44LTEuNy00LjEtMi44LTcuNSwzLjEtMTQuNCw4LjItMjAuMiwxNC43LS4yLjMtLjUuNi0uNy44LDE2LDExLjUsMjcuMywzMS40LDMwLjcsNTQuNWgzMS45YzEwLTEyLjEsMTcuOC0yNi4yLDIyLjUtNDEuNS03LjEtMTMuNC0xNy41LTIzLjYtMjkuNy0yOC42WiIvPgogIDxwYXRoIGZpbGw9ImJsYWNrIiBkPSJNMzE2LjMsMTcyLjdjNjksMCwxMjUsNTYsMTI1LDEyNXMtNTYsMTI1LTEyNSwxMjUtMTI1LTU2LTEyNS0xMjUsNTYtMTI1LDEyNS0xMjVNMzE2LjMsMTYxLjdjLTM2LjMsMC03MC41LDE0LjEtOTYuMiwzOS44LTI1LjcsMjUuNy0zOS44LDU5LjgtMzkuOCw5Ni4yczE0LjEsNzAuNSwzOS44LDk2LjJjMjUuNywyNS43LDU5LjgsMzkuOCw5Ni4yLDM5LjhzNzAuNS0xNC4xLDk2LjItMzkuOGMyNS43LTI1LjcsMzkuOC01OS44LDM5LjgtOTYuMnMtMTQuMS03MC41LTM5LjgtOTYuMmMtMjUuNy0yNS43LTU5LjgtMzkuOC05Ni4yLTM5LjhoMFoiLz4KPC9zdmc+', 28 );
        if ( current_user_can( self::CAPABILITY ) ) {
            add_submenu_page('freedomofassembly','Privacy & system health','Privacy & health','manage_options','foa-safety',[$this,'safety_page']);
            add_submenu_page( 'freedomofassembly', 'Dashboard', 'Dashboard', self::CAPABILITY, 'freedomofassembly', array( $this, 'admin_dashboard' ) );
            add_submenu_page( 'freedomofassembly', 'Event Settings', 'Event Settings', self::CAPABILITY, 'freedomofassembly-event', array( $this, 'admin_event_settings' ) );
            add_submenu_page( 'freedomofassembly', 'Event Presets', 'Event Presets', self::CAPABILITY, 'freedomofassembly-presets', array( $this, 'admin_presets' ) );
        }
        if ( current_user_can('manage_options') ) add_submenu_page('freedomofassembly','Sponsors & Media','Sponsors & Media','manage_options','foa-sponsors',array($this,'foa_sponsor_admin'));
        if ( current_user_can('manage_options') ) add_submenu_page('freedomofassembly','Events Hub','Events Hub','manage_options','foa-hub',array($this,'foa_hub_admin'));
        if ( current_user_can('manage_options') ) add_submenu_page('freedomofassembly','Foundation & Branding','Foundation & Branding','manage_options','freedomofassembly-foundation',array($this,'foundation_page'));
        if ( current_user_can( 'manage_options' ) ) { add_submenu_page( 'freedomofassembly', 'Mail Safety', 'Mail Safety', 'manage_options', 'freedomofassembly-mail-safety', array( $this, 'alpha_settings_page' ) ); }
        add_submenu_page( 'freedomofassembly', 'Invitees', 'Invitees', self::VIEW_CAPABILITY, 'freedomofassembly-invitees', array( $this, 'admin_invitees' ) );
        add_submenu_page( 'freedomofassembly', 'Reminder Emails', 'Reminders', self::REMINDER_CAPABILITY, 'freedomofassembly-reminders', array( $this, 'admin_reminders' ) );
        if ( current_user_can( self::ATTENDEE_CAPABILITY ) ) {
            add_submenu_page( 'freedomofassembly', 'Emails', 'Emails', self::ATTENDEE_CAPABILITY, 'freedomofassembly-emails', array( $this, 'admin_emails' ) );
        }
        if ( current_user_can( self::CAPABILITY ) ) {
            add_submenu_page( 'freedomofassembly', 'Legal & Disclaimer', 'Legal & Disclaimer', self::CAPABILITY, 'freedomofassembly-legal', array( $this, 'admin_legal_settings' ) );
            add_submenu_page( 'freedomofassembly', 'Suppression List', 'Suppression List', self::CAPABILITY, 'freedomofassembly-suppressions', array( $this, 'admin_suppressions' ) );
        }
        add_submenu_page( 'freedomofassembly', 'Reports', 'Reports', self::EXPORT_CAPABILITY, 'freedomofassembly-reports', array( $this, 'admin_reports' ) );
        add_submenu_page( 'freedomofassembly', 'User Guide', current_user_can( self::CAPABILITY ) ? 'Help & User Guides' : 'User Guide', self::VIEW_CAPABILITY, 'freedomofassembly-help', array( $this, 'admin_user_guide' ) );
        if ( current_user_can( self::CAPABILITY ) ) {
            add_submenu_page( 'freedomofassembly', 'Registration Diagnostics', 'Diagnostics', self::CAPABILITY, 'freedomofassembly-diagnostics', array( $this, 'admin_diagnostics' ) );
        }
        if ( current_user_can( self::USER_ACCESS_CAPABILITY ) ) { add_submenu_page( 'freedomofassembly', 'User Access', 'User Access', self::USER_ACCESS_CAPABILITY, 'freedomofassembly-users', array( $this, 'admin_user_access' ) ); }
    }

    public function limit_restricted_admin_menu() {
        if ( ! current_user_can( self::VIEW_CAPABILITY ) || ! $this->is_event_only_user() ) { return; }
        global $menu;
        $allowed = array( 'freedomofassembly', 'profile.php' );
        foreach ( $menu as $key => $item ) {
            if ( empty( $item[2] ) || ! in_array( $item[2], $allowed, true ) ) { unset( $menu[$key] ); }
        }
    }

    public function restricted_login_redirect( $redirect_to, $requested, $user ) {
        if(is_string($requested)&&str_starts_with($requested,admin_url('admin-post.php?action=foa_door&event_id='))){
            $door_id=absint(substr($requested,strrpos($requested,'=')+1));
            if($door_id&&$requested===$this->door_url($door_id))return $requested;
        }
        if ( $user instanceof WP_User && $this->is_event_only_user( $user ) && $user->has_cap( self::VIEW_CAPABILITY ) ) {
            return $user->has_cap( self::CAPABILITY )
                ? admin_url( 'admin.php?page=freedomofassembly' )
                : admin_url( 'admin.php?page=freedomofassembly-invitees' );
        }
        return $redirect_to;
    }

    /**
     * Keep Freedom of Assembly users in the plugin's own editor for generated event
     * pages. Users whose ordinary WordPress role includes page editing may
     * intentionally use the native editor only from Pages > All Pages; a Freedom of Assembly
     * Events assignment never adds or removes that ordinary WordPress access.
     */
    public function redirect_restricted_event_page_editor() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing to the authorized editor.
        $action  = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing to the authorized editor.
        $post_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
        if ( 'edit' !== $action || ! $post_id ) {
            return;
        }

        $event = $this->get_event_by_page_id( $post_id );
        if ( ! $event ) {
            return;
        }

        // A user whose principal WordPress role permits page editing may
        // deliberately enter the native editor from Pages > All Pages. Event-
        // only users and other entry points return to the Freedom of Assembly editor.
        if ( current_user_can( 'edit_pages' ) && ! $this->is_event_only_user() ) {
            $referer = wp_get_referer();
            if ( $referer ) {
                $referer_path  = wp_parse_url( $referer, PHP_URL_PATH );
                $referer_query = wp_parse_url( $referer, PHP_URL_QUERY );
                $referer_args  = array();
                if ( $referer_query ) {
                    parse_str( $referer_query, $referer_args );
                }

                $from_pages_list = $referer_path && 'edit.php' === wp_basename( $referer_path );
                $post_type       = isset( $referer_args['post_type'] ) ? sanitize_key( $referer_args['post_type'] ) : 'post';
                if ( $from_pages_list && 'page' === $post_type ) {
                    return;
                }
            }
        }

        if ( ! current_user_can( self::VIEW_CAPABILITY ) && ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $destination = current_user_can( self::CAPABILITY ) || current_user_can( 'manage_options' )
            ? $this->admin_url_for( 'freedomofassembly-event', array( 'event_id' => (int) $event->id ) )
            : $this->admin_url_for( 'freedomofassembly-invitees', array( 'event_id' => (int) $event->id ) );

        wp_safe_redirect( $destination );
        exit;
    }

    public function admin_assets( $hook ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only asset selection.
        $page=isset($_GET['page']) && is_string($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if ( false === strpos( $hook, 'freedomofassembly' ) && ! in_array( $page, array( 'foa-safety', 'foa-sponsors', 'foa-hub', 'foa-starter', 'foa-onboarding', 'foa-review', 'foa-recurring' ), true ) ) {
            return;
        }
        if ('foa-hub'===$page) wp_enqueue_style('foa-hub',plugins_url('assets/css/hub.css',__FILE__),array(),self::VERSION);
        if ('foa-hub'===$page) wp_enqueue_script('foa-hub-display',plugins_url('assets/js/hub.js',__FILE__),[],self::VERSION,true);
        // Invitees has no media controls; avoid loading the WordPress media library UI there.
        if ( 'freedomofassembly-invitees' !== $page ) { wp_enqueue_media(); }
        wp_enqueue_style( 'freedomofassembly-admin', plugins_url( 'assets/css/admin.css', __FILE__ ), array(), self::VERSION );
        wp_enqueue_script( 'jquery-ui-sortable' );
        wp_enqueue_script('foa-setup',plugins_url('assets/js/setup.js',__FILE__),[],self::VERSION,true);
        wp_enqueue_script('foa-workspace',plugins_url('assets/js/workspace.js',__FILE__),array('jquery','freedomofassembly-admin'),self::VERSION,true);
        if(current_user_can('upload_files') && current_user_can(self::CAPABILITY)){
            $assets=array(); foreach($this->foa_starter_files() as $file){$name=basename($file);$assets[]=$this->foa_asset_info($name);}
            wp_localize_script('foa-workspace','FOAStarter',array('assets'=>$assets,'url'=>admin_url('admin-ajax.php'),'nonce'=>wp_create_nonce('foa_pick_starter')));
        }
        if ( in_array($page,array('foa-sponsors','freedomofassembly-event','freedomofassembly-emails','foa-onboarding'),true) ) wp_enqueue_script('foa-sponsors',plugins_url('assets/js/sponsors.js',__FILE__),array('jquery','jquery-ui-sortable','media-editor'),self::VERSION,true);
        if ('freedomofassembly-foundation' === $page) { wp_enqueue_style('wp-color-picker'); wp_enqueue_script('foa-brand',plugins_url('assets/js/brand.js',__FILE__),array('jquery','wp-color-picker'),self::VERSION,true); }
        wp_enqueue_script( 'freedomofassembly-admin', plugins_url( 'assets/js/admin.js', __FILE__ ), array( 'jquery', 'jquery-ui-sortable' ), self::VERSION, true );
        wp_localize_script( 'freedomofassembly-admin', 'FreedomOfAssemblyEventsReminders', array( 'ajaxUrl' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'freedomofassembly_send_reminder' ) ) );
    }

    public function foa_dedicated_template($template) {
        if (get_option('gatherflow_installation_type')==='dedicated' && is_page() && $this->get_event_by_page_id(get_queried_object_id())) return __DIR__.'/includes/dedicated-event.php';
        return $template;
    }

    public function front_assets() {
        wp_enqueue_script('foa-hub-display',plugins_url('assets/js/hub.js',__FILE__),[],self::VERSION,true);
        wp_enqueue_style('foa-hub',plugins_url('assets/css/hub.css',__FILE__),array(),self::VERSION);
        $is_event_page = $this->is_event_page();
        if ( ! $is_event_page && ! $this->is_unsubscribe_page() ) {
            return;
        }
        wp_enqueue_style( 'freedomofassembly-front', plugins_url( 'assets/css/front.css', __FILE__ ), array(), self::VERSION );
        if ( ! $is_event_page ) {
            return;
        }
        wp_enqueue_script( 'freedomofassembly-front', plugins_url( 'assets/js/front.js', __FILE__ ), array(), self::VERSION . '-rsvp-assistance', true );
        wp_localize_script(
            'freedomofassembly-front',
            'FreedomOfAssemblyReception',
            array(
                'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                'nonce'   => wp_create_nonce( 'freedomofassembly_public_rsvp' ),
                'manageToken' => $this->foa_public_manage_token(),
                'supportEmail' => ( function() { $event = $this->get_event_by_page_id( get_queried_object_id() ); return $event ? sanitize_email( $event->reply_to_email ?? '' ) : ''; } )(),
                'labels'  => array(
                    'working' => 'Please wait…',
                    'error'   => 'We could not process your request. Please try again.',
                ),
            )
        );
    }

    private function is_event_page() {
        if ( is_admin() || ! is_singular() ) {
            return false;
        }
        global $post;
        return $post && ( has_shortcode( str_replace('[gatherflow_event','[freedomofassembly_event',$post->post_content), 'freedomofassembly_event' ) || $this->get_event_by_page_id( $post->ID ) );
    }

    private function is_unsubscribe_page() {
        if ( is_admin() || ! is_singular( 'page' ) ) {
            return false;
        }
        global $post;
        if ( $post && ( has_shortcode( str_replace('[gatherflow_event','[freedomofassembly_event',$post->post_content), 'freedomofassembly_event_unsubscribe' ) || has_shortcode( str_replace('[gatherflow_event','[freedomofassembly_event',$post->post_content), 'freedomofassembly_event_subscribe' ) ) ) {
            return true;
        }
        $page_id = absint( get_option( self::OPTION_UNSUBSCRIBE_PAGE, 0 ) );
        return $page_id && is_page( $page_id );
    }

    public function body_class( $classes ) {
        if ( $this->is_event_page() || $this->is_unsubscribe_page() ) {
            $classes[] = 'freedomofassembly-event-page';
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only preview CSS selection.
            if ( ! empty( $_GET['freedomofassembly_event_preview'] ) && is_user_logged_in() && current_user_can( self::CAPABILITY ) ) {
                $classes[] = 'freedomofassembly-event-preview-document';
            }
        }
        return $classes;
    }

    public function robots( $robots ) {
        if ( $this->is_event_page() || $this->is_unsubscribe_page() ) {
            $robots['noindex'] = true;
            $robots['nofollow'] = true;
        }
        return $robots;
    }

    private function active_event_id() {
        if ( is_admin() && is_user_logged_in() && current_user_can( self::VIEW_CAPABILITY ) ) {
            $user = wp_get_current_user();
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Authorized navigation stores only the current user's active-event preference.
            $requested = isset($_GET['event_id']) && (is_string($_GET['event_id']) || is_int($_GET['event_id'])) ? filter_var(wp_unslash($_GET['event_id']), FILTER_VALIDATE_INT, array('options'=>array('min_range'=>1))) : 0;
            if ( $requested && $this->user_can_access_event( $user, $requested ) ) {
                update_user_meta( $user->ID, self::USER_META_ACTIVE_EVENT, $requested );
                return $requested;
            }
            $saved = absint( get_user_meta( $user->ID, self::USER_META_ACTIVE_EVENT, true ) );
            if ( $saved && $this->user_can_access_event( $user, $saved ) ) {
                return $saved;
            }
            $events = $this->events_for_user( $user );
            if ( ! empty( $events ) ) {
                $id = (int) $events[0]->id;
                update_user_meta( $user->ID, self::USER_META_ACTIVE_EVENT, $id );
                return $id;
            }
            return 0;
        }

        $id = absint( get_option( self::OPTION_ACTIVE_EVENT, 0 ) );
        if ( $id && $this->get_event( $id ) ) {
            return $id;
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current fallback event selection must not reference deleted events.
        $id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i ORDER BY event_date DESC, id DESC LIMIT 1", $this->events_table ) );
        if ( $id ) {
            update_option( self::OPTION_ACTIVE_EVENT, $id );
        }
        return $id;
    }

    private function get_event( $event_id ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current event settings are used for authorization, publication and admission checks; never rely on stale cached state.
        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d", $this->events_table, $event_id ) );
    }

    private function get_event_by_page_id( $page_id ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current event page association determines private-page handling and permissions.
        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE page_id = %d LIMIT 1", $this->events_table, absint( $page_id ) ) );
    }

    private function get_events() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current plugin-owned event records are used for event access, publication and administrative listing. Avoid persistent caching of full administrative settings.
        return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i ORDER BY event_date DESC, id DESC", $this->events_table ) );
    }

    /**
     * Fields that are copied into reusable presets. Event identity, dates,
     * status and queue runtime state are intentionally excluded.
     */
    private function preset_excluded_fields() {
        return array(
            'id', 'title', 'slug', 'page_id', 'event_date', 'start_time', 'end_time', 'timezone',
            'registration_open', 'registration_close', 'status', 'duplicated_from', 'created_at', 'updated_at',
            'invitation_queue_status', 'invitation_queue_started_at',
            'privacy_url', 'email_legal_footer', 'legal_footer'
        );
    }

    private function preset_settings_from_event( $event ) {
        $data = is_object( $event ) ? (array) $event : (array) $event;
        foreach ( $this->preset_excluded_fields() as $field ) {
            unset( $data[ $field ] );
        }
        return $data;
    }

    private function built_in_presets() {
        $base = $this->preset_settings_from_event( $this->blank_event_data( 'Event', gmdate( 'Y-m-d' ), '17:00', '20:00', wp_timezone_string() ?: 'UTC' ) );
        $common = array(
            'created_at' => '',
            'updated_at' => '',
            'status' => 'active',
            'type' => 'built_in',
        );

        $reception = array_replace( $base, array(
            'registration_access' => 'invitation_only', 'response_mode' => 'rsvp',
            'hero_eyebrow' => 'the event organizer', 'hero_heading' => '{event_name}',
            'rsvp_kicker' => 'Invitation only', 'rsvp_heading' => 'Please confirm your attendance',
            'rsvp_intro' => 'Use the email address to which your invitation was sent.',
            'response_prompt' => 'Are you able to attend?', 'positive_response_label' => 'Yes, I will attend.',
            'negative_response_label' => 'No, I cannot attend.', 'response_submit_label' => 'Submit RSVP',
            'hero_action_label' => 'Confirm your attendance', 'show_calendar_links' => 1,
            'invitation_subject' => 'Invitation: {event_name}', 'invitation_heading' => 'You’re invited to {event_name}',
            'invitation_greeting_mode' => 'custom', 'invitation_greeting' => '{first_name},',
            'invitation_body' => 'Join the event organizer for {event_name} at {venue}. Please use the link below to let us know whether you will attend.',
            'confirmation_subject' => 'Your response for {event_name}', 'confirmation_heading' => 'Thank you for responding',
            'confirmation_greeting_mode' => 'custom', 'confirmation_greeting' => '{first_name},',
            'confirmation_body' => 'We have recorded your response for {event_name}. Event details are included below. You may use the link provided to review or change your response.'
        ) );
        $public = array_replace( $base, array(
            'registration_access' => 'public', 'response_mode' => 'rsvp',
            'rsvp_kicker' => 'Registration open', 'rsvp_heading' => 'Reserve your place',
            'rsvp_intro' => 'Complete the form below to register.', 'response_prompt' => 'Will you attend?',
            'positive_response_label' => 'Yes, I will attend.', 'negative_response_label' => 'No, I cannot attend.',
            'response_submit_label' => 'Submit registration', 'hero_action_label' => 'Register',
            'show_calendar_links' => 1, 'invitation_subject' => 'Register for {event_name}',
            'invitation_heading' => 'Register for {event_name}', 'invitation_greeting_mode' => 'custom',
            'invitation_greeting' => 'Hello {first_name},',
            'invitation_body' => 'Registration is open for {event_name}. Review the event details below and use the registration link to reserve your place.',
            'confirmation_subject' => 'Registration received: {event_name}', 'confirmation_heading' => 'Your registration is confirmed',
            'confirmation_greeting_mode' => 'custom', 'confirmation_greeting' => 'Hello {first_name},',
            'confirmation_body' => 'We have received your registration for {event_name}. Event details are included below. Please retain this email for reference.'
        ) );
        $connect = array_replace( $base, array(
            'registration_access' => 'public', 'response_mode' => 'connect',
            'date_display_mode' => 'custom', 'custom_date_text' => 'During {event_name}',
            'time_display_mode' => 'custom', 'custom_time_text' => 'Meetings by appointment',
            'show_calendar_links' => 0, 'hero_heading' => 'Connect with the event organizer',
            'hero_subheading' => 'Tell us how we can connect during the event.', 'hero_action_label' => 'Connect with us',
            'rsvp_kicker' => 'Connect with us', 'rsvp_heading' => 'Tell us about your interest',
            'rsvp_intro' => 'Share your contact information and a member of our team will follow up.',
            'response_prompt' => 'How can we connect?', 'positive_response_label' => 'I would like to connect',
            'negative_response_label' => '', 'response_submit_label' => 'Submit your interest',
            'invitation_subject' => 'Connect with the event organizer at {event_name}',
            'invitation_heading' => 'Connect with us at {event_name}', 'invitation_greeting_mode' => 'custom',
            'invitation_greeting' => 'Hello {first_name},',
            'invitation_body' => 'the event organizer will be participating in {event_name}. Share your information using the link below if you would like to connect with our team.',
            'confirmation_subject' => 'We received your request to connect', 'confirmation_heading' => 'Thank you for connecting with us',
            'confirmation_greeting_mode' => 'custom', 'confirmation_greeting' => 'Hello {first_name},',
            'confirmation_body' => 'We have received your information. A member of the the event organizer team will follow up as appropriate.'
        ) );
        $interest = array_replace( $base, array(
            'registration_access' => 'public', 'response_mode' => 'interest',
            'date_display_mode' => 'hidden', 'time_display_mode' => 'hidden', 'show_calendar_links' => 0,
            'hero_heading' => 'Stay connected', 'hero_subheading' => 'Let us know you are interested.',
            'hero_action_label' => 'Indicate interest', 'rsvp_kicker' => 'Stay informed',
            'rsvp_heading' => 'Indicate your interest', 'rsvp_intro' => 'Share your information and we will keep you informed.',
            'response_prompt' => 'Would you like to stay informed?', 'positive_response_label' => 'I am interested',
            'negative_response_label' => '', 'response_submit_label' => 'Submit interest',
            'invitation_subject' => 'Stay informed about {event_name}', 'invitation_heading' => 'Interested in {event_name}?',
            'invitation_greeting_mode' => 'custom', 'invitation_greeting' => 'Hello {first_name},',
            'invitation_body' => 'Use the link below to let us know you are interested in {event_name}. We will keep you informed as additional details become available.',
            'confirmation_subject' => 'Thank you for your interest in {event_name}', 'confirmation_heading' => 'Thank you for your interest',
            'confirmation_greeting_mode' => 'custom', 'confirmation_greeting' => 'Hello {first_name},',
            'confirmation_body' => 'We have recorded your interest in {event_name}. We will keep you informed as additional details become available.'
        ) );

        return array(
            'invitation-only-reception' => array_merge( $common, array( 'id'=>'invitation-only-reception', 'name'=>'Invitation-Only Reception', 'description'=>'Private reception with invitee lookup, Yes/No RSVP and calendar links.', 'settings'=>$reception ) ),
            'public-rsvp' => array_merge( $common, array( 'id'=>'public-rsvp', 'name'=>'Public RSVP', 'description'=>'Open registration with Yes/No attendance response and calendar links.', 'settings'=>$public ) ),
            'connect-with-us' => array_merge( $common, array( 'id'=>'connect-with-us', 'name'=>'Connect With Us', 'description'=>'Public contact-interest form without automatic meeting scheduling.', 'settings'=>$connect ) ),
            'indicate-interest' => array_merge( $common, array( 'id'=>'indicate-interest', 'name'=>'Indicate Interest', 'description'=>'Simple public interest form without a required date or time.', 'settings'=>$interest ) ),
            'custom-event' => array_merge( $common, array( 'id'=>'custom-event', 'name'=>'Custom Event', 'description'=>'Neutral Freedom of Assembly-branded starting point with all supported settings available.', 'settings'=>$base ) ),
        );
    }

    private function custom_presets() {
        $presets = get_option( self::OPTION_CUSTOM_PRESETS, array() );
        return is_array( $presets ) ? $presets : array();
    }

    private function save_custom_presets( $presets ) {
        update_option( self::OPTION_CUSTOM_PRESETS, $presets, false );
    }

    private function all_presets( $include_archived = false ) {
        $all = array_merge( $this->built_in_presets(), $this->custom_presets() );
        if ( $include_archived ) { return $all; }
        return array_filter( $all, function( $preset ) { return empty( $preset['status'] ) || 'archived' !== $preset['status']; } );
    }

    private function get_preset( $preset_id ) {
        $all = $this->all_presets( true );
        return isset( $all[ $preset_id ] ) ? $all[ $preset_id ] : null;
    }

    private function unique_preset_id( $name ) {
        $base = sanitize_title( $name );
        if ( '' === $base ) { $base = 'event-preset'; }
        $id = $base; $i = 2; $all = $this->all_presets( true );
        while ( isset( $all[ $id ] ) ) { $id = $base . '-' . $i; $i++; }
        return $id;
    }

    private function apply_preset_to_event_data( $data, $preset_id ) {
        $preset = $this->get_preset( sanitize_key( $preset_id ) );
        if ( ! $preset || empty( $preset['settings'] ) || ! is_array( $preset['settings'] ) ) { return $data; }
        $identity = array_intersect_key( $data, array_flip( array( 'title','slug','page_id','event_date','start_time','end_time','timezone','registration_open','registration_close','status','duplicated_from','created_at','updated_at' ) ) );
        $data = array_replace( $data, $preset['settings'], $identity );
        $data['registration_open'] = null; $data['registration_close'] = null;
        $data['invitation_queue_status'] = 'idle'; $data['invitation_queue_started_at'] = null;
        return $data;
    }

    private function font_presets() {
        return array(
            'site'          => array( 'label' => 'Site default', 'stack' => 'inherit' ),
            'sans'          => array( 'label' => 'Sans serif (Arial)', 'stack' => 'Arial, Helvetica, sans-serif' ),
            'humanist'      => array( 'label' => 'Humanist sans serif (Verdana)', 'stack' => 'Verdana, Geneva, sans-serif' ),
            'serif'         => array( 'label' => 'Serif (Georgia)', 'stack' => 'Georgia, "Times New Roman", serif' ),
            'classic_serif' => array( 'label' => 'Classic serif (Times)', 'stack' => '"Times New Roman", Times, serif' ),
        );
    }

    private function font_stack( $preset, $fallback = 'sans' ) {
        $fonts = $this->font_presets();
        $key = isset( $fonts[ $preset ] ) ? $preset : $fallback;
        return $fonts[ $key ]['stack'];
    }

    /**
     * Return a single, Outlook-friendly face name for the legacy HTML font
     * attribute. The full CSS stack is still used alongside this fallback.
     */
    private function email_font_face( $preset, $fallback = 'sans' ) {
        $faces = array(
            'sans'          => 'Arial',
            'humanist'      => 'Verdana',
            'serif'         => 'Georgia',
            'classic_serif' => 'Times New Roman',
        );
        $key = isset( $faces[ $preset ] ) ? $preset : $fallback;
        return $faces[ $key ] ?? 'Arial';
    }

    /**
     * Keep the two company names together when rendered on public pages and
     * in HTML emails. Stored copy, admin fields, CSV exports, URLs and plain
     * text remain unchanged.
     */
    private function brand_no_wrap_html( $html, $email = false ) {
        $parts = preg_split( '/(<[^>]+>)/', (string) $html, -1, PREG_SPLIT_DELIM_CAPTURE );
        if ( ! is_array( $parts ) ) {
            return (string) $html;
        }

        $class_or_style = $email ? ' style="white-space:nowrap"' : ' class="freedomofassembly-brand-nowrap"';
        foreach ( $parts as $index => $part ) {
            if ( '' === $part || '<' === substr( $part, 0, 1 ) ) {
                continue;
            }
            $part = str_replace(
                array( 'the event organizer', 'secondary organizer' ),
                array(
                    '<span' . $class_or_style . '>the event organizer</span>',
                    '<span' . $class_or_style . '>secondary organizer</span>',
                ),
                $part
            );
            $parts[ $index ] = $part;
        }
        return implode( '', $parts );
    }

    private function brand_text_html( $text, $email = false ) {
        return $this->brand_no_wrap_html( esc_html( (string) $text ), $email );
    }

    private function editor_settings( $textarea_name ) {
        return array(
            'textarea_name' => $textarea_name,
            'textarea_rows' => 8,
            'media_buttons' => false,
            'teeny'         => false,
            'quicktags'     => array( 'buttons' => 'strong,em,link,ul,ol,li,close' ),
            'tinymce'       => array(
                'toolbar1'     => 'formatselect,styleselect,bold,italic,bullist,numlist,link,unlink,undo,redo',
                'toolbar2'     => '',
                'block_formats'=> 'Paragraph=p;Heading 2=h2;Heading 3=h3;Heading 4=h4',
                'style_formats'=> wp_json_encode( array(
                    array( 'title' => 'Small text', 'inline' => 'span', 'classes' => 'freedomofassembly-text-small' ),
                    array( 'title' => 'Large text', 'inline' => 'span', 'classes' => 'freedomofassembly-text-large' ),
                    array( 'title' => 'Extra-large text', 'inline' => 'span', 'classes' => 'freedomofassembly-text-xl' ),
                ) ),
            ),
        );
    }

    private function format_event_date( $event ) {
        $mode = $event->date_display_mode ?? 'exact';
        if ( 'hide' === $mode ) { return ''; }
        if ( 'custom' === $mode ) { return strtr(trim((string)($event->custom_date_text??'')),array('{event_name}'=>(string)$event->title)); }
        try {
            $date = new DateTimeImmutable( $event->event_date, new DateTimeZone( $event->timezone ) );
            return wp_date( 'l, F j, Y', $date->getTimestamp(), new DateTimeZone( $event->timezone ) );
        } catch ( Exception $e ) { return (string) $event->event_date; }
    }

    private function format_event_time( $event ) {
        $mode = $event->time_display_mode ?? 'exact';
        if ( 'hide' === $mode ) { return ''; }
        if ( 'custom' === $mode ) { return strtr(trim((string)($event->custom_time_text??'')),array('{event_name}'=>(string)$event->title)); }
        try {
            $tz = new DateTimeZone( $event->timezone );
            $start = new DateTimeImmutable( $event->event_date . ' ' . $event->start_time, $tz );
            $end = new DateTimeImmutable( $event->event_date . ' ' . $event->end_time, $tz );
            return wp_date( 'g:i A', $start->getTimestamp(), $tz ) . '–' . wp_date( 'g:i A', $end->getTimestamp(), $tz ) . ' ' . ($end->getOffset()===0?'UTC':$end->format('T'));
        } catch ( Exception $e ) { return ''; }
    }


    private function event_page_url( $event ) {
        if ( ! empty( $event->page_id ) ) {
            $url = get_permalink( (int) $event->page_id );
            if ( $url ) {
                return $url;
            }
        }
        return home_url( '/' . trim( $event->slug, '/' ) . '/' );
    }

    private function map_embed_url( $event ) {
        if ( ! empty( $event->maps_embed_url ) ) {
            return esc_url_raw( $event->maps_embed_url );
        }
        $query = trim( $event->venue . ', ' . $event->address );
        return 'https://www.google.com/maps?q=' . rawurlencode( $query ) . '&output=embed';
    }

    private function alpha_event_status_message( $event ) {
        if ( ! $event ) { return 'Event not found.'; }
        if ( 'cancelled' === $event->status ) { return 'This event has been cancelled.'; }
        if ( 'archived' === $event->status ) { return 'This event is no longer active.'; }
        return 'Registration is not currently available.';
    }

    private function registration_state( $event ) {
        if(!empty($event->id)&&$this->admission($event->id)['mode']==='none')return 'closed';
        try {
            $tz = new DateTimeZone( ! empty( $event->timezone ) ? $event->timezone : 'UTC' );
            $now = new DateTimeImmutable( 'now', $tz );
            if ( ! empty( $event->registration_open ) ) {
                $open = new DateTimeImmutable( $event->registration_open, $tz );
                if ( $now < $open ) {
                    return 'not_open';
                }
            }
            if ( ! empty( $event->registration_close ) ) {
                $close = new DateTimeImmutable( $event->registration_close, $tz );
                if ( $now > $close ) {
                    return 'closed';
                }
            }
        } catch ( Exception $e ) {
            return 'open';
        }
        return 'open';
    }

    private function foa_event_text($event,$value,$html=false) {
        $brand=get_option('gatherflow_brand_snapshot_'.(int)$event->id,array());
        $tokens=array('{event_name}'=>(string)$event->title,'{event_date}'=>$this->format_event_date($event),'{event_time}'=>$this->format_event_time($event),'{venue}'=>(string)$event->venue,'{event_address}'=>(string)$event->address,'{company_name}'=>(string)($brand['brand']['name']??get_bloginfo('name')),'{reply_to_email}'=>(string)($event->reply_to_email??''));
        if($html) $tokens=array_map('esc_html',$tokens);
        return strtr((string)$value,$tokens);
    }
    private function foa_public_manage_token() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bearer token extraction; downstream token authorization remains required.
        $new=is_string($_GET['foa_manage']??null)?sanitize_text_field(wp_unslash($_GET['foa_manage'])):'';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only bearer token extraction; downstream token authorization remains required.
        $old=is_string($_GET['freedomofassembly_manage']??null)?sanitize_text_field(wp_unslash($_GET['freedomofassembly_manage'])):'';
        return $new && $old && $new!==$old?'':($new?:$old);
    }

    private function registration_notice( $event, $state ) {
        if ( 'not_open' === $state ) {
            return ! empty( $event->registration_not_open_message ) ? $this->foa_event_text($event,$event->registration_not_open_message) : 'Registration for this event is not yet open.';
        }
        if ( 'closed' === $state ) {
            return ! empty( $event->registration_closed_message ) ? $this->foa_event_text($event,$event->registration_closed_message) : 'Registration for this event has closed.';
        }
        return '';
    }

    private function datetime_local_value( $value ) {
        if ( empty( $value ) ) {
            return '';
        }
        return str_replace( ' ', 'T', substr( (string) $value, 0, 16 ) );
    }

    private function sanitize_event_datetime( $value ) {
        $value = sanitize_text_field( $value );
        if ( '' === $value ) {
            return null;
        }
        $value = str_replace( 'T', ' ', $value );
        $date = DateTime::createFromFormat( 'Y-m-d H:i', $value );
        return $date ? $date->format( 'Y-m-d H:i:s' ) : null;
    }

    private function ensure_manage_token( $invitee ) {
        if ( ! empty( $invitee->manage_token ) ) {
            return (string) $invitee->manage_token;
        }
        global $wpdb;
        do {
            $token = wp_generate_password( 48, false, false );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current token ownership and email identity must be verified against plugin-owned guest records.
            $exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE manage_token = %s", $this->invitees_table, $token ) );
        } while ( $exists );
        // Do not overwrite a token created concurrently, or a token rotated after an email correction.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current token ownership and email identity must be verified against plugin-owned guest records.
        $saved = $wpdb->update( $this->invitees_table, array( 'manage_token' => $token, 'updated_at' => current_time( 'mysql' ) ), array( 'id' => (int) $invitee->id, 'email_normalized' => $invitee->email_normalized, 'manage_token' => $invitee->manage_token ), array( '%s', '%s' ), array( '%d', '%s', '%s' ) );
        if ( 1 !== $saved ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current token ownership and email identity must be verified against plugin-owned guest records.
            $current = $wpdb->get_row( $wpdb->prepare( "SELECT email_normalized, manage_token FROM %i WHERE id = %d", $this->invitees_table, (int) $invitee->id ) );
            if ( ! $current || $current->email_normalized !== $invitee->email_normalized || empty( $current->manage_token ) ) { return ''; }
            $token = (string) $current->manage_token;
        }
        $invitee->manage_token = $token;
        return $token;
    }

    private function manage_rsvp_url( $event, $invitee ) {
        if ( ! $invitee || empty( $invitee->id ) ) {
            return $this->event_page_url( $event );
        }
        return $this->event_page_url( $event );
    }

    private function ics_url( $event ) {
        return add_query_arg( array( 'action' => 'freedomofassembly_event_ics', 'event_id' => (int) $event->id ), admin_url( 'admin-post.php' ) );
    }

    private function default_legal_settings() {
        return array(
            'privacy_url'            => get_privacy_policy_url(),
            'privacy_link_text'      => 'Privacy Notice',
            'terms_url'              => '',
            'terms_link_text'        => 'Terms of Use',
            'group_website_url'      => home_url( '/' ),
            'group_website_link_text'=> 'website',
            'unsubscribe_enabled'     => 1,
            'unsubscribe_link_text'   => 'Unsubscribe from future the event organizer event invitations',
            'unsubscribe_heading'     => 'Unsubscribe from event invitations',
            'unsubscribe_intro'       => 'Enter the email address that received the invitation. This will stop future the event organizer event invitations and promotional event messages.',
            'unsubscribe_notification_to' => '',
            'email_disclaimer' => '',
        );
    }

    private function legal_settings() {
        $defaults = $this->default_legal_settings();
        $saved = get_option( self::OPTION_LEGAL_SETTINGS, array() );
        if ( ! is_array( $saved ) ) {
            $saved = array();
        }
        $settings = wp_parse_args( $saved, $defaults );
        foreach ( array( 'privacy_url', 'terms_url', 'group_website_url' ) as $key ) {
            $settings[ $key ] = esc_url_raw( $settings[ $key ] );
            if ( '' === $settings[ $key ] ) {
                $settings[ $key ] = $defaults[ $key ];
            }
        }
        foreach ( array( 'privacy_link_text', 'terms_link_text', 'group_website_link_text' ) as $key ) {
            $settings[ $key ] = sanitize_text_field( $settings[ $key ] );
            if ( '' === $settings[ $key ] ) {
                $settings[ $key ] = $defaults[ $key ];
            }
        }
        $settings['unsubscribe_enabled'] = empty( $settings['unsubscribe_enabled'] ) ? 0 : 1;
        foreach ( array( 'unsubscribe_link_text', 'unsubscribe_heading' ) as $key ) {
            $settings[ $key ] = sanitize_text_field( $settings[ $key ] );
            if ( '' === $settings[ $key ] ) { $settings[ $key ] = $defaults[ $key ]; }
        }
        $settings['unsubscribe_intro'] = sanitize_textarea_field( $settings['unsubscribe_intro'] );
        if ( '' === $settings['unsubscribe_intro'] ) { $settings['unsubscribe_intro'] = $defaults['unsubscribe_intro']; }
        $settings['unsubscribe_notification_to'] = sanitize_email( $settings['unsubscribe_notification_to'] );
        if ( ! is_email( $settings['unsubscribe_notification_to'] ) ) { $settings['unsubscribe_notification_to'] = $defaults['unsubscribe_notification_to']; }
        $settings['email_disclaimer'] = sanitize_textarea_field( $settings['email_disclaimer'] );
        if ( '' === $settings['email_disclaimer'] ) {
            $settings['email_disclaimer'] = $defaults['email_disclaimer'];
        }
        return $settings;
    }

    private function ensure_legal_settings_defaults() {
        $current = get_option( self::OPTION_LEGAL_SETTINGS, array() );
        $settings = $this->legal_settings();
        if ( ! is_array( $current ) || $settings !== wp_parse_args( $current, $this->default_legal_settings() ) ) {
            update_option( self::OPTION_LEGAL_SETTINGS, $settings, false );
        }
    }

    private function legal_link_html( $type, $email_style = false, $new_window = false ) {
        $settings = $this->legal_settings();
        $map = array(
            'privacy' => array( 'privacy_url', 'privacy_link_text' ),
            'terms'   => array( 'terms_url', 'terms_link_text' ),
            'website' => array( 'group_website_url', 'group_website_link_text' ),
        );
        if ( ! isset( $map[ $type ] ) ) {
            return '';
        }
        $url = $settings[ $map[ $type ][0] ];
        $text = $settings[ $map[ $type ][1] ];
        if ( ! $url ) { return esc_html( $text ); }
        $style = $email_style ? ' style="color:inherit;text-decoration:underline"' : '';
        $target = $new_window ? ' target="_blank" rel="noopener"' : '';
        return '<a href="' . esc_url( $url ) . '"' . $style . $target . '>' . esc_html( $text ) . '</a>';
    }

    private function replace_global_legal_tokens_html( $content, $email_style = false ) {
        $safe = esc_html( (string) $content );
        return strtr( $safe, array(
            '{privacy_notice}' => $this->legal_link_html( 'privacy', $email_style ),
            '{privacy_link}'   => $this->legal_link_html( 'privacy', $email_style ),
            '{terms_of_use}'   => $this->legal_link_html( 'terms', $email_style ),
            '{terms_link}'     => $this->legal_link_html( 'terms', $email_style ),
            '{group_website}'  => esc_html( $this->legal_settings()['group_website_link_text'] ),
            '{website_link}'   => esc_html( $this->legal_settings()['group_website_url'] ),
        ) );
    }

    private function global_email_disclaimer_html() {
        $settings = $this->legal_settings();
        $html = nl2br( $this->replace_global_legal_tokens_html( $settings['email_disclaimer'], true ) );
        return wp_kses_post( $this->brand_no_wrap_html( $html, true ) );
    }

    private function privacy_acknowledgment_html( $event ) {
        if ( isset( $event->privacy_acknowledgment_enabled ) && ! (int) $event->privacy_acknowledgment_enabled ) {
            return '';
        }
        $text = trim( (string) ( $event->privacy_acknowledgment_text ?? '' ) );
        if ( '' === $text ) {
            $text = 'By submitting this form, you acknowledge that the event organizer will use the information provided to administer this event in accordance with our Privacy Notice.';
        }
        $settings = $this->legal_settings();
        $safe = esc_html( $text );
        $link = $this->legal_link_html( 'privacy', false, true );
        if ( false !== strpos( $safe, '{privacy_notice}' ) || false !== strpos( $safe, '{privacy_link}' ) ) {
            $safe = strtr( $safe, array( '{privacy_notice}' => $link, '{privacy_link}' => $link ) );
        } elseif ( false !== stripos( $safe, 'Privacy Notice' ) ) {
            $safe = preg_replace( '/Privacy Notice/i', $link, $safe, 1 );
        } elseif ( false !== stripos( $safe, $settings['privacy_link_text'] ) ) {
            $safe = preg_replace( '/' . preg_quote( $settings['privacy_link_text'], '/' ) . '/i', $link, $safe, 1 );
        }
        return wp_kses_post( $this->brand_no_wrap_html( $safe ) );
    }

    private function unsubscribe_reason_options() {
        return array(
            'never_requested' => 'Never requested these messages',
            'too_many'        => 'Too many messages',
            'not_relevant'    => 'Events are not relevant to me',
            'wrong_contact'   => 'No longer the appropriate contact',
            'other'           => 'Other',
            'prefer_not'      => 'Prefer not to say',
        );
    }

    private function ensure_unsubscribe_page() {
        // Prefer the currently published page using the canonical /unsubscribe/
        // slug. This is important when an administrator replaces the original
        // plugin-created page with a branded Divi page: the stored page ID may
        // otherwise continue pointing to the retired page.
        $canonical = get_page_by_path( 'freedomofassembly-unsubscribe', OBJECT, 'page' );
        if ( $canonical && 'publish' === get_post_status( $canonical ) ) {
            update_option( self::OPTION_UNSUBSCRIBE_PAGE, (int) $canonical->ID, false );
            return (int) $canonical->ID;
        }

        $page_id = absint( get_option( self::OPTION_UNSUBSCRIBE_PAGE, 0 ) );
        $page    = $page_id ? get_post( $page_id ) : null;
        if ( $page && 'publish' === get_post_status( $page ) ) {
            return (int) $page_id;
        }

        $page_id = wp_insert_post( array(
            'post_title'   => 'Unsubscribe',
            'post_name'    => 'freedomofassembly-unsubscribe',
            'post_type'    => 'page',
            'post_status'  => 'publish',
            'post_content' => '[freedomofassembly_event_unsubscribe]',
        ), true );
        if ( is_wp_error( $page_id ) ) {
            return 0;
        }

        update_option( self::OPTION_UNSUBSCRIBE_PAGE, (int) $page_id, false );
        return (int) $page_id;
    }

    private function unsubscribe_page_url( $invitee = null ) {
        $page_id = absint( get_option( self::OPTION_UNSUBSCRIBE_PAGE, 0 ) );
        if ( ! $page_id || ! get_post( $page_id ) ) { $page_id = $this->ensure_unsubscribe_page(); }
        $url = $page_id ? get_permalink( $page_id ) : home_url( '/freedomofassembly-unsubscribe/' );
        if ( $invitee && ! empty( $invitee->id ) ) {
            $token = $this->ensure_unsubscribe_token( $invitee );
            if ( $token ) { $url = add_query_arg( 'freedomofassembly_unsubscribe', rawurlencode( $token ), $url ); }
        }
        return $url;
    }

    private function one_click_unsubscribe_url( $invitee ) {
        if ( ! $invitee || empty( $invitee->id ) ) { return ''; }
        $token = $this->ensure_unsubscribe_token( $invitee );
        if ( ! $token ) { return ''; }
        return add_query_arg( array( 'action' => 'freedomofassembly_one_click_unsubscribe', 'token' => rawurlencode( $token ) ), admin_url( 'admin-post.php' ) );
    }

    private function ensure_unsubscribe_token( $invitee ) {
        if ( ! empty( $invitee->unsubscribe_token ) ) { return (string) $invitee->unsubscribe_token; }
        global $wpdb;
        do {
            $token = wp_generate_password( 48, false, false );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current token ownership and email identity must be verified against plugin-owned guest records.
            $exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE unsubscribe_token = %s", $this->invitees_table, $token ) );
        } while ( $exists );
        // Do not overwrite a token created concurrently, or a token rotated after an email correction.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current token ownership and email identity must be verified against plugin-owned guest records.
        $saved = $wpdb->update( $this->invitees_table, array( 'unsubscribe_token' => $token, 'updated_at' => current_time( 'mysql' ) ), array( 'id' => (int) $invitee->id, 'email_normalized' => $invitee->email_normalized, 'unsubscribe_token' => $invitee->unsubscribe_token ), array( '%s', '%s' ), array( '%d', '%s', '%s' ) );
        if ( 1 !== $saved ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current token ownership and email identity must be verified against plugin-owned guest records.
            $current = $wpdb->get_row( $wpdb->prepare( "SELECT email_normalized, unsubscribe_token FROM %i WHERE id = %d", $this->invitees_table, (int) $invitee->id ) );
            if ( ! $current || $current->email_normalized !== $invitee->email_normalized || empty( $current->unsubscribe_token ) ) { return ''; }
            $token = (string) $current->unsubscribe_token;
        }
        $invitee->unsubscribe_token = $token;
        return $token;
    }

    private function suppression_record( $email ) {
        global $wpdb;
        $normalized = $this->normalize_email( $email );
        if ( ! $normalized ) { return null; }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Consent and suppression decisions must reflect current records, including immediately after updates.
        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE email_normalized = %s AND active = 1", $this->suppressions_table, $normalized ) );
    }

    private function is_globally_suppressed( $email ) {
        return (bool) $this->suppression_record( $email );
    }

    private function record_suppression( $email, $args = array() ) {
        global $wpdb;
        $email = sanitize_email( $email );
        $normalized = $this->normalize_email( $email );
        if ( ! is_email( $email ) || ! $normalized ) { return new WP_Error( 'invalid_email', 'Enter a valid email address.' ); }
        $defaults = array( 'source_event_id'=>0, 'source_invitee_id'=>0, 'method'=>'recipient_link', 'reason_code'=>'', 'reason_text'=>'' );
        $args = wp_parse_args( $args, $defaults );
        $reason_options = $this->unsubscribe_reason_options();
        $reason_code = sanitize_key( $args['reason_code'] );
        if ( $reason_code && ! isset( $reason_options[ $reason_code ] ) ) { $reason_code = 'other'; }
        $now = current_time( 'mysql' );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Consent and suppression decisions must reflect current records, including immediately after updates.
        $existing = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE email_normalized = %s", $this->suppressions_table, $normalized ) );
        $data = array(
            'email'             => $email,
            'email_normalized'  => $normalized,
            'source_event_id'   => absint( $args['source_event_id'] ),
            'source_invitee_id' => absint( $args['source_invitee_id'] ),
            'method'            => sanitize_key( $args['method'] ) ?: 'recipient_link',
            'reason_code'       => $reason_code,
            'reason_text'       => sanitize_textarea_field( $args['reason_text'] ),
            'active'            => 1,
            'unsubscribed_at'   => $now,
            'restored_at'       => null,
            'restored_by'       => 0,
            'restore_note'      => null,
            'updated_at'        => $now,
        );
        if ( $existing ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Consent and suppression decisions must reflect current records, including immediately after updates.
            $ok = $wpdb->update( $this->suppressions_table, $data, array( 'id' => (int) $existing->id ) );
        } else {
            $data['created_at'] = $now;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Consent and suppression decisions must reflect current records, including immediately after updates.
            $ok = $wpdb->insert( $this->suppressions_table, $data );
        }
        if ( false === $ok ) { return new WP_Error( 'suppression_failed', 'The unsubscribe request could not be saved.' ); }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Consent and suppression decisions must reflect current records, including immediately after updates.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET invitation_queued = 0, invitation_last_error = %s, updated_at = %s WHERE email_normalized = %s AND invitation_sent = 0", $this->invitees_table, 'Globally unsubscribed', $now, $normalized ) );
        return $this->suppression_record( $email );
    }

    private function notify_unsubscribe_admin( $record ) {
        if ( ! $record ) { return false; }
        $settings = $this->legal_settings();
        $to = sanitize_email( $settings['unsubscribe_notification_to'] );
        if ( ! is_email( $to ) ) { return false; }
        $reasons = $this->unsubscribe_reason_options();
        $reason = isset( $reasons[ $record->reason_code ] ) ? $reasons[ $record->reason_code ] : ( $record->reason_code ?: 'Not provided' );
        $event = ! empty( $record->source_event_id ) ? $this->get_event( (int) $record->source_event_id ) : null;
        $html = '<p><strong>Email:</strong> ' . esc_html( $record->email ) . '</p>'
            . '<p><strong>Event:</strong> ' . esc_html( $event ? $event->title : 'Not identified' ) . '</p>'
            . '<p><strong>Method:</strong> ' . esc_html( str_replace( '_', ' ', $record->method ) ) . '</p>'
            . '<p><strong>Reason:</strong> ' . esc_html( $reason ) . '</p>';
        if ( ! empty( $record->reason_text ) ) { $html .= '<p><strong>Comments:</strong> ' . nl2br( esc_html( $record->reason_text ) ) . '</p>'; }
        return $this->alpha_mail( $to, '[Freedom of Assembly] Global unsubscribe: ' . $record->email, $html, array( 'Content-Type: text/html; charset=UTF-8' ) );
    }

    private function preference_return_url() {
        return home_url( '/' );
    }

    private function masked_email( $email ) {
        $email = sanitize_email( $email );
        if ( ! is_email( $email ) || false === strpos( $email, '@' ) ) { return ''; }
        list( $local, $domain ) = explode( '@', $email, 2 );
        $visible = substr( $local, 0, 1 );
        $mask_count = max( 3, min( 8, strlen( $local ) - 1 ) );
        return $visible . str_repeat( '•', $mask_count ) . '@' . $domain;
    }

    private function redirect_success_html() {
        $url = $this->preference_return_url();
        return '<p><a class="freedomofassembly-preference-return" href="' . esc_url( $url ) . '">Return to Freedom of Assembly</a></p>'
            . '<p class="freedomofassembly-preference-redirect-note">You will be redirected automatically in 5 seconds.</p>'
            . '<script>(function(){window.setTimeout(function(){window.location.href=' . wp_json_encode( $url ) . ';},5000);}());</script>';
    }

    private function unsubscribe_success_message( $email = '' ) {
        $address = $this->masked_email( $email );
        $detail = $address
            ? '<p>You will no longer receive future the event organizer event invitations or promotional event messages at <strong>' . esc_html( $address ) . '</strong>.</p>'
            : '<p>You will no longer receive future the event organizer event invitations or promotional event messages.</p>';
        return '<div class="freedomofassembly-unsubscribe-success"><h2>Your preferences have been updated</h2>' . $detail
            . '<p>You may still receive confirmations or essential updates for an event for which you have already registered.</p>'
            . $this->redirect_success_html() . '</div>';
    }

    private function subscribe_page_url() {
        $page = get_page_by_path( 'subscribe', OBJECT, 'page' );
        return $page ? get_permalink( $page ) : home_url( '/subscribe/' );
    }

    private function restore_recipient_subscription( $email ) {
        global $wpdb;
        $email = sanitize_email( $email );
        $normalized = $this->normalize_email( $email );
        if ( ! is_email( $email ) || ! $normalized ) { return new WP_Error( 'invalid_email', 'Enter a valid email address.' ); }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Consent and suppression decisions must reflect current records, including immediately after updates.
        $record = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE email_normalized = %s", $this->suppressions_table, $normalized ) );
        if ( ! $record || empty( $record->active ) ) { return array( 'status' => 'already_subscribed', 'email' => $email ); }
        $now = current_time( 'mysql' );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Consent and suppression decisions must reflect current records, including immediately after updates.
        $ok = $wpdb->update(
            $this->suppressions_table,
            array( 'active'=>0, 'restored_at'=>$now, 'restored_by'=>0, 'restore_note'=>'Recipient verified resubscription', 'updated_at'=>$now ),
            array( 'id'=>(int)$record->id ),
            array( '%d','%s','%d','%s','%s' ),
            array( '%d' )
        );
        if ( false === $ok ) { return new WP_Error( 'restore_failed', 'Your subscription preference could not be updated. Please try again.' ); }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Consent and suppression decisions must reflect current records, including immediately after updates.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET invitation_last_error = NULL, updated_at = %s WHERE email_normalized = %s AND invitation_last_error = %s", $this->invitees_table, $now, $normalized, 'Globally unsubscribed' ) );
        return array( 'status'=>'subscribed', 'email'=>$email );
    }

    private function subscription_success_message( $email ) {
        $address = $this->masked_email( $email );
        return '<div class="freedomofassembly-unsubscribe-success"><h2>Your preferences have been updated</h2>'
            . '<p>You are now subscribed to receive future the event organizer event invitations and related event messages' . ( $address ? ' at <strong>' . esc_html( $address ) . '</strong>' : '' ) . '.</p>'
            . '<p>You can unsubscribe again at any time using the link included in our event emails.</p>'
            . $this->redirect_success_html() . '</div>';
    }

    public function subscribe_shortcode() {
        $message = '';
        $show_form = true;
        $verify_token = isset( $_GET['freedomofassembly_subscribe_verify'] ) ? sanitize_text_field( wp_unslash( $_GET['freedomofassembly_subscribe_verify'] ) ) : '';

        if ( $verify_token ) {
            nocache_headers();
            $key = 'gatherflow_subscribe_verify_' . hash( 'sha256', $verify_token );
            $data = get_transient( $key );
            if ( is_array( $data ) && ! empty( $data['email'] ) ) {
                delete_transient( $key );
                $result = $this->restore_recipient_subscription( $data['email'] );
                if ( is_wp_error( $result ) ) {
                    $message = '<div class="freedomofassembly-unsubscribe-error"><h2>We could not update your preferences</h2><p>' . esc_html( $result->get_error_message() ) . '</p></div>';
                } elseif ( 'already_subscribed' === ( $result['status'] ?? '' ) ) {
                    $message = '<div class="freedomofassembly-unsubscribe-success"><h2>Your email preferences are already up to date</h2><p>This email address is already subscribed to future the event organizer event invitations.</p>' . $this->redirect_success_html() . '</div>';
                } else {
                    $message = $this->subscription_success_message( $result['email'] );
                }
            } else {
                $message = '<div class="freedomofassembly-unsubscribe-error"><h2>This confirmation link has expired</h2><p>For your security, subscription confirmation links are available for 24 hours. Please submit your request again.</p></div>';
            }
            $show_form = false;
        } elseif ( 'POST' === strtoupper( isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : 'GET' ) && ! empty( $_POST['freedomofassembly_subscribe_form_submit'] ) ) {
            nocache_headers();
            $nonce = sanitize_text_field( wp_unslash( $_POST['freedomofassembly_subscribe_nonce'] ?? '' ) );
            $email = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
            if ( ! wp_verify_nonce( $nonce, 'freedomofassembly_process_subscribe' ) ) {
                $message = '<div class="freedomofassembly-unsubscribe-error"><p>The form expired. Please refresh the page and try again.</p></div>';
            } elseif ( ! is_email( $email ) ) {
                $message = '<div class="freedomofassembly-unsubscribe-error"><p>Enter a valid email address.</p></div>';
            } elseif ( ! $this->is_globally_suppressed( $email ) ) {
                $message = '<div class="freedomofassembly-unsubscribe-success"><h2>Your email preferences are already up to date</h2><p>This email address is already subscribed to future the event organizer event invitations.</p>' . $this->redirect_success_html() . '</div>';
                $show_form = false;
            } else {
                $token = wp_generate_password( 48, false, false );
                set_transient( 'gatherflow_subscribe_verify_' . hash( 'sha256', $token ), array( 'email'=>$email ), DAY_IN_SECONDS );
                $verify_url = add_query_arg( 'freedomofassembly_subscribe_verify', rawurlencode( $token ), $this->subscribe_page_url() );
                $html = '<p>Hello,</p>'
                    . '<p>We received a request to resubscribe this email address to future the event organizer event invitations and related event messages.</p>'
                    . '<p>To confirm, please select the button below:</p>'
                    . '<p><a href="' . esc_url( $verify_url ) . '" style="display:inline-block;background:#00aacc;color:#ffffff;text-decoration:none;padding:12px 20px;font-weight:700">Confirm subscription</a></p>'
                    . '<p>This link will expire after 24 hours.</p>'
                    . '<p>If you did not request this change, no action is required and your email address will remain unsubscribed.</p>'
                    . '<p>the event organizer</p>'
                    . '<div style="border-top:1px solid #d9e1e5;margin-top:26px;padding-top:16px;font-size:11px;line-height:1.5;color:#576672">' . $this->global_email_disclaimer_html() . '</div>';
                $sent = $this->alpha_mail( $email, 'Confirm your Freedom of Assembly subscription', $html, $this->mail_headers() );
                if ( ! $sent ) {
                    delete_transient( 'gatherflow_subscribe_verify_' . hash( 'sha256', $token ) );
                    $message = '<div class="freedomofassembly-unsubscribe-error"><p>The verification email could not be sent. Please try again later or contact the event organizer.</p></div>';
                } else {
                    $message = '<div class="freedomofassembly-unsubscribe-success"><h2>Check your email</h2><p>We sent a verification link to confirm your subscription request. The link will expire after 24 hours.</p></div>';
                    $show_form = false;
                }
            }
        }

        if ( ! $show_form ) { return '<div class="freedomofassembly-unsubscribe-page">' . $message . '</div>'; }
        ob_start(); ?>
        <div class="freedomofassembly-unsubscribe-page" style="max-width:700px;margin:50px auto;padding:36px;background:#fff;box-shadow:0 8px 30px rgba(6,28,43,.12);font-family:Arial,sans-serif;color:#263746">
            <?php echo wp_kses_post( $message ); ?>
            <h1 style="color:#061c2b;margin-top:0">Resubscribe to event invitations</h1>
            <p>Enter your email address to request resubscription to future the event organizer event invitations and related event messages.</p>
            <form method="post" action="">
                <input type="hidden" name="freedomofassembly_subscribe_form_submit" value="1">
                <?php wp_nonce_field( 'freedomofassembly_process_subscribe', 'freedomofassembly_subscribe_nonce' ); ?>
                <p><label><strong>Email address</strong><br><input type="email" name="email" required autocomplete="email" style="width:100%;max-width:520px;padding:11px;margin-top:6px"></label></p>
                <p><button type="submit" style="background:#00aacc;color:#fff;border:0;padding:12px 20px;font-weight:700;cursor:pointer">Send confirmation email</button></p>
            </form>
        </div>
        <?php return ob_get_clean();
    }

    private function process_unsubscribe_form_submission( $email, $token, $reason_code, $reason_text ) {
        $email = sanitize_email( $email );
        $token = sanitize_text_field( $token );
        $reason_code = sanitize_key( $reason_code );
        $reason_text = sanitize_textarea_field( $reason_text );

        if ( ! is_email( $email ) ) {
            return new WP_Error( 'invalid_email', 'Enter a valid email address.' );
        }

        if ( $token ) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current token ownership and email identity must be verified against plugin-owned guest records.
            $invitee = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE unsubscribe_token = %s", $this->invitees_table, $token ) );
            if ( ! $invitee || $this->normalize_email( $invitee->email ) !== $this->normalize_email( $email ) ) {
                return new WP_Error( 'email_mismatch', 'The email address did not match the invitation. Please try again.' );
            }
            $record = $this->record_suppression( $email, array(
                'source_event_id'   => (int) $invitee->event_id,
                'source_invitee_id' => (int) $invitee->id,
                'method'            => 'recipient_link',
                'reason_code'       => $reason_code,
                'reason_text'       => $reason_text,
            ) );
            if ( is_wp_error( $record ) ) {
                return $record;
            }
            $this->notify_unsubscribe_admin( $record );
            return array( 'status' => 'unsubscribed', 'email' => $email );
        }

        $verify_token = wp_generate_password( 48, false, false );
        set_transient(
            'gatherflow_unsubscribe_verify_' . hash( 'sha256', $verify_token ),
            array( 'email' => $email, 'reason_code' => $reason_code, 'reason_text' => $reason_text ),
            DAY_IN_SECONDS
        );
        $verify_url = add_query_arg( 'freedomofassembly_verify', rawurlencode( $verify_token ), $this->unsubscribe_page_url() );
        $verification_html = '<p>Confirm that you no longer wish to receive future the event organizer event invitations by clicking the link below.</p>'
            . '<p><a href="' . esc_url( $verify_url ) . '">Confirm unsubscribe</a></p>'
            . '<div style="border-top:1px solid #d9e1e5;margin-top:26px;padding-top:16px;font-size:11px;line-height:1.5;color:#576672">' . $this->global_email_disclaimer_html() . '</div>';
        $sent = $this->alpha_mail( $email, 'Confirm your Freedom of Assembly unsubscribe request', $verification_html, $this->mail_headers() );
        if ( ! $sent ) {
            delete_transient( 'gatherflow_unsubscribe_verify_' . hash( 'sha256', $verify_token ) );
            return new WP_Error( 'verification_failed', 'The verification email could not be sent. Please use the unsubscribe link in your invitation or contact the event organizer.' );
        }
        return array( 'status' => 'verification_sent' );
    }

    public function unsubscribe_shortcode() {
        $settings = $this->legal_settings();
        $token = isset( $_GET['freedomofassembly_unsubscribe'] ) ? sanitize_text_field( wp_unslash( $_GET['freedomofassembly_unsubscribe'] ) ) : '';
        $verified_invitee = null;
        if ( $token ) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current token ownership and email identity must be verified against plugin-owned guest records.
            $verified_invitee = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE unsubscribe_token = %s", $this->invitees_table, $token ) );
        }

        $message = '';
        $show_form = true;

        // Generic requests are verified through a link emailed to the entered
        // address. Process that verification directly on the public page so
        // the workflow does not depend on a host's admin-post routing.
        $verify_token = isset( $_GET['freedomofassembly_verify'] ) ? sanitize_text_field( wp_unslash( $_GET['freedomofassembly_verify'] ) ) : '';
        if ( $verify_token ) {
            nocache_headers();
            $key = 'gatherflow_unsubscribe_verify_' . hash( 'sha256', $verify_token );
            $data = get_transient( $key );
            if ( is_array( $data ) && is_email( $data['email'] ?? '' ) ) {
                delete_transient( $key );
                $record = $this->record_suppression( $data['email'], array(
                    'method'      => 'email_verification',
                    'reason_code' => $data['reason_code'] ?? '',
                    'reason_text' => $data['reason_text'] ?? '',
                ) );
                if ( is_wp_error( $record ) ) {
                    $message = '<div class="freedomofassembly-unsubscribe-error"><p>' . esc_html( $record->get_error_message() ) . '</p></div>';
                } else {
                    $this->notify_unsubscribe_admin( $record );
                    $message = $this->unsubscribe_success_message( $data['email'] );
                    $show_form = false;
                }
            } else {
                $message = '<div class="freedomofassembly-unsubscribe-error"><p>The unsubscribe link is invalid or has expired.</p></div>';
            }
        }

        // Submit the visible form to the page itself rather than admin-post.php.
        // This avoids 404 responses caused by host, security, or copied-site
        // routing rules while retaining the existing admin-post handlers for
        // previously cached versions of the page.
        if ( $show_form && 'POST' === strtoupper( isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : 'GET' ) && ! empty( $_POST['freedomofassembly_unsubscribe_form_submit'] ) ) {
            nocache_headers();
            $nonce = sanitize_text_field( wp_unslash( $_POST['freedomofassembly_unsubscribe_nonce'] ?? '' ) );
            if ( ! wp_verify_nonce( $nonce, 'freedomofassembly_process_unsubscribe' ) ) {
                $message = '<div class="freedomofassembly-unsubscribe-error"><p>The form expired. Please refresh the page and try again.</p></div>';
            } else {
                $token = sanitize_text_field( wp_unslash( $_POST['unsubscribe_token'] ?? $token ) );
                $result = $this->process_unsubscribe_form_submission(
                    sanitize_email( isset($_POST['email']) && is_string($_POST['email']) ? wp_unslash($_POST['email']) : '' ),
                    $token,
                    sanitize_key( isset($_POST['reason_code']) && is_string($_POST['reason_code']) ? wp_unslash($_POST['reason_code']) : '' ),
                    sanitize_textarea_field( isset($_POST['reason_text']) && is_string($_POST['reason_text']) ? wp_unslash($_POST['reason_text']) : '' )
                );
                if ( is_wp_error( $result ) ) {
                    $message = '<div class="freedomofassembly-unsubscribe-error"><p>' . esc_html( $result->get_error_message() ) . '</p></div>';
                } elseif ( 'unsubscribed' === ( $result['status'] ?? '' ) ) {
                    $message = $this->unsubscribe_success_message( $result['email'] ?? '' );
                    $show_form = false;
                } else {
                    $message = '<div class="freedomofassembly-unsubscribe-success"><h2>Check your email.</h2><p>We sent a verification link to confirm the unsubscribe request.</p></div>';
                    $show_form = false;
                }
            }
        } elseif ( ! $verify_token ) {
            if ( ! empty( $_GET['freedomofassembly_unsubscribed'] ) ) {
                $message = $this->unsubscribe_success_message();
                $show_form = false;
            } elseif ( ! empty( $_GET['freedomofassembly_verification_sent'] ) ) {
                $message = '<div class="freedomofassembly-unsubscribe-success"><h2>Check your email.</h2><p>We sent a verification link to confirm the unsubscribe request.</p></div>';
                $show_form = false;
            } elseif ( ! empty( $_GET['freedomofassembly_unsubscribe_error'] ) ) {
                $message = '<div class="freedomofassembly-unsubscribe-error"><p>' . esc_html( sanitize_text_field( wp_unslash( $_GET['freedomofassembly_unsubscribe_error'] ) ) ) . '</p></div>';
            }
        }

        if ( ! $show_form ) {
            return '<div class="freedomofassembly-unsubscribe-page">' . $message . '</div>';
        }

        $reasons = $this->unsubscribe_reason_options();
        ob_start();
        ?>
        <div class="freedomofassembly-unsubscribe-page" style="max-width:700px;margin:50px auto;padding:36px;background:#fff;box-shadow:0 8px 30px rgba(6,28,43,.12);font-family:Arial,sans-serif;color:#263746">
            <?php echo wp_kses_post( $message ); ?>
            <h1 style="color:#061c2b;margin-top:0"><?php echo esc_html( $settings['unsubscribe_heading'] ); ?></h1>
            <p><?php echo esc_html( $settings['unsubscribe_intro'] ); ?></p>
            <form method="post" action="">
                <input type="hidden" name="freedomofassembly_unsubscribe_form_submit" value="1">
                <input type="hidden" name="unsubscribe_token" value="<?php echo esc_attr( $token ); ?>">
                <?php wp_nonce_field( 'freedomofassembly_process_unsubscribe', 'freedomofassembly_unsubscribe_nonce' ); ?>
                <p><label><strong>Email address</strong><br><input type="email" name="email" required autocomplete="email" value="" style="width:100%;max-width:520px;padding:11px;margin-top:6px"></label></p>
                <?php if ( $verified_invitee ) : ?><p class="description">For security, enter the email address to which the invitation was sent.</p><?php endif; ?>
                <fieldset style="border:0;padding:0;margin:24px 0"><legend><strong>Why are you unsubscribing? <span style="font-weight:400">(optional)</span></strong></legend>
                    <?php foreach ( $reasons as $value => $label ) : ?><label style="display:block;margin:9px 0"><input type="radio" name="reason_code" value="<?php echo esc_attr( $value ); ?>"> <?php echo esc_html( $label ); ?></label><?php endforeach; ?>
                </fieldset>
                <p><label>Additional comments <span style="font-weight:400">(optional)</span><br><textarea name="reason_text" rows="4" style="width:100%;max-width:520px;padding:10px;margin-top:6px"></textarea></label></p>
                <p><button type="submit" style="background:#00aacc;color:#fff;border:0;padding:12px 20px;font-weight:700;cursor:pointer">Confirm unsubscribe</button></p>
            </form>
        </div>
        <?php
        return ob_get_clean();
    }

    public function handle_process_unsubscribe() {
        check_admin_referer( 'freedomofassembly_process_unsubscribe', 'freedomofassembly_unsubscribe_nonce' );
        $email = sanitize_email( wp_unslash( $_POST['email'] ?? '' ) );
        $token = sanitize_text_field( wp_unslash( $_POST['unsubscribe_token'] ?? '' ) );
        $reason_code = sanitize_key( wp_unslash( $_POST['reason_code'] ?? '' ) );
        $reason_text = sanitize_textarea_field( wp_unslash( $_POST['reason_text'] ?? '' ) );
        $return = $this->unsubscribe_page_url();
        if ( ! is_email( $email ) ) {
            wp_safe_redirect( add_query_arg( 'freedomofassembly_unsubscribe_error', rawurlencode( 'Enter a valid email address.' ), $return ) ); exit;
        }
        if ( $token ) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current token ownership and email identity must be verified against plugin-owned guest records.
            $invitee = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE unsubscribe_token = %s", $this->invitees_table, $token ) );
            if ( ! $invitee || $this->normalize_email( $invitee->email ) !== $this->normalize_email( $email ) ) {
                wp_safe_redirect( add_query_arg( 'freedomofassembly_unsubscribe_error', rawurlencode( 'The email address did not match the invitation. Please try again.' ), add_query_arg( 'freedomofassembly_unsubscribe', rawurlencode( $token ), $return ) ) ); exit;
            }
            $record = $this->record_suppression( $email, array( 'source_event_id'=>(int)$invitee->event_id, 'source_invitee_id'=>(int)$invitee->id, 'method'=>'recipient_link', 'reason_code'=>$reason_code, 'reason_text'=>$reason_text ) );
            if ( is_wp_error( $record ) ) { wp_safe_redirect( add_query_arg( 'freedomofassembly_unsubscribe_error', rawurlencode( $record->get_error_message() ), $return ) ); exit; }
            $this->notify_unsubscribe_admin( $record );
            wp_safe_redirect( add_query_arg( 'freedomofassembly_unsubscribed', 1, $return ) ); exit;
        }
        $verify_token = wp_generate_password( 48, false, false );
        set_transient( 'gatherflow_unsubscribe_verify_' . hash( 'sha256', $verify_token ), array( 'email'=>$email, 'reason_code'=>$reason_code, 'reason_text'=>$reason_text ), DAY_IN_SECONDS );
        $verify_url = add_query_arg( 'freedomofassembly_verify', rawurlencode( $verify_token ), $this->unsubscribe_page_url() );
        $verification_html = '<p>Confirm that you no longer wish to receive future the event organizer event invitations by clicking the link below.</p>'
            . '<p><a href="' . esc_url( $verify_url ) . '">Confirm unsubscribe</a></p>'
            . '<div style="border-top:1px solid #d9e1e5;margin-top:26px;padding-top:16px;font-size:11px;line-height:1.5;color:#576672">' . $this->global_email_disclaimer_html() . '</div>';
        $sent = $this->alpha_mail( $email, 'Confirm your Freedom of Assembly unsubscribe request', $verification_html, $this->mail_headers() );
        if ( ! $sent ) { wp_safe_redirect( add_query_arg( 'freedomofassembly_unsubscribe_error', rawurlencode( 'The verification email could not be sent. Please use the unsubscribe link in your invitation or contact the event organizer.' ), $return ) ); exit; }
        wp_safe_redirect( add_query_arg( 'freedomofassembly_verification_sent', 1, $return ) ); exit;
    }

    // Email-link authorization uses an existing token, not the recipient's WordPress login.
    private function foa_unsubscribe_link_parameter( $name ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read bearer proof; validity checked in the unsubscribe handler.
        if (array_key_exists($name,$_GET) && !is_string($_GET[$name])) return null;
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read bearer proof; validity checked in the unsubscribe handler.
        if (array_key_exists($name,$_POST) && !is_string($_POST[$name])) return null;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read bearer proof; validity checked in the unsubscribe handler.
        $get = isset($_GET[$name]) ? sanitize_text_field(wp_unslash($_GET[$name])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read bearer proof; validity checked in the unsubscribe handler.
        $post = isset($_POST[$name]) ? sanitize_text_field(wp_unslash($_POST[$name])) : '';
        if ($get !== '' && $post !== '' && !hash_equals($get,$post)) return null;
        return $post !== '' ? $post : $get;
    }

    public function handle_one_click_unsubscribe() {
        $token = $this->foa_unsubscribe_link_parameter('token');
        $verify = $this->foa_unsubscribe_link_parameter('verify');
        $return = $this->unsubscribe_page_url();
        $record = null;
        if ( null === $token || null === $verify || ($token && $verify) ) { $token = $verify = ''; }
        if ( $verify ) {
            $key = 'gatherflow_unsubscribe_verify_' . hash( 'sha256', $verify );
            $data = get_transient( $key );
            if ( is_array( $data ) && is_email( $data['email'] ?? '' ) ) {
                delete_transient( $key );
                $record = $this->record_suppression( $data['email'], array( 'method'=>'email_verification', 'reason_code'=>$data['reason_code'] ?? '', 'reason_text'=>$data['reason_text'] ?? '' ) );
            }
        } elseif ( $token ) {
            // RFC 8058 one-click unsubscribe is actioned only on POST. A GET
            // may be generated by a security scanner, so route it to the
            // human confirmation page instead of suppressing immediately.
            if ( 'POST' !== strtoupper( isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : 'GET' ) ) {
                wp_safe_redirect( add_query_arg( 'freedomofassembly_unsubscribe', rawurlencode( $token ), $return ) );
                exit;
            }
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Current token ownership and email identity must be verified against plugin-owned guest records.
            $invitee = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE unsubscribe_token = %s", $this->invitees_table, $token ) );
            if ( $invitee ) { $record = $this->record_suppression( $invitee->email, array( 'source_event_id'=>(int)$invitee->event_id, 'source_invitee_id'=>(int)$invitee->id, 'method'=>'one_click_invitation' ) ); }
        }
        if ( $record && ! is_wp_error( $record ) ) {
            $this->notify_unsubscribe_admin( $record );
            if ( 'POST' === strtoupper( isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : 'GET' ) && $token && ! $verify ) { status_header( 200 ); header( 'Content-Type: text/plain; charset=UTF-8' ); echo 'Unsubscribed'; exit; }
            wp_safe_redirect( add_query_arg( 'freedomofassembly_unsubscribed', 1, $return ) ); exit;
        }
        if ( 'POST' === strtoupper( isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : 'GET' ) ) { status_header( 400 ); header( 'Content-Type: text/plain; charset=UTF-8' ); echo 'Unable to process unsubscribe'; exit; }
        wp_safe_redirect( add_query_arg( 'freedomofassembly_unsubscribe_error', rawurlencode( 'The unsubscribe link is invalid or has expired.' ), $return ) ); exit;
    }

    private function event_preview_transient_key( $token ) {
        return 'freedomofassembly_event_preview_' . sanitize_key( $token );
    }

    private function preview_event_from_request( $event ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only preview selection; preview proof and ownership checked separately.
        $token = isset( $_GET['freedomofassembly_event_preview_token'] ) ? sanitize_key( wp_unslash( $_GET['freedomofassembly_event_preview_token'] ) ) : '';
        if ( ! $token || ! is_user_logged_in() || ! current_user_can( self::CAPABILITY ) || !$this->user_can_access_event(wp_get_current_user(),$event->id) ) {
            return array( $event, false, 'lookup' );
        }
        $snapshot = get_transient( $this->event_preview_transient_key( $token ) );
        if ( ! is_array( $snapshot ) || (int) ( $snapshot['user_id'] ?? 0 ) !== get_current_user_id() || (int) ( $snapshot['event_id'] ?? 0 ) !== (int) $event->id ) {
            return array( $event, false, 'lookup' );
        }
        $preview_event = clone $event;
        foreach ( (array) ( $snapshot['event'] ?? array() ) as $key => $value ) {
            if ( property_exists( $preview_event, $key ) || array_key_exists( $key, (array) $preview_event ) ) {
                $preview_event->{$key} = $value;
            }
        }
        $state = sanitize_key( $snapshot['state'] ?? 'lookup' );
        if ( ! in_array( $state, array( 'lookup', 'form', 'confirmation', 'decline', 'not_open', 'closed' ), true ) ) {
            $state = 'lookup';
        }
        return array( $preview_event, true, $state );
    }

    private function sanitize_event_preview_payload( $event, $source ) {
        if(isset($source['freedomofassembly_logo_id']))$source['gatherflow_logo_id']=$source['freedomofassembly_logo_id'];
        $preview = (array) $event;
        $text_fields = array(
            'title','slug','event_date','start_time','end_time','timezone','custom_date_text','custom_time_text','venue',
            'response_prompt','positive_response_label','negative_response_label','response_submit_label','privacy_acknowledgment_text','hero_action_label',
            'hero_eyebrow','hero_heading','details_eyebrow','details_heading','rsvp_kicker','rsvp_heading',
            'page_heading_font','page_body_font','date_display_mode','time_display_mode','registration_access','response_mode',
            'hero_background_mode','details_background_mode','rsvp_background_mode'
        );
        foreach ( $text_fields as $key ) {
            if ( isset( $source[ $key ] ) ) { $preview[ $key ] = sanitize_text_field( wp_unslash( $source[ $key ] ) ); }
        }
        foreach ( array( 'address','hero_subheading','rsvp_intro','unrecognized_message','confirmation_message','decline_message','registration_not_open_message','registration_closed_message' ) as $key ) {
            if ( isset( $source[ $key ] ) ) { $preview[ $key ] = sanitize_textarea_field( wp_unslash( $source[ $key ] ) ); }
        }
        foreach ( array( 'description','post_rsvp_content','legal_footer' ) as $key ) {
            if ( isset( $source[ $key ] ) ) { $preview[ $key ] = wp_kses_post( wp_unslash( $source[ $key ] ) ); }
        }
        foreach ( array( 'maps_url','maps_embed_url' ) as $key ) {
            if ( isset( $source[ $key ] ) ) { $preview[ $key ] = esc_url_raw( wp_unslash( $source[ $key ] ) ); }
        }
        foreach ( array( 'gatherflow_logo_id','lr_logo_id','hero_static_image_id','details_background_image_id','rsvp_background_image_id','capacity','slide_interval','transition_duration','hero_eyebrow_font_size','hero_title_font_size','hero_title_mobile_size','rsvp_kicker_font_size','rsvp_heading_font_size','rsvp_intro_font_size','hero_eyebrow_font_weight','hero_title_font_weight','rsvp_kicker_font_weight' ) as $key ) {
            if ( isset( $source[ $key ] ) ) { $preview[ $key ] = absint( $source[ $key ] ); }
        }
        foreach ( array( 'overlay_opacity','details_overlay_opacity','rsvp_overlay_opacity' ) as $key ) {
            if ( isset( $source[ $key ] ) ) { $preview[ $key ] = min( 1, max( 0, (float) $source[ $key ] ) ); }
        }
        foreach ( array( 'hero_solid_color','details_overlay_color','rsvp_overlay_color','overlay_color','hero_text_color','heading_color','body_text_color','accent_color','details_background_color','card_background_color','rsvp_background_color','rsvp_text_color','footer_background_color','footer_text_color','hero_eyebrow_color','hero_title_color','rsvp_kicker_color','rsvp_heading_color','rsvp_intro_color' ) as $key ) {
            if ( isset( $source[ $key ] ) ) { $preview[ $key ] = sanitize_hex_color( wp_unslash( $source[ $key ] ) ) ?: ( $preview[ $key ] ?? '#ffffff' ); }
        }
        if ( isset( $source['hero_image_ids'] ) ) {
            $ids = array_slice( array_values( array_filter( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $source['hero_image_ids'] ) ) ) ) ) ), 0, 12 );
            $preview['hero_image_ids'] = wp_json_encode( $ids );
        }
        $preview['show_calendar_links'] = ! empty( $source['show_calendar_links'] ) ? 1 : 0;
        $preview['privacy_acknowledgment_enabled'] = ! empty( $source['privacy_acknowledgment_enabled'] ) ? 1 : 0;
        if ( isset( $source['privacy_url'] ) ) { $preview['privacy_url'] = esc_url_raw( wp_unslash( $source['privacy_url'] ) ); }
        $preview['additional_fields_enabled'] = ! empty( $source['additional_fields_enabled'] ) ? 1 : 0;
        if ( isset( $source['fields'] ) && is_array( $source['fields'] ) ) {
            $preview['registration_fields'] = wp_json_encode( $this->sanitize_registration_fields_request( $source['fields'] ) );
        }
        return $preview;
    }

    public function ajax_refresh_event_preview() {
        $this->require_admin();
        check_ajax_referer( 'freedomofassembly_event_live_preview', 'nonce' );
        $event_id = absint( $_POST['event_id'] ?? 0 );
        $event = $this->get_event( $event_id );
        if ( ! $event || !$this->user_can_access_event(wp_get_current_user(),$event_id) ) { wp_send_json_error( array( 'message' => 'Event not found.' ), 404 ); }
        $state = (isset($_POST['preview_state']) && is_string($_POST['preview_state']) ? sanitize_key(wp_unslash($_POST['preview_state'])) : 'lookup');
        if ( ! in_array( $state, array( 'lookup', 'form', 'confirmation', 'decline', 'not_open', 'closed' ), true ) ) { $state = 'lookup'; }
        $token = isset( $_POST['preview_token'] ) ? sanitize_key( wp_unslash( $_POST['preview_token'] ) ) : '';
        if ( ! $token ) { $token = wp_generate_password( 20, false, false ); }
        $snapshot = array(
            'user_id' => get_current_user_id(),
            'event_id' => $event_id,
            'state' => $state,
            'event' => $this->sanitize_event_preview_payload( $event, $_POST ),
        );
        set_transient( $this->event_preview_transient_key( $token ), $snapshot, 30 * MINUTE_IN_SECONDS );
        $page = ! empty( $event->page_id ) ? get_post( (int) $event->page_id ) : null;
        $url = ( $page && 'publish' !== $page->post_status ) ? get_preview_post_link( (int) $event->page_id ) : $this->event_page_url( $event );
        $url = add_query_arg( array(
            'freedomofassembly_event_preview_token'   => $token,
            'freedomofassembly_event_preview'         => 1,
            'freedomofassembly_event_preview_state'   => $state,
            'freedomofassembly_event_preview_refresh' => wp_generate_password( 12, false, false ),
        ), $url );
        wp_send_json_success( array( 'url' => $url, 'token' => $token ) );
    }

    public function shortcode( $atts ) {
        $atts = shortcode_atts( array( 'event_id' => 0 ), $atts, 'freedomofassembly_event' );
        $event_id = absint( $atts['event_id'] );
        if ( ! $event_id ) {
            $event_id = absint( get_option( self::OPTION_ACTIVE_EVENT, 0 ) );
        }
        $event = $this->get_event( $event_id );
        if ( ! $event ) {
            return '<div class="freedomofassembly-notice freedomofassembly-notice-error">Event not found.</div>';
        }
        list( $event, $is_event_preview, $event_preview_state ) = $this->preview_event_from_request( $event );
        if ( 'published' !== $event->status && ! $is_event_preview ) { return '<div class="freedomofassembly-notice">' . esc_html( $this->alpha_event_status_message( $event ) ) . '</div>'; }
        $registration_state = $this->registration_state( $event );
        if ( $is_event_preview && in_array( $event_preview_state, array( 'not_open', 'closed' ), true ) ) {
            $registration_state = $event_preview_state;
        } elseif ( $is_event_preview ) {
            $registration_state = 'open';
        }

        $foa_snapshot=get_option('gatherflow_brand_snapshot_'.(int)$event->id,array());
        // Render a copy: never overwrite saved template text or customized headings.
        $event=clone $event;
        foreach(array('hero_eyebrow','hero_heading','hero_subheading','details_eyebrow','details_heading','rsvp_kicker','rsvp_heading','rsvp_intro','hero_action_label','response_prompt','positive_response_label','negative_response_label','response_submit_label','confirmation_message','decline_message','privacy_acknowledgment_text') as $field) {
            if(isset($event->{$field})) $event->{$field}=$this->foa_event_text($event,$event->{$field});
        }
        foreach(array('description','post_rsvp_content','legal_footer') as $field) if(isset($event->{$field})) $event->{$field}=$this->foa_event_text($event,$event->{$field},true);
        $capacity_full=!$is_event_preview && 'open'===$registration_state && $this->foa_open_rsvp($event) && $this->wl_blocked($event);
        if('public'===($event->registration_access??'')){
            if(strtolower(trim((string)$event->rsvp_kicker))==='invitation only') $event->rsvp_kicker='Open registration';
            if(trim((string)$event->rsvp_intro)==='Use the email address to which your invitation was sent.') $event->rsvp_intro='Enter your email address to receive a registration link.';
        }
        if($capacity_full){
            $event->hero_action_label='Manage existing registration';
            $event->rsvp_kicker='Registration full';
            $event->rsvp_heading='This event has reached capacity';
            $event->rsvp_intro='Already confirmed? You can still view or change your response during the registration window.';
        }
        $show_wait=$capacity_full && $this->wl_active($event);
        if($show_wait){
            $event->hero_action_label='Waitlist or manage RSVP';
            $event->rsvp_heading='Join the waitlist';
            $event->rsvp_intro='Enter your email to request a waitlist link. If you have a place offer or confirmed RSVP, leave the box unchecked to continue.';
        }
        $image_ids = json_decode( (string) $event->hero_image_ids, true );
        if ( ! is_array( $image_ids ) ) {
            $image_ids = array();
        }
        $registration_fields = json_decode( (string) $event->registration_fields, true );
        if ( ! is_array( $registration_fields ) ) {
            $registration_fields = array();
        }
        $slides = array();
        foreach ( $image_ids as $image_id ) {
            $url = wp_get_attachment_image_url( absint( $image_id ), 'full' );
            if ( $url ) {
                $slides[] = $url;
            }
        }
        $hero_mode = in_array( $event->hero_background_mode ?? 'slideshow', array( 'slideshow', 'static', 'solid' ), true ) ? $event->hero_background_mode : 'slideshow';
        if ( 'static' === $hero_mode ) {
            $static_url = ! empty( $event->hero_static_image_id ) ? wp_get_attachment_image_url( (int) $event->hero_static_image_id, 'full' ) : '';
            $slides = array( $static_url ?: ( $slides[0] ?? '' ) );
        } elseif ( 'solid' === $hero_mode ) {
            $slides = array();
        } elseif ( empty( $slides ) ) {
            $slides = array_fill( 0, 6, '' );
        }
        $details_style = '';
        if ( 'none' === ( $event->details_background_mode ?? 'color' ) ) { $details_style = 'background:none;'; }
        elseif ( 'image' === ( $event->details_background_mode ?? 'color' ) && ! empty( $event->details_background_image_id ) ) {
            $u = wp_get_attachment_image_url( (int) $event->details_background_image_id, 'full' );
            if ( $u ) { $details_style = 'background-image:linear-gradient(' . $this->hex_rgba( $event->details_overlay_color ?? '#061c2b', (float) ( $event->details_overlay_opacity ?? 0.15 ) ) . ',' . $this->hex_rgba( $event->details_overlay_color ?? '#061c2b', (float) ( $event->details_overlay_opacity ?? 0.15 ) ) . '),url(' . esc_url_raw( $u ) . ');background-size:cover;background-position:center;'; }
        }
        $rsvp_style = '';
        if ( 'none' === ( $event->rsvp_background_mode ?? 'color' ) ) { $rsvp_style = 'background:none;'; }
        elseif ( 'image' === ( $event->rsvp_background_mode ?? 'color' ) && ! empty( $event->rsvp_background_image_id ) ) {
            $u = wp_get_attachment_image_url( (int) $event->rsvp_background_image_id, 'full' );
            if ( $u ) { $rsvp_style = 'background-image:linear-gradient(' . $this->hex_rgba( $event->rsvp_overlay_color ?? '#061c2b', (float) ( $event->rsvp_overlay_opacity ?? 0.55 ) ) . ',' . $this->hex_rgba( $event->rsvp_overlay_color ?? '#061c2b', (float) ( $event->rsvp_overlay_opacity ?? 0.55 ) ) . '),url(' . esc_url_raw( $u ) . ');background-size:cover;background-position:center;'; }
        }

        ob_start();
        ?>
        <main class="freedomofassembly-event<?php echo $is_event_preview ? ' freedomofassembly-event-is-preview' : ''; ?>" data-preview-state="<?php echo esc_attr( $event_preview_state ); ?>" data-event-id="<?php echo esc_attr( $event->id ); ?>" style="--freedomofassembly-hero-text:<?php echo esc_attr( $event->hero_text_color ); ?>;--freedomofassembly-heading:<?php echo esc_attr( $event->heading_color ); ?>;--freedomofassembly-body:<?php echo esc_attr( $event->body_text_color ); ?>;--freedomofassembly-accent:<?php echo esc_attr( $event->accent_color ); ?>;--freedomofassembly-details-bg:<?php echo esc_attr( $event->details_background_color ); ?>;--freedomofassembly-card-bg:<?php echo esc_attr( $event->card_background_color ); ?>;--freedomofassembly-rsvp-bg:<?php echo esc_attr( $event->rsvp_background_color ); ?>;--freedomofassembly-rsvp-text:<?php echo esc_attr( $event->rsvp_text_color ); ?>;--freedomofassembly-footer-bg:<?php echo esc_attr( $event->footer_background_color ); ?>;--freedomofassembly-footer-text:<?php echo esc_attr( $event->footer_text_color ); ?>;--freedomofassembly-heading-font:<?php echo esc_attr( $this->font_stack( $event->page_heading_font ?? 'serif', 'serif' ) ); ?>;--freedomofassembly-body-font:<?php echo esc_attr( $this->font_stack( $event->page_body_font ?? 'sans', 'sans' ) ); ?>;--freedomofassembly-hero-eyebrow-color:<?php echo esc_attr( sanitize_hex_color( $event->hero_eyebrow_color ?? '' ) ?: $event->hero_text_color ); ?>;--freedomofassembly-hero-eyebrow-size:<?php echo esc_attr( max( 8, min( 30, (int) ( $event->hero_eyebrow_font_size ?? 12 ) ) ) ); ?>px;--freedomofassembly-hero-eyebrow-weight:<?php echo esc_attr( (int) ( $event->hero_eyebrow_font_weight ?? 700 ) ); ?>;--freedomofassembly-hero-title-color:<?php echo esc_attr( sanitize_hex_color( $event->hero_title_color ?? '' ) ?: $event->hero_text_color ); ?>;--freedomofassembly-hero-title-size:<?php echo esc_attr( max( 36, min( 120, (int) ( $event->hero_title_font_size ?? 94 ) ) ) ); ?>px;--freedomofassembly-hero-title-mobile-size:<?php echo esc_attr( max( 28, min( 72, (int) ( $event->hero_title_mobile_size ?? 52 ) ) ) ); ?>px;--freedomofassembly-hero-title-weight:<?php echo esc_attr( (int) ( $event->hero_title_font_weight ?? 400 ) ); ?>;--freedomofassembly-rsvp-kicker-color:<?php echo esc_attr( sanitize_hex_color( $event->rsvp_kicker_color ?? '' ) ?: $event->rsvp_text_color ); ?>;--freedomofassembly-rsvp-kicker-size:<?php echo esc_attr( max( 8, min( 30, (int) ( $event->rsvp_kicker_font_size ?? 12 ) ) ) ); ?>px;--freedomofassembly-rsvp-kicker-weight:<?php echo esc_attr( (int) ( $event->rsvp_kicker_font_weight ?? 700 ) ); ?>;--freedomofassembly-rsvp-heading-color:<?php echo esc_attr( sanitize_hex_color( $event->rsvp_heading_color ?? '' ) ?: $event->rsvp_text_color ); ?>;--freedomofassembly-rsvp-heading-size:<?php echo esc_attr( max( 28, min( 80, (int) ( $event->rsvp_heading_font_size ?? 60 ) ) ) ); ?>px;--freedomofassembly-rsvp-intro-color:<?php echo esc_attr( sanitize_hex_color( $event->rsvp_intro_color ?? '' ) ?: $event->rsvp_text_color ); ?>;--freedomofassembly-rsvp-intro-size:<?php echo esc_attr( max( 12, min( 30, (int) ( $event->rsvp_intro_font_size ?? 18 ) ) ) ); ?>px;">
            <section class="freedomofassembly-hero freedomofassembly-hero-mode-<?php echo esc_attr( $hero_mode ); ?>" style="<?php if ( 'solid' === $hero_mode ) : ?>background:<?php echo esc_attr( $event->hero_solid_color ?? '#061c2b' ); ?>;<?php endif; ?>--freedomofassembly-overlay-color:<?php echo esc_attr( $event->overlay_color ); ?>;--freedomofassembly-overlay-opacity:<?php echo esc_attr( $event->overlay_opacity ); ?>;--freedomofassembly-slide-interval:<?php echo esc_attr( $event->slide_interval ); ?>ms;--freedomofassembly-transition-duration:<?php echo esc_attr( $event->transition_duration ); ?>ms;">
                <div class="freedomofassembly-slides" aria-hidden="true" data-interval="<?php echo esc_attr( $event->slide_interval ); ?>" data-duration="<?php echo esc_attr( $event->transition_duration ); ?>">
                    <?php foreach ( $slides as $index => $slide_url ) : ?>
                        <div class="freedomofassembly-slide <?php echo 0 === $index ? 'is-active' : ''; ?> <?php echo $slide_url ? '' : 'freedomofassembly-placeholder-slide freedomofassembly-placeholder-' . esc_attr( (string) ( $index + 1 ) ); ?>"<?php echo $slide_url ? ' style="background-image:url(' . esc_url( $slide_url ) . ')"' : ''; ?>></div>
                    <?php endforeach; ?>
                </div>
                <div class="freedomofassembly-hero-overlay"></div>
                <div class="freedomofassembly-hero-content">
                    <div class="freedomofassembly-brand-lockup">
                        <?php if ( $event->gatherflow_logo_id ) : ?>
                            <?php echo wp_get_attachment_image( (int) $event->gatherflow_logo_id, 'medium', false, array( 'class' => 'freedomofassembly-brand-logo', 'alt' => 'the event organizer' ) ); ?>
                        <?php else : ?>
                            <span class="freedomofassembly-wordmark"><?php echo esc_html( $foa_snapshot['brand']['name'] ?? get_bloginfo( 'name' ) ); ?></span>
                        <?php endif; ?>
                        
                    </div>
                    <?php if ( $event->hero_eyebrow ) : ?><p class="freedomofassembly-eyebrow"><?php echo $this->brand_text_html( $event->hero_eyebrow ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p><?php endif; ?>
                    <h1><?php echo $this->brand_text_html( $event->hero_heading ? $event->hero_heading : $event->title ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></h1>
                    <?php if ( $event->hero_subheading ) : ?><p class="freedomofassembly-hero-subheading"><?php echo $this->brand_text_html( $event->hero_subheading ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p><?php endif; ?>
                    <div class="freedomofassembly-hero-facts">
                        <?php if ( $this->format_event_date( $event ) ) : ?><span><?php echo esc_html( $this->format_event_date( $event ) ); ?></span><?php endif; ?>
                        <?php if ( $this->format_event_time( $event ) ) : ?><span><?php echo esc_html( $this->format_event_time( $event ) ); ?></span><?php endif; ?>
                        <span><?php echo $this->brand_text_html( $event->venue ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
                    </div>
                    <?php if($this->admission($event->id)["mode"]!=="none"): ?><a class="freedomofassembly-button freedomofassembly-button-primary" href="#freedomofassembly-rsvp"><?php echo esc_html( $event->hero_action_label ?? 'Confirm your attendance' ); ?></a><?php endif; ?>
                </div>
            </section>

            <section class="freedomofassembly-event-details" style="<?php echo esc_attr( $details_style ); ?>" aria-labelledby="freedomofassembly-details-heading">
                <div class="freedomofassembly-content-wrap freedomofassembly-details-grid">
                    <div>
                        <?php if ( ! empty( $event->details_eyebrow ) ) : ?><p class="freedomofassembly-section-kicker"><?php echo $this->brand_text_html( $event->details_eyebrow ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p><?php endif; ?>
                        <?php if ( ! empty( $event->details_heading ) ) : ?><h2 id="freedomofassembly-details-heading"><?php echo $this->brand_text_html( $event->details_heading ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></h2><?php endif; ?>
                        <div class="freedomofassembly-description"><?php echo $this->brand_no_wrap_html( wpautop( wp_kses_post( $event->description ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
                    </div>
                    <dl class="freedomofassembly-facts-card">
                        <?php if ( $this->format_event_date( $event ) ) : ?><div><dt>Date</dt><dd><?php echo esc_html( $this->format_event_date( $event ) ); ?></dd></div><?php endif; ?>
                        <?php if ( $this->format_event_time( $event ) ) : ?><div><dt>Time</dt><dd><?php echo esc_html( $this->format_event_time( $event ) ); ?></dd></div><?php endif; ?>
                        <?php if (trim((string)$event->venue) || trim((string)$event->address)) : ?><div class="freedomofassembly-location-fact">
                            <dt>Location</dt>
                            <dd>
                                <a href="<?php echo esc_url( $event->maps_url ?: "https://www.google.com/maps/search/?api=1&query=" . rawurlencode( trim( $event->venue . ", " . $event->address, ", " ) ) ); ?>" target="_blank" rel="noopener noreferrer"><?php echo $this->brand_text_html( $event->venue ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><br><?php echo $this->brand_text_html( $event->address ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></a>
                                <?php if (trim((string)$event->address) || !empty($event->maps_embed_url)) : ?><div class="freedomofassembly-map-preview">
                                    <button type="button" class="foa-map-load" aria-expanded="false">Show external map</button>
                                    <p class="foa-map-note">Loading the map connects to the map provider.</p>
                                    <template class="foa-map-template"><iframe
                                        title="Map showing <?php echo esc_attr( $event->venue ); ?>"
                                        src="<?php echo esc_url( $this->map_embed_url( $event ) ); ?>"
                                        referrerpolicy="no-referrer"
                                        allowfullscreen
                                    ></iframe></template>
                                    <noscript><p>Use the location link above to view the map.</p></noscript>
                                </div><?php endif; ?>
                            </dd>
                        </div>
                        <?php endif; ?>
                    </dl>
                </div>
            </section>

            <?php if($this->admission($event->id)['mode']!=='none'): ?>
            <section class="freedomofassembly-rsvp-section"  style="<?php echo esc_attr( $rsvp_style ); ?>" id="freedomofassembly-rsvp" aria-labelledby="freedomofassembly-rsvp-heading">
                <div class="freedomofassembly-content-wrap freedomofassembly-rsvp-wrap">
                    <div class="freedomofassembly-rsvp-intro">
                        <?php if ( ! empty( $event->rsvp_kicker ) ) : ?><p class="freedomofassembly-section-kicker freedomofassembly-rsvp-kicker"><?php echo $this->brand_text_html( $event->rsvp_kicker ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p><?php endif; ?>
                        <?php if ( ! empty( $event->rsvp_heading ) ) : ?><h2 id="freedomofassembly-rsvp-heading"><?php echo $this->brand_text_html( $event->rsvp_heading ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></h2><?php endif; ?>
                        <?php if ( ! empty( $event->rsvp_intro ) ) : ?><p class="freedomofassembly-rsvp-supporting"><?php echo $this->brand_text_html( $event->rsvp_intro ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p><?php endif; ?>
                    </div>
                    <?php if ( 'open' !== $registration_state ) : ?>
                        <div class="freedomofassembly-rsvp-card freedomofassembly-registration-window-notice">
                            <h3><?php echo 'not_open' === $registration_state ? 'Registration is not yet open' : 'Registration has closed'; ?></h3>
                            <p><?php echo $this->brand_text_html( $this->registration_notice( $event, $registration_state ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
                        </div>
                    <?php else : ?>
                    <div class="freedomofassembly-rsvp-card" data-event-id="<?php echo esc_attr( $event->id ); ?>" data-event-title="<?php echo esc_attr( $event->title ); ?>" data-response-mode="<?php echo esc_attr( $event->response_mode ?? 'rsvp' ); ?>">
                        <div class="freedomofassembly-rsvp-state freedomofassembly-state-lookup <?php echo ( ! $is_event_preview || 'lookup' === $event_preview_state ) ? 'is-active' : ''; ?>"<?php echo ( $is_event_preview && 'lookup' !== $event_preview_state ) ? ' hidden' : ''; ?>>
                            <form class="freedomofassembly-lookup-form" novalidate>
                                <?php if ($show_wait) : ?>
                                    <label><input type="checkbox" name="foa_wait" value="1"> Send me a link to join or leave the waitlist</label>
                                <?php elseif ($capacity_full) : ?>
                                    <p role="status"><strong>New attendance registration is full.</strong> Existing confirmed attendees may enter their email to view or change their response.</p>
                                <?php endif; ?>
                                <label for="freedomofassembly-email-<?php echo esc_attr( $event->id ); ?>">Email address</label>
                                <div class="freedomofassembly-input-action">
                                    <input id="freedomofassembly-email-<?php echo esc_attr( $event->id ); ?>" name="email" type="email" autocomplete="email" required>
                                    <small class="freedomofassembly-business-email-guidance"><?php echo esc_html( get_option( 'gatherflow_alpha_guidance', '' ) ); ?></small>
                                    <button class="freedomofassembly-button freedomofassembly-button-secondary" type="submit"><?php echo ($capacity_full && !$show_wait) ? 'Manage existing registration' : 'Continue'; ?></button>
                                </div>
                                <p class="freedomofassembly-form-message" role="status" aria-live="polite"></p>
                            </form>
                        </div>

                        <div class="freedomofassembly-rsvp-state freedomofassembly-state-form"<?php echo ( $is_event_preview && 'form' === $event_preview_state ) ? '' : ' hidden'; ?>>
                            <p class="freedomofassembly-returning-message" hidden></p>
                            <p class="freedomofassembly-welcome-message"></p>
                            <form class="freedomofassembly-response-form" novalidate>
                                <input type="hidden" name="invitee_token" value="">
                                <div class="freedomofassembly-form-grid">
                                    <div><label>First name<input name="first_name" type="text" required></label></div>
                                    <div><label>Last name<input name="last_name" type="text" required></label></div>
                                    <div class="freedomofassembly-field-full"><label>Organization<input name="organization" type="text"></label></div>
                                </div>
                                <?php $this->render_registration_fields( $event ); ?>
                                <?php if ( 'rsvp' === ( $event->response_mode ?? 'rsvp' ) ) : ?>
                                <fieldset class="freedomofassembly-rsvp-options">
                                    <legend><?php echo esc_html( $event->response_prompt ?? 'Are you able to attend?' ); ?></legend>
                                    <label class="freedomofassembly-choice"><input type="radio" name="rsvp_status" value="attending" required><span><?php echo esc_html( $event->positive_response_label ?? 'Yes, I will attend.' ); ?></span></label>
                                    <label class="freedomofassembly-choice"><input type="radio" name="rsvp_status" value="not_attending" required><span><?php echo esc_html( $event->negative_response_label ?? 'No, I cannot attend.' ); ?></span></label>
                                </fieldset>
                                <?php else : ?>
                                <p class="freedomofassembly-response-prompt"><?php echo esc_html( $event->response_prompt ?? 'Please submit your interest.' ); ?></p>
                                <input type="hidden" name="rsvp_status" value="attending">
                                <?php endif; ?>
                                <button class="freedomofassembly-button freedomofassembly-button-primary" type="submit"><?php echo esc_html( $event->response_submit_label ?? 'Submit RSVP' ); ?></button>
                                <?php if($this->safety_policy($event->id)['ack']): ?><label><input type="checkbox" name="foa_acknowledge" value="1" required> I acknowledge the organizer’s <?php echo wp_kses_post($this->legal_link_html('privacy',false,true)); ?>.</label><?php endif; ?>
                                <?php $privacy_acknowledgment = $this->privacy_acknowledgment_html( $event ); if ( '' !== $privacy_acknowledgment ) : ?><p class="freedomofassembly-privacy-acknowledgment"><?php echo $privacy_acknowledgment; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p><?php endif; ?>
                                <button class="freedomofassembly-link-button freedomofassembly-start-over" type="button">Use a different email address</button>
                                <p class="freedomofassembly-form-message" role="status" aria-live="polite"></p>
                            </form>
                        </div>

                        <div class="freedomofassembly-rsvp-state freedomofassembly-state-confirmation"<?php echo ( $is_event_preview && 'confirmation' === $event_preview_state ) ? '' : ' hidden'; ?>>
                            <p class="freedomofassembly-confirmation-icon" aria-hidden="true">✓</p><p class="freedomofassembly-alpha-email-notice" role="status"></p>
                            <h3>We look forward to seeing you.</h3>
                            <p><?php echo $this->brand_text_html( $event->confirmation_message ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
                            <?php if ( ! isset( $event->show_calendar_links ) || (int) $event->show_calendar_links ) : ?>
                            <div class="freedomofassembly-calendar-actions">
                                <a class="freedomofassembly-button freedomofassembly-button-secondary freedomofassembly-google-calendar" href="#" target="_blank" rel="noopener">Google Calendar</a>
                                <a class="freedomofassembly-button freedomofassembly-button-secondary freedomofassembly-outlook-calendar" href="#" target="_blank" rel="noopener">Outlook</a>
                                <a class="freedomofassembly-button freedomofassembly-button-secondary freedomofassembly-ics-calendar" href="<?php echo esc_url( $this->ics_url( $event ) ); ?>">Apple / .ics</a>
                            </div>
                            <?php endif; ?>
                            <button class="freedomofassembly-link-button freedomofassembly-update-response" type="button">Update your response</button>
                        </div>

                        <div class="freedomofassembly-rsvp-state freedomofassembly-state-decline"<?php echo ( $is_event_preview && 'decline' === $event_preview_state ) ? '' : ' hidden'; ?>>
                            <h3>Thank you for letting us know.</h3>
                            <p><?php echo $this->brand_text_html( $event->decline_message ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></p>
                            <button class="freedomofassembly-button freedomofassembly-button-secondary freedomofassembly-update-response" type="button">Change your response</button>
                        </div>

                        <div class="freedomofassembly-referral-panel" hidden>
                            <details class="freedomofassembly-referral-details">
                                <summary class="freedomofassembly-referral-summary">Refer an attendee</summary>
                                <div class="freedomofassembly-referral-body">
                                    <p class="freedomofassembly-referral-explainer"></p>
                                    <form class="freedomofassembly-referral-form" novalidate>
                                        <input type="hidden" name="invitee_token" value="">
                                        <div class="freedomofassembly-form-grid">
                                            <div><label>First name<input name="referral_first_name" type="text" required></label></div>
                                            <div><label>Last name<input name="referral_last_name" type="text" required></label></div>
                                            <div class="freedomofassembly-field-full"><label>Company / organization<input name="referral_organization" type="text" required></label></div>
                                            <div class="freedomofassembly-field-full"><label>Business email address<input name="referral_email" type="email" required></label></div>
                                        </div>
                                        <div class="freedomofassembly-referral-reason" hidden>
                                            <label><span class="freedomofassembly-referral-reason-label">Reason for referral</span><textarea name="referral_reason" rows="4"></textarea></label>
                                            <p class="freedomofassembly-referral-reason-help" hidden>This field is required.</p>
                                        </div>
                                        <label class="freedomofassembly-choice freedomofassembly-referral-acknowledgment"><input type="checkbox" name="business_purpose_acknowledged" value="1" required><span>I confirm that I have a legitimate business purpose for providing this person’s business contact information and have appropriate permission to share it for purposes of this event.</span></label>
                                        <button class="freedomofassembly-button freedomofassembly-button-secondary freedomofassembly-referral-submit" type="submit">Submit</button>
                                        <p class="freedomofassembly-form-message freedomofassembly-referral-message" role="status" aria-live="polite"></p>
                                    </form>
                                </div>
                            </details>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </section>

            <?php endif; ?>
            <?php if ( ! empty( $event->post_rsvp_content ) ) : ?>
                <section class="freedomofassembly-post-rsvp-content">
                    <div class="freedomofassembly-content-wrap freedomofassembly-rich-content"><?php echo $this->brand_no_wrap_html( wpautop( wp_kses_post( $event->post_rsvp_content ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
                </section>
            <?php endif; ?>

            <?php
            // The renderers escape every dynamic URL, attribute and text value before assembling markup.
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Preserve carousel data attributes and organizer links.
            echo $this->foa_sponsor_render($event), $this->foa_social_links($event);
            ?>
        </main>
        <?php if ( $is_event_preview ) : ?>
        <script>document.addEventListener("DOMContentLoaded",function(){document.documentElement.classList.add("freedomofassembly-preview-document");document.querySelectorAll(".freedomofassembly-event-is-preview form,.freedomofassembly-event-is-preview button,.freedomofassembly-event-is-preview a").forEach(function(el){el.addEventListener("click",function(e){e.preventDefault();});el.addEventListener("submit",function(e){e.preventDefault();});if(["INPUT","SELECT","TEXTAREA","BUTTON"].indexOf(el.tagName)!==-1){el.setAttribute("disabled","disabled");}});});</script>
        <?php endif; ?>
        <?php
        return ob_get_clean();
    }

    private function registration_fields( $event ) {
        $fields = json_decode( (string) $event->registration_fields, true );
        if ( ! is_array( $fields ) ) { return array(); }

        // Notices are independent of the additional attendee-input-fields toggle.
        // When input fields are disabled, retain and render notice records while
        // excluding attendee-input fields from forms, responses and exports.
        if ( empty( $event->additional_fields_enabled ) ) {
            $fields = array_values( array_filter( $fields, static function( $field ) {
                return 'notice' === sanitize_key( $field['type'] ?? '' );
            } ) );
        }

        return $fields;
    }

    private function render_registration_fields( $event ) {
        $fields = $this->registration_fields( $event );
        if ( empty( $fields ) ) { return; }
        $has_inputs = false;
        foreach ( $fields as $field ) { if ( 'notice' !== sanitize_key( $field['type'] ?? '' ) ) { $has_inputs = true; break; } }
        echo '<div class="freedomofassembly-additional-fields">';
        if ( $has_inputs ) { echo '<h4>Additional information</h4>'; }
        foreach ( $fields as $field ) {
            $type = sanitize_key( $field['type'] ?? 'text' );
            if ( 'notice' === $type ) {
                $items = isset( $field['options'] ) && is_array( $field['options'] ) ? array_values( array_filter( array_map( 'sanitize_text_field', $field['options'] ) ) ) : array();
                if ( ! empty( $items ) ) {
                    echo '<p class="freedomofassembly-registration-notice"><strong>Notice:</strong> ' . esc_html( implode( ' ', $items ) ) . '</p>';
                }
                continue;
            }
            $key = sanitize_key( $field['key'] ?? '' );
            if ( ! $key ) { continue; }
            $label = sanitize_text_field( $field['label'] ?? $key );
            $required = ! empty( $field['required'] );
            $attending_only = ! empty( $field['attending_only'] );
            $wrap = 'freedomofassembly-custom-field freedomofassembly-field-' . $type . ( $attending_only ? ' freedomofassembly-attending-only' : '' );
            echo '<div class="' . esc_attr($wrap) . '" data-field-key="' . esc_attr( $key ) . '"' . ( $attending_only ? ' hidden' : '' ) . '><label>' . esc_html( $label ) . ( $required ? ' <span aria-hidden="true">*</span>' : '' );
            $name='additional['.$key.']';
            if ( 'textarea' === $type ) {
                echo '<textarea name="' . esc_attr($name) . '" rows="3"' . ( $required ? ' required' : '' ) . '></textarea>';
            } elseif ( in_array( $type, array('select','radio','checkboxes'), true ) ) {
                $options = isset($field['options']) && is_array($field['options']) ? $field['options'] : array();
                if ( 'select' === $type ) {
                    echo '<select name="'.esc_attr($name).'"'.($required?' required':'').'><option value="">Please select</option>';
                    foreach($options as $o){ echo '<option value="'.esc_attr($o).'">'.esc_html($o).'</option>'; }
                    echo '</select>';
                } else {
                    echo '</label><div class="freedomofassembly-custom-choices">';
                    foreach($options as $o){ $n=$name.('checkboxes'===$type?'[]':''); echo '<label class="freedomofassembly-choice"><input type="'.('radio'===$type?'radio':'checkbox').'" name="'.esc_attr($n).'" value="'.esc_attr($o).'"'.($required&&'radio'===$type?' required':'').'><span>'.esc_html($o).'</span></label>'; }
                    echo '</div>';
                }
            } elseif ( 'address' === $type ) {
                echo '</label><div class="freedomofassembly-address-grid">';
                echo '<label>Country<select class="freedomofassembly-address-country" name="'.esc_attr($name.'[country]').'"'.($required?' required':'').'><option value="">Please select</option>';
                foreach(array('Ireland','United Kingdom','United States','Canada','Australia','France','Germany','Netherlands','Spain','Italy','Other') as $country){ echo '<option value="'.esc_attr($country).'">'.esc_html($country).'</option>'; }
                echo '</select></label>';
                $parts=array('line1'=>'Address line 1','line2'=>'Address line 2','city'=>'City / locality','region'=>'State / province / county / region','postal'=>'Postal / ZIP code');
                foreach($parts as $pk=>$pl){ echo '<label'.('region'===$pk?' class="freedomofassembly-address-region-label"':('postal'===$pk?' class="freedomofassembly-address-postal-label"':'')).'>'.esc_html($pl).'<input name="'.esc_attr($name.'['.$pk.']').'" type="text"'.(($required&&in_array($pk,array('line1','city','postal'),true))?' required':'').'></label>'; }
                echo '</div>';
            } else {
                $html_type = in_array($type,array('email','secondary_email','tel','number','date','time'),true) ? ('secondary_email' === $type ? 'email' : $type) : 'text';
                echo '<input name="'.esc_attr($name).'" type="'.esc_attr($html_type).'"'.($required?' required':'').'>';
                if ( in_array( $type, array( 'email', 'secondary_email' ), true ) ) { echo '<small class="freedomofassembly-business-email-guidance">' . esc_html( get_option( 'gatherflow_alpha_guidance', '' ) ) . '</small>'; }
            }
            if ( ! in_array($type,array('radio','checkboxes','address'),true) ) { echo '</label>'; }
            if ( ! empty($field['help']) ) { echo '<small>'.esc_html($field['help']).'</small>'; }
            echo '</div>';
        }
        echo '</div>';
    }

    private function sanitize_additional_answers( $event, $raw, $status ) {
        $out=array(); $fields=$this->registration_fields($event); $raw=is_array($raw)?$raw:array();
        foreach($fields as $field){
            $type=sanitize_key($field['type']??'text'); if('notice'===$type) continue;
            $key=sanitize_key($field['key']??''); if(!$key) continue;
            if(!empty($field['attending_only']) && 'attending'!==$status) continue;
            $val=$raw[$key]??'';
            if('address'===$type && is_array($val)){ $clean=array(); foreach(array('country','line1','line2','city','region','postal') as $p){$clean[$p]=sanitize_text_field($val[$p]??'');} $val=$clean; }
            elseif(is_array($val)){ $val=array_values(array_filter(array_map('sanitize_text_field',$val))); }
            elseif('textarea'===$type){ $val=sanitize_textarea_field($val); }
            elseif(in_array($type,array('email','secondary_email'),true)){ $val=sanitize_email($val); }
            else { $val=sanitize_text_field($val); }
            if(!empty($field['required'])){ $empty=is_array($val)?empty(array_filter($val)):''===trim((string)$val); if($empty) return new WP_Error('required_field', sprintf('%s is required.', $field['label']??'This field')); }
            $out[$key]=$val;
        }
        return $out;
    }

    private function rate_limit_lookup() {
        $ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
        $key = 'freedomofassembly_lookup_' . md5( $ip );
        $count = (int) get_transient( $key );
        if ( $count >= 30 ) {
            return false;
        }
        set_transient( $key, $count + 1, 10 * MINUTE_IN_SECONDS );
        return true;
    }

    private function normalize_email( $email ) {
        if ( ! is_string( $email ) ) { return ''; }
        // Strip only boundary whitespace/format marks, never rewrite an internal typo.
        $email = preg_replace( '/^[\s\p{Z}\x{FEFF}\x{200B}\x{200C}\x{200D}\x{2060}]+|[\s\p{Z}\x{FEFF}\x{200B}\x{200C}\x{200D}\x{2060}]+$/u', '', $email );
        return is_string( $email ) && is_email( $email ) ? strtolower( $email ) : '';
    }

    public function ajax_lookup_invitee() {
        $this->verify_public_nonce();
        if ( ! $this->rate_limit_lookup() ) {
            wp_send_json_error( array( 'message' => 'Too many attempts. Please wait a few minutes and try again.' ), 429 );
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public AJAX nonce verified by verify_public_nonce() before request processing.
        $event_id = isset( $_POST['event_id'] ) && is_string( $_POST['event_id'] ) ? absint( wp_unslash( $_POST['event_id'] ) ) : 0;
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Public AJAX nonce verified by verify_public_nonce() before request processing. normalize_email() validates the complete address without rewriting invalid addresses.
        $email = isset( $_POST['email'] ) && is_string( $_POST['email'] ) ? $this->normalize_email( wp_unslash( $_POST['email'] ) ) : '';
        $event = $this->get_event( $event_id );
        if ( ! $event || 'published' !== $event->status ) { wp_send_json_error( array( 'message' => $this->alpha_event_status_message( $event ) ) ); }
        if ( ! is_email( $email ) ) { wp_send_json_error( array( 'message' => 'Please enter a valid email address.' ) ); }
        $registration_state = $this->registration_state( $event );
        if ( 'open' !== $registration_state ) {
            wp_send_json_error( array( 'message' => $this->registration_notice( $event, $registration_state ) ) );
        }

        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Registration and referral operations require current event-scoped guest data for identity, duplicate checks and RSVP updates.
        $invitee = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM %i WHERE event_id = %d AND email_normalized = %s",
                $this->invitees_table, $event_id,
                $email
            )
        );
        if ( $wpdb->last_error ) {
            $ref = $this->record_public_failure( 'lookup_database_error', $this->public_action_name() );
            wp_send_json_error( array( 'code' => 'freedomofassembly_technical_failure', 'message' => 'We could not process your request. Please try again.', 'reference' => $ref ), 500 );
        }
        $full=$this->foa_open_rsvp($event) && $this->wl_blocked($event,$email);
        $waiting=$this->wl_active($event) && $this->wl_blocked($event);
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public AJAX nonce verified by verify_public_nonce() before request processing.
        if(!empty($_POST['foa_wait'])){
            if(!$waiting)wp_send_json_success(['verificationRequired'=>true,'message'=>'Waitlist unavailable. Reload the event page to check registration.']);
            if(!$invitee || ($invitee->active && $invitee->rsvp_status!=='attending'))$this->wl_request($event,$email);
            wp_send_json_success(['verificationRequired'=>true,'message'=>'If eligible, check your inbox to confirm or leave the waitlist. Already registered? Uncheck the box to manage your RSVP.']);
        }
        if($wpdb->last_error) wp_send_json_error(array('message'=>'Registration is temporarily unavailable. Please try again.'),503);
        $public='public'===($event->registration_access??'');
        $new_public = !$invitee && $public && !$full;
        $eligible=$invitee && (int)$invitee->active===1 && (!$full || 'attending'===$invitee->rsvp_status);
        if ($eligible || $new_public) {
            $key = 'freedomofassembly_verify_' . hash_hmac('sha256', $event_id . ':' . $email, wp_salt('nonce'));
            if (!get_transient($key)) {
                set_transient($key, 1, 2 * MINUTE_IN_SECONDS);
                 $secret = bin2hex(random_bytes(32));
                set_transient('gatherflow_verify_link_' . hash('sha256',$secret), ($new_public ? array('event'=>$event_id,'new_email'=>$email) : array('id'=>(int)$invitee->id,'event'=>$event_id,'fingerprint'=>$this->invitee_session_fingerprint($invitee))), 15 * MINUTE_IN_SECONDS);
                $url = add_query_arg('foa_manage','verify_'.$secret,$this->event_page_url($event));
                $sent=$this->alpha_mail($email, 'Verify your event registration', $this->email_shell('Verify your email address','<p>We received a request to access your registration for '.esc_html($event->title).'.</p><p>This private link expires after 15 minutes. If you did not request it, disregard this email.</p>',$event,'Verify email and continue',$url,false,null,'',array(),'',false,'verification'), array('Content-Type: text/html; charset=UTF-8'));
                if(!$sent) delete_transient('gatherflow_verify_link_'.hash('sha256',$secret));
            }
        }
        // A uniform response protects attendee and invitation lists from email enumeration.
        $message=$full?'Registration is full. If you already have a confirmed registration, check your inbox or spam folder for a link to manage it.':($public?'Check your inbox for your registration link. If it does not arrive, check your spam folder or try again.':'If this address is eligible, a private registration link will be sent. Check your inbox or spam folder.');
        if($waiting)$message='If you have an offer or confirmed RSVP, check your inbox for a private link. Otherwise select the waitlist checkbox and continue.';
        wp_send_json_success(array('verificationRequired'=>true,'capacityFull'=>$full && !$waiting,'message'=>$message));
    }

    public function ajax_manage_invitee() {
        $this->verify_public_nonce();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public AJAX nonce verified by verify_public_nonce() before request processing.
        $event_id = isset( $_POST['event_id'] ) && is_string( $_POST['event_id'] ) ? absint( wp_unslash( $_POST['event_id'] ) ) : 0;
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public AJAX nonce verified by verify_public_nonce() before request processing.
        $manage_token = isset( $_POST['manage_token'] ) && is_string( $_POST['manage_token'] ) ? sanitize_text_field( wp_unslash( $_POST['manage_token'] ) ) : '';
        $event = $this->get_event( $event_id );
        if ( ! $event || 'published' !== $event->status || ! $manage_token ) {
            wp_send_json_error( array( 'message' => 'This RSVP link is invalid or incomplete.' ) );
        }
        global $wpdb;
        if (!$this->rate_limit_lookup()) wp_send_json_error(array('message'=>'Too many attempts.'),429);
        $invitee = null;
        if (preg_match('/^verify_([a-f0-9]{64})$/D',$manage_token,$m)) {
            $lock=$this->foa_event_lock($event_id);
            if (!$lock) wp_send_json_error(array('message'=>'Registration is busy. Please try again.'),503);
            $this->wl_refresh($event_id);
            $key='gatherflow_verify_link_'.hash('sha256',$m[1]); $proof=get_transient($key);
            $event=$this->get_event($event_id);
            if(is_array($proof) && (int)$proof['event']===$event_id && $event && 'published'===$event->status) {
                if(isset($proof['new_email']) && 'public'===($event->registration_access??'') && 'open'===$this->registration_state($event)){
                    $verified=$this->normalize_email($proof['new_email']);
                    if($verified){
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Registration and referral operations require current event-scoped guest data for identity, duplicate checks and RSVP updates.
                        $candidate=$wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE event_id=%d AND email_normalized=%s",$this->invitees_table, $event_id,$verified));
                        if(!$candidate && !$wpdb->last_error && (!$this->foa_open_rsvp($event)||!$this->wl_blocked($event,$verified))){
                            $now=current_time('mysql');
                            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Registration and referral operations require current event-scoped guest data for identity, duplicate checks and RSVP updates.
                            $wpdb->insert($this->invitees_table,array('event_id'=>$event_id,'email'=>$verified,'email_normalized'=>$verified,'invitation_source'=>'public','active'=>1,'rsvp_status'=>'no_response','created_at'=>$now,'updated_at'=>$now));
                            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Registration and referral operations require current event-scoped guest data for identity, duplicate checks and RSVP updates.
                            $candidate=$wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE event_id=%d AND email_normalized=%s",$this->invitees_table, $event_id,$verified));
                        }
                        if($candidate && (int)$candidate->active===1) $invitee=$candidate;
                    }
                } elseif(isset($proof['id'],$proof['fingerprint'])){
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Registration and referral operations require current event-scoped guest data for identity, duplicate checks and RSVP updates.
                    $candidate=$wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d AND event_id=%d AND active=1",$this->invitees_table, $proof['id'],$event_id));
                    if($candidate && hash_equals($proof['fingerprint'],$this->invitee_session_fingerprint($candidate))) $invitee=$candidate;
                }
                if($invitee && $this->foa_open_rsvp($event) && 'attending'!==$invitee->rsvp_status && $this->wl_blocked($event,$invitee->email_normalized)) $invitee=null;
                if($invitee) delete_transient($key);
            }
            $this->foa_event_unlock($lock);
        }
        // Legacy permanent links are intentionally rejected; request a fresh verification link.

        if ( ! $invitee ) {
            wp_send_json_error( array( 'message' => 'This RSVP link is no longer valid. Enter your email address again to request a fresh link.' ) );
        }

        $first_name = $invitee->updated_first_name !== null && $invitee->updated_first_name !== '' ? $invitee->updated_first_name : $invitee->first_name;
        $last_name = $invitee->updated_last_name !== null && $invitee->updated_last_name !== '' ? $invitee->updated_last_name : $invitee->last_name;
        $organization = $invitee->updated_organization !== null && $invitee->updated_organization !== '' ? $invitee->updated_organization : $invitee->organization;
        $token = $this->issue_bound_invitee_session( $invitee );
        $returning_message = 'attending' === $invitee->rsvp_status ? 'You are currently attending.' : ( 'not_attending' === $invitee->rsvp_status ? 'You previously responded that you will not attend.' : '' );
        $referral_state = $this->referral_public_state( $event );

        wp_send_json_success( array(
            'token'             => $token,
            'firstName'         => $first_name,
            'lastName'          => $last_name,
            'organization'      => $organization,
            'additionalAnswers' => json_decode( (string) $invitee->additional_answers, true ) ?: array(),
            'status'            => $invitee->rsvp_status,
            'returningMessage'  => $returning_message,
            'welcomeMessage'    => sprintf( 'Welcome, %s%s.', $first_name ? $first_name : 'guest', $organization ? ' of ' . $organization : '' ),
            'googleUrl'         => $this->google_calendar_url( $event ),
            'outlookUrl'        => $this->outlook_calendar_url( $event ),
            'icsUrl'            => $this->ics_url( $event ),
            'manageUrl'         => $this->manage_rsvp_url( $event, $invitee ),
            'referralMode'      => $referral_state['mode'],
            'referralAvailable' => (bool) $referral_state['available'],
            'capacityReached'   => (bool) $referral_state['capacityReached'],
        ) );
    }

    public function ajax_submit_rsvp() {
        $this->verify_public_nonce();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public AJAX nonce verified by verify_public_nonce() before request processing.
        $event_id = isset( $_POST['event_id'] ) && is_string( $_POST['event_id'] ) ? absint( wp_unslash( $_POST['event_id'] ) ) : 0;
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public AJAX nonce verified by verify_public_nonce() before request processing.
        $token = isset( $_POST['invitee_token'] ) && is_string( $_POST['invitee_token'] ) ? sanitize_text_field( wp_unslash( $_POST['invitee_token'] ) ) : '';
        $invitee_id = $token ? absint( get_transient( 'gatherflow_invitee_token_' . $token ) ) : 0;
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public AJAX nonce verified by verify_public_nonce() before request processing.
        $status = isset( $_POST['rsvp_status'] ) && is_string( $_POST['rsvp_status'] ) ? sanitize_key( wp_unslash( $_POST['rsvp_status'] ) ) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public AJAX nonce verified by verify_public_nonce() before request processing.
        $first_name = isset( $_POST['first_name'] ) && is_string( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['first_name'] ) ) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public AJAX nonce verified by verify_public_nonce() before request processing.
        $last_name = isset( $_POST['last_name'] ) && is_string( $_POST['last_name'] ) ? sanitize_text_field( wp_unslash( $_POST['last_name'] ) ) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public AJAX nonce verified by verify_public_nonce() before request processing.
        $organization = isset( $_POST['organization'] ) && is_string( $_POST['organization'] ) ? sanitize_text_field( wp_unslash( $_POST['organization'] ) ) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Public AJAX nonce verified by verify_public_nonce() before request processing. The array is unslashed here and every accepted field is sanitized by sanitize_additional_answers() before storage.
        $additional_raw = isset( $_POST['additional'] ) && is_array( $_POST['additional'] ) ? wp_unslash( $_POST['additional'] ) : array();

        if ( ! $invitee_id ) { $this->public_session_expired(); }
        if ( ! in_array( $status, array( 'attending', 'not_attending' ), true ) || ! $first_name || ! $last_name ) {
            wp_send_json_error( array( 'message' => 'Please complete all required fields and select a response.' ) );
        }

        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Registration and referral operations require current event-scoped guest data for identity, duplicate checks and RSVP updates.
        $invitee = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d AND event_id = %d AND active = 1", $this->invitees_table, $invitee_id, $event_id ) );
        $event = $this->get_event( $event_id );
        if ( ! $invitee || ! $event || 'published' !== $event->status || ! $this->invitee_session_matches( $token, $invitee ) ) {
            $this->public_session_expired();
        }
        $registration_state = $this->registration_state( $event );
        if ( 'open' !== $registration_state ) {
            wp_send_json_error( array( 'message' => $this->registration_notice( $event, $registration_state ) ) );
        }

        $additional = $this->sanitize_additional_answers( $event, $additional_raw, $status );
        if ( is_wp_error( $additional ) ) { wp_send_json_error( array( 'message' => $additional->get_error_message() ) ); }

        $data_changed = (
            trim( $first_name ) !== trim( $invitee->first_name ) ||
            trim( $last_name ) !== trim( $invitee->last_name ) ||
            trim( $organization ) !== trim( $invitee->organization )
        );
        $now = current_time( 'mysql' );

        $lock=$this->foa_event_lock($event_id);
        if(!$lock) wp_send_json_error(array('message'=>'Registration is busy. Please try again.'),503);
        $event=$this->get_event($event_id);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Registration and referral operations require current event-scoped guest data for identity, duplicate checks and RSVP updates.
        $invitee=$wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d AND event_id=%d AND active=1",$this->invitees_table, $invitee_id,$event_id));
        if(!$event || 'published'!==$event->status || !$invitee || !$this->invitee_session_matches($token,$invitee)){
            $this->foa_event_unlock($lock); $this->public_session_expired();
        }
        if('open'!==$this->registration_state($event)){
            $this->foa_event_unlock($lock); wp_send_json_error(array('message'=>$this->registration_notice($event,$this->registration_state($event))));
        }
        $previous_full=false;
        if($this->foa_open_rsvp($event)){
            $previous_full=$this->event_capacity_reached($event);
            if($wpdb->last_error){$this->foa_event_unlock($lock);wp_send_json_error(array('message'=>'Registration is temporarily unavailable.'),503);}
        }
        if($this->foa_open_rsvp($event) && 'attending'===$status && 'attending'!==$invitee->rsvp_status){
            $confirmed=$this->confirmed_attendee_count($event_id);
            $this->wl_refresh($event_id);
            if($wpdb->last_error || $confirmed>=max(1,(int)$event->capacity) || $this->wl_blocked($event,$invitee->email_normalized)){
                $this->foa_event_unlock($lock);
                wp_send_json_error(array('message'=>'This event has reached its registration capacity. Please contact the event organizer.'));
            }
        }
        $ack48=$this->safety_policy($event_id)['ack'];
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public AJAX nonce verified by verify_public_nonce() before request processing.
        if($ack48 && empty($_POST['foa_acknowledge'])){
            $this->foa_event_unlock($lock);wp_send_json_error(['message'=>'Please acknowledge the privacy notice before submitting.']);
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Registration and referral operations require current event-scoped guest data for identity, duplicate checks and RSVP updates.
        $rsvp_saved = $wpdb->update(
            $this->invitees_table,
            array(
                'updated_first_name'   => $data_changed ? $first_name : null,
                'updated_last_name'    => $data_changed ? $last_name : null,
                'updated_organization' => $data_changed ? $organization : null,
                'data_change_flag'     => $data_changed ? 1 : 0,
                'rsvp_status'          => $status,
                'response_at'          => $now,
                'additional_answers'   => wp_json_encode( $additional ),
                'updated_at'           => $now,
            ),
            array( 'id' => $invitee_id, 'event_id' => $event_id, 'email_normalized' => $invitee->email_normalized, 'manage_token' => $invitee->manage_token ),
            array( '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' ),
            array( '%d', '%d', '%s', '%s' )
        );
        if($ack48 && $rsvp_saved){
            $ack=get_option('foa_ack_'.$event_id,[]);$ack[$invitee_id]=gmdate('c');update_option('foa_ack_'.$event_id,$ack,false);
        }
        $this->foa_event_unlock($lock);
        if ( false === $rsvp_saved ) {
            $ref = $this->record_public_failure( 'rsvp_database_error', $this->public_action_name() );
            wp_send_json_error( array( 'code' => 'freedomofassembly_technical_failure', 'message' => 'We could not save your response. Please try again.', 'reference' => $ref ), 500 );
        }
        if ( 0 === $rsvp_saved ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Registration and referral operations require current event-scoped guest data for identity, duplicate checks and RSVP updates.
            $current = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d AND event_id = %d AND active = 1", $this->invitees_table, $invitee_id, $event_id ) );
            if ( ! $current || $current->email_normalized !== $invitee->email_normalized || ! $this->invitee_session_matches( $token, $current ) ) { $this->public_session_expired(); }
            if ( $current->rsvp_status !== $status || $current->response_at !== $now ) { $this->public_session_expired(); }
        }

        $this->foa_capacity_alert($event,$previous_full);
        $email_sent = 0;
        // A positive public RSVP always triggers the saved confirmation template.
        // This is intentionally independent of whether the invitation was sent by
        // WordPress, Outlook/Word mail merge or as a one-off invitation.
        if ( 'attending' === $status ) {
            $email_sent = $this->send_confirmation_email( $event, $invitee, $first_name, $last_name, $organization ) ? 1 : 0;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Registration and referral operations require current event-scoped guest data for identity, duplicate checks and RSVP updates.
        $wpdb->insert(
            $this->responses_table,
            array(
                'event_id'                  => $event_id,
                'invitee_id'                => $invitee_id,
                'rsvp_status'               => $status,
                'submitted_first_name'      => $first_name,
                'submitted_last_name'       => $last_name,
                'submitted_organization'    => $organization,
                'source'                    => 'public',
                'confirmation_email_sent'   => $email_sent,
                'additional_answers'         => wp_json_encode( $additional ),
                'created_at'                => $now,
            )
        );

        $this->send_internal_response_notification( $event, $invitee, $status, $first_name, $last_name, $organization, $additional );

        // Keep the short-lived edit token available so the attendee can make another change during the same session.
        $referral_state = $this->referral_public_state( $event );

        wp_send_json_success(
            array(
                'status'      => $status,
                'googleUrl'   => $this->google_calendar_url( $event ),
                'outlookUrl'  => $this->outlook_calendar_url( $event ),
                'icsUrl'      => $this->ics_url( $event ),
                'manageUrl'   => $this->manage_rsvp_url( $event, $invitee ),
                'emailSent'   => (bool) $email_sent,
                'emailNotice' => 'attending' !== $status ? '' : ( 'disabled' === $this->alpha_mail_mode() ? 'Your response is saved. Email notifications are disabled.' : ( $email_sent ? ( 'test' === $this->alpha_mail_mode() ? 'Your response is saved. Confirmation submitted to the controlled test inbox.' : 'Your response is saved. Confirmation submitted to the mail service.' ) : 'Your response is saved, but confirmation email could not be sent.' ) ),
                'referralMode'      => $referral_state['mode'],
                'referralAvailable' => (bool) $referral_state['available'],
                'capacityReached'   => (bool) $referral_state['capacityReached'],
                'reasonEnabled'     => (bool) $referral_state['reasonEnabled'],
                'reasonRequired'    => (bool) $referral_state['reasonRequired'],
                'reasonQuestion'    => (string) $referral_state['reasonQuestion'],
            )
        );
    }

    public function ajax_submit_referral() {
        $this->verify_public_nonce();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public AJAX nonce verified by verify_public_nonce() before request processing.
        $event_id = absint( $_POST['event_id'] ?? 0 );
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public AJAX nonce verified by verify_public_nonce() before request processing.
        $token = (isset($_POST['invitee_token']) && is_string($_POST['invitee_token']) ? sanitize_text_field(wp_unslash($_POST['invitee_token'])) : '');
        $source_invitee_id = $token ? absint( get_transient( 'gatherflow_invitee_token_' . $token ) ) : 0;
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public AJAX nonce verified by verify_public_nonce() before request processing.
        $first_name = (isset($_POST['referral_first_name']) && is_string($_POST['referral_first_name']) ? sanitize_text_field(wp_unslash($_POST['referral_first_name'])) : '');
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public AJAX nonce verified by verify_public_nonce() before request processing.
        $last_name = (isset($_POST['referral_last_name']) && is_string($_POST['referral_last_name']) ? sanitize_text_field(wp_unslash($_POST['referral_last_name'])) : '');
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public AJAX nonce verified by verify_public_nonce() before request processing.
        $organization = (isset($_POST['referral_organization']) && is_string($_POST['referral_organization']) ? sanitize_text_field(wp_unslash($_POST['referral_organization'])) : '');
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Public AJAX nonce verified by verify_public_nonce() before request processing. normalize_email() validates the complete address without rewriting invalid addresses.
        $email = $this->normalize_email( isset($_POST['referral_email']) && is_string($_POST['referral_email']) ? wp_unslash($_POST['referral_email']) : '' );
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public AJAX nonce verified by verify_public_nonce() before request processing.
        $referral_reason = (isset($_POST['referral_reason']) && is_string($_POST['referral_reason']) ? sanitize_textarea_field(wp_unslash($_POST['referral_reason'])) : '');
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public AJAX nonce verified by verify_public_nonce() before request processing.
        $acknowledged = ! empty( $_POST['business_purpose_acknowledged'] );
        if ( ! $source_invitee_id ) { $this->public_session_expired(); }
        if ( ! $first_name || ! $last_name || ! $organization || ! is_email( $email ) ) {
            wp_send_json_error( array( 'message' => 'Please provide the attendee’s first name, last name, company / organization and a valid business email address.' ) );
        }
        if ( ! $acknowledged ) {
            wp_send_json_error( array( 'message' => 'Please confirm the business-purpose and contact-information acknowledgement before submitting.' ) );
        }
        $event = $this->get_event( $event_id );
        if ( ! $event || 'published' !== $event->status ) { wp_send_json_error( array( 'message' => 'Event not found.' ) ); }
        if ( 'open' !== $this->registration_state( $event ) ) {
            wp_send_json_error( array( 'message' => $this->registration_notice( $event, $this->registration_state( $event ) ) ) );
        }
        if ( 'invitation_only' !== ( $event->registration_access ?? 'invitation_only' ) ) {
            wp_send_json_error( array( 'message' => 'Attendee referrals are available only to verified invitees for invitation-only events.' ) );
        }
        $mode = sanitize_key( $event->guest_referral_mode ?? 'neither' );
        if ( ! in_array( $mode, array( 'nominate', 'invite' ), true ) ) {
            wp_send_json_error( array( 'message' => 'Attendee referrals are not enabled for this event.' ) );
        }
        $referral_state = $this->referral_public_state( $event );
        if ( ! empty( $referral_state['reasonRequired'] ) && '' === trim( $referral_reason ) ) {
            wp_send_json_error( array( 'message' => 'Please provide the requested reason before submitting.' ) );
        }
        if ( empty( $referral_state['reasonEnabled'] ) ) { $referral_reason = ''; }
        $referral_state = $this->referral_public_state( $event );
        if ( 'invite' === $mode && $this->event_capacity_reached( $event ) ) {
            wp_send_json_error( array( 'message' => 'This event has reached its current capacity and additional attendee invitations are no longer available.' ) );
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Registration and referral operations require current event-scoped guest data for identity, duplicate checks and RSVP updates.
        $source_invitee = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d AND event_id = %d AND active = 1", $this->invitees_table, $source_invitee_id, $event_id ) );
        if ( ! $source_invitee || ! $this->invitee_session_matches( $token, $source_invitee ) ) {
            $this->public_session_expired();
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Registration and referral operations require current event-scoped guest data for identity, duplicate checks and RSVP updates.
        $existing_invitee = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE event_id = %d AND email_normalized = %s AND active = 1 LIMIT 1", $this->invitees_table, $event_id, $email ) );
        if ( $existing_invitee ) {
            wp_send_json_error( array( 'message' => 'This person is already on the event invitation list.' ) );
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Registration and referral operations require current event-scoped guest data for identity, duplicate checks and RSVP updates.
        $existing_referral = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE event_id = %d AND email_normalized = %s AND status IN ('pending','approved','invited','invite_failed') ORDER BY id DESC LIMIT 1", $this->referrals_table, $event_id, $email ) );
        if ( $existing_referral ) {
            wp_send_json_error( array( 'message' => 'This person has already been nominated or invited for this event.' ) );
        }
        $source_first = ! empty( $source_invitee->updated_first_name ) ? $source_invitee->updated_first_name : $source_invitee->first_name;
        $source_last = ! empty( $source_invitee->updated_last_name ) ? $source_invitee->updated_last_name : $source_invitee->last_name;
        $source_contacts = $this->resolve_invitee_source_contacts( $source_invitee );
        $primary_source = $source_contacts ? reset( $source_contacts ) : array();
        $now = current_time( 'mysql' );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Registration and referral operations require current event-scoped guest data for identity, duplicate checks and RSVP updates.
        $inserted = $wpdb->insert( $this->referrals_table, array(
            'event_id'                     => $event_id,
            'source_invitee_id'            => $source_invitee_id,
            'referral_type'                => $mode,
            'first_name'                   => $first_name,
            'last_name'                    => $last_name,
            'organization'                 => $organization,
            'email'                        => $email,
            'email_normalized'             => $email,
            'referred_by_name'             => trim( $source_first . ' ' . $source_last ),
            'referred_by_email'            => sanitize_email( $source_invitee->email ),
            'source_contact_name'          => sanitize_text_field( $primary_source['name'] ?? '' ),
            'source_contact_email'         => sanitize_email( $primary_source['email'] ?? '' ),
            'source_contact_user_id'       => absint( $primary_source['user_id'] ?? 0 ),
            'business_purpose_acknowledged'=> 1,
            'referral_reason'              => $referral_reason,
            'status'                       => 'nominate' === $mode ? 'pending' : 'processing',
            'created_at'                   => $now,
            'updated_at'                   => $now,
        ) );
        if ( ! $inserted ) {
            wp_send_json_error( array( 'message' => 'The referral could not be recorded. Please try again or contact the event team.' ) );
        }
        $referral = $this->get_referral( (int) $wpdb->insert_id );
        if ( 'nominate' === $mode ) {
            $this->send_referral_notification( $event, $referral, $source_invitee, 'nomination', false );
            wp_send_json_success( array(
                'mode' => 'nominate',
                'message' => sprintf( 'Thank you. %s %s has been nominated for this event. The nomination will be reviewed. If approved and event limitations allow, %s %s will receive an invitation at %s.', $first_name, $last_name, $first_name, $last_name, $email ),
            ) );
        }
        $created = $this->create_invitee_from_referral( $event, $referral, true );
        if ( is_wp_error( $created ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Registration and referral operations require current event-scoped guest data for identity, duplicate checks and RSVP updates.
            $wpdb->update( $this->referrals_table, array( 'status' => 'invite_failed', 'review_note' => $created->get_error_message(), 'updated_at' => current_time( 'mysql' ) ), array( 'id' => (int) $referral->id ) );
            wp_send_json_error( array( 'message' => $created->get_error_message() ) );
        }
        $invitee = $created['invitee'];
        $email_sent = ! empty( $created['email_sent'] );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Registration and referral operations require current event-scoped guest data for identity, duplicate checks and RSVP updates.
        $wpdb->update( $this->referrals_table, array(
            'status'                   => $email_sent ? 'invited' : 'invite_failed',
            'created_invitee_id'       => $invitee ? (int) $invitee->id : 0,
            'invitation_email_sent'    => $email_sent ? 1 : 0,
            'invitation_email_sent_at' => $email_sent ? current_time( 'mysql' ) : null,
            'updated_at'               => current_time( 'mysql' ),
        ), array( 'id' => (int) $referral->id ) );
        $referral = $this->get_referral( (int) $referral->id );
        $this->send_referral_notification( $event, $referral, $source_invitee, 'invitation', $email_sent );
        if ( ! $email_sent ) {
            wp_send_json_error( array( 'message' => sprintf( '%s %s was added to the event list, but WordPress did not confirm that the invitation email was accepted for delivery. The event team has been notified.', $first_name, $last_name ) ) );
        }
        wp_send_json_success( array(
            'mode' => 'invite',
            'message' => sprintf( 'Thank you. %s %s will be receiving an invitation to %s.', $first_name, $last_name, $email ),
        ) );
    }

    private function calendar_datetimes( $event ) {
        try {
            $tz = new DateTimeZone( $event->timezone );
            $start = new DateTimeImmutable( $event->event_date . ' ' . $event->start_time, $tz );
            $end = new DateTimeImmutable( $event->event_date . ' ' . $event->end_time, $tz );
            return array( $start, $end );
        } catch ( Exception $e ) {
            return array( null, null );
        }
    }

    private function google_calendar_url( $event ) {
        list( $start, $end ) = $this->calendar_datetimes( $event );
        if ( ! $start || ! $end ) {
            return '#';
        }
        $dates = $start->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Ymd\THis\Z' ) . '/' . $end->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Ymd\THis\Z' );
        return add_query_arg(
            array(
                'action'   => 'TEMPLATE',
                'text'     => $event->title,
                'dates'    => $dates,
                'details'  => $event->venue . ' — ' . $event->address,
                'location' => $event->venue . ', ' . $event->address,
                'ctz'      => $event->timezone,
            ),
            'https://calendar.google.com/calendar/render'
        );
    }

    private function outlook_calendar_url( $event ) {
        list( $start, $end ) = $this->calendar_datetimes( $event );
        if ( ! $start || ! $end ) {
            return '#';
        }
        return add_query_arg(
            array(
                'path'     => '/calendar/action/compose',
                'rru'      => 'addevent',
                'subject'  => $event->title,
                'startdt'  => $start->format( DateTimeInterface::ATOM ),
                'enddt'    => $end->format( DateTimeInterface::ATOM ),
                'body'     => $event->venue . ' — ' . $event->address,
                'location' => $event->venue . ', ' . $event->address,
            ),
            'https://outlook.office.com/calendar/0/deeplink/compose'
        );
    }

    public function download_ics() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only publication-checked calendar download.
        $event_id = isset( $_GET['event_id'] ) ? absint( $_GET['event_id'] ) : 0;
        $event = $this->get_event( $event_id );
        if ( ! $event || 'published' !== $event->status ) {
            wp_die( 'Event not found.', '', array( 'response' => 404 ) );
        }
        list( $start, $end ) = $this->calendar_datetimes( $event );
        if ( ! $start || ! $end ) {
            wp_die( 'Invalid event date.', 500 );
        }
        $uid = 'freedomofassembly-event-' . $event->id . '@' . wp_parse_url( home_url(), PHP_URL_HOST );
        $escape = function( $text ) {
            return str_replace( array( "\\", ";", ",", "\r\n", "\n", "\r" ), array( "\\\\", "\\;", "\\,", "\\n", "\\n", "\\n" ), (string) $text );
        };
        $ics = "BEGIN:VCALENDAR\r\n";
        $ics .= "VERSION:2.0\r\n";
        $ics .= "PRODID:-//the event organizer//Freedom of Assembly//EN\r\n";
        $ics .= "CALSCALE:GREGORIAN\r\n";
        $ics .= "METHOD:PUBLISH\r\n";
        $ics .= "BEGIN:VEVENT\r\n";
        $ics .= 'UID:' . $uid . "\r\n";
        $ics .= 'DTSTAMP:' . gmdate( 'Ymd\THis\Z' ) . "\r\n";
        $ics .= 'DTSTART:' . $start->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Ymd\THis\Z' ) . "\r\n";
        $ics .= 'DTEND:' . $end->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Ymd\THis\Z' ) . "\r\n";
        $ics .= 'SUMMARY:' . $escape( $event->title ) . "\r\n";
        $ics .= 'LOCATION:' . $escape( $event->venue . ', ' . $event->address ) . "\r\n";
        $ics .= 'DESCRIPTION:' . $escape( $event->venue . ' — ' . $event->address ) . "\r\n";
        $ics .= "BEGIN:VALARM\r\n";
        $ics .= "TRIGGER:-PT1H\r\n";
        $ics .= "ACTION:DISPLAY\r\n";
        $ics .= 'DESCRIPTION:' . $escape( $event->title . ' begins in one hour.' ) . "\r\n";
        $ics .= "END:VALARM\r\n";
        $ics .= "END:VEVENT\r\n";
        $ics .= "END:VCALENDAR\r\n";

        nocache_headers();
        header( 'Content-Type: text/calendar; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $event->slug ?: 'freedomofassembly-event' ) . '.ics"' );
        echo $ics; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    }

    private function email_token_values( $event, $invitee = null, $context = 'html' ) {
        $first_name = '';
        $last_name = '';
        $organization = '';
        $email = '';

        if ( $invitee ) {
            $first_name = ! empty( $invitee->updated_first_name ) ? $invitee->updated_first_name : ( $invitee->first_name ?? '' );
            $last_name = ! empty( $invitee->updated_last_name ) ? $invitee->updated_last_name : ( $invitee->last_name ?? '' );
            $organization = ! empty( $invitee->updated_organization ) ? $invitee->updated_organization : ( $invitee->organization ?? '' );
            $email = $invitee->email ?? '';
        }

        $legal_settings = $this->legal_settings();
        $privacy_url = $legal_settings['privacy_url'];
        $event_url = $this->event_page_url( $event );
        $reply_email = ! empty( $event->reply_to_email ) && is_email( $event->reply_to_email ) ? $event->reply_to_email : '';
        $full_name = trim( $first_name . ' ' . $last_name );

        $values = array(
            '{first_name}'     => $first_name,
            '{last_name}'      => $last_name,
            '{full_name}'      => $full_name,
            '{organization}'   => $organization,
            '{email}'          => $email,
            '{event_name}'     => $event->title,
            '{event_date}'     => $this->format_event_date( $event ),
            '{event_time}'     => $this->format_event_time( $event ),
            '{venue}'          => $event->venue,
            '{event_address}'  => $event->address,
            '{rsvp_link}'             => $event_url,
            '{event_link}'            => $event_url,
            '{manage_rsvp_link}'      => $invitee ? $this->manage_rsvp_url( $event, $invitee ) : $event_url,
            '{unsubscribe_link}'       => $invitee ? $this->unsubscribe_page_url( $invitee ) : $this->unsubscribe_page_url(),
            '{google_calendar_link}'  => $this->google_calendar_url( $event ),
            '{outlook_calendar_link}' => $this->outlook_calendar_url( $event ),
            '{ics_link}'              => $this->ics_url( $event ),
            '{privacy_link}'          => $privacy_url,
            '{privacy_notice}'        => $legal_settings['privacy_link_text'],
            '{terms_of_use}'          => $legal_settings['terms_link_text'],
            '{terms_link}'            => $legal_settings['terms_url'],
            '{group_website}'         => $legal_settings['group_website_link_text'],
            '{website_link}'          => $legal_settings['group_website_url'],
            '{reply_to_email}'        => $reply_email,
        );

        if ( 'html' !== $context ) {
            return $values;
        }

        foreach ( $values as $token => $value ) {
            if ( in_array( $token, array( '{rsvp_link}', '{event_link}', '{manage_rsvp_link}', '{unsubscribe_link}', '{google_calendar_link}', '{outlook_calendar_link}', '{ics_link}' ), true ) ) {
                $values[ $token ] = esc_url( $value );
            } elseif ( in_array( $token, array( '{privacy_link}', '{privacy_notice}' ), true ) ) {
                $values[ $token ] = $this->legal_link_html( 'privacy', true );
            } elseif ( in_array( $token, array( '{terms_of_use}', '{terms_link}' ), true ) ) {
                $values[ $token ] = $this->legal_link_html( 'terms', true );
            } elseif ( in_array( $token, array( '{group_website}', '{website_link}' ), true ) ) {
                $values[ $token ] = esc_html( $value );
            } else {
                $values[ $token ] = esc_html( $value );
            }
        }

        return $values;
    }

    private function replace_email_tokens( $content, $event, $invitee = null, $context = 'html' ) {
        $result = strtr( (string) $content, $this->email_token_values( $event, $invitee, $context ) );
        // Remove unsupported token-like placeholders rather than exposing them in a live email.
        $result = preg_replace( '/\{[a-zA-Z0-9_]+\}/', '', $result );
        if ( 'html' !== $context ) {
            $result = wp_strip_all_tags( $result );
            $result = preg_replace( '/\s+([,.;:!?])/', '$1', $result );
            $result = preg_replace( '/[ \t]+/', ' ', $result );
        }
        return trim( $result );
    }

    private function email_greeting_html( $event, $invitee, $type = 'invitation' ) {
        $mode_field = 'confirmation' === $type ? 'confirmation_greeting_mode' : 'invitation_greeting_mode';
        $text_field = 'confirmation' === $type ? 'confirmation_greeting' : 'invitation_greeting';
        $default_mode = 'confirmation' === $type ? 'none' : 'first_name';
        $mode = ! empty( $event->{$mode_field} ) ? sanitize_key( $event->{$mode_field} ) : $default_mode;
        if ( 'none' === $mode ) { return ''; }
        $template = 'custom' === $mode ? (string) ( $event->{$text_field} ?? '' ) : '{first_name},';
        $rendered = $this->replace_email_tokens( $template, $event, $invitee, 'text' );
        // A missing name must not leave a punctuation-only greeting.
        if ( '' === trim( preg_replace( '/[^\p{L}\p{N}]+/u', '', $rendered ) ) ) { return ''; }
        return '<p style="margin:0 0 16px">' . esc_html( $rendered ) . '</p>';
    }

    private function email_legal_html( $event, $invitee = null ) {
        $settings = $this->legal_settings();
        $text = $this->replace_email_tokens( $settings['email_disclaimer'], $event, $invitee, 'html' );
        return wp_kses_post( $this->brand_no_wrap_html( nl2br( $text ), true ) );
    }

    private function email_shell( $heading, $body, $event, $button_text = '', $button_url = '', $link_venue = true, $invitee = null, $post_button_body = '', $calendar_links = array(), $greeting_html = '', $marketing = false, $email_type = 'invitation' ) {
        $email_type = in_array( sanitize_key( $email_type ), array( 'invitation', 'confirmation', 'reminder', 'verification' ), true ) ? sanitize_key( $email_type ) : 'invitation';
        $heading = $this->replace_email_tokens( $heading, $event, $invitee, 'text' );
        $body = $this->brand_no_wrap_html( $this->replace_email_tokens( wp_kses_post( $body ), $event, $invitee, 'html' ), true );
        $button_text = $this->replace_email_tokens( $button_text, $event, $invitee, 'text' );
        $button_url = $this->replace_email_tokens( $button_url, $event, $invitee, 'text' );
        $greeting_html = $this->brand_no_wrap_html( wp_kses_post( $greeting_html ), true );
        $post_button_body = $this->brand_no_wrap_html( $this->replace_email_tokens( wp_kses_post( $post_button_body ), $event, $invitee, 'html' ), true );

        $outer_bg = sanitize_hex_color( $event->email_outer_background_color ?? '' ) ?: '#f2f4f6';
        $card_bg = sanitize_hex_color( $event->email_card_background_color ?? '' ) ?: '#ffffff';
        $header_bg = sanitize_hex_color( $event->email_header_background_color ?? '' ) ?: '#061c2b';
        $header_text = sanitize_hex_color( $event->email_header_text_color ?? '' ) ?: '#ffffff';
        $heading_color = sanitize_hex_color( $event->email_heading_color ?? '' ) ?: '#061c2b';
        $body_color = sanitize_hex_color( $event->email_body_text_color ?? '' ) ?: '#263746';
        $button_bg = sanitize_hex_color( $event->email_button_background_color ?? '' ) ?: '#00aacc';
        $button_hover = sanitize_hex_color( $event->email_button_hover_color ?? '' ) ?: '#008fa8';
        $button_text_color = sanitize_hex_color( $event->email_button_text_color ?? '' ) ?: '#ffffff';
        $divider_color = sanitize_hex_color( $event->email_divider_color ?? '' ) ?: '#d9e1e5';
        $footer_bg = sanitize_hex_color( $event->email_footer_background_color ?? '' ) ?: '#eef1f3';
        $footer_text = sanitize_hex_color( $event->email_footer_text_color ?? '' ) ?: '#576672';
        $heading_preset = $event->email_heading_font ?? 'sans';
        $heading_font = $this->font_stack( $heading_preset, 'sans' );
        $heading_face = $this->email_font_face( $heading_preset, 'sans' );
        $body_font = $this->font_stack( $event->email_body_font ?? 'sans', 'sans' );
        $button_font = $this->font_stack( $event->email_button_font ?? 'sans', 'sans' );
        $logo_width = isset( $event->email_logo_max_width ) ? max( 80, min( 400, (int) $event->email_logo_max_width ) ) : 250;

        $date_line = esc_html( $this->format_event_date( $event ) );
        $time_line = esc_html( $this->format_event_time( $event ) );
        $date_html = $date_line ? '<p style="font-weight:700;margin:0 0 3px;color:' . esc_attr( $body_color ) . ';font-family:' . esc_attr( $body_font ) . '">' . $date_line . '</p>' : '';
        $time_html = $time_line ? '<p style="font-weight:700;margin:0 0 8px;color:' . esc_attr( $body_color ) . ';font-family:' . esc_attr( $body_font ) . '">' . $time_line . '</p>' : '';
        $venue_line = $this->brand_text_html( implode(', ', array_filter(array(trim((string)$event->venue),trim((string)$event->address)))), true );
        // Keep the venue and address visible without adding an additional email link.
        $venue_html = $venue_line;

        $header_content = '<span style="font-size:18px;font-weight:700;color:' . esc_attr( $header_text ) . '"><span style="white-space:nowrap">' . esc_html(get_option('gatherflow_brand_snapshot_'.(int)$event->id,array())['brand']['name'] ?? 'EVENT ORGANIZER') . '</span></span>';
        if ( ! empty( $event->email_logo_id ) ) {
            $logo_src = wp_get_attachment_image_src( (int) $event->email_logo_id, 'full' );
            if ( $logo_src && ! empty( $logo_src[0] ) ) {
                $logo_url           = $logo_src[0];
                $source_logo_width  = max( 1, (int) $logo_src[1] );
                $source_logo_height = max( 1, (int) $logo_src[2] );
                $render_logo_width  = min( $logo_width, $source_logo_width );
                $render_logo_height = max( 1, (int) round( $render_logo_width * $source_logo_height / $source_logo_width ) );

                // Keep the header compact without distorting the logo's native aspect ratio.
                if ( $render_logo_height > 90 ) {
                    $render_logo_height = 90;
                    $render_logo_width  = max( 1, (int) round( 90 * $source_logo_width / $source_logo_height ) );
                }

                $header_content = '<table role="presentation" cellpadding="0" cellspacing="0" border="0" align="center"><tr><td align="center"><img src="' . esc_url( $logo_url ) . '" alt="the event organizer" width="' . esc_attr( $render_logo_width ) . '" height="' . esc_attr( $render_logo_height ) . '" style="display:block;width:' . esc_attr( $render_logo_width ) . 'px;height:auto;max-width:100%;border:0;outline:none;text-decoration:none;-ms-interpolation-mode:bicubic"></td></tr></table>';
            }
        }

        $banner = '';
        $banner_id_field = $email_type . '_banner_id';
        $banner_alt_field = $email_type . '_banner_alt_text';
        $banner_id = ! empty( $event->{$banner_id_field} ) ? (int) $event->{$banner_id_field} : (int) ($this->foa_sponsors($event)['header'] ?? ($event->email_banner_id ?? 0));
        if ( $banner_id ) {
            $banner_url = wp_get_attachment_image_url( $banner_id, 'medium_large' );
            if ( $banner_url ) {
                $banner_alt = ! empty( $event->{$banner_alt_field} ) ? $event->{$banner_alt_field} : (string) ( $event->email_banner_alt_text ?? '' );
                $banner = '<tr><td style="padding:0"><img src="' . esc_url( $banner_url ) . '" alt="' . esc_attr( $banner_alt ) . '" width="600" style="display:block;width:100%;max-width:600px;height:auto;border:0"></td></tr>';
            }
        }

        $button = '';
        if ( $button_text && $button_url ) {
            $button = '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:28px 0 0"><tr><td bgcolor="' . esc_attr( $button_bg ) . '" style="border-radius:3px"><a class="freedomofassembly-email-button" href="' . esc_url( $button_url ) . '" style="display:inline-block;background:' . esc_attr( $button_bg ) . ';color:' . esc_attr( $button_text_color ) . ';text-decoration:none;padding:13px 22px;border-radius:3px;font-weight:700;font-family:' . esc_attr( $button_font ) . '">' . $this->brand_text_html( $button_text, true ) . '</a></td></tr></table>';
        }

        $calendar_actions = '';
        if ( ! empty( $calendar_links ) ) {
            $calendar_actions = '<div style="margin-top:28px"><p style="font-weight:700;margin:0 0 10px;color:' . esc_attr( $body_color ) . ';font-family:' . esc_attr( $body_font ) . '">Add to your calendar</p><table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr>';
            foreach ( $calendar_links as $calendar_label => $calendar_url ) {
                if ( ! $calendar_url ) { continue; }
                $calendar_actions .= '<td style="padding:0 8px 8px 0"><a href="' . esc_url( $calendar_url ) . '" style="display:inline-block;border:1px solid ' . esc_attr( $divider_color ) . ';color:' . esc_attr( $body_color ) . ';text-decoration:none;padding:9px 12px;border-radius:3px;font-size:13px;font-weight:700;font-family:' . esc_attr( $button_font ) . '">' . esc_html( $calendar_label ) . '</a></td>';
            }
            $calendar_actions .= '</tr></table></div>';
        }

        $post_button_html = '';
        if ( '' !== trim( wp_strip_all_tags( $post_button_body ) ) ) {
            $post_button_html = '<div style="margin-top:24px;font-size:14px;line-height:1.55;color:' . esc_attr( $body_color ) . ';font-family:' . esc_attr( $body_font ) . '">' . wpautop( $post_button_body ) . '</div>';
        }
        $signoff_raw = ! empty( $event->email_signoff ) ? wp_kses_post( $event->email_signoff ) : "Sincerely,\nThe team at the event organizer";
        $signoff = $this->brand_no_wrap_html( wpautop( $this->replace_email_tokens( $signoff_raw, $event, $invitee, 'html' ) ), true );
        $legal = $this->email_legal_html( $event, $invitee );
        $unsubscribe_html = '';
        $unsubscribe_settings = $this->legal_settings();
        if ( $marketing && ! empty( $unsubscribe_settings['unsubscribe_enabled'] ) ) {
            $unsubscribe_url = $invitee && ! empty( $invitee->id ) ? $this->unsubscribe_page_url( $invitee ) : $this->unsubscribe_page_url();
            $unsubscribe_html = '<p style="margin:0 0 12px"><a href="' . esc_url( $unsubscribe_url ) . '" style="color:inherit;text-decoration:underline">' . esc_html( $unsubscribe_settings['unsubscribe_link_text'] ) . '</a></p>';
        }

        // Classic Outlook can inherit the body font into heading elements even
        // when the H1 has its own inline family. Repeat the heading family on
        // nested elements and provide the legacy face attribute as a fallback.
        $heading_html = '<h1 class="freedomofassembly-email-title" style="font-size:28px;line-height:1.2;margin:0 0 18px;color:' . esc_attr( $heading_color ) . ';font-family:' . esc_attr( $heading_font ) . ' !important;"><span style="font-family:' . esc_attr( $heading_font ) . ' !important;"><font face="' . esc_attr( $heading_face ) . '" style="font-family:' . esc_attr( $heading_font ) . ' !important;">' . $this->brand_text_html( $heading, true ) . '</font></span></h1>';

        return '<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><style>.freedomofassembly-email-button:hover{background:' . esc_attr( $button_hover ) . '!important}@media only screen and (max-width:620px){.freedomofassembly-email-pad{padding-left:22px!important;padding-right:22px!important}.freedomofassembly-email-title{font-size:25px!important}}</style></head><body style="margin:0;background:' . esc_attr( $outer_bg ) . ';font-family:' . esc_attr( $body_font ) . ';color:' . esc_attr( $body_color ) . '"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:' . esc_attr( $outer_bg ) . '"><tr><td align="center" style="padding:28px 12px"><table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;background:' . esc_attr( $card_bg ) . ';border-collapse:collapse"><tr><td align="center" style="background:' . esc_attr( $header_bg ) . ';color:' . esc_attr( $header_text ) . ';padding:24px 32px">' . $header_content . '</td></tr>' . $banner . '<tr><td class="freedomofassembly-email-pad" style="padding:36px 32px;background:' . esc_attr( $card_bg ) . ';color:' . esc_attr( $body_color ) . '">' . $heading_html . $greeting_html . '<div style="font-size:16px;line-height:1.6;color:' . esc_attr( $body_color ) . ';font-family:' . esc_attr( $body_font ) . '">' . wpautop( $body ) . '</div><div style="border-top:1px solid ' . esc_attr( $divider_color ) . ';margin:26px 0 22px"></div>' . $date_html . $time_html . '<p style="margin:0;color:' . esc_attr( $body_color ) . ';font-family:' . esc_attr( $body_font ) . '">' . $venue_html . '</p>' . $calendar_actions . $button . $post_button_html . '<div style="margin-top:28px;color:' . esc_attr( $body_color ) . ';font-family:' . esc_attr( $body_font ) . '">' . $signoff . '</div>' . $this->foa_sponsor_render($event,$email_type) . '</td></tr><tr><td class="freedomofassembly-email-pad" style="background:' . esc_attr( $footer_bg ) . ';padding:18px 32px;font-size:11px;line-height:1.5;color:' . esc_attr( $footer_text ) . '">' . $this->foa_social_links($event,true) . $unsubscribe_html . $legal . '</td></tr></table></td></tr></table></body></html>';
    }

    private function alpha_mail_mode() {
        $mode = get_option( 'gatherflow_alpha_mode', 'disabled' );
        return in_array( $mode, array( 'disabled', 'test', 'live' ), true ) ? $mode : 'disabled';
    }

    public function alpha_settings_page() {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Access denied.' ); }
        $mode = $this->alpha_mail_mode();
        echo '<div class="wrap"><h1>Freedom of Assembly — Mail Safety</h1><p>Uses WordPress mail and any configured SMTP connector. Test mode redirects plugin mail to one inbox; test messages may contain synthetic attendee links. Bulk queues are paused outside live mode.</p>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status message.
        if ( isset( $_GET['saved'] ) ) { echo '<div class="notice notice-info"><p>Settings saved. Check the selected mode below.</p></div>'; }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status message.
        if ( isset( $_GET['test_result'] ) ) { echo '<div class="notice notice-info"><p>' . esc_html( '1' === $_GET['test_result'] ? 'Test message accepted by WordPress mail; check your inbox.' : 'Test message not accepted or email disabled.' ) . '</p></div>'; }
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="freedomofassembly_alpha_settings">';
        wp_nonce_field( 'freedomofassembly_alpha_settings' );
        foreach ( array( 'disabled'=>'Disabled — no plugin mail', 'test'=>'Test — redirect all plugin mail', 'live'=>'Live — send to actual recipients' ) as $key=>$label ) { echo '<p><label><input type="radio" name="mode" value="' . esc_attr( $key ) . '" ' . checked( $mode, $key, false ) . '> ' . esc_html( $label ) . '</label></p>'; }
        echo '<p><label>Controlled test inbox <input type="email" name="recipient" value="' . esc_attr( get_option( 'gatherflow_alpha_recipient', '' ) ) . '"></label></p><p><label><input type="checkbox" name="confirm_live" value="1"> I explicitly authorize live email to actual recipients (required each time live mode is saved).</label></p><p><label>Registration email guidance (optional) <input class="regular-text" name="guidance" value="' . esc_attr( get_option( 'gatherflow_alpha_guidance', '' ) ) . '"></label></p><button class="button button-primary" name="operation" value="save">Save settings</button> <button class="button" name="operation" value="test">Send test using saved settings</button></form></div>';
    }

    public function save_alpha_settings() {
        if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'Access denied.' ); }
        check_admin_referer( 'freedomofassembly_alpha_settings' );
        $url = admin_url( 'admin.php?page=freedomofassembly-mail-safety' );
        if ( 'test' === (isset($_POST['operation']) && is_string($_POST['operation']) ? sanitize_key(wp_unslash($_POST['operation'])) : '') ) {
            $to = get_option( 'gatherflow_alpha_recipient', '' );
            $ok = is_email( $to ) && $this->alpha_mail( $to, 'Freedom of Assembly mail test', 'This is a controlled WordPress mail test.' );
            wp_safe_redirect( add_query_arg( 'test_result', $ok ? '1' : '0', $url ) ); exit;
        }
        $mode = sanitize_key( wp_unslash( $_POST['mode'] ?? '' ) );
        $to = sanitize_email( wp_unslash( $_POST['recipient'] ?? '' ) );
        if ( ! in_array( $mode, array( 'disabled', 'test', 'live' ), true ) || ( 'test' === $mode && ! is_email( $to ) ) || ( 'live' === $mode && empty( $_POST['confirm_live'] ) ) ) { wp_die( 'Invalid settings. Test mode requires a valid inbox; live mode requires explicit confirmation.' ); }
        update_option( 'gatherflow_alpha_recipient', $to );
        update_option( 'gatherflow_alpha_guidance', sanitize_text_field( wp_unslash( $_POST['guidance'] ?? '' ) ) );
        update_option( 'gatherflow_alpha_mode', $mode );
        wp_safe_redirect( add_query_arg( 'saved', '1', $url ) ); exit;
    }

    private function alpha_mail( $to, $subject, $message, $headers = array() ) {
        $mode = $this->alpha_mail_mode();
        if ( 'disabled' === $mode ) { $this->foundation_log($mode,'blocked'); return false; }
        if ( 'test' === $mode ) {
            $to = get_option( 'gatherflow_alpha_recipient', '' );
            if ( ! is_email( $to ) ) { return false; }
            $subject = '[TEST] ' . preg_replace('/^(?:\[TEST\]\s*|\[ALPHA TEST\]\s*)+/', '', $subject);
            $headers = array( 'Content-Type: text/html; charset=UTF-8' );
        }
        $ok = wp_mail( $to, $subject, $message, $headers );
        $this->foundation_log($mode,$ok?'submitted':'failed');
        return $ok;
    }

    private function mail_headers( $event = null, $invitee = null, $marketing = false ) {
        $headers = array( 'Content-Type: text/html; charset=UTF-8' );
        $reply_email = $event && ! empty( $event->reply_to_email ) ? sanitize_email( $event->reply_to_email ) : '';
        $reply_name  = $event && ! empty( $event->reply_to_name ) ? sanitize_text_field( $event->reply_to_name ) : 'Freedom of Assembly';
        if ( is_email( $reply_email ) ) {
            $headers[] = 'Reply-To: ' . $reply_name . ' <' . $reply_email . '>';
        }
        /*
         * v1.3.12: Do not add List-Unsubscribe headers through wp_mail().
         * WPO365's Microsoft Graph transport does not preserve the standard
         * List-Unsubscribe / List-Unsubscribe-Post headers when it constructs
         * the Graph JSON message. Freedom of Assembly therefore keeps the tested,
         * visible invitation-footer unsubscribe link as the authoritative
         * suppression path rather than introducing a second/custom Graph
         * transport that could diverge from WPO365.
         *
         * The existing POST-capable one-click endpoint is intentionally retained
         * for forward compatibility if the connector later exposes native
         * RFC 8058 support, but v1.3.12 does not advertise it in message headers.
         */
        // The connector authenticates delivery; Freedom of Assembly supplies the event From and Reply-To identity.
        return $headers;
    }

    private function notification_addresses( $value ) {
        $addresses = array();
        foreach ( preg_split( '/[,;\s]+/', (string) $value ) as $address ) {
            $address = sanitize_email( trim( $address ) );
            if ( is_email( $address ) ) { $addresses[] = $address; }
        }
        return array_values( array_unique( $addresses ) );
    }

    private function send_internal_response_notification( $event, $invitee, $status, $first_name, $last_name, $organization, $additional ) {
        $to = sanitize_email( $event->notification_to ?? '' );
        // Repair the legacy subdomain-derived RSVP notification address if it survives in stored data.
        if ( 'legacy@example.invalid' === strtolower( $to ) ) {
            $to = '';
        }
        if ( ! is_email( $to ) ) { return false; }
        $mode_labels = array( 'rsvp' => 'RSVP', 'interest' => 'interest submission', 'connect' => 'connection request', 'custom' => 'response' );
        $mode = $event->response_mode ?? 'rsvp';
        if ( 'rsvp' === $mode ) {
            $previous_status = $invitee->rsvp_status ?? 'no_response';
            $previous_is_response = in_array( $previous_status, array( 'attending', 'not_attending' ), true );
            $status_changed = $previous_is_response && $previous_status !== $status;
            $response_label = 'attending' === $status ? 'Accepted' : 'Declined';
            if ( $status_changed ) {
                $response_label = 'Changed/' . $response_label;
            }
            $subject = sprintf(
                '[Freedom of Assembly] New RSVP: %s %s - %s - %s',
                $first_name,
                $last_name,
                $response_label,
                wp_strip_all_tags( $event->title )
            );
        } else {
            $subject = sprintf( '[Freedom of Assembly] New %s: %s %s', $mode_labels[ $mode ] ?? 'response', $first_name, $last_name );
        }
        $lines = array(
            '<strong>Event:</strong> ' . esc_html( $event->title ),
            '<strong>Name:</strong> ' . esc_html( trim( $first_name . ' ' . $last_name ) ),
            '<strong>Organization:</strong> ' . esc_html( $organization ),
            '<strong>Email:</strong> ' . esc_html( $invitee->email ),
            '<strong>Response:</strong> ' . esc_html( 'attending' === $status ? ( 'rsvp' === $mode ? 'Attending' : 'Submitted / interested' ) : 'Not attending' ),
        );
        if ( ! empty( $additional ) ) {
            $lines[] = '<strong>Additional information:</strong><pre style="white-space:pre-wrap">' . esc_html( wp_json_encode( $additional, JSON_PRETTY_PRINT ) ) . '</pre>';
        }
        $headers = array( 'Content-Type: text/html; charset=UTF-8' );
        foreach ( $this->notification_addresses( $event->notification_cc ?? '' ) as $address ) { $headers[] = 'Cc: ' . $address; }
        foreach ( $this->notification_addresses( $event->notification_bcc ?? '' ) as $address ) { $headers[] = 'Bcc: ' . $address; }
        return $this->alpha_mail( $to, $subject, '<p>' . implode( '</p><p>', $lines ) . '</p>', $headers );
    }

    private function send_confirmation_email( $event, $invitee, $first_name, $last_name, $organization ) {
        $button_text = ! empty( $event->confirmation_button_text ) ? $event->confirmation_button_text : 'View or change RSVP';
        $instructions = ! empty( $event->confirmation_instructions ) ? $event->confirmation_instructions : 'Add the event to your calendar below. Should your plans change, use the View or change RSVP link or contact us at {reply_to_email}.';
        $post_actions = wp_kses_post( $instructions );
        if ( ! empty( $event->confirmation_post_rsvp ) ) {
            $post_actions .= "

" . wp_kses_post( $event->confirmation_post_rsvp );
        }
        $calendar_links = ( ! isset( $event->show_calendar_links ) || (int) $event->show_calendar_links ) ? array(
            'Google Calendar' => $this->google_calendar_url( $event ),
            'Outlook / Microsoft 365' => $this->outlook_calendar_url( $event ),
            'Download .ics' => $this->ics_url( $event ),
        ) : array();
        $greeting = $this->email_greeting_html( $event, $invitee, 'confirmation' );
        $html = $this->email_shell( $event->confirmation_heading, $event->confirmation_body, $event, $button_text, $this->manage_rsvp_url( $event, $invitee ), true, $invitee, $post_actions, $calendar_links, $greeting, false, 'confirmation' );
        $prefs=$this->admission($event->id);
        if($prefs['auto']&&$prefs['mode']==='ticket'&&$event->status==='published'&&($confirmed=$this->ticket_guest($event->id,$invitee->id))){
            $link='<p style="text-align:center;padding:16px"><a href="'.esc_url($this->ticket_url($confirmed)).'">View and download your admission ticket</a></p>';
            $html=str_replace('</body>',$link.'</body>',$html);
        }
        $subject = $this->replace_email_tokens( $event->confirmation_subject, $event, $invitee, 'text' );
        return $this->alpha_mail( $invitee->email, $subject, $html, $this->mail_headers( $event ) );
    }

    private function send_invitation_email( $event, $invitee ) {
        $body = wp_kses_post( (string) $event->invitation_body );
        $greeting = $this->email_greeting_html( $event, $invitee, 'invitation' );
        $button_text = ! empty( $event->invitation_button_text ) ? $event->invitation_button_text : 'RSVP';
        $html = $this->email_shell( $event->invitation_heading, $body, $event, $button_text, $this->event_page_url( $event ), false, $invitee, $event->invitation_post_rsvp ?? '', array(), $greeting, true, 'invitation' );
        $subject = $this->replace_email_tokens( $event->invitation_subject, $event, $invitee, 'text' );
        if ( $this->is_globally_suppressed( $invitee->email ) ) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
            $wpdb->update( $this->invitees_table, array( 'invitation_queued'=>0, 'invitation_last_error'=>'Globally unsubscribed', 'updated_at'=>current_time('mysql') ), array( 'id'=>(int)$invitee->id ) );
            return false;
        }
        $sent = $this->alpha_mail( $invitee->email, $subject, $html, $this->mail_headers( $event, $invitee, true ) );
        if ( $sent ) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
            $wpdb->update(
                $this->invitees_table,
                array( 'invitation_sent' => 1, 'invitation_sent_at' => current_time( 'mysql' ), 'invitation_sent_method' => 'wordpress', 'invitation_queued' => 0, 'invitation_last_error' => null, 'updated_at' => current_time( 'mysql' ) ),
                array( 'id' => $invitee->id ),
                array( '%d', '%s', '%s', '%d', '%s', '%s' ),
                array( '%d' )
            );
        }
        return $sent;
    }

    private function get_referral( $referral_id ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Registration and referral operations require current event-scoped guest data for identity, duplicate checks and RSVP updates.
        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d", $this->referrals_table, absint( $referral_id ) ) );
    }

    private function nomination_review_url( $referral ) {
        if ( ! $referral ) { return ''; }
        return $this->admin_url_for( 'freedomofassembly-invitees', array(
            'event_id'      => (int) $referral->event_id,
            'nomination_id' => (int) $referral->id,
        ) );
    }

    private function can_review_nomination( $referral, $user = null ) {
        if ( ! $referral || 'nominate' !== (string) $referral->referral_type || 'pending' !== (string) $referral->status ) { return false; }
        if ( null === $user ) { $user = wp_get_current_user(); }
        if ( ! ( $user instanceof WP_User ) || ! $user->exists() ) { return false; }
        $access = $this->event_access_for_user( $user );
        if ( 'event_admin' === $access ) { return true; }
        if ( 'events_coordinator' === $access ) {
            return in_array( (int) $referral->event_id, $this->coordinator_event_ids( $user ), true );
        }
        if ( 'event_contributor' === $access ) {
            if(!$this->user_can_access_event($user,$referral->event_id))return false;
            if ( ! empty( $referral->source_contact_user_id ) && (int) $referral->source_contact_user_id === (int) $user->ID ) { return true; }
            return is_email( $referral->source_contact_email ) && 0 === strcasecmp( $referral->source_contact_email, $user->user_email );
        }
        return false;
    }

    private function referral_notification_headers( $event_id, $primary_email, $additional_source_contacts = array() ) {
        $primary_email = strtolower( sanitize_email( $primary_email ) );
        $cc = array();
        foreach ( array_merge( (array) $additional_source_contacts, $this->event_contact_recipients( $event_id ) ) as $address ) {
            if ( is_array( $address ) ) { $address = $address['email'] ?? ''; }
            $address = strtolower( sanitize_email( $address ) );
            if ( ! is_email( $address ) || $address === $primary_email ) { continue; }
            $cc[ $address ] = $address;
        }
        $headers = array( 'Content-Type: text/html; charset=UTF-8' );
        foreach ( $cc as $address ) { $headers[] = 'Cc: ' . $address; }
        return $headers;
    }

    private function send_referral_notification( $event, $referral, $source_invitee, $kind = 'nomination', $invitation_sent = false ) {
        if ( ! $event || ! $referral || ! $source_invitee ) { return false; }
        $source_contacts = $this->resolve_invitee_source_contacts( $source_invitee );
        $primary = $source_contacts ? array_shift( $source_contacts ) : array();
        $to = sanitize_email( $primary['email'] ?? $referral->source_contact_email ?? '' );
        if ( ! is_email( $to ) ) {
            $fallbacks = $this->event_contact_recipients( (int) $event->id );
            $to = $fallbacks ? sanitize_email( reset( $fallbacks ) ) : sanitize_email( $event->notification_to ?? '' );
        }
        if ( ! is_email( $to ) ) { return false; }

        $person = trim( $referral->first_name . ' ' . $referral->last_name );
        $referrer = trim( (string) $referral->referred_by_name );
        $subject = 'nomination' === $kind
            ? sprintf( '[Freedom of Assembly] Attendee nomination: %s - %s', $person, wp_strip_all_tags( $event->title ) )
            : sprintf( '[Freedom of Assembly] Attendee invited: %s - %s', $person, wp_strip_all_tags( $event->title ) );
        $action = 'nomination' === $kind ? 'Nominated' : 'Invited';
        $lines = array(
            '<strong>Event:</strong> ' . esc_html( $event->title ),
            '<strong>' . esc_html( $action ) . ' attendee:</strong> ' . esc_html( $person ),
            '<strong>Company / organization:</strong> ' . esc_html( $referral->organization ?: 'Not supplied' ),
            '<strong>Email:</strong> ' . esc_html( $referral->email ),
            '<strong>' . esc_html( $action ) . ' by attendee:</strong> ' . esc_html( $referrer ?: 'Invited attendee' ) . ( is_email( $referral->referred_by_email ) ? ' &lt;' . esc_html( $referral->referred_by_email ) . '&gt;' : '' ),
            '<strong>Original Freedom of Assembly source / Invited By:</strong> ' . esc_html( $referral->source_contact_name ?: ( $primary['name'] ?? 'Not recorded' ) ) . ( is_email( $referral->source_contact_email ) ? ' &lt;' . esc_html( $referral->source_contact_email ) . '&gt;' : '' ),
        );
        if ( ! empty( $referral->referral_reason ) ) {
            $lines[] = '<strong>Reason provided:</strong><br>' . nl2br( esc_html( $referral->referral_reason ) );
        }
        if ( 'nomination' === $kind ) {
            $review_url = $this->nomination_review_url( $referral );
            $lines[] = '<strong>Status:</strong> Pending review. The nominee has not been invited.';
            $lines[] = '<a href="' . esc_url( $review_url ) . '" style="display:inline-block;padding:10px 16px;background:#061c2b;color:#fff;text-decoration:none;border-radius:3px"><strong>Review nomination</strong></a>';
            $lines[] = 'Approval requires an authorized Freedom of Assembly login. The Freedom of Assembly employee listed as Invited By receives this message first; assigned Event Coordinators and Event Admins are copied.';
        } else {
            $lines[] = '<strong>Invitation email:</strong> ' . ( $invitation_sent ? 'Sent through WordPress.' : 'The invitee record was created, but WordPress did not confirm that the invitation email was accepted for delivery.' );
        }
        $html = '<p>' . implode( '</p><p>', $lines ) . '</p>';
        return $this->alpha_mail( $to, $subject, $html, $this->referral_notification_headers( (int) $event->id, $to, $source_contacts ) );
    }

    private function create_invitee_from_referral( $event, $referral, $send_invitation = true ) {
        global $wpdb;
        if ( ! $event || ! $referral ) { return new WP_Error( 'invalid_referral', 'Referral information is incomplete.' ); }
        $normalized = $this->normalize_email( $referral->email );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Registration and referral operations require current event-scoped guest data for identity, duplicate checks and RSVP updates.
        $existing = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE event_id = %d AND email_normalized = %s", $this->invitees_table, (int) $event->id, $normalized ) );
        if ( $existing ) { return new WP_Error( 'duplicate_invitee', 'This person is already on the event invitation list.' ); }
        if ( $this->event_capacity_reached( $event ) ) { return new WP_Error( 'capacity_reached', 'The event has reached its current capacity.' ); }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Registration and referral operations require current event-scoped guest data for identity, duplicate checks and RSVP updates.
        $source_invitee = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d AND event_id = %d", $this->invitees_table, (int) $referral->source_invitee_id, (int) $event->id ) );
        if ( ! $source_invitee ) { return new WP_Error( 'source_missing', 'The originating attendee record could not be found.' ); }
        $now = current_time( 'mysql' );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Registration and referral operations require current event-scoped guest data for identity, duplicate checks and RSVP updates.
        $inserted = $wpdb->insert( $this->invitees_table, array(
            'event_id'                    => (int) $event->id,
            'first_name'                  => sanitize_text_field( $referral->first_name ),
            'last_name'                   => sanitize_text_field( $referral->last_name ),
            'organization'                => sanitize_text_field( $referral->organization ),
            'email'                       => sanitize_email( $referral->email ),
            'email_normalized'            => $normalized,
            'invited_by'                  => (string) $source_invitee->invited_by,
            'invited_by_details'          => (string) ( $source_invitee->invited_by_details ?? '' ),
            'invitation_source'           => 'attendee_referral',
            'referral_id'                 => (int) $referral->id,
            'referral_source_invitee_id'  => (int) $source_invitee->id,
            'referred_by_name'            => sanitize_text_field( $referral->referred_by_name ),
            'referred_by_email'           => sanitize_email( $referral->referred_by_email ),
            'rsvp_status'                 => 'no_response',
            'active'                      => 1,
            'created_at'                  => $now,
            'updated_at'                  => $now,
        ) );
        if ( ! $inserted ) { return new WP_Error( 'invitee_create_failed', 'The referred attendee could not be added to the invitation list.' ); }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Registration and referral operations require current event-scoped guest data for identity, duplicate checks and RSVP updates.
        $invitee = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d", $this->invitees_table, (int) $wpdb->insert_id ) );
        $email_sent = false;
        if ( $send_invitation && $invitee ) { $email_sent = $this->send_invitation_email( $event, $invitee ); }
        return array( 'invitee' => $invitee, 'email_sent' => (bool) $email_sent );
    }

    private function record_reminder_history( $event_id, $invitee, $method, $status, $subject, $error = '' ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
        $wpdb->insert(
            $this->reminders_table,
            array(
                'event_id'      => absint( $event_id ),
                'invitee_id'    => absint( $invitee->id ),
                'email'         => sanitize_email( $invitee->email ),
                'method'        => sanitize_key( $method ),
                'status'        => sanitize_key( $status ),
                'subject'       => sanitize_text_field( $subject ),
                'error_message' => sanitize_textarea_field( $error ),
                'sent_by'       => get_current_user_id(),
                'sent_at'       => current_time( 'mysql' ),
            ),
            array( '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s' )
        );
    }

    private function send_reminder_email( $event, $invitee, $subject_template = '', $body_template = '' ) {
        global $wpdb;
        if ( ! $event || ! $invitee || ! is_email( $invitee->email ) ) { return new WP_Error( 'invalid_recipient', 'The selected recipient is invalid.' ); }
        // Global unsubscribe suppresses invitation activity. If the recipient has
        // already accepted this event, reminders/updates are operational event
        // communications and remain deliverable. For recipients who have not
        // accepted, honor the global invitation suppression.
        if ( $this->is_globally_suppressed( $invitee->email ) && 'attending' !== ( $invitee->rsvp_status ?? 'no_response' ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
            $wpdb->update( $this->invitees_table, array( 'reminder_last_status' => 'suppressed', 'reminder_last_error' => 'Globally unsubscribed from future invitations', 'updated_at' => current_time( 'mysql' ) ), array( 'id' => (int) $invitee->id ) );
            $this->record_reminder_history( $event->id, $invitee, 'wordpress', 'suppressed', $subject_template, 'Globally unsubscribed from future invitations' );
            return new WP_Error( 'suppressed', 'Skipped because the address is globally unsubscribed from future invitations.' );
        }

        $subject_template = '' !== trim( (string) $subject_template ) ? $subject_template : ( $event->reminder_subject ?? 'Reminder: {event_name} — {event_date}' );
        $body_template = '' !== trim( (string) $body_template ) ? $body_template : ( $event->reminder_body ?? '' );
        $subject = $this->replace_email_tokens( $subject_template, $event, $invitee, 'text' );
        if ( '' === $subject ) { return new WP_Error( 'empty_subject', 'The reminder subject is empty.' ); }

        $calendar_links = ( ! isset( $event->show_calendar_links ) || (int) $event->show_calendar_links ) ? array(
            'Google Calendar' => $this->google_calendar_url( $event ),
            'Outlook / Microsoft 365' => $this->outlook_calendar_url( $event ),
            'Download .ics' => $this->ics_url( $event ),
        ) : array();
        $html = $this->email_shell(
            $event->reminder_heading ?? 'A reminder about {event_name}',
            wp_kses_post( $body_template ),
            $event,
            $event->reminder_button_text ?? 'View or change RSVP',
            $this->manage_rsvp_url( $event, $invitee ),
            true,
            $invitee,
            '',
            $calendar_links,
            '',
            false,
            'reminder'
        );
        $sent = $this->alpha_mail( $invitee->email, $subject, $html, $this->mail_headers( $event ) );
        $now = current_time( 'mysql' );
        if ( $sent ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
            $wpdb->query( $wpdb->prepare( "UPDATE %i SET reminder_sent_at = %s, reminder_count = reminder_count + 1, reminder_sent_method = 'wordpress', reminder_last_status = 'sent', reminder_last_error = NULL, updated_at = %s WHERE id = %d AND event_id = %d", $this->invitees_table, $now, $now, (int) $invitee->id, (int) $event->id ) );
            $this->record_reminder_history( $event->id, $invitee, 'wordpress', 'sent', $subject );
            return true;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
        $wpdb->update( $this->invitees_table, array( 'reminder_last_status' => 'failed', 'reminder_last_error' => 'WordPress mailer reported a failure', 'updated_at' => $now ), array( 'id' => (int) $invitee->id, 'event_id' => (int) $event->id ) );
        $this->record_reminder_history( $event->id, $invitee, 'wordpress', 'failed', $subject, 'WordPress mailer reported a failure' );
        return new WP_Error( 'mail_failed', 'WordPress reported that the reminder could not be sent.' );
    }

    private function invitation_delivery_label( $invitee ) {
        if ( ! empty( $invitee->invitation_queued ) && empty( $invitee->invitation_sent ) ) {
            return 'Queued for WordPress';
        }
        if ( ! empty( $invitee->invitation_sent ) ) {
            if ( 'outlook' === (string) $invitee->invitation_sent_method ) {
                return 'Sent via Outlook';
            }
            if ( 'wordpress' === (string) $invitee->invitation_sent_method ) {
                return 'Sent via WordPress';
            }
            return 'Sent';
        }
        if ( (int) $invitee->invitation_attempts >= 3 ) {
            return 'Send failed';
        }
        return 'Not sent';
    }

    private function invitation_delivery_key( $invitee ) {
        if ( ! empty( $invitee->invitation_queued ) && empty( $invitee->invitation_sent ) ) {
            return 'queued';
        }
        if ( ! empty( $invitee->invitation_sent ) ) {
            return 'outlook' === (string) $invitee->invitation_sent_method ? 'sent_outlook' : 'sent_wordpress';
        }
        if ( (int) $invitee->invitation_attempts >= 3 ) {
            return 'failed';
        }
        return 'unsent';
    }

    private function hex_rgba( $hex, $opacity ) {
        $hex = sanitize_hex_color( $hex ) ?: '#000000';
        $hex = ltrim( $hex, '#' );
        return 'rgba(' . hexdec( substr( $hex, 0, 2 ) ) . ',' . hexdec( substr( $hex, 2, 2 ) ) . ',' . hexdec( substr( $hex, 4, 2 ) ) . ',' . min( 1, max( 0, $opacity ) ) . ')';
    }

    private function start_invitation_queue( $event_id ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
        $wpdb->update(
            $this->events_table,
            array( 'invitation_queue_status' => 'running', 'invitation_queue_started_at' => current_time( 'mysql' ), 'updated_at' => current_time( 'mysql' ) ),
            array( 'id' => absint( $event_id ) )
        );
        $this->clear_scheduled_queue_run( $event_id );
        $this->schedule_queue_run( $event_id, 5 );
    }

    private function require_event_capability( $capability, $message, $event_id = 0 ) {
        if ( ! current_user_can( $capability ) ) { wp_die( esc_html( $message ) ); }
        $event_id = $event_id ? absint( $event_id ) : $this->event_id_for_permission_from_request();
        $user = wp_get_current_user();
        if ( in_array($this->event_access_for_user($user),['events_coordinator','event_contributor'],true) ) {
            if ( ! $event_id || ! $this->user_can_access_event( $user, $event_id ) ) {
                wp_die( 'You are not assigned to manage this event.' );
            }
        }
    }

    private function require_attendee_access( $event_id = 0 ) {
        $this->require_event_capability( self::ATTENDEE_CAPABILITY, 'You do not have permission to manage attendees.', $event_id );
    }

    private function require_view_access( $event_id = 0 ) {
        $this->require_event_capability( self::VIEW_CAPABILITY, 'You do not have permission to view event attendees.', $event_id );
    }

    private function require_add_access( $event_id = 0 ) {
        $this->require_event_capability( self::ADD_CAPABILITY, 'You do not have permission to add event attendees.', $event_id );
    }

    private function require_export_access( $event_id = 0 ) {
        $this->require_event_capability( self::EXPORT_CAPABILITY, 'You do not have permission to export event attendees.', $event_id );
    }

    private function require_reminder_access( $event_id = 0 ) {
        $this->require_event_capability( self::REMINDER_CAPABILITY, 'You do not have permission to send event reminders.', $event_id );
    }

    private function require_admin() {
        if ( ! current_user_can( self::CAPABILITY ) ) {
            wp_die( 'You do not have permission to manage this event.' );
        }
    }

    private function admin_url_for( $page, $args = array() ) {
        $args['page'] = $page;
        return add_query_arg( $args, admin_url( 'admin.php' ) );
    }

    private function notice() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status notice.
        if ( empty( $_GET['freedomofassembly_message'] ) ) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status notice.
        $message = sanitize_text_field( wp_unslash( $_GET['freedomofassembly_message'] ) );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status notice.
        $type = ! empty( $_GET['freedomofassembly_error'] ) ? 'error' : 'success';
        echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
    }

    private function admin_event_selector( $event_id ) {
        $events = $this->events_for_user();
        if ( empty( $events ) ) {
            if ( 'events_coordinator' === $this->event_access_for_user( wp_get_current_user() ) ) {
                echo '<div class="notice notice-warning inline"><p>You are not currently assigned to an event. Contact an Event Admin to have an event assigned.</p></div>';
            }
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only event navigation, not a form submission.
        if($event_id && $this->foa_event_context_page((isset($_GET['page']) && is_string($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '')) && $this->user_can_access_event(wp_get_current_user(),$event_id)) return;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only event navigation, not a form submission.
        echo '<form method="get" class="freedomofassembly-event-selector foa-event-switcher"><input type="hidden" name="page" value="' . esc_attr( isset( $_GET['page'] ) ? sanitize_key( $_GET['page'] ) : 'freedomofassembly' ) . '"><label for="freedomofassembly-event-select">Current event</label><select id="freedomofassembly-event-select" name="event_id" onchange="this.form.submit()">';
        foreach ( $events as $event ) {
            $suffix = 'archived' === $event->status ? ' — Archived' : ( 'published' === $event->status ? ' — Published' : ' — Draft' );
            echo '<option value="' . esc_attr( $event->id ) . '" ' . selected( $event_id, $event->id, false ) . '>' . esc_html( $event->title . " — " . $event->event_date . $suffix ) . '</option>';
        }
        echo '</select><noscript><button class="button">Open event</button></noscript></form>';
    }

    private function counts( $event_id ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue and capacity statistics must be current for administrators making operational decisions.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT rsvp_status, COUNT(*) AS total FROM %i WHERE event_id = %d AND active = 1 GROUP BY rsvp_status",
                $this->invitees_table, $event_id
            ),
            OBJECT_K
        );
        $counts = array( 'attending' => 0, 'not_attending' => 0, 'no_response' => 0 );
        foreach ( $counts as $key => $unused ) {
            if ( isset( $rows[ $key ] ) ) {
                $counts[ $key ] = (int) $rows[ $key ]->total;
            }
        }
        $counts['total'] = array_sum( array( $counts['attending'], $counts['not_attending'], $counts['no_response'] ) );
        return $counts;
    }

    private function guide_feature_link( $page, $label, $anchor = '', $event_id = 0 ) {
        $caps = array(
            'freedomofassembly' => self::CAPABILITY, 'freedomofassembly-event' => self::CAPABILITY,
            'freedomofassembly-presets' => self::CAPABILITY, 'freedomofassembly-legal' => self::CAPABILITY,
            'freedomofassembly-suppressions' => self::CAPABILITY, 'freedomofassembly-diagnostics' => self::CAPABILITY,
            'freedomofassembly-invitees' => self::VIEW_CAPABILITY, 'freedomofassembly-reminders' => self::REMINDER_CAPABILITY,
            'freedomofassembly-reports' => self::EXPORT_CAPABILITY, 'freedomofassembly-emails' => self::ATTENDEE_CAPABILITY,
            'freedomofassembly-users' => self::USER_ACCESS_CAPABILITY,
        );
        if ( ! isset( $caps[$page] ) || ! current_user_can( $caps[$page] ) ) { return; }
        $anchor_caps = array( 'freedomofassembly-add-invitee' => self::ADD_CAPABILITY, 'freedomofassembly-import-invitees' => self::ATTENDEE_CAPABILITY,
            'freedomofassembly-merge-recipients' => self::ATTENDEE_CAPABILITY, 'freedomofassembly-record-outlook' => self::ATTENDEE_CAPABILITY,
            'freedomofassembly-bulk-update' => self::ATTENDEE_CAPABILITY, 'freedomofassembly-invitation-queue' => self::CAPABILITY );
        if ( isset( $anchor_caps[$anchor] ) && ! current_user_can( $anchor_caps[$anchor] ) ) { return; }
        $args = array();
        if ( $event_id && $this->user_can_access_event( wp_get_current_user(), $event_id ) ) { $args['event_id'] = (int) $event_id; }
        $url = $this->admin_url_for( $page, $args ) . ( $anchor ? '#' . sanitize_key( $anchor ) : '' );
        echo '<a class="freedomofassembly-guide-feature-link" href="' . esc_url( $url ) . '">' . esc_html( $label ) . ' &rarr;</a> ';
    }

    private function guide_context_link( $chapter, $event_id = 0, $label = 'How to use this section' ) {
        if ( ! current_user_can( self::VIEW_CAPABILITY ) ) { return; }
        $args = array();
        if ( $event_id && $this->user_can_access_event( wp_get_current_user(), $event_id ) ) { $args['event_id'] = (int) $event_id; }
        echo '<a class="freedomofassembly-context-help" href="' . esc_url( $this->admin_url_for( 'freedomofassembly-help', $args ) . '#guide-' . sanitize_key( $chapter ) ) . '">' . esc_html( $label ) . '</a>';
    }

    public function render_admin_release_footer() {
        if ( ! is_admin() ) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin page selection.
        $page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
        if ( 0 !== strpos( $page, 'freedomofassembly' ) ) {
            return;
        }
        ?>
        <div class="freedomofassembly-release-footer" role="note" aria-label="Freedom of Assembly release information">
            <strong>Freedom of Assembly v<?php echo esc_html( self::VERSION ); ?></strong> · <a href="https://freedom-of-assembly.com/">Freedom of Assembly</a> · <a href="mailto:events@freedom-of-assembly.com">events@freedom-of-assembly.com</a>
            <?php if ( current_user_can( self::VIEW_CAPABILITY ) && 'freedomofassembly-help' !== $page ) : ?> · <?php
                $chapters = array( 'freedomofassembly' => 'event-management', 'freedomofassembly-event' => 'event-management', 'freedomofassembly-presets' => 'event-management', 'freedomofassembly-invitees' => 'find-guests', 'freedomofassembly-reminders' => 'reminders', 'freedomofassembly-reports' => 'reports', 'freedomofassembly-emails' => 'outlook', 'freedomofassembly-legal' => 'email-settings', 'freedomofassembly-suppressions' => 'email-settings', 'freedomofassembly-users' => 'user-access', 'freedomofassembly-diagnostics' => 'diagnostics' );
                if ( 'freedomofassembly' === $page && ! current_user_can( self::CAPABILITY ) ) { $chapters[$page] = 'find-guests'; }
                if ( isset( $chapters[$page] ) ) { $this->guide_context_link( $chapters[$page], $this->active_event_id(), 'User Guide: this screen' ); }
                else { $this->guide_context_link( 'choose-event', $this->active_event_id(), 'User Guide' ); }
            endif; ?>
        </div>
        <?php
    }

    private function foa_dashboard_counts($events) {
        global $wpdb;
        $counts=array(); $ids=array();
        foreach($events as $e){$id=(int)$e->id;$ids[]=$id;$counts[$id]=array('attending'=>0,'not_attending'=>0,'no_response'=>0,'total'=>0);}
        foreach(array_chunk($ids,200) as $chunk){
            $placeholders=implode(',',array_fill(0,count($chunk),'%d'));
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Queue and capacity statistics must be current for administrators making operational decisions. SQL fragments are selected from literal whitelists or generated solely as repeated placeholders; all request values are separately bound by prepare().
            $rows=$wpdb->get_results($wpdb->prepare("SELECT event_id,rsvp_status,COUNT(*) AS total FROM %i WHERE active=1 AND event_id IN ($placeholders) GROUP BY event_id,rsvp_status",array_merge([$this->invitees_table],$chunk)));
            if($wpdb->last_error){foreach($chunk as $id) $counts[$id]=null;continue;}
            foreach((array)$rows as $r){
                $id=(int)$r->event_id;
                if(isset($counts[$id][$r->rsvp_status]) && in_array($r->rsvp_status,array('attending','not_attending','no_response'),true)){
                    $counts[$id][$r->rsvp_status]=(int)$r->total;
                    $counts[$id]['total']+=(int)$r->total;
                }
            }
        }
        return $counts;
    }

    private function foa_admin_registration_label($event,$counts) {
        if($this->admission($event->id)['mode']==='none')return ['inactive','No registration required'];
        if('published'!==$event->status) return array('inactive','Registration inactive');
        $state=$this->registration_state($event);
        if('open'!==$state) return array($state==='not_open'?'pending':'inactive',$state==='not_open'?'Not yet open':'Registration closed');
        if($this->foa_open_rsvp($event)){
            if(!is_array($counts)) return array('pending','Capacity unavailable');
            if($counts['attending']>=max(1,(int)$event->capacity)) return array('full','Registration full');
            if($counts['attending'] >= $this->foa_capacity_threshold($event)) return array('pending','Approaching capacity');
        }
        return array('open',($event->registration_access??'')==='public'?'Registration open':'Invitation only');
    }

    private function foa_dashboard_events($events,$active_id) {
        $counts=$this->foa_dashboard_counts($events);
        $summary=array('upcoming'=>0,'draft'=>0,'full'=>0);$capacity_unknown=false;
        $items=array();
        foreach($events as $event){
            $id=(int)$event->id;$past=$this->foa_event_is_past($event);$reg=$this->foa_admin_registration_label($event,$counts[$id]??null);
            $category=$event->status==='draft'?'draft':($event->status==='archived'?'archived':($past?'past':'upcoming'));
            if(isset($summary[$category])) $summary[$category]++;
            if(!$past && $reg[0]==='full') $summary['full']++;
            if(!$past && $reg[1]==='Capacity unavailable') $capacity_unknown=true;
            $items[]=array($event,$category,$reg);
        }
        ?>
        <div class="foa-dashboard" id="foa-dashboard" data-user="<?php echo esc_attr(get_current_user_id()); ?>">
            <div class="foa-dashboard-stats">
                <?php foreach(array('upcoming'=>'Upcoming published events','draft'=>'Draft events','full'=>'Upcoming events at capacity') as $key=>$label): ?>
                <div class="foa-dashboard-stat"><span><?php echo esc_html($label); ?></span><strong><?php echo esc_html($key==='full' && $capacity_unknown?'Unavailable':number_format_i18n($summary[$key])); ?></strong></div>
                <?php endforeach; ?>
            </div>
            <section class="foa-dashboard-list" aria-labelledby="foa-your-events">
                <div class="foa-list-heading"><h2 id="foa-your-events">Your events</h2><span class="description" id="foa-event-result" aria-live="polite"><?php echo esc_html(count($events).' events'); ?></span></div>
                <div class="foa-dashboard-filters" hidden>
                    <div class="foa-event-filter-tabs" role="group" aria-label="Filter events">
                        <?php foreach(array('all'=>'All events','upcoming'=>'Upcoming','draft'=>'Drafts','past'=>'Previous','archived'=>'Archived') as $k=>$label): ?><button type="button" data-foa-filter="<?php echo esc_attr($k); ?>" aria-pressed="<?php echo $k==='all'?'true':'false'; ?>"><?php echo esc_html($label); ?></button><?php endforeach; ?>
                    </div>
                    <div class="foa-event-filter-tools">
                        <label class="screen-reader-text" for="foa-event-search">Search events</label><input type="search" id="foa-event-search" placeholder="Search events">
                        <label class="screen-reader-text" for="foa-event-sort">Sort events</label><select id="foa-event-sort"><option value="date-asc">Date: earliest first</option><option value="date-desc">Date: latest first</option><option value="title">Name: A–Z</option><option value="status">Status</option></select>
                        <div role="group" aria-label="Event view" class="foa-view-toggle"><button type="button" data-foa-view="cards" aria-pressed="true">Cards</button><button type="button" data-foa-view="list" aria-pressed="false">List</button></div>
                    </div>
                </div>
                <div class="foa-event-grid" id="foa-event-grid">
                <?php foreach($items as $item): list($e,$category,$reg)=$item;$id=(int)$e->id;$c=$counts[$id]??null;$current=$id===(int)$active_id;
                    $url=$this->admin_url_for('freedomofassembly-event',array('event_id'=>$id));$guests=$this->admin_url_for('freedomofassembly-invitees',array('event_id'=>$id));
                    $thumb=absint($this->foa_sponsors($e)['thumbnail']??0);
                    $image=$thumb?wp_get_attachment_image($thumb,'medium_large',false,array('alt'=>'','loading'=>'lazy')):'';
                    $capacity=$this->foa_open_rsvp($e)?max(1,(int)$e->capacity):0;
                    $confirmed=is_array($c)?$c['attending']:0;
                    ?>
                    <article class="foa-event-tile<?php echo $current?' is-current':''; ?>" data-category="<?php echo esc_attr($category); ?>" data-title="<?php echo esc_attr($e->title); ?>" data-search="<?php echo esc_attr($e->title.' '.$e->venue.' '.$e->event_date); ?>" data-date="<?php echo esc_attr($e->event_date.' '.$e->start_time); ?>" data-status="<?php echo esc_attr($e->status); ?>">
                        <a class="foa-event-thumb" href="<?php echo esc_url($url); ?>" aria-label="<?php echo esc_attr('Manage '.$e->title); ?>"><?php if($image): echo wp_kses_post($image); else: ?><span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span><?php endif; ?></a>
                        <div class="foa-event-body">
                            <div class="foa-event-badges"><span class="foa-status foa-status-<?php echo esc_attr($e->status); ?>"><?php echo esc_html(ucfirst($e->status)); ?></span><span class="foa-status foa-status-<?php echo esc_attr($reg[0]); ?>"><?php echo esc_html($reg[1]); ?></span><?php if($current): ?><span class="foa-current">Selected</span><?php endif; ?></div>
                            <h3><a href="<?php echo esc_url($url); ?>"><?php echo esc_html($e->title); ?></a></h3>
                            <p class="foa-event-date"><?php echo esc_html($this->format_event_date($e).' · '.$this->format_event_time($e)); ?></p>
                            <?php if('published'===$e->status && (!$e->page_id || 'publish'!==get_post_status((int)$e->page_id))): ?><p class="foa-event-venue">WordPress event page is not published.</p><?php endif; ?>
                            <?php if($e->venue): ?><p class="foa-event-venue"><?php echo esc_html($e->venue); ?></p><?php endif; ?>
                            <div class="foa-event-metrics">
                                <?php if(is_array($c)): ?>
                                    <?php if($capacity): ?><div class="foa-capacity-line"><span><?php echo esc_html($confirmed.' / '.$capacity.' confirmed'); ?></span><span><?php echo esc_html(max(0,$capacity-$confirmed).' available'); ?></span></div><progress class="foa-capacity-progress<?php echo $confirmed>=$capacity?' is-full':''; ?>" max="<?php echo esc_attr($capacity); ?>" value="<?php echo esc_attr(min($confirmed,$capacity)); ?>" aria-label="Confirmed attendance"></progress><?php else: ?><p><strong><?php echo esc_html($confirmed); ?></strong> <?php echo ($e->response_mode??'rsvp')==='rsvp'?'attending':'positive responses'; ?></p><?php endif; ?>
                                    <p class="foa-event-count-detail"><?php echo esc_html($c['total'].' guests · '.$c['no_response'].' no response · '.$c['not_attending'].' declined'); ?></p>
                                <?php else: ?><p>Guest totals are temporarily unavailable.</p><?php endif; ?>
                            </div>
                            <div class="foa-event-card-actions">
                                <a class="button button-primary" href="<?php echo esc_url($url); ?>">Manage</a>
                                <a class="button" href="<?php echo esc_url($guests); ?>">Guests</a>
                                <a class="button" href="<?php echo esc_url($this->foa_saved_preview_url($e)); ?>" target="_blank" rel="noopener noreferrer">Preview</a>
                                <details class="foa-event-more"><summary>More actions</summary><div class="foa-event-more-panel">
                                    <a href="<?php echo esc_url($this->admin_url_for('freedomofassembly',array('event_id'=>$id)).'#freedomofassembly-duplicate-event'); ?>">Duplicate</a>
                                    <?php if('draft'===$e->status): $this->foa_dashboard_status_form($id,'publish','Publish'); endif; ?>
                                    <?php if('archived'===$e->status) $this->foa_dashboard_status_form($id,'restore','Restore to draft'); else $this->foa_dashboard_status_form($id,'archive','Archive'); ?>
                                    <div class="foa-danger-actions">
                                        <a href="<?php echo esc_url($this->admin_url_for('freedomofassembly',array('event_id'=>$id,'freedomofassembly_confirm'=>'purge','confirm_event_id'=>$id)).'#freedomofassembly-data-confirmation'); ?>">Purge attendee data</a>
                                        <a href="<?php echo esc_url($this->admin_url_for('freedomofassembly',array('event_id'=>$id,'freedomofassembly_confirm'=>'delete','confirm_event_id'=>$id)).'#freedomofassembly-data-confirmation'); ?>">Delete event</a>
                                    </div>
                                </div></details>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
                </div>
                <div class="foa-empty-events" id="foa-empty-events" <?php echo $events?'hidden':''; ?>><h3><?php echo $events?'No matching events':'Create your first event'; ?></h3><p><?php echo $events?'Change the search or status filter.':'Choose a preset and add your event details to get started.'; ?></p><?php if(!$events): ?><a href="#freedomofassembly-add-event" class="button button-primary">Create event</a><?php endif; ?></div>
            </section>
        </div>
        <?php
    }

    private function foa_dashboard_status_form($id,$action,$label) {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        wp_nonce_field('freedomofassembly_event_status_'.(int)$id);
        echo '<input type="hidden" name="action" value="freedomofassembly_event_status"><input type="hidden" name="event_id" value="'.esc_attr($id).'"><input type="hidden" name="event_status_action" value="'.esc_attr($action).'"><button type="submit" class="button-link">'.esc_html($label).'</button></form>';
    }

    public function admin_dashboard() {
        $this->require_admin();
        $events   = $this->events_for_user();
        $event_id = $this->active_event_id();
        $event    = $this->get_event( $event_id );

        if ( ! $event && ! empty( $events ) ) {
            $event    = $events[0];
            $event_id = (int) $event->id;
            update_user_meta( get_current_user_id(), self::USER_META_ACTIVE_EVENT, $event_id );
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only confirmation dialog selection; action has a separate nonce.
        $confirm_action   = isset( $_GET['freedomofassembly_confirm'] ) ? sanitize_key( wp_unslash( $_GET['freedomofassembly_confirm'] ) ) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only confirmation dialog selection; action has a separate nonce.
        $confirm_event_id = isset( $_GET['confirm_event_id'] ) ? absint( $_GET['confirm_event_id'] ) : 0;
        $confirm_event    = $confirm_event_id && $this->user_can_access_event(wp_get_current_user(),$confirm_event_id) ? $this->get_event( $confirm_event_id ) : null;
        ?>
        <div class="wrap freedomofassembly-admin-wrap">
            <div class="foa-page-header"><div><h1><img alt="" width="36" height="36" style="vertical-align:middle;margin-right:10px;border-radius:50%" src="<?php echo esc_url(plugins_url('assets/foa.png',__FILE__)); ?>">Events dashboard</h1></div><div class="foa-header-actions"><?php if(current_user_can('manage_options')): ?><a class="button" href="<?php echo esc_url($this->foa_onboarding_url('venues')); ?>">Venue library</a><?php endif; ?><?php if(current_user_can('manage_options')): ?><a class="button" href="<?php echo esc_url($this->admin_url_for('foa-onboarding')); ?>">Site &amp; company setup</a><?php endif; ?><a href="#freedomofassembly-add-event" class="button button-primary">Create event</a></div></div>
            <hr class="wp-header-end">
            <?php $this->notice(); ?>

            <?php if ( $confirm_event && in_array( $confirm_action, array( 'purge', 'delete' ), true ) ) :
                $confirm_counts = $this->counts( (int) $confirm_event->id );
                $report_url = wp_nonce_url(
                    add_query_arg(
                        array(
                            'action'        => 'freedomofassembly_export_csv',
                            'event_id'      => (int) $confirm_event->id,
                            'status'        => 'all',
                            'invite_status' => 'all',
                        ),
                        admin_url( 'admin-post.php' )
                    ),
                    'freedomofassembly_export_csv'
                );
                ?>
                <section class="freedomofassembly-admin-card freedomofassembly-danger-card" id="freedomofassembly-data-confirmation">
                    <?php if ( 'purge' === $confirm_action ) : ?>
                        <h2>Permanently purge attendee data</h2>
                        <p><strong><?php echo esc_html( $confirm_event->title ); ?></strong> currently contains <?php echo esc_html( $confirm_counts['total'] ); ?> active invitee record(s), together with RSVP history, additional-field responses, invitation history and internal attendee notes.</p>
                        <p>The event settings, page, images, email templates and registration-field configuration will remain. This action cannot be undone.</p>
                        <p><a class="button" href="<?php echo esc_url( $report_url ); ?>">Download final attendee report first</a></p>
                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                            <?php wp_nonce_field( 'freedomofassembly_purge_event_' . (int) $confirm_event->id ); ?>
                            <input type="hidden" name="action" value="freedomofassembly_purge_event">
                            <input type="hidden" name="event_id" value="<?php echo esc_attr( (int) $confirm_event->id ); ?>">
                            <p><label><strong>Type the event name or PURGE to confirm</strong><br><input class="regular-text" name="confirmation" autocomplete="off" required></label></p>
                            <p><button class="button button-danger">Permanently purge attendee data</button> <a class="button" href="<?php echo esc_url( $this->admin_url_for( 'freedomofassembly', array( 'event_id' => (int) $confirm_event->id ) ) ); ?>">Cancel</a></p>
                        </form>
                    <?php else : ?>
                        <h2>Permanently delete event</h2>
                        <p><strong><?php echo esc_html( $confirm_event->title ); ?></strong> and all related data will be removed, including its WordPress page, event settings, invitees, RSVP history, additional responses, email-send history and internal notes.</p>
                        <p>Archiving is the safer choice when the event may be reused. This action cannot be undone.</p>
                        <?php if ( $confirm_counts['total'] > 0 ) : ?><p><a class="button" href="<?php echo esc_url( $report_url ); ?>">Download final attendee report first</a></p><?php endif; ?>
                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                            <?php wp_nonce_field( 'freedomofassembly_delete_event_' . (int) $confirm_event->id ); ?>
                            <input type="hidden" name="action" value="freedomofassembly_delete_event">
                            <input type="hidden" name="event_id" value="<?php echo esc_attr( (int) $confirm_event->id ); ?>">
                            <p><label><strong>Unpublish or archive first. Type DELETE <?php echo (int)$confirm_event->id; ?> to confirm</strong><br><input class="regular-text" name="confirmation" autocomplete="off" required></label></p>
                            <p><button class="button button-danger">Permanently delete event</button> <a class="button" href="<?php echo esc_url( $this->admin_url_for( 'freedomofassembly', array( 'event_id' => (int) $confirm_event->id ) ) ); ?>">Cancel</a></p>
                        </form>
                    <?php endif; ?>
                </section>
            <?php endif; ?>

            <?php if(current_user_can('manage_options')): ?><p><a class="button" href="<?php echo esc_url($this->safety_url($event_id)); ?>">Privacy &amp; system health</a></p><?php endif;?>
            <?php $this->foa_dashboard_events($events,$event_id); ?>

            <div class="foa-dashboard-forms">
                <details class="freedomofassembly-admin-card foa-dashboard-form" id="freedomofassembly-add-event">
                    <summary>Create a new event</summary>
                    <p>Create a new event from a reusable preset. The preset supplies starting settings only and never links future changes back to the event.</p>
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                        <?php wp_nonce_field( 'freedomofassembly_add_event' ); ?>
                        <input type="hidden" name="action" value="freedomofassembly_add_event">
                        <p><label>Starting preset<br><select name="preset_id">
                            <?php foreach ( $this->all_presets() as $preset_id => $preset ) : ?><option value="<?php echo esc_attr( $preset_id ); ?>"><?php echo esc_html( $preset['name'] ); ?> — <?php echo esc_html( $preset['description'] ); ?></option><?php endforeach; ?>
                        </select></label></p>
                        <fieldset class="foa-new-visual"><legend><strong>Visual template</strong></legend><label><input type="radio" name="foa_visual" value="suggested"<?php checked(current_user_can('upload_files')); ?>> Suggested imagery for built-in presets</label><br><label><input type="radio" name="foa_visual" value=""<?php checked(!current_user_can('upload_files')); ?>> Keep preset imagery / no starter imagery</label><div>
                        <?php if(current_user_can('upload_files')) foreach($this->foa_visual_categories() as $key=>$label): $design=$this->foa_visual_designs()[$key]; ?><label class="foa-template-card"><input type="radio" name="foa_visual" value="<?php echo esc_attr($key); ?>"><img loading="lazy" alt="" src="<?php echo esc_url($this->foa_asset_info($design[0])['url']); ?>"><?php echo esc_html($label); ?></label><?php endforeach; ?></div></fieldset>
                        <p><label>Event title<br><input class="regular-text" name="title" required></label></p>
                        <div class="freedomofassembly-mini-grid">
                            <p><label>Event date<br><input type="date" name="event_date" required></label></p>
                            <p><label>Start time<br><input type="time" name="start_time" value="17:00" required></label></p>
                            <p><label>End time<br><input type="time" name="end_time" value="20:00" required></label></p>
                            <p><label>Timezone<br><input name="timezone" value="<?php echo esc_attr( $event ? $event->timezone : wp_timezone_string() ); ?>" required></label></p>
                        </div>
                        <?php $this->place_selector('new_place',get_option('foa_default_place',''),'Venue for this event'); $this->admission_fields($this->initial_policy(),false); ?>
                        <button class="button button-primary">Create event</button>
                    </form>
                </details>

                <?php if ( $event ) : ?>
                <details class="freedomofassembly-admin-card foa-dashboard-form" id="freedomofassembly-duplicate-event">
                    <summary>Duplicate <?php echo esc_html($event->title); ?></summary>
                    <p>Create another event and choose which reusable elements to copy. RSVP responses are never copied.</p>
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                        <?php wp_nonce_field( 'freedomofassembly_duplicate_event' ); ?>
                        <input type="hidden" name="action" value="freedomofassembly_duplicate_event">
                        <input type="hidden" name="event_id" value="<?php echo esc_attr( $event_id ); ?>">
                        <p><label>New title<br><input class="regular-text" name="title" value="<?php echo esc_attr( $event->title ); ?> Copy" required></label></p>
                        <div class="freedomofassembly-mini-grid">
                            <p><label>New date<br><input type="date" name="event_date" value="<?php echo esc_attr( $event->event_date ); ?>" required></label></p>
                            <p><label>Start time<br><input type="time" name="start_time" value="<?php echo esc_attr( substr( $event->start_time, 0, 5 ) ); ?>" required></label></p>
                            <p><label>End time<br><input type="time" name="end_time" value="<?php echo esc_attr( substr( $event->end_time, 0, 5 ) ); ?>" required></label></p>
                            <p><label>Timezone<br><input name="timezone" value="<?php echo esc_attr( $event->timezone ); ?>" required></label></p>
                        </div>
                        <fieldset class="freedomofassembly-copy-options"><legend><strong>Copy from <?php echo esc_html( $event->title ); ?></strong></legend>
                            <label><input type="checkbox" name="copy_details" value="1" checked> Venue, description and event-page copy</label>
                            <label><input type="checkbox" name="copy_design" value="1" checked> Images, logos, colors and typography</label>
                            <label><input type="checkbox" name="copy_emails" value="1" checked> Email templates, branding and Reply-To settings</label>
                            <label><input type="checkbox" name="copy_fields" value="1" checked> Additional registration-field configuration</label>
                            <label><input type="checkbox" name="copy_admission" checked> Admission and ticket policy without staff assignments</label>
                            <label><input type="checkbox" name="copy_brand" checked> Company profile snapshot</label>
                            <label><input type="checkbox" name="copy_sponsors" checked> Sponsors and Hub thumbnail</label>
                            <label><input type="checkbox" name="copy_invitees"  value="1"> Invitee list and host assignments (without RSVP answers or send status)</label>
                        </fieldset>
                        <p class="description">Registration opening and closing dates are reset so they can be set specifically for the new event.</p>
                        <button class="button button-primary">Duplicate event</button>
                    </form>
                </details>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    private function preset_editor_text_field( $settings, $key, $label, $class = 'regular-text' ) {
        $value = isset( $settings[ $key ] ) ? $settings[ $key ] : '';
        printf( '<p><label><strong>%s</strong><br><input class="%s" name="preset_settings[%s]" value="%s"></label></p>', esc_html( $label ), esc_attr( $class ), esc_attr( $key ), esc_attr( $value ) );
    }

    private function preset_editor_textarea( $settings, $key, $label, $rows = 3 ) {
        $value = isset( $settings[ $key ] ) ? $settings[ $key ] : '';
        printf( '<p><label><strong>%s</strong><br><textarea class="large-text" rows="%d" name="preset_settings[%s]">%s</textarea></label></p>', esc_html( $label ), absint( $rows ), esc_attr( $key ), esc_textarea( $value ) );
    }

    private function preset_editor_select( $settings, $key, $label, $options ) {
        $value = isset( $settings[ $key ] ) ? (string) $settings[ $key ] : '';
        echo '<p><label><strong>' . esc_html( $label ) . '</strong><br><select name="preset_settings[' . esc_attr( $key ) . ']">';
        foreach ( $options as $option_value => $option_label ) {
            echo '<option value="' . esc_attr( $option_value ) . '" ' . selected( $value, (string) $option_value, false ) . '>' . esc_html( $option_label ) . '</option>';
        }
        echo '</select></label></p>';
    }

    private function render_preset_editor( $id, $preset ) {
        $settings = isset( $preset['settings'] ) && is_array( $preset['settings'] ) ? $preset['settings'] : array();
        $back = $this->admin_url_for( 'freedomofassembly-presets' );
        ?>
        <div class="wrap freedomofassembly-admin-wrap">
            <h1>Edit Event Preset</h1>
            <p><a href="<?php echo esc_url( $back ); ?>">&larr; Back to Event Presets</a></p>
            <div class="notice notice-info inline"><p>Changes apply only to events created after this preset is saved. Existing and archived events are never updated.</p></div>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php wp_nonce_field( 'freedomofassembly_save_preset_settings_' . $id ); ?>
                <input type="hidden" name="action" value="freedomofassembly_save_preset_settings">
                <input type="hidden" name="preset_id" value="<?php echo esc_attr( $id ); ?>">

                <section class="freedomofassembly-admin-card"><h2>Preset identity</h2>
                    <p><label><strong>Preset name</strong><br><input class="regular-text" name="preset_name" value="<?php echo esc_attr( $preset['name'] ); ?>" required></label></p>
                    <p><label><strong>Description</strong><br><textarea class="large-text" rows="3" name="preset_description"><?php echo esc_textarea( $preset['description'] ?? '' ); ?></textarea></label></p>
                </section>

                <section class="freedomofassembly-admin-card"><h2>Access and response</h2><div class="freedomofassembly-admin-grid freedomofassembly-admin-grid-3">
                    <?php $this->preset_editor_select( $settings, 'registration_access', 'Who may respond', array( 'invitation_only'=>'Invitation list only', 'public'=>'Anyone with the page link' ) ); ?>
                    <?php $this->preset_editor_select( $settings, 'response_mode', 'Response purpose', array( 'rsvp'=>'Attendance RSVP', 'interest'=>'Indicate interest', 'connect'=>'Connect with us', 'custom'=>'Custom response' ) ); ?>
                    <?php $this->preset_editor_select( $settings, 'show_calendar_links', 'Calendar links', array( '1'=>'Enabled', '0'=>'Disabled' ) ); ?>
                    <?php $this->preset_editor_text_field( $settings, 'response_prompt', 'Response prompt' ); ?>
                    <?php $this->preset_editor_text_field( $settings, 'positive_response_label', 'Positive response label' ); ?>
                    <?php $this->preset_editor_text_field( $settings, 'negative_response_label', 'Negative response label' ); ?>
                    <?php $this->preset_editor_text_field( $settings, 'response_submit_label', 'Submit button label' ); ?>
                    <?php $this->preset_editor_select( $settings, 'privacy_acknowledgment_enabled', 'Privacy acknowledgment', array( '1'=>'Enabled', '0'=>'Disabled' ) ); ?>
                    <?php $this->preset_editor_textarea( $settings, 'privacy_acknowledgment_text', 'Privacy acknowledgment text', 3 ); ?>
                    <?php $this->preset_editor_text_field( $settings, 'hero_action_label', 'Hero action label' ); ?>
                    <?php $this->preset_editor_select( $settings, 'additional_fields_enabled', 'Additional registration fields', array( '1'=>'Enabled', '0'=>'Disabled' ) ); ?>
                </div></section>

                <section class="freedomofassembly-admin-card"><h2>Date, time and location defaults</h2><div class="freedomofassembly-admin-grid freedomofassembly-admin-grid-3">
                    <?php $this->preset_editor_select( $settings, 'date_display_mode', 'Date display', array( 'exact'=>'Exact event date', 'custom'=>'Custom text', 'hidden'=>'Hidden' ) ); ?>
                    <?php $this->preset_editor_text_field( $settings, 'custom_date_text', 'Custom date text' ); ?>
                    <?php $this->preset_editor_select( $settings, 'time_display_mode', 'Time display', array( 'exact'=>'Exact start/end time', 'custom'=>'Custom text', 'hidden'=>'Hidden' ) ); ?>
                    <?php $this->preset_editor_text_field( $settings, 'custom_time_text', 'Custom time text' ); ?>
                    <?php $this->preset_editor_text_field( $settings, 'venue', 'Default venue' ); ?>
                    <?php $this->preset_editor_text_field( $settings, 'address', 'Default address' ); ?>
                </div></section>

                <section class="freedomofassembly-admin-card"><h2>Page copy</h2><div class="freedomofassembly-admin-grid freedomofassembly-admin-grid-2">
                    <div><?php $this->preset_editor_text_field( $settings, 'hero_eyebrow', 'Hero eyebrow' ); ?><?php $this->preset_editor_text_field( $settings, 'hero_heading', 'Hero heading' ); ?><?php $this->preset_editor_textarea( $settings, 'hero_subheading', 'Hero supporting text', 2 ); ?><?php $this->preset_editor_text_field( $settings, 'details_eyebrow', 'Event details eyebrow' ); ?><?php $this->preset_editor_text_field( $settings, 'details_heading', 'Event details heading' ); ?><?php $this->preset_editor_textarea( $settings, 'description', 'Event details body', 5 ); ?></div>
                    <div><?php $this->preset_editor_text_field( $settings, 'rsvp_kicker', 'Response section eyebrow' ); ?><?php $this->preset_editor_text_field( $settings, 'rsvp_heading', 'Response section heading' ); ?><?php $this->preset_editor_textarea( $settings, 'rsvp_intro', 'Response section introduction', 3 ); ?><?php $this->preset_editor_textarea( $settings, 'confirmation_message', 'On-page confirmation message', 3 ); ?><?php $this->preset_editor_textarea( $settings, 'decline_message', 'On-page decline message', 3 ); ?><?php $this->preset_editor_textarea( $settings, 'registration_not_open_message', 'Registration-not-open notice', 3 ); ?><?php $this->preset_editor_textarea( $settings, 'registration_closed_message', 'Registration-closed notice', 3 ); ?></div>
                </div></section>

                <section class="freedomofassembly-admin-card"><h2>Design defaults</h2><div class="freedomofassembly-admin-grid freedomofassembly-admin-grid-3">
                    <?php $this->preset_editor_select( $settings, 'hero_background_mode', 'Hero background', array( 'slideshow'=>'Slideshow', 'static'=>'Static image', 'solid'=>'Solid color' ) ); ?>
                    <?php $this->preset_editor_select( $settings, 'details_background_mode', 'Event details background', array( 'color'=>'Solid color', 'image'=>'Static image', 'none'=>'No background' ) ); ?>
                    <?php $this->preset_editor_select( $settings, 'rsvp_background_mode', 'Response section background', array( 'color'=>'Solid color', 'image'=>'Static image', 'none'=>'No background' ) ); ?>
                    <?php foreach ( array( 'overlay_color'=>'Hero overlay color','hero_text_color'=>'Hero text color','heading_color'=>'Heading color','body_text_color'=>'Body text color','accent_color'=>'Accent color','details_background_color'=>'Event details background color','rsvp_background_color'=>'Response background color','rsvp_text_color'=>'Response text color' ) as $key=>$label ) : $value=$settings[$key]??'#ffffff'; ?><p><label><strong><?php echo esc_html($label); ?></strong><br><input type="color" name="preset_settings[<?php echo esc_attr($key); ?>]" value="<?php echo esc_attr($value); ?>"> <code><?php echo esc_html($value); ?></code></label></p><?php endforeach; ?>
                    <?php $this->preset_editor_select( $settings, 'page_heading_font', 'Heading font', array( 'serif'=>'Serif', 'sans'=>'Sans serif', 'humanist'=>'Humanist sans serif', 'classic_serif'=>'Classic serif', 'site'=>'Site default' ) ); ?>
                    <?php $this->preset_editor_select( $settings, 'page_body_font', 'Body font', array( 'sans'=>'Sans serif', 'humanist'=>'Humanist sans serif', 'serif'=>'Serif', 'classic_serif'=>'Classic serif', 'site'=>'Site default' ) ); ?>
                </div><p class="description">Image selections already stored in a duplicated or event-derived preset are retained. To replace preset images, use “Refresh from event” on the presets list after saving a source event with the desired images.</p></section>

                <section class="freedomofassembly-admin-card"><h2>Invitation email defaults</h2><div class="freedomofassembly-admin-grid freedomofassembly-admin-grid-2"><div>
                    <?php $this->preset_editor_text_field( $settings, 'invitation_subject', 'Subject' ); ?><?php $this->preset_editor_text_field( $settings, 'invitation_heading', 'Heading' ); ?><?php $this->preset_editor_select( $settings, 'invitation_greeting_mode', 'Greeting', array( 'none'=>'No greeting', 'first_name'=>'First name only', 'custom'=>'Custom greeting' ) ); ?><?php $this->preset_editor_text_field( $settings, 'invitation_greeting', 'Custom greeting' ); ?><?php $this->preset_editor_textarea( $settings, 'invitation_body', 'Body', 6 ); ?><?php $this->preset_editor_text_field( $settings, 'invitation_button_text', 'Button text' ); ?>
                </div><div><h3>Reusable tokens</h3><p><code>{first_name}</code> <code>{last_name}</code> <code>{event_name}</code> <code>{event_date}</code> <code>{event_time}</code> <code>{venue}</code> <code>{reply_to_email}</code></p><p class="description">Tokens may be typed or pasted into subjects, headings, greetings and body copy.</p></div></div></section>

                <section class="freedomofassembly-admin-card"><h2>Confirmation email defaults</h2><div class="freedomofassembly-admin-grid freedomofassembly-admin-grid-2"><div>
                    <?php $this->preset_editor_text_field( $settings, 'confirmation_subject', 'Subject' ); ?><?php $this->preset_editor_text_field( $settings, 'confirmation_heading', 'Heading' ); ?><?php $this->preset_editor_select( $settings, 'confirmation_greeting_mode', 'Greeting', array( 'none'=>'No greeting', 'first_name'=>'First name only', 'custom'=>'Custom greeting' ) ); ?><?php $this->preset_editor_text_field( $settings, 'confirmation_greeting', 'Custom greeting' ); ?><?php $this->preset_editor_textarea( $settings, 'confirmation_body', 'Body', 6 ); ?><?php $this->preset_editor_textarea( $settings, 'confirmation_instructions', 'Instructions', 4 ); ?><?php $this->preset_editor_text_field( $settings, 'confirmation_button_text', 'Button text' ); ?>
                </div><div><?php $this->preset_editor_textarea( $settings, 'email_signoff', 'Email signoff', 3 ); ?><p><strong>Global legal disclaimer</strong><br><span class="description">Managed under Freedom of Assembly &gt; Legal &amp; Disclaimer and applied when the email is generated.</span></p><?php $this->preset_editor_text_field( $settings, 'reply_to_email', 'Reply-to email' ); ?><?php $this->preset_editor_text_field( $settings, 'reply_to_name', 'Reply-to name' ); ?></div></div></section>

                <section class="freedomofassembly-admin-card"><h2>Reminder email defaults</h2><div class="freedomofassembly-admin-grid freedomofassembly-admin-grid-2"><div>
                    <?php $this->preset_editor_text_field( $settings, 'reminder_subject', 'Subject' ); ?><?php $this->preset_editor_text_field( $settings, 'reminder_heading', 'Heading' ); ?><?php $this->preset_editor_textarea( $settings, 'reminder_body', 'Body', 6 ); ?><?php $this->preset_editor_text_field( $settings, 'reminder_button_text', 'Button text' ); ?>
                </div><div><p class="description">Reminder emails are manually triggered from the Invitees list. The default subject is <code>Reminder: {event_name} — {event_date}</code>.</p></div></div></section>

                <section class="freedomofassembly-admin-card"><h2>Internal notifications</h2><div class="freedomofassembly-admin-grid freedomofassembly-admin-grid-3">
                    <?php $this->preset_editor_text_field( $settings, 'notification_to', 'To' ); ?><?php $this->preset_editor_text_field( $settings, 'notification_cc', 'CC' ); ?><?php $this->preset_editor_text_field( $settings, 'notification_bcc', 'BCC' ); ?>
                </div></section>

                <p class="submit"><button class="button button-primary button-hero">Save preset</button> <a class="button" href="<?php echo esc_url( $back ); ?>">Cancel</a></p>
            </form>
        </div>
        <?php
    }

    private function foa_preset_thumbnail($settings, $name) {
        $color = static function($key,$fallback) use ($settings) { return sanitize_hex_color($settings[$key] ?? '') ?: $fallback; };
        $ids = json_decode($settings['hero_image_ids'] ?? '[]',true);
        $id = ($settings['hero_background_mode'] ?? '') === 'static' ? ($settings['hero_static_image_id'] ?? 0) : ($ids[0] ?? 0);
        $url = ($settings['hero_background_mode'] ?? '') === 'solid' ? '' : wp_get_attachment_image_url((int)$id,'medium');
        $heading = str_replace('{event_name}',$name,$settings['hero_heading'] ?? '{event_name}');
        echo '<div class="foa-preset-thumb" style="background:'.esc_attr($color('details_background_color','#ffffff')).';color:'.esc_attr($color('heading_color','#193b60')).'"><div class="foa-preset-thumb-hero" style="background-color:'.esc_attr($color('overlay_color','#193b60')).';color:'.esc_attr($color('hero_title_color','#ffffff')).'">';
        if($url) echo '<img alt="" src="'.esc_url($url).'">';
        echo '<strong>'.esc_html($heading).'</strong><span style="background:'.esc_attr($color('accent_color','#193b60')).';color:white">'.esc_html($settings['hero_action_label'] ?? 'RSVP').'</span></div><small>Event details</small><div class="foa-preset-swatches">';
        foreach(array('overlay_color','accent_color','details_background_color','heading_color') as $key) echo '<i style="background:'.esc_attr($color($key,'#193b60')).'"></i>';
        echo '</div></div>';
    }

    public function foa_demo_install_one($index) {
        if (!current_user_can("manage_options") || !current_user_can("upload_files")) return new WP_Error("access","Access denied");
        require_once __DIR__."/includes/demo-api.php";
        return $this->foa_demo_seed($index);
    }

    public function admin_presets() {
        $this->require_admin();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only preset selection.
        $edit_id = isset( $_GET['edit_preset'] ) ? sanitize_key( wp_unslash( $_GET['edit_preset'] ) ) : '';
        if ( $edit_id ) {
            $preset = $this->get_preset( $edit_id );
            if ( ! $preset ) { wp_die( 'Preset not found.' ); }
            if ( 'built_in' === ( $preset['type'] ?? '' ) ) {
                wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-presets', array( 'freedomofassembly_message'=>'Built-in presets are protected. Duplicate the preset to create an editable copy.', 'freedomofassembly_error'=>1 ) ) ); exit;
            }
            $this->render_preset_editor( $edit_id, $preset );
            return;
        }
        $presets = $this->all_presets( true );
        $events  = $this->get_events();
        $active_event_id = $this->active_event_id();
        ?>
        <div class="wrap freedomofassembly-admin-wrap">
            <h1>Event templates</h1>
            <?php $this->notice(); ?>
            <p>Presets provide starting settings for new events only. Changing a preset never updates existing, duplicated or archived events.</p>
            <div class="freedomofassembly-admin-grid">
                <section class="freedomofassembly-admin-card">
                    <h2>Create preset from an event</h2>
                    <p>Use an existing event as the complete preset editor. Save the event first, then capture its current page, form, email and design settings.</p>
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                        <?php wp_nonce_field( 'freedomofassembly_create_preset' ); ?>
                        <input type="hidden" name="action" value="freedomofassembly_create_preset">
                        <p><label>Preset name<br><input class="regular-text" name="preset_name" required></label></p>
                        <p><label>Description<br><textarea class="large-text" rows="3" name="preset_description"></textarea></label></p>
                        <p><label>Source event<br><select name="event_id" required><?php foreach ( $events as $event ) : ?><option value="<?php echo esc_attr( $event->id ); ?>" <?php selected( $active_event_id, $event->id ); ?>><?php echo esc_html( $event->title ); ?></option><?php endforeach; ?></select></label></p>
                        <button class="button button-primary">Create Preset</button>
                    </form>
                </section>
                <section class="freedomofassembly-admin-card">
                    <h2>How preset changes work</h2>
                    <ul>
                        <li>Built-in presets are protected; duplicate one to customize it.</li>
                        <li>Custom presets can be renamed or refreshed from any saved event.</li>
                        <li>Archived presets are unavailable when creating a new event but remain recoverable.</li>
                        <li>Deleting a custom preset does not affect events already created from it.</li>
                    </ul>
                </section>
            </div>
            <section class="freedomofassembly-admin-card freedomofassembly-admin-card-wide">
                <h2>Available templates</h2>
                <div class="foa-library-tools" id="foa-preset-tools" hidden><label>Search templates <input type="search" id="foa-preset-search"></label><label>Type <select id="foa-preset-filter"><option value="all">All types</option><option value="built-in">Built-in</option><option value="custom">Custom</option></select></label><span id="foa-preset-count" aria-live="polite"></span></div>
                <div class="freedomofassembly-table-wrap"><table id="foa-preset-table" class="widefat striped"><thead><tr><th>Preset</th><th>Type</th><th>Status</th><th>Summary</th><th>Actions</th></tr></thead><tbody>
                <?php foreach ( $presets as $id => $preset ) : $built_in = 'built_in' === ( $preset['type'] ?? '' ); ?>
                    <tr data-preset-type="<?php echo $built_in?'built-in':'custom'; ?>">
                        <td><?php $this->foa_preset_thumbnail($preset['settings'] ?? array(),$preset['name']); ?><strong><?php echo esc_html( $preset['name'] ); ?></strong><br><span class="description"><?php echo esc_html( $preset['description'] ?? '' ); ?></span></td>
                        <td><?php echo $built_in ? 'Built-in' : 'Custom'; ?></td>
                        <td><?php echo esc_html( ucfirst( $preset['status'] ?? 'active' ) ); ?></td>
                        <td><?php $settings=$preset['settings'] ?? array(); echo esc_html( ( 'public' === ( $settings['registration_access'] ?? '' ) ? 'Public' : 'Invitation only' ) . ' · ' . ucfirst( str_replace('_',' ', $settings['response_mode'] ?? 'rsvp') ) . ' · Calendar ' . ( ! empty($settings['show_calendar_links']) ? 'on' : 'off' ) ); ?></td>
                        <td><div class="freedomofassembly-event-row-actions">
                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'freedomofassembly_duplicate_preset_' . $id ); ?><input type="hidden" name="action" value="freedomofassembly_duplicate_preset"><input type="hidden" name="preset_id" value="<?php echo esc_attr( $id ); ?>"><input type="hidden" name="preset_name" value="<?php echo esc_attr( $preset['name'] . ' Copy' ); ?>"><button class="button button-small">Duplicate</button></form>
                            <?php if ( ! $built_in ) : ?>
                            <a class="button button-small button-primary" href="<?php echo esc_url( $this->admin_url_for( 'freedomofassembly-presets', array( 'edit_preset'=>$id ) ) ); ?>">Edit preset</a>
                            <details><summary class="button button-small">Refresh from event</summary><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="freedomofassembly-preset-inline-form"><?php wp_nonce_field( 'freedomofassembly_update_preset_' . $id ); ?><input type="hidden" name="action" value="freedomofassembly_update_preset"><input type="hidden" name="preset_id" value="<?php echo esc_attr( $id ); ?>"><input type="hidden" name="preset_name" value="<?php echo esc_attr( $preset['name'] ); ?>"><input type="hidden" name="preset_description" value="<?php echo esc_attr( $preset['description'] ?? '' ); ?>"><p><label>Replace all settings from saved event<br><select name="event_id" required><option value="">Choose an event</option><?php foreach ( $events as $event ) : ?><option value="<?php echo esc_attr( $event->id ); ?>"><?php echo esc_html( $event->title ); ?></option><?php endforeach; ?></select></label></p><button class="button button-primary button-small">Refresh preset</button></form></details>
                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'freedomofassembly_preset_status_' . $id ); ?><input type="hidden" name="action" value="freedomofassembly_preset_status"><input type="hidden" name="preset_id" value="<?php echo esc_attr( $id ); ?>"><input type="hidden" name="preset_status_action" value="<?php echo 'archived' === ( $preset['status'] ?? '' ) ? 'restore' : 'archive'; ?>"><button class="button button-small"><?php echo 'archived' === ( $preset['status'] ?? '' ) ? 'Restore' : 'Archive'; ?></button></form>
                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Delete this custom preset? Existing events will not be affected.');"><?php wp_nonce_field( 'freedomofassembly_delete_preset_' . $id ); ?><input type="hidden" name="action" value="freedomofassembly_delete_preset"><input type="hidden" name="preset_id" value="<?php echo esc_attr( $id ); ?>"><button class="button button-small button-link-delete">Delete</button></form>
                            <?php endif; ?>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table></div>
            </section>
        </div>
        <?php
    }

    public function admin_event_settings() {
        $this->require_admin();
        $event_id = $this->active_event_id();
        $event = $this->get_event( $event_id );
        if ( ! $event ) {
            echo '<div class="wrap freedomofassembly-admin-wrap"><h1>Event settings</h1><p>No event selected. <a href="'.esc_url($this->admin_url_for('freedomofassembly')).'#freedomofassembly-add-event">Create or select an event</a>.</p></div>';
            return;
        }
        $registration_fields = $this->registration_fields( $event );
        if ( ! is_array( $registration_fields ) ) {
            $registration_fields = array();
        }
        $image_ids = json_decode( (string) $event->hero_image_ids, true );
        if ( ! is_array( $image_ids ) ) {
            $image_ids = array();
        }
        $available_coordinators = $this->get_coordinator_users();
        $assigned_coordinator_ids = array_map( static function( $user ) { return (int) $user->ID; }, $this->get_coordinators_for_event( $event_id ) );
        $event_preview_data = array(
            'eventName' => $event->title,
            'eventDate' => $this->format_event_date( $event ),
            'eventTime' => $this->format_event_time( $event ),
            'venue' => $event->venue,
            'address' => $event->address,
            'heroImage' => ! empty( $image_ids ) ? wp_get_attachment_image_url( (int) $image_ids[0], 'large' ) : '',
            'staticImage' => ! empty( $event->hero_static_image_id ) ? wp_get_attachment_image_url( (int) $event->hero_static_image_id, 'large' ) : '',
        );
        $event_tokens = array(
            '{event_name}' => 'Event name',
            '{event_date}' => 'Displayed event date',
            '{event_time}' => 'Displayed event time',
            '{venue}' => 'Venue',
            '{event_address}' => 'Venue address',
            '{reply_to_email}' => 'Event Reply-To email',
        );
        ?>
        <div class="wrap freedomofassembly-admin-wrap">
            <h1>Event Settings</h1>
            <?php $this->notice(); ?>
            <?php $this->admin_event_selector( $event_id ); $this->foa_event_workflow($event_id,'freedomofassembly-event'); ?>
            <nav class="foa-settings-tabs" aria-label="Event settings sections" hidden>
                <button type="button" class="button" data-foa-tab="details">Details</button>
                <button type="button" class="button" data-foa-tab="design">Design</button>
                <button type="button" class="button" data-foa-tab="registration">Registration</button>
            </nav>
            <div class="foa-editor-tools foa-event-toolbar" hidden><button type="button" class="button" id="foa-preview-toggle" aria-controls="foa-live-preview" aria-expanded="true">Hide live preview</button><span class="description">Preview unsaved page changes</span></div>
            <div data-foa-panel="design"><?php $this->foa_visual_form($event_id); if(current_user_can('manage_options')) { $this->foa_event_brand_form($event); $this->foa_event_media_form($event,'thumbnail'); } ?></div>
            <?php $this->door_link($event); $this->foa_series_link($event); ?>
            <div class="freedomofassembly-event-summary"><strong><?php echo esc_html( ucfirst( str_replace( '_', ' ', $event->registration_access ?? 'invitation_only' ) ) ); ?> · <?php echo esc_html( ucfirst( $event->response_mode ?? 'rsvp' ) ); ?></strong><span><?php echo esc_html( $this->format_event_date( $event ) ?: 'Date hidden' ); ?> · <?php echo esc_html( $this->format_event_time( $event ) ?: 'Time hidden' ); ?> · Calendar links <?php echo ! empty( $event->show_calendar_links ) ? 'on' : 'off'; ?></span></div>
            <div id="freedomofassembly-event-settings-designer" class="freedomofassembly-event-settings-designer" data-preview="<?php echo esc_attr( wp_json_encode( $event_preview_data ) ); ?>" data-ajax-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-preview-nonce="<?php echo esc_attr( wp_create_nonce( 'freedomofassembly_event_live_preview' ) ); ?>" data-preview-token="<?php echo esc_attr( wp_generate_password( 20, false, false ) ); ?>">
                <div class="freedomofassembly-event-settings-controls">
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="freedomofassembly-settings-form freedomofassembly-event-settings-form" id="foa-event-save">
                <?php wp_nonce_field( 'freedomofassembly_save_event' ); ?>
                <input type="hidden" name="action" value="freedomofassembly_save_event">
                <input type="hidden" name="foa_settings_tab" value="details">
                <?php $this->foa_workflow_input(); ?>
                <input type="hidden" name="event_id" value="<?php echo esc_attr( $event_id ); ?>">
                <section class="freedomofassembly-admin-card freedomofassembly-token-card" data-foa-panel="shared" data-default-open="false">
                    <h2>Reusable event tokens</h2>
                    <p>Click a token to insert it at the cursor in a compatible Event Settings text field. The preview uses the current event values.</p>
                    <div class="freedomofassembly-token-list">
                        <?php foreach ( $event_tokens as $token => $label ) : ?><button type="button" class="freedomofassembly-token-chip" data-token="<?php echo esc_attr( $token ); ?>" title="<?php echo esc_attr( $label ); ?>"><?php echo esc_html( $token ); ?></button><?php endforeach; ?>
                    </div>
                </section>

                <section class="freedomofassembly-admin-card" data-foa-panel="details" data-default-open="true">
                    <h2>Event identity &amp; public heading</h2><p class="description">Set the event name used in the dashboard and email tokens, its URL, and the heading visitors see.</p>
                    <div class="freedomofassembly-admin-form-grid">
                        <p><label>Event name *<input name="title" value="<?php echo esc_attr( $event->title ); ?>" required></label></p>
                        <p><label>URL slug *<input name="slug" value="<?php echo esc_attr( $event->slug ); ?>" required></label><span class="foa-slug-preview" data-base="<?php echo esc_attr(home_url('/')); ?>">Proposed URL: <code><?php echo esc_html(home_url('/'.$event->slug.'/')); ?></code></span><span class="description">WordPress may adjust the final URL. Existing event paths are redirected where possible.</span></p>
                        <div class="freedomofassembly-field-wide foa-hero-heading-control"><fieldset class="foa-heading-mode"><legend><strong>Public event heading</strong></legend><label><input type="radio" name="foa_heading_display" value="dynamic" <?php checked(trim((string)$event->hero_heading)===''||trim((string)$event->hero_heading)==='{event_name}'); ?>> Use current event name</label> <label><input type="radio" name="foa_heading_display" value="custom" <?php checked(trim((string)$event->hero_heading)!==''&&trim((string)$event->hero_heading)!=='{event_name}'); ?>> Use a custom heading</label></fieldset><p class="foa-hero-heading-input"><label>Custom heading<input name="hero_heading" value="<?php echo esc_attr( $event->hero_heading ); ?>"></label><small>Use the current event name or enter a custom headline.</small></p><p class="foa-heading-example" hidden aria-live="polite"></p></div>
                    </div>
                </section>

                <section class="freedomofassembly-admin-card" data-foa-panel="details">
                    <h2>Event Coordinators</h2>
                    <p>Assign one or more Events Coordinators to this event. Assigned Coordinators can manage this event’s invitees, reminders, mail-merge activity and reports, but cannot manage attendee data for other events unless separately assigned.</p>
                    <?php if ( $available_coordinators ) : ?>
                        <?php foreach ( $available_coordinators as $coordinator ) : ?>
                            <label style="display:block;margin:6px 0"><input type="checkbox" name="event_coordinator_user_ids[]" value="<?php echo esc_attr( $coordinator->ID ); ?>" <?php checked( in_array( (int) $coordinator->ID, $assigned_coordinator_ids, true ) ); ?>> <strong><?php echo esc_html( $coordinator->display_name ?: $coordinator->user_email ); ?></strong> — <?php echo esc_html( $coordinator->user_email ); ?></label>
                        <?php endforeach; ?>
                    <?php else : ?>
                        <p>No Events Coordinators are currently available. Add one under <a href="<?php echo esc_url( $this->admin_url_for( 'freedomofassembly-users' ) ); ?>">User Access</a>.</p>
                    <?php endif; ?>
                    <p class="description">Event Admins retain access to every event regardless of assignment.</p>
                </section>

                <section class="freedomofassembly-admin-card" data-foa-panel="details" data-default-open="true">
                    <h2>Date and time</h2>
                    <div class="freedomofassembly-admin-form-grid">
                        <p><label>Date<input type="date" name="event_date" value="<?php echo esc_attr( $event->event_date ); ?>" required></label></p>
                        <p><label>Start time<input type="time" name="start_time" value="<?php echo esc_attr( substr( $event->start_time, 0, 5 ) ); ?>" required></label></p>
                        <p><label>End time<input type="time" name="end_time" value="<?php echo esc_attr( substr( $event->end_time, 0, 5 ) ); ?>" required></label></p>
                        <p><label>Timezone<input name="timezone" value="<?php echo esc_attr( $event->timezone ); ?>" required></label></p>
                        <p><label>Date shown publicly<select name="date_display_mode"><option value="exact" <?php selected( $event->date_display_mode ?? 'exact', 'exact' ); ?>>Exact event date</option><option value="custom" <?php selected( $event->date_display_mode ?? 'exact', 'custom' ); ?>>Custom date text</option><option value="hide" <?php selected( $event->date_display_mode ?? 'exact', 'hide' ); ?>>Hide date</option></select></label></p>
                        <p><label>Custom date text<input name="custom_date_text" value="<?php echo esc_attr( $event->custom_date_text ?? '' ); ?>" placeholder="For example: During the Paris Air Show"></label></p>
                        <p><label>Time shown publicly<select name="time_display_mode"><option value="exact" <?php selected( $event->time_display_mode ?? 'exact', 'exact' ); ?>>Exact event time</option><option value="custom" <?php selected( $event->time_display_mode ?? 'exact', 'custom' ); ?>>Custom time text</option><option value="hide" <?php selected( $event->time_display_mode ?? 'exact', 'hide' ); ?>>Hide time</option></select></label></p>
                        <p><label>Custom time text<input name="custom_time_text" value="<?php echo esc_attr( $event->custom_time_text ?? '' ); ?>" placeholder="For example: Meetings by appointment"></label></p>
                    </div>
                </section>

                <section class="freedomofassembly-admin-card" data-foa-panel="details" data-default-open="true">
                    <h2>Location</h2>
                    <?php if($this->library_places()): $this->place_selector('pick_place'); ?>
                    <p><button type="button" id="foa-use-place" class="button">Use saved venue</button> <span id="foa-place-result" role="status"></span></p>
                    <?php endif; if(current_user_can('manage_options')): ?><p><a href="<?php echo esc_url($this->foa_onboarding_url('venues')); ?>" target="_blank" rel="noopener">Manage venue library ↗</a></p><?php endif; ?>
                    <div class="freedomofassembly-admin-form-grid">
                        <p><label>Venue<input name="venue" value="<?php echo esc_attr( $event->venue ); ?>"></label></p>
                        <p class="freedomofassembly-field-wide"><label>Address<textarea name="address" rows="2"><?php echo esc_textarea( $event->address ); ?></textarea></label></p>
                        <p class="freedomofassembly-field-wide"><label>Google Maps link URL<input type="url" name="maps_url" value="<?php echo esc_attr( $event->maps_url ); ?>"></label></p>
                        <p class="freedomofassembly-field-wide"><label>Google Maps embed URL<input type="url" name="maps_embed_url" value="<?php echo esc_attr( $event->maps_embed_url ); ?>"><small>Use a Google Maps embed URL. The default is generated from the venue address.</small></label></p>
                    </div>
                </section>

                <section class="freedomofassembly-admin-card" data-foa-panel="design">
                    <h2>Design colors</h2>
                    <p>These colors apply only to the self-contained event page and are retained when the event is duplicated.</p>
                    <div class="freedomofassembly-admin-form-grid freedomofassembly-background-mode-controls">
                        <p><label>Event details background type<select name="details_background_mode" class="freedomofassembly-background-mode" data-group="details"><option value="color" <?php selected( $event->details_background_mode ?? 'color', 'color' ); ?>>Solid color</option><option value="image" <?php selected( $event->details_background_mode ?? 'color', 'image' ); ?>>Static image</option><option value="none" <?php selected( $event->details_background_mode ?? 'color', 'none' ); ?>>No background</option></select></label></p>
                        <p><label>Response section background type<select name="rsvp_background_mode" class="freedomofassembly-background-mode" data-group="rsvp"><option value="color" <?php selected( $event->rsvp_background_mode ?? 'color', 'color' ); ?>>Solid color</option><option value="image" <?php selected( $event->rsvp_background_mode ?? 'color', 'image' ); ?>>Static image</option><option value="none" <?php selected( $event->rsvp_background_mode ?? 'color', 'none' ); ?>>No background</option></select></label></p>
                    </div>
                    <div class="freedomofassembly-admin-grid">
                      <div data-mode-group="details" data-mode-show="image"><h3>Event details image</h3><input type="hidden" id="details_background_image_id" name="details_background_image_id" value="<?php echo esc_attr( (int) ( $event->details_background_image_id ?? 0 ) ); ?>"><button type="button" class="button freedomofassembly-select-logo" data-target="#details_background_image_id" data-preview="#details-bg-preview">Select image</button> <button type="button" class="button-link-delete freedomofassembly-clear-logo" data-target="#details_background_image_id" data-preview="#details-bg-preview">Clear</button><div id="details-bg-preview" class="freedomofassembly-logo-preview"><?php if ( ! empty( $event->details_background_image_id ) ) { echo wp_get_attachment_image( (int) $event->details_background_image_id, 'medium' ); } ?></div><p><label>Overlay color<input type="color" name="details_overlay_color" value="<?php echo esc_attr( $event->details_overlay_color ?? '#061c2b' ); ?>"></label></p><p><label>Overlay opacity<input type="number" min="0" max="1" step="0.05" name="details_overlay_opacity" value="<?php echo esc_attr( $event->details_overlay_opacity ?? 0.15 ); ?>"></label></p></div>
                      <div data-mode-group="rsvp" data-mode-show="image"><h3>Response section image</h3><input type="hidden" id="rsvp_background_image_id" name="rsvp_background_image_id" value="<?php echo esc_attr( (int) ( $event->rsvp_background_image_id ?? 0 ) ); ?>"><button type="button" class="button freedomofassembly-select-logo" data-target="#rsvp_background_image_id" data-preview="#rsvp-bg-preview">Select image</button> <button type="button" class="button-link-delete freedomofassembly-clear-logo" data-target="#rsvp_background_image_id" data-preview="#rsvp-bg-preview">Clear</button><div id="rsvp-bg-preview" class="freedomofassembly-logo-preview"><?php if ( ! empty( $event->rsvp_background_image_id ) ) { echo wp_get_attachment_image( (int) $event->rsvp_background_image_id, 'medium' ); } ?></div><p><label>Overlay color<input type="color" name="rsvp_overlay_color" value="<?php echo esc_attr( $event->rsvp_overlay_color ?? '#061c2b' ); ?>"></label></p><p><label>Overlay opacity<input type="number" min="0" max="1" step="0.05" name="rsvp_overlay_opacity" value="<?php echo esc_attr( $event->rsvp_overlay_opacity ?? 0.55 ); ?>"></label></p></div>
                    </div>
                    <div class="freedomofassembly-admin-form-grid">
                        <p><label>Accent and button color<input type="color" name="accent_color" value="<?php echo esc_attr( $event->accent_color ); ?>"></label></p>
                        <p><label>Hero text color<input type="color" name="hero_text_color" value="<?php echo esc_attr( $event->hero_text_color ); ?>"></label></p>
                        <p><label>Heading color<input type="color" name="heading_color" value="<?php echo esc_attr( $event->heading_color ); ?>"></label></p>
                        <p><label>Body text color<input type="color" name="body_text_color" value="<?php echo esc_attr( $event->body_text_color ); ?>"></label></p>
                        <p><label>Event details background<input type="color" name="details_background_color" value="<?php echo esc_attr( $event->details_background_color ); ?>"></label></p>
                        <p><label>Details / response card background<input type="color" name="card_background_color" value="<?php echo esc_attr( $event->card_background_color ); ?>"></label></p>
                        <p><label>Response section background<input type="color" name="rsvp_background_color" value="<?php echo esc_attr( $event->rsvp_background_color ); ?>"></label></p>
                        <p><label>Response section text<input type="color" name="rsvp_text_color" value="<?php echo esc_attr( $event->rsvp_text_color ); ?>"></label></p>
                        <p><label>Footer background<input type="color" name="footer_background_color" value="<?php echo esc_attr( $event->footer_background_color ); ?>"></label></p>
                        <p><label>Footer text<input type="color" name="footer_text_color" value="<?php echo esc_attr( $event->footer_text_color ); ?>"></label></p>
                    </div>
                </section>

                <section class="freedomofassembly-admin-card" data-foa-panel="design">
                    <h2>Page typography</h2>
                    <p>Choose broad, reliable font families. The heading font applies to the hero title and section headings; the body font applies to small headings, supporting and paragraph text. Site default inherits the active theme.</p>
                    <div class="freedomofassembly-admin-form-grid">
                        <p><label>Heading font<select name="page_heading_font"><?php foreach ( $this->font_presets() as $key => $font ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $event->page_heading_font ?? 'serif', $key ); ?>><?php echo esc_html( $font['label'] ); ?></option><?php endforeach; ?></select></label></p>
                        <p><label>Body font<select name="page_body_font"><?php foreach ( $this->font_presets() as $key => $font ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $event->page_body_font ?? 'sans', $key ); ?>><?php echo esc_html( $font['label'] ); ?></option><?php endforeach; ?></select></label></p>
                    </div>
                </section>

                <section class="freedomofassembly-admin-card" data-foa-panel="design" data-default-open="true">
                    <h2>Hero and branding</h2>
                    <p>Choose a slideshow, a single static image or a solid-color hero. Select 6–12 images. Prepare each image at 1800 × 1200 px. Images crossfade while gently panning, gliding, zooming in or zooming out behind a dark overlay; the event text remains static.</p>
                    <div class="freedomofassembly-logo-settings">
                        <div>
                            <h3>Primary organizer logo</h3>
                            <input type="hidden" id="freedomofassembly_logo_id" name="freedomofassembly_logo_id" value="<?php echo esc_attr( (int) $event->gatherflow_logo_id ); ?>">
                            <button type="button" class="button freedomofassembly-select-logo" data-target="#freedomofassembly_logo_id" data-preview="#freedomofassembly-logo-preview">Select or replace logo</button>
                            <button type="button" class="button-link-delete freedomofassembly-clear-logo" data-target="#freedomofassembly_logo_id" data-preview="#freedomofassembly-logo-preview">Clear</button>
                            <div id="freedomofassembly-logo-preview" class="freedomofassembly-logo-preview"><?php if ( $event->gatherflow_logo_id ) { echo wp_get_attachment_image( (int) $event->gatherflow_logo_id, 'medium' ); } ?></div>
                        </div>
                        <input type="hidden" name="lr_logo_id" value="<?php echo esc_attr((int)$event->lr_logo_id); ?>">
                    </div>
                    <div class="freedomofassembly-admin-form-grid freedomofassembly-background-mode-controls">
                        <p><label>Hero background<select name="hero_background_mode" class="freedomofassembly-background-mode" data-group="hero"><option value="slideshow" <?php selected( $event->hero_background_mode ?? 'slideshow', 'slideshow' ); ?>>Slideshow</option><option value="static" <?php selected( $event->hero_background_mode ?? 'slideshow', 'static' ); ?>>Static image</option><option value="solid" <?php selected( $event->hero_background_mode ?? 'slideshow', 'solid' ); ?>>Solid color</option></select></label></p>
                        <p data-mode-group="hero" data-mode-show="solid"><label>Hero solid color<input type="color" name="hero_solid_color" value="<?php echo esc_attr( $event->hero_solid_color ?? '#061c2b' ); ?>"></label></p>
                    </div>
                    <div data-mode-group="hero" data-mode-show="static">
                        <input type="hidden" id="hero_static_image_id" name="hero_static_image_id" value="<?php echo esc_attr( (int) ( $event->hero_static_image_id ?? 0 ) ); ?>" data-url="<?php echo esc_url( ! empty( $event->hero_static_image_id ) ? wp_get_attachment_image_url( (int) $event->hero_static_image_id, 'medium' ) : '' ); ?>">
                        <button type="button" class="button freedomofassembly-select-logo" data-target="#hero_static_image_id" data-preview="#hero-static-preview">Select or replace static image</button>
                        <button type="button" class="button-link-delete freedomofassembly-clear-logo" data-target="#hero_static_image_id" data-preview="#hero-static-preview">Clear</button>
                        <div id="hero-static-preview" class="freedomofassembly-logo-preview"><?php if ( ! empty( $event->hero_static_image_id ) ) { echo wp_get_attachment_image( (int) $event->hero_static_image_id, 'medium' ); } ?></div>
                    </div>
                    <div data-mode-group="hero" data-mode-show="slideshow">
                    <input type="hidden" id="freedomofassembly_hero_image_ids" name="hero_image_ids" value="<?php echo esc_attr( implode( ',', array_map( 'absint', $image_ids ) ) ); ?>">
                    <button type="button" class="button" id="freedomofassembly-select-hero-images">Select or replace slideshow images</button>
                    <button type="button" class="button-link-delete" id="freedomofassembly-clear-hero-images">Clear images</button>
                    <div id="freedomofassembly-hero-preview" class="freedomofassembly-image-preview">
                        <?php foreach ( $image_ids as $image_id ) : $thumb = wp_get_attachment_image_url( (int) $image_id, 'thumbnail' ); if ( $thumb ) : ?><img src="<?php echo esc_url( $thumb ); ?>" data-id="<?php echo esc_attr( $image_id ); ?>" alt=""><?php endif; endforeach; ?>
                    </div>
                    </div>
                    <div class="freedomofassembly-admin-form-grid">
                        <p><label>Overlay color<input type="color" name="overlay_color" value="<?php echo esc_attr( $event->overlay_color ); ?>"></label></p>
                        <p><label>Overlay opacity (0–1)<input type="number" name="overlay_opacity" value="<?php echo esc_attr( $event->overlay_opacity ); ?>" min="0" max="1" step="0.05"></label></p>
                        <p><label>Time per slide (ms)<input type="number" name="slide_interval" value="<?php echo esc_attr( $event->slide_interval ); ?>" min="3000" step="100"></label></p>
                        <p><label>Crossfade duration (ms)<input type="number" name="transition_duration" value="<?php echo esc_attr( $event->transition_duration ); ?>" min="400" step="100"></label></p>
                        <p class="freedomofassembly-field-wide"><label>Small heading above event title (optional)<input name="hero_eyebrow" value="<?php echo esc_attr( $event->hero_eyebrow ); ?>"></label></p>
                        <p><label>Small heading color<input type="color" name="hero_eyebrow_color" value="<?php echo esc_attr( sanitize_hex_color( $event->hero_eyebrow_color ?? '' ) ?: $event->hero_text_color ); ?>"></label></p>
                        <p><label>Small heading size (px)<input type="number" name="hero_eyebrow_font_size" min="8" max="30" value="<?php echo esc_attr( (int) ( $event->hero_eyebrow_font_size ?? 12 ) ); ?>"></label></p>
                        <p><label>Small heading weight<select name="hero_eyebrow_font_weight"><?php foreach ( array( 400 => 'Regular', 600 => 'Semibold', 700 => 'Bold' ) as $weight => $label ) : ?><option value="<?php echo esc_attr( $weight ); ?>" <?php selected( (int) ( $event->hero_eyebrow_font_weight ?? 700 ), $weight ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></label></p>
                        <p><label>Event title color<input type="color" name="hero_title_color" value="<?php echo esc_attr( sanitize_hex_color( $event->hero_title_color ?? '' ) ?: $event->hero_text_color ); ?>"></label></p>
                        <p><label>Desktop title size (px)<input type="number" name="hero_title_font_size" min="36" max="120" value="<?php echo esc_attr( (int) ( $event->hero_title_font_size ?? 94 ) ); ?>"></label></p>
                        <p><label>Mobile title size (px)<input type="number" name="hero_title_mobile_size" min="28" max="72" value="<?php echo esc_attr( (int) ( $event->hero_title_mobile_size ?? 52 ) ); ?>"></label></p>
                        <p><label>Event title weight<select name="hero_title_font_weight"><?php foreach ( array( 400 => 'Regular', 600 => 'Semibold', 700 => 'Bold' ) as $weight => $label ) : ?><option value="<?php echo esc_attr( $weight ); ?>" <?php selected( (int) ( $event->hero_title_font_weight ?? 400 ), $weight ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></label></p>
                        <p class="freedomofassembly-field-wide"><label>Hero subheading<textarea name="hero_subheading" rows="2"><?php echo esc_textarea( $event->hero_subheading ); ?></textarea></label></p>
                    </div>
                </section>

                <section class="freedomofassembly-admin-card" data-foa-panel="details">
                    <h2>Event details copy</h2>
                    <div class="freedomofassembly-admin-form-grid">
                        <p><label>Small heading above event details (optional)<input name="details_eyebrow" value="<?php echo esc_attr( $event->details_eyebrow ?? 'Event details' ); ?>"></label><small>Leave blank to hide the small heading.</small></p>
                        <p><label>Details section heading<input name="details_heading" value="<?php echo esc_attr( $event->details_heading ?? 'Join us' ); ?>"></label></p>
                    </div>
                    <div class="freedomofassembly-editor-field"><label><strong>Description</strong></label><?php wp_editor( $event->description, 'freedomofassembly_event_description', $this->editor_settings( 'description' ) ); ?><p class="description">Use Paragraph, Heading 2–4, bold, italic, links, lists and the Small/Large text presets. H1 remains reserved for the event title.</p></div>
                </section>

                <section class="foa-registration-overview" data-foa-panel="registration">
                    <div class="foa-list-heading"><h2>Registration overview</h2><?php $saved_counts=$this->foa_dashboard_counts(array($event))[$event_id]??null; $limit=max(1,(int)$event->capacity); $reg=$this->foa_admin_registration_label($event,$saved_counts); ?><span class="foa-status foa-status-<?php echo esc_attr($reg[0]); ?>"><?php echo esc_html($reg[1]); ?></span></div>
                    <?php if(is_array($saved_counts)): ?>
                    <?php if($this->foa_open_rsvp($event)): $confirmed=$saved_counts['attending']; ?>
                    <div class="foa-capacity-line"><strong><?php echo esc_html($confirmed.' / '.$limit); ?> confirmed</strong><span><?php echo esc_html(max(0,$limit-$confirmed)); ?> places remaining</span></div>
                    <progress class="foa-capacity-progress<?php echo $confirmed>=$limit?' is-full':''; ?>" max="<?php echo esc_attr($limit); ?>" value="<?php echo esc_attr(min($confirmed,$limit)); ?>" aria-label="Confirmed attendance"></progress>
                    <?php endif; ?>
                    <div class="foa-overview-counts"><div><strong><?php echo esc_html($saved_counts['total']); ?></strong><span>Guests</span></div><div><strong><?php echo esc_html($saved_counts['attending']); ?></strong><span><?php echo ($event->response_mode??'rsvp')==='rsvp'?'Confirmed':'Positive responses'; ?></span></div><div><strong><?php echo esc_html($saved_counts['no_response']); ?></strong><span>No response</span></div><div><strong><?php echo esc_html($saved_counts['not_attending']); ?></strong><span>Declined</span></div></div>
                    <?php else: ?><p>Guest totals are temporarily unavailable.</p><?php endif; ?>
                    <p class="description">Based on saved settings and current guest records. Save changes to update registration status. <a href="<?php echo esc_url($this->admin_url_for('freedomofassembly-invitees',array('event_id'=>$event_id))); ?>">Manage guests</a></p>
                    <?php if($this->foa_open_rsvp($event)): $notice_state=get_option('foa_capacity_notice_v2_'.(int)$event_id,array()); $prefs=$this->foa_capacity_preferences($event_id); ?>
                    <div class="foa-alert-summary"><?php foreach(array('approach'=>'Approaching capacity','full'=>'Capacity reached','reopen'=>'Places available again') as $type=>$label): ?><span><?php echo esc_html($label); ?>: <strong><?php echo !empty($prefs[$type])?((int)($notice_state['limit']??0)===$limit&&!empty($notice_state['notices'][$type]['sent'])?'Handled':'Enabled'):'Off'; ?></strong></span><?php endforeach; ?></div>
                    <?php endif; ?>
                </section>
                <section class="freedomofassembly-admin-card" data-foa-panel="registration" data-default-open="true">
                    <h2>Registration and tickets</h2>
                    <?php $policy=$this->admission($event_id); $this->admission_fields($policy); ?>
                    <input type="hidden" name="policy_version" value="<?php echo esc_attr(hash('sha256',wp_json_encode($policy))); ?>">
                    <p><a target="_blank" rel="noopener" href="<?php echo esc_url($this->door_url($event_id)); ?>">Assign check-in staff and open attendance ↗</a></p>
                    <p>These settings broaden an event without changing the invitation-only RSVP workflow used for private events.</p>
                    <div class="freedomofassembly-admin-form-grid">
                        <p><label>Who may respond<select name="registration_access"><option value="invitation_only" <?php selected( $event->registration_access ?? 'invitation_only', 'invitation_only' ); ?>>Invitation list only</option><option value="public" <?php selected( $event->registration_access ?? 'invitation_only', 'public' ); ?>>Anyone with the page link</option></select></label></p>
                        <p><label>Response purpose<select name="response_mode"><option value="rsvp" <?php selected( $event->response_mode ?? 'rsvp', 'rsvp' ); ?>>Attendance RSVP</option><option value="interest" <?php selected( $event->response_mode ?? 'rsvp', 'interest' ); ?>>Indicate interest</option><option value="connect" <?php selected( $event->response_mode ?? 'rsvp', 'connect' ); ?>>Connect with us</option><option value="custom" <?php selected( $event->response_mode ?? 'rsvp', 'custom' ); ?>>Custom response</option></select></label></p>
                        <p class="freedomofassembly-field-wide"><label>Response prompt<input name="response_prompt" value="<?php echo esc_attr( $event->response_prompt ?? 'Are you able to attend?' ); ?>"></label></p>
                        <p><label>Positive response label<input name="positive_response_label" value="<?php echo esc_attr( $event->positive_response_label ?? 'Yes, I will attend.' ); ?>"></label></p>
                        <p><label>Negative response label<input name="negative_response_label" value="<?php echo esc_attr( $event->negative_response_label ?? 'No, I cannot attend.' ); ?>"><small>Used only for Attendance RSVP mode.</small></label></p>
                        <p><label>Submit button label<input name="response_submit_label" value="<?php echo esc_attr( $event->response_submit_label ?? 'Submit RSVP' ); ?>"></label></p>
                        <p><label>Hero action label<input name="hero_action_label" value="<?php echo esc_attr( $event->hero_action_label ?? 'Confirm your attendance' ); ?>"></label></p>
                        <p><label><input type="checkbox" name="show_calendar_links" value="1" <?php checked( ! isset( $event->show_calendar_links ) || (int) $event->show_calendar_links ); ?>> Show Add to Calendar links after a positive response</label></p>
                    </div>
                </section>

                <section class="freedomofassembly-admin-card" data-foa-panel="registration" data-default-open="true">
                    <h2>Capacity and availability</h2>
                    <p>For public attendance RSVPs, new confirmations close automatically at capacity and prioritize the enabled waitlist when places open. Administrators can override the limit.</p>
                    <?php $this->wl_fields($event_id); ?>
                    <div class="freedomofassembly-admin-form-grid">
                        <p><label>Maximum attendees<input type="number" name="capacity" value="<?php echo esc_attr( $event->capacity ); ?>" min="1" max="1000000" required></label><small><?php echo esc_html($this->confirmed_attendee_count($event->id)); ?> confirmed. Public attendance registration stops accepting new confirmations at this limit. Existing RSVP changes remain available during the registration window.</small></p>
                        <p><label>Capacity alert at (%)<input type="number" name="foa_capacity_threshold" min="1" max="99" value="<?php echo esc_attr(get_option('foa_capacity_threshold_'.(int)$event->id,90)); ?>"></label><small>Event managers receive separate alerts. Raise the maximum to keep registration open.</small></p>
                        <fieldset><legend><strong>Capacity notifications</strong></legend><input type="hidden" name="foa_capacity_preferences_present" value="1">
                        <?php $prefs=$this->foa_capacity_preferences($event->id); foreach(array('approach'=>'Approaching capacity','full'=>'Capacity reached — new registration full','reopen'=>'Places available again (optional)') as $type=>$label): ?>
                        <p><label><input type="checkbox" name="foa_capacity_notice[<?php echo esc_attr($type); ?>]" value="1" <?php checked(!empty($prefs[$type])); ?>> <?php echo esc_html($label); ?></label></p><?php endforeach; ?>
                        <small>Each alert is sent at most once per capacity setting (changing the threshold also resets the approaching alert). Available-again alerts require an open registration window. These do not change the registration limit.</small></fieldset>
                    </div>
                </section>

                <section class="freedomofassembly-admin-card" data-foa-panel="registration" data-default-open="true">
                    <h2>Registration availability</h2>
                    <p>Leave the opening date blank to allow registration immediately when the page is published. Leave the closing date blank to keep registration open indefinitely.</p>
                    <div class="freedomofassembly-admin-form-grid">
                        <p><label>Registration opens<input type="datetime-local" name="registration_open" value="<?php echo esc_attr( $this->datetime_local_value( $event->registration_open ) ); ?>"></label><small>Optional. Uses the event timezone: <?php echo esc_html( $event->timezone ); ?>.</small></p>
                        <p><label>Registration closes<input type="datetime-local" name="registration_close" value="<?php echo esc_attr( $this->datetime_local_value( $event->registration_close ) ); ?>"></label><small>Optional. Uses the event timezone: <?php echo esc_html( $event->timezone ); ?>.</small></p>
                        <p class="freedomofassembly-field-wide"><label>Message before registration opens<textarea name="registration_not_open_message" rows="3"><?php echo esc_textarea( $event->registration_not_open_message ); ?></textarea></label></p>
                        <p class="freedomofassembly-field-wide"><label>Message after registration closes<textarea name="registration_closed_message" rows="3"><?php echo esc_textarea( $event->registration_closed_message ); ?></textarea></label></p>
                    </div>
                </section>

                <section class="freedomofassembly-admin-card" data-foa-panel="design" data-default-open="true">
                    <h2>Response section copy and styling</h2>
                    <div class="freedomofassembly-admin-form-grid">
                        <p class="freedomofassembly-field-wide"><label>Small heading above registration (optional)<input name="rsvp_kicker" value="<?php echo esc_attr( $event->rsvp_kicker ?? 'Space is limited' ); ?>"><small>Leave blank to hide this line.</small></label></p>
                        <p><label>Callout color<input type="color" name="rsvp_kicker_color" value="<?php echo esc_attr( sanitize_hex_color( $event->rsvp_kicker_color ?? '' ) ?: $event->rsvp_text_color ); ?>"></label></p>
                        <p><label>Callout size (px)<input type="number" name="rsvp_kicker_font_size" min="8" max="30" value="<?php echo esc_attr( (int) ( $event->rsvp_kicker_font_size ?? 12 ) ); ?>"></label></p>
                        <p><label>Callout weight<select name="rsvp_kicker_font_weight"><?php foreach ( array( 400 => 'Regular', 600 => 'Semibold', 700 => 'Bold' ) as $weight => $label ) : ?><option value="<?php echo esc_attr( $weight ); ?>" <?php selected( (int) ( $event->rsvp_kicker_font_weight ?? 700 ), $weight ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></label></p>
                        <p class="freedomofassembly-field-wide"><label>RSVP heading<input name="rsvp_heading" value="<?php echo esc_attr( $event->rsvp_heading ?? 'Please confirm your attendance' ); ?>"></label></p>
                        <p><label>Heading color<input type="color" name="rsvp_heading_color" value="<?php echo esc_attr( sanitize_hex_color( $event->rsvp_heading_color ?? '' ) ?: $event->rsvp_text_color ); ?>"></label></p>
                        <p><label>Heading size (px)<input type="number" name="rsvp_heading_font_size" min="28" max="80" value="<?php echo esc_attr( (int) ( $event->rsvp_heading_font_size ?? 60 ) ); ?>"></label></p>
                        <p class="freedomofassembly-field-wide"><label>Supporting text<textarea name="rsvp_intro" rows="2"><?php echo esc_textarea( $event->rsvp_intro ?? 'Use the email address to which your invitation was sent.' ); ?></textarea><small>Leave blank to hide this line.</small></label></p>
                        <p><label>Supporting text color<input type="color" name="rsvp_intro_color" value="<?php echo esc_attr( sanitize_hex_color( $event->rsvp_intro_color ?? '' ) ?: $event->rsvp_text_color ); ?>"></label></p>
                        <p><label>Supporting text size (px)<input type="number" name="rsvp_intro_font_size" min="12" max="30" value="<?php echo esc_attr( (int) ( $event->rsvp_intro_font_size ?? 18 ) ); ?>"></label></p>
                        <p class="freedomofassembly-field-wide"><label><input type="checkbox" name="privacy_acknowledgment_enabled" value="1" <?php checked( ! isset( $event->privacy_acknowledgment_enabled ) || (int) $event->privacy_acknowledgment_enabled ); ?>> <strong>Show privacy acknowledgment below the submit button</strong></label></p>
                        <p class="freedomofassembly-field-wide"><label>Privacy acknowledgment text<textarea name="privacy_acknowledgment_text" rows="3"><?php echo esc_textarea( $event->privacy_acknowledgment_text ?? 'By submitting this form, you acknowledge that the event organizer will use the information provided to administer this event in accordance with our Privacy Notice.' ); ?></textarea><small>The words “Privacy Notice” will link automatically.</small></label></p>
                        <p class="freedomofassembly-field-wide"><strong>Privacy Notice link</strong><br><?php echo $this->legal_link_html( 'privacy', false, true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><br><small>Managed globally under <a href="<?php echo esc_url( $this->admin_url_for( 'freedomofassembly-legal' ) ); ?>">Legal &amp; Disclaimer</a>. Changes apply immediately to all events.</small></p>
                    </div>
                </section>


                <section class="freedomofassembly-admin-card" data-foa-panel="registration">
                    <h2>Attendee referrals</h2>
                    <p>Choose whether verified invitees may refer a business contact from the event response page. This applies to invitation-only events, and only one referral option is shown for an event.</p>
                    <p><label>Referral option<select name="guest_referral_mode">
                        <option value="neither" <?php selected( $event->guest_referral_mode ?? 'neither', 'neither' ); ?>>Neither — no attendee referral option</option>
                        <option value="nominate" <?php selected( $event->guest_referral_mode ?? 'neither', 'nominate' ); ?>>Nominate an attendee — requires review and approval</option>
                        <option value="invite" <?php selected( $event->guest_referral_mode ?? 'neither', 'invite' ); ?>>Invite an attendee — sends the invitation immediately while capacity remains</option>
                    </select></label></p>
                    <div class="freedomofassembly-admin-form-grid">
                        <p><label><input type="checkbox" name="referral_reason_enabled" value="1" <?php checked( ! isset( $event->referral_reason_enabled ) || (int) $event->referral_reason_enabled ); ?>> Include a reason/question field</label><br><span class="description">Useful for explaining why the contact is appropriate for the event.</span></p>
                        <p><label><input type="checkbox" name="referral_reason_required" value="1" <?php checked( ! empty( $event->referral_reason_required ) ); ?>> Require a response</label><br><span class="description">If enabled, the referral cannot be submitted without an answer.</span></p>
                        <p class="freedomofassembly-field-wide"><label>Question text<input name="referral_reason_question" value="<?php echo esc_attr( $event->referral_reason_question ?? '' ); ?>" placeholder="Leave blank for the mode-specific default"></label><small>Default: “Reason for nominating this person” or “Reason for inviting this person,” depending on the selected referral option.</small></p>
                    </div>
                    <p class="description"><strong>Recommended defaults:</strong> for nominations, show the reason and require it; for direct invitations, show it but make it optional. These settings can be changed for each event.</p>
                    <p class="description"><strong>Nominate:</strong> the Freedom of Assembly employee recorded as Invited By receives the review request, with assigned Coordinator(s) and Event Admin(s) copied. <strong>Invite:</strong> the referred person is added to the invitee list and the saved WordPress invitation is sent automatically. The invite option is unavailable once the current Attending RSVP count reaches event capacity.</p>
                </section>

                <?php
                $notice_fields = array_values( array_filter( $registration_fields, static function( $field ) { return 'notice' === ( $field['type'] ?? '' ); } ) );
                $input_fields = array_values( array_filter( $registration_fields, static function( $field ) { return 'notice' !== ( $field['type'] ?? '' ); } ) );
                $notice_field = ! empty( $notice_fields ) ? $notice_fields[0] : null;
                $notice_enabled = null !== $notice_field;
                $notice_options = $notice_enabled && isset( $notice_field['options'] ) && is_array( $notice_field['options'] ) ? array_values( $notice_field['options'] ) : array();
                $notice_names = $notice_enabled && isset( $notice_field['notice_names'] ) && is_array( $notice_field['notice_names'] ) ? array_values( $notice_field['notice_names'] ) : array();
                ?>
                <section class="freedomofassembly-admin-card" id="freedomofassembly-registration-notices" data-foa-panel="registration">
                    <h2>Notices</h2>
                    <p><label><input type="checkbox" id="freedomofassembly-include-registration-notices" value="1" <?php checked( $notice_enabled ); ?>> <strong>Include Notice(s)</strong></label></p>
                    <p class="description">Selected statements are combined into one paragraph beginning with <strong>Notice:</strong>. Notices do not request or store an attendee response.</p>
                    <div id="freedomofassembly-registration-notices-editor" <?php echo $notice_enabled ? '' : 'hidden'; ?>>
                        <p class="description">Select the statements to include, edit them if needed, and drag them into the desired order. No statements are selected when notices are first enabled.</p>
                        <div id="freedomofassembly-registration-notices-list">
                            <div class="freedomofassembly-registration-notice-row">
                                <input type="hidden" class="freedomofassembly-notice-field-input" name="fields[0][type]" value="notice">
                                <input type="hidden" class="freedomofassembly-notice-field-input" name="fields[0][label]" value="Notice">
                                <input type="hidden" class="freedomofassembly-notice-field-input" name="fields[0][key]" value="<?php echo esc_attr( $notice_field['key'] ?? 'notice' ); ?>">
                                <div class="freedomofassembly-notice-items" data-existing-options="<?php echo esc_attr( wp_json_encode( $notice_options ) ); ?>" data-existing-names="<?php echo esc_attr( wp_json_encode( $notice_names ) ); ?>"></div>
                                <p><button type="button" class="button" id="freedomofassembly-add-custom-notice">Add custom notice</button></p>
                            </div>
                        </div>
                    </div>
                </section>

                <section class="freedomofassembly-admin-card" id="freedomofassembly-additional-registration-fields" data-foa-panel="registration">
                    <h2>Additional registration fields</h2>
                    <p><label><input type="checkbox" id="freedomofassembly-use-additional-registration-fields" name="additional_fields_enabled" value="1" <?php checked( ! empty( $event->additional_fields_enabled ) ); ?>> <strong>Use additional registration fields</strong></label></p>
                    <p class="description">Add only attendee-input fields that are reasonably necessary to administer the event. New or materially changed fields require confirmation before they can be saved.</p>
                    <div id="freedomofassembly-additional-registration-fields-editor" <?php echo empty( $event->additional_fields_enabled ) ? 'hidden' : ''; ?>>
                        <div class="freedomofassembly-fields-toolbar"><h4>Configured fields</h4><div><button type="button" class="button" id="freedomofassembly-add-registration-field">Add input field</button></div></div>
                        <div id="freedomofassembly-registration-fields-list">
                        <?php foreach ( $input_fields as $i => $f ) :
                            $opts = isset( $f['options'] ) && is_array( $f['options'] ) ? implode( "\n", $f['options'] ) : ''; ?>
                            <div class="freedomofassembly-registration-field-row" data-original-hash="<?php echo esc_attr( $this->registration_field_material_hash( $f ) ); ?>"><span class="dashicons dashicons-move freedomofassembly-field-handle"></span><div class="freedomofassembly-admin-form-grid">
                                <p><label>Label<input name="fields[<?php echo esc_attr( $i + ( $notice_enabled ? 1 : 0 ) ); ?>][label]" value="<?php echo esc_attr( $f['label'] ?? '' ); ?>" required></label></p>
                                <p><label>Type<select name="fields[<?php echo esc_attr( $i + ( $notice_enabled ? 1 : 0 ) ); ?>][type]"><?php foreach ( array( 'text' => 'Single-line text', 'textarea' => 'Multi-line text', 'email' => 'Email', 'secondary_email' => 'Secondary email', 'tel' => 'International phone', 'address' => 'Mailing address', 'number' => 'Number', 'date' => 'Date', 'time' => 'Time', 'select' => 'Dropdown', 'radio' => 'Radio buttons', 'checkboxes' => 'Checkboxes' ) as $k => $v ) : ?><option value="<?php echo esc_attr( $k ); ?>" <?php selected( $f['type'] ?? 'text', $k ); ?>><?php echo esc_html( $v ); ?></option><?php endforeach; ?></select></label></p>
                                <p><label>Internal key<input name="fields[<?php echo esc_attr( $i + ( $notice_enabled ? 1 : 0 ) ); ?>][key]" value="<?php echo esc_attr( $f['key'] ?? '' ); ?>" placeholder="auto-generated if blank"></label></p>
                                <p><label>Help text<input name="fields[<?php echo esc_attr( $i + ( $notice_enabled ? 1 : 0 ) ); ?>][help]" value="<?php echo esc_attr( $f['help'] ?? '' ); ?>"></label></p>
                                <p class="freedomofassembly-field-wide freedomofassembly-field-options"><label>Options (one per line)<textarea name="fields[<?php echo esc_attr( $i + ( $notice_enabled ? 1 : 0 ) ); ?>][options]" rows="4"><?php echo esc_textarea( $opts ); ?></textarea></label></p>
                                <p><label><input type="checkbox" name="fields[<?php echo esc_attr( $i + ( $notice_enabled ? 1 : 0 ) ); ?>][required]" value="1" <?php checked( ! empty( $f['required'] ) ); ?>> Required</label></p>
                                <p><label><input type="checkbox" name="fields[<?php echo esc_attr( $i + ( $notice_enabled ? 1 : 0 ) ); ?>][attending_only]" value="1" <?php checked( ! empty( $f['attending_only'] ) ); ?>> Show only when attending</label></p>
                            </div><div class="freedomofassembly-field-actions"><button type="button" class="button button-primary freedomofassembly-save-registration-field">Save this field</button> <button type="button" class="button freedomofassembly-remove-registration-field">Delete field</button></div></div>
                        <?php endforeach; ?>
                        </div>
                    </div>
                    <input type="hidden" name="freedomofassembly_field_compliance_confirmed" id="freedomofassembly-field-compliance-confirmed" value="0">
                    <div id="freedomofassembly-compliance-modal" class="freedomofassembly-compliance-modal" hidden><div class="freedomofassembly-compliance-dialog" role="dialog" aria-modal="true" aria-labelledby="freedomofassembly-compliance-title"><h2 id="freedomofassembly-compliance-title">Confirm permitted registration information</h2><p>Before saving new or materially changed attendee-input fields, confirm that they do not request the following information.</p>
                    <label><input type="checkbox" class="freedomofassembly-compliance-check"> Racial or ethnic origin, political opinions, religious or philosophical beliefs, or trade-union membership.</label>
                    <label><input type="checkbox" class="freedomofassembly-compliance-check"> Genetic or biometric data used to uniquely identify an individual.</label>
                    <label><input type="checkbox" class="freedomofassembly-compliance-check"> Health information, sex life or sexual orientation.</label>
                    <label><input type="checkbox" class="freedomofassembly-compliance-check"> Criminal convictions, offences or related security measures.</label>
                    <label><input type="checkbox" class="freedomofassembly-compliance-check"> Each field is reasonably necessary to administer this event.</label>
                    <p class="description">Confirmation will be recorded as <strong><?php $u = wp_get_current_user(); echo esc_html( $u->display_name . ' (' . $u->user_login . ')' ); ?></strong> with the event, field configuration, user ID and timestamp.</p><div class="freedomofassembly-compliance-actions"><button type="button" class="button button-primary" id="freedomofassembly-confirm-compliance">Confirm and save</button><button type="button" class="button" id="freedomofassembly-cancel-compliance">Cancel</button></div></div></div>
                </section>


                <section class="freedomofassembly-admin-card" data-foa-panel="registration">
                    <h2>Internal response notification</h2>
                    <p class="description">A notification is sent after each submitted response. Separate multiple CC or BCC addresses with commas.</p>
                    <div class="freedomofassembly-admin-form-grid">
                        <p><label>To<input type="email" name="notification_to" value="<?php echo esc_attr( $event->notification_to ?? '' ); ?>"></label></p>
                        <p><label>CC<input name="notification_cc" value="<?php echo esc_attr( $event->notification_cc ?? '' ); ?>"></label></p>
                        <p><label>BCC<input name="notification_bcc" value="<?php echo esc_attr( $event->notification_bcc ?? '' ); ?>"></label></p>
                    </div>
                </section>

                <section class="freedomofassembly-admin-card" data-foa-panel="design">
                    <h2>Optional content below the response section</h2>
                    <p>Leave blank to omit this section from the public event page.</p>
                    <?php wp_editor( $event->post_rsvp_content ?? '', 'freedomofassembly_post_rsvp_content', $this->editor_settings( 'post_rsvp_content' ) ); ?>
                </section>

                <section class="freedomofassembly-admin-card" data-foa-panel="registration">
                    <h2>Public messages</h2>
                    <p><label>Unrecognized email message<textarea name="unrecognized_message" rows="3"><?php echo esc_textarea( $event->unrecognized_message ); ?></textarea></label></p>
                    <p><label>Attending confirmation message<textarea name="confirmation_message" rows="3"><?php echo esc_textarea( $event->confirmation_message ); ?></textarea></label></p>
                    <p><label>Decline message<textarea name="decline_message" rows="3"><?php echo esc_textarea( $event->decline_message ); ?></textarea></label></p>
                </section>
                <div class="foa-save-bar"><span class="foa-save-state" aria-live="polite">Saved settings</span><button class="button button-primary" type="submit">Save event settings</button></div>
            </form>
                </div>
                <aside class="freedomofassembly-event-preview-panel" id="foa-live-preview">
                    <div class="freedomofassembly-event-preview-toolbar">
                        <strong>Live preview</strong>
                        <div><button type="button" class="button" data-foa-event-preview-toggle aria-controls="foa-live-preview" hidden>Hide</button> <button type="button" class="button freedomofassembly-preview-width is-active" data-width="desktop">Desktop</button> <button type="button" class="button freedomofassembly-preview-width" data-width="mobile">Mobile</button></div>
                    </div>
                    <label class="freedomofassembly-preview-state-label" for="freedomofassembly-event-preview-state">Visitor view</label>
                    <select id="freedomofassembly-event-preview-state">
                        <option value="lookup">Initial email-entry screen</option>
                        <option value="form">Attendee response form</option>
                        <option value="confirmation">Accepted confirmation</option>
                        <option value="decline">Declined confirmation</option>
                        <option value="not_open">Registration not yet open</option>
                        <option value="closed">Registration closed</option>
                    </select>
                    <div id="freedomofassembly-event-preview-shell" class="freedomofassembly-event-preview-shell" aria-live="polite">
                        <div class="freedomofassembly-event-preview-loading">Loading the actual event page…</div>
                        <iframe id="freedomofassembly-event-preview-frame" title="Live event page preview" sandbox="allow-same-origin allow-scripts"></iframe>
                    </div>
                    <p class="description">This preview uses the actual event-page renderer and reflects unsaved settings. Forms and links are disabled.</p>
                </aside>
            </div>
            <section class="freedomofassembly-admin-card" data-foa-panel="details">
                <h2>Event page</h2>
                <p>The plugin uses the theme's standard page shell and a shortcode. A dedicated Divi Theme Builder template may also be assigned if desired.</p>
                <?php if ( $event->page_id && get_post( (int) $event->page_id ) ) : ?>
                    <p>Draft page: <a href="<?php echo esc_url( $this->admin_url_for( 'freedomofassembly-event', array( 'event_id' => $event_id ) ) ); ?>"><?php echo esc_html( get_the_title( (int) $event->page_id ) ); ?></a></p>
                    <?php $event_page_post = get_post( (int) $event->page_id ); $event_page_view_url = $this->foa_saved_preview_url($event); ?>
                    <p><a class="button" href="<?php echo esc_url( $event_page_view_url ); ?>" target="_blank" rel="noopener"><?php echo $event_page_post && 'publish' === $event_page_post->post_status ? 'View published page' : 'Preview draft page'; ?></a></p>
                <?php else : ?>
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'freedomofassembly_create_event_page' ); ?><input type="hidden" name="action" value="freedomofassembly_create_event_page"><input type="hidden" name="event_id" value="<?php echo esc_attr( $event_id ); ?>"><button class="button">Create draft event page</button></form>
                <?php endif; ?>
            </section>
        </div>
        <script type="text/template" id="freedomofassembly-registration-field-template"><div class="freedomofassembly-registration-field-row" data-original-hash=""><span class="dashicons dashicons-move freedomofassembly-field-handle"></span><div class="freedomofassembly-admin-form-grid"><p><label>Label<input name="fields[__INDEX__][label]" required></label></p><p><label>Type<select name="fields[__INDEX__][type]"><option value="text">Single-line text</option><option value="textarea">Multi-line text</option><option value="email">Email</option><option value="secondary_email">Secondary email</option><option value="tel">International phone</option><option value="address">Mailing address</option><option value="number">Number</option><option value="date">Date</option><option value="time">Time</option><option value="select">Dropdown</option><option value="radio">Radio buttons</option><option value="checkboxes">Checkboxes</option></select></label></p><p><label>Internal key<input name="fields[__INDEX__][key]" placeholder="auto-generated if blank"></label></p><p><label>Help text<input name="fields[__INDEX__][help]"></label></p><p class="freedomofassembly-field-wide freedomofassembly-field-options"><label>Options (one per line)<textarea name="fields[__INDEX__][options]" rows="4"></textarea></label></p><p><label><input type="checkbox" name="fields[__INDEX__][required]" value="1"> Required</label></p><p><label><input type="checkbox" name="fields[__INDEX__][attending_only]" value="1" checked> Show only when attending</label></p></div><div class="freedomofassembly-field-actions"><button type="button" class="button button-primary freedomofassembly-save-registration-field">Save this field</button> <button type="button" class="button freedomofassembly-remove-registration-field">Delete field</button></div></div></script>
        <?php
    }

    public function admin_invitees() {
        $this->require_view_access();
        global $wpdb;
        $event_id = $this->active_event_id();
        $event = $this->get_event( $event_id );
        $event_title = $event ? $event->title : 'Current event';
        $can_manage = current_user_can( self::ATTENDEE_CAPABILITY );
        $can_add = current_user_can( self::ADD_CAPABILITY );
        $can_export = current_user_can( self::EXPORT_CAPABILITY );
        $can_remind = current_user_can( self::REMINDER_CAPABILITY );
        $current_event_access = $this->event_access_for_user( wp_get_current_user() );
        $contributor_invited_by = 'event_contributor' === $current_event_access ? $this->contributor_invited_by_code() : '';
        $current_source_contact = $this->event_source_contact_for_user();
        $contributor_invited_by_email = 'event_contributor' === $current_event_access ? ( $current_source_contact['email'] ?? '' ) : '';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Authorized export or roster selection uses current plugin-owned records; avoid persisting attendee data or stale consent in an object cache.
        $pending_nominations = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE event_id = %d AND referral_type = 'nominate' AND status = 'pending' ORDER BY created_at ASC, id ASC", $this->referrals_table, $event_id ) );
        $pending_nominations = array_values( array_filter( (array) $pending_nominations, function( $referral ) { return $this->can_review_nomination( $referral ); } ) );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filters in an access-checked admin view.
        $requested_nomination_id = absint( $_GET['nomination_id'] ?? 0 );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filters in an access-checked admin view.
        $status = isset( $_GET['status'] ) && is_string( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filters in an access-checked admin view.
        $invite_status = isset( $_GET['invite_status'] ) && is_string( $_GET['invite_status'] ) ? sanitize_key( wp_unslash( $_GET['invite_status'] ) ) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filters in an access-checked admin view.
        $reminder_status = isset( $_GET['reminder_status'] ) && is_string( $_GET['reminder_status'] ) ? sanitize_key( wp_unslash( $_GET['reminder_status'] ) ) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filters in an access-checked admin view.
        $search = isset( $_GET['s'] ) && is_string( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filters in an access-checked admin view.
        $host = isset( $_GET['host'] ) && is_string( $_GET['host'] ) ? sanitize_text_field( wp_unslash( $_GET['host'] ) ) : '';

        $where = array( 'event_id = %d', 'active = 1' );
        $where_args = array( $event_id );
        if ( in_array( $status, array( 'attending', 'not_attending', 'no_response' ), true ) ) {
            $where[] = 'rsvp_status = %s';
            $where_args[] = $status;
        }
        if ( 'unsent' === $invite_status ) {
            $where[] = 'invitation_sent = 0 AND invitation_queued = 0 AND invitation_attempts < 3';
        } elseif ( 'queued' === $invite_status ) {
            $where[] = 'invitation_sent = 0 AND invitation_queued = 1';
        } elseif ( 'sent_wordpress' === $invite_status ) {
            $where[] = "invitation_sent = 1 AND (invitation_sent_method = 'wordpress' OR invitation_sent_method IS NULL OR invitation_sent_method = '')";
        } elseif ( 'sent_outlook' === $invite_status ) {
            $where[] = "invitation_sent = 1 AND invitation_sent_method = 'outlook'";
        } elseif ( 'failed' === $invite_status ) {
            $where[] = 'invitation_sent = 0 AND invitation_attempts >= 3';
        }
        if ( 'sent' === $reminder_status ) {
            $where[] = 'reminder_count > 0';
        } elseif ( 'not_sent' === $reminder_status ) {
            $where[] = 'reminder_count = 0';
        } elseif ( 'failed' === $reminder_status ) {
            $where[] = "reminder_last_status = 'failed'";
        }
        if ( $search ) {
            $like = '%' . $wpdb->esc_like( $search ) . '%';
            $where[] = '(first_name LIKE %s OR last_name LIKE %s OR email LIKE %s OR organization LIKE %s)';
            array_push( $where_args, $like, $like, $like, $like );
        }
        if ( $host ) {
            $where[] = 'invited_by LIKE %s';
            $where_args[] = '%' . $wpdb->esc_like( $host ) . '%';
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filters in an access-checked admin view.
        $orderby = isset( $_GET['orderby'] ) && is_string( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'name';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filters in an access-checked admin view.
        $order   = isset( $_GET['order'] ) && is_string( $_GET['order'] ) && 'desc' === strtolower( sanitize_text_field( wp_unslash( $_GET['order'] ) ) ) ? 'DESC' : 'ASC';
        $sortable_columns = array(
            'name'              => "COALESCE(NULLIF(updated_last_name, ''), last_name)",
            'email'             => 'email_normalized',
            'organization'      => "COALESCE(NULLIF(updated_organization, ''), organization)",
            'invited_by'        => 'invited_by',
            'rsvp_status'       => 'rsvp_status',
            'invitation_status' => "CASE WHEN invitation_sent = 1 AND invitation_sent_method = 'outlook' THEN 4 WHEN invitation_sent = 1 THEN 3 WHEN invitation_queued = 1 THEN 2 WHEN invitation_attempts >= 3 THEN 1 ELSE 0 END",
            'flags'             => '(multiple_host_flag + data_change_flag + conflict_flag)',
            'reminder'          => 'reminder_sent_at',
            'created_at'        => 'created_at',
            'response_at'       => 'response_at',
        );
        if ( ! isset( $sortable_columns[ $orderby ] ) ) {
            $orderby = 'name';
        }
        $order_expression = $sortable_columns[ $orderby ];
        $secondary_order  = 'name' === $orderby ? ", COALESCE(NULLIF(updated_first_name, ''), first_name) {$order}" : ', last_name ASC, first_name ASC';
        // Display pagination only: exports and write handlers retain their existing scope.
        $page_sizes = array( 25, 50, 100, 250, 1000 );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filters in an access-checked admin view.
        $requested_size = isset( $_GET['freedomofassembly_rows'] ) ? absint( $_GET['freedomofassembly_rows'] ) : 0;
        $page_size = in_array( $requested_size, $page_sizes, true ) ? $requested_size : 50;
        $where_sql = implode( ' AND ', $where );
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Authorized export or roster selection uses current plugin-owned records; avoid persisting attendee data or stale consent in an object cache. SQL fragments are selected from literal whitelists or generated solely as repeated placeholders; all request values are separately bound by prepare().
        $total_rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE {$where_sql}", array_merge( array( $this->invitees_table ), $where_args ) ) );
        $total_pages = max( 1, (int) ceil( $total_rows / $page_size ) );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filters in an access-checked admin view.
        $list_page = min( $total_pages, max( 1, absint( $_GET['freedomofassembly_list_page'] ?? 1 ) ) );
        $offset = ( $list_page - 1 ) * $page_size;
        // WHERE fragments and sort expressions originate solely from the fixed options above.
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Authorized export or roster selection uses current plugin-owned records; avoid persisting attendee data or stale consent in an object cache. SQL fragments are selected from literal whitelists or generated solely as repeated placeholders; all request values are separately bound by prepare().
        $invitees = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$where_sql} ORDER BY {$order_expression} {$order}{$secondary_order}, id ASC LIMIT %d OFFSET %d", array_merge( array( $this->invitees_table ), $where_args, array( $page_size, $offset ) ) ) );
        // Batch the display-only suppression lookup. On query failure retain the original per-row check.
        $suppressed = array();
        $suppression_lookup_ok = true;
        $emails = array_values( array_unique( array_filter( array_map( function( $row ) { return $this->normalize_email( $row->email ); }, (array) $invitees ) ) ) );
        foreach ( array_chunk( $emails, 250 ) as $chunk ) {
            $placeholders = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Authorized export or roster selection uses current plugin-owned records; avoid persisting attendee data or stale consent in an object cache. SQL fragments are selected from literal whitelists or generated solely as repeated placeholders; all request values are separately bound by prepare().
            $matches = $wpdb->get_col( $wpdb->prepare( "SELECT email_normalized FROM %i WHERE active = 1 AND email_normalized IN ($placeholders)", array_merge([$this->suppressions_table],$chunk) ) );
            if ( $wpdb->last_error ) { $suppression_lookup_ok = false; break; }
            foreach ( $matches as $email ) { $suppressed[ $this->normalize_email( $email ) ] = true; }
        }
        $page_args = array( 'page' => 'freedomofassembly-invitees', 'event_id' => $event_id, 'status' => $status, 'invite_status' => $invite_status, 'reminder_status' => $reminder_status, 'host' => $host, 's' => $search, 'orderby' => $orderby, 'order' => strtolower( $order ), 'freedomofassembly_rows' => $page_size );
        $render_pagination = function() use ( $total_rows, $offset, $invitees, $list_page, $total_pages, $page_args ) {
            echo '<div class="freedomofassembly-list-pagination"><span>' . esc_html( sprintf( 'Showing %s–%s of %s invitees', number_format_i18n( $total_rows ? $offset + 1 : 0 ), number_format_i18n( $offset + count( (array) $invitees ) ), number_format_i18n( $total_rows ) ) ) . '</span><nav aria-label="Invitee pages">';
            foreach ( array( 'First' => 1, 'Previous' => $list_page - 1, 'Next' => $list_page + 1, 'Last' => $total_pages ) as $label => $target ) {
                if ( 'Next' === $label ) { echo '<span>' . esc_html( "Page {$list_page} of {$total_pages}" ) . '</span>'; }
                if ( $target < 1 || $target > $total_pages || $target === $list_page ) { echo '<span class="button disabled" aria-disabled="true">' . esc_html( $label ) . '</span>'; }
                else { echo '<a class="button" href="' . esc_url( add_query_arg( array_merge( $page_args, array( 'freedomofassembly_list_page' => $target ) ), admin_url( 'admin.php' ) ) ) . '">' . esc_html( $label ) . '</a>'; }
            }
            echo '</nav></div>';
        };
        $merge_url = wp_nonce_url(
            add_query_arg( array( 'action' => 'freedomofassembly_export_mail_merge', 'event_id' => $event_id ), admin_url( 'admin-post.php' ) ),
            'freedomofassembly_export_mail_merge'
        );
        $sample_invitees_url = wp_nonce_url( add_query_arg( array( 'action' => 'freedomofassembly_download_sample_csv', 'sample' => 'invitees' ), admin_url( 'admin-post.php' ) ), 'freedomofassembly_download_sample_csv' );
        $sample_outlook_url = wp_nonce_url( add_query_arg( array( 'action' => 'freedomofassembly_download_sample_csv', 'sample' => 'outlook-status' ), admin_url( 'admin-post.php' ) ), 'freedomofassembly_download_sample_csv' );
        $sample_bulk_update_url = wp_nonce_url( add_query_arg( array( 'action' => 'freedomofassembly_download_sample_csv', 'sample' => 'bulk-update' ), admin_url( 'admin-post.php' ) ), 'freedomofassembly_download_sample_csv' );
        $current_export_url = wp_nonce_url( add_query_arg( array_filter( array(
            'action' => 'freedomofassembly_export_invitees', 'event_id' => $event_id, 'status' => $status, 'invite_status' => $invite_status, 'reminder_status' => $reminder_status,
            'host' => $host, 's' => $search, 'orderby' => $orderby, 'order' => strtolower( $order ),
        ), static function( $value ) { return '' !== $value; } ), admin_url( 'admin-post.php' ) ), 'freedomofassembly_export_invitees' );
        $sort_url = function( $column ) use ( $event_id, $status, $invite_status, $reminder_status, $search, $host, $orderby, $order, $page_size ) {
            $next_order = ( $orderby === $column && 'ASC' === $order ) ? 'desc' : 'asc';
            $args = array(
                'page'          => 'freedomofassembly-invitees',
                'freedomofassembly_rows'      => $page_size,
                'event_id'      => $event_id,
                'orderby'       => $column,
                'order'         => $next_order,
                'status'        => $status,
                'invite_status' => $invite_status,
                'reminder_status'=> $reminder_status,
                'host'          => $host,
                's'             => $search,
            );
            return add_query_arg( array_filter( $args, static function( $value ) { return '' !== $value; } ), admin_url( 'admin.php' ) );
        };
        $sort_label = function( $label, $column ) use ( $orderby, $order ) {
            $indicator = $orderby === $column ? ( 'ASC' === $order ? ' ▲' : ' ▼' ) : '';
            return $label . $indicator;
        };
        ?>
        <div class="wrap freedomofassembly-admin-wrap">
            <div class="foa-page-header foa-guest-page-header"><h1>Guests &amp; invitations</h1><div class="foa-header-actions"><?php if($can_add && $event_id): ?><a class="button button-primary" href="#freedomofassembly-add-invitee">+ Add invitee</a><?php endif; ?><?php if($can_manage && $event_id): ?><a class="button" href="#freedomofassembly-import-invitees">Import CSV</a><?php endif; ?><?php if($can_export): ?><a class="button" href="<?php echo esc_url($current_export_url); ?>">Export current view</a><?php endif; ?></div></div>
            <?php $this->notice(); ?>
            <?php $this->admin_event_selector( $event_id ); ?>
            <?php if ( 'event_contributor' === $current_event_access && $event_id ) { $this->render_event_contacts( $event_id ); } ?>
            <?php if ( $requested_nomination_id && ! array_filter( $pending_nominations, static function( $item ) use ( $requested_nomination_id ) { return (int) $item->id === $requested_nomination_id; } ) ) : ?>
                <div class="notice notice-warning inline"><p>This nomination is no longer pending, does not belong to the selected event, or is not within your review permissions.</p></div>
            <?php endif; ?>
            <?php if ( $pending_nominations ) : ?>
            <section class="freedomofassembly-admin-card freedomofassembly-nominations-card" id="freedomofassembly-pending-nominations">
                <h2>Pending attendee nominations — <?php echo esc_html( $event_title ); ?></h2>
                <p class="freedomofassembly-context-help-row"><?php $this->guide_context_link( 'nominations', $event_id ); ?></p>
                <p>Nominations do not send an invitation until approved. The Freedom of Assembly employee recorded as <strong>Invited By</strong> has the first opportunity to approve; assigned Event Coordinators and Event Admins may also act. Capacity is checked again at approval.</p>
                <?php foreach ( $pending_nominations as $nomination ) : ?>
                    <?php $is_requested = $requested_nomination_id && (int) $nomination->id === $requested_nomination_id; ?>
                    <div class="freedomofassembly-nomination-review<?php echo $is_requested ? ' freedomofassembly-nomination-review-highlight' : ''; ?>">
                        <h3><?php echo esc_html( trim( $nomination->first_name . ' ' . $nomination->last_name ) ); ?></h3>
                        <p><strong>Company / organization:</strong> <?php echo esc_html( $nomination->organization ?: 'Not supplied' ); ?><br>
                        <strong>Email:</strong> <?php echo esc_html( $nomination->email ); ?><br>
                        <strong>Nominated by attendee:</strong> <?php echo esc_html( $nomination->referred_by_name ); ?><?php echo is_email( $nomination->referred_by_email ) ? ' &lt;' . esc_html( $nomination->referred_by_email ) . '&gt;' : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><br>
                        <strong>Original Freedom of Assembly source / Invited By:</strong> <?php echo esc_html( $nomination->source_contact_name ?: 'Not recorded' ); ?><?php echo is_email( $nomination->source_contact_email ) ? ' &lt;' . esc_html( $nomination->source_contact_email ) . '&gt;' : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?><br>
                        <strong>Nominated:</strong> <?php echo esc_html( mysql2date( 'j M Y, g:i a', $nomination->created_at ) ); ?></p>
                        <?php if ( ! empty( $nomination->referral_reason ) ) : ?><p><strong>Reason provided:</strong><br><?php echo nl2br( esc_html( $nomination->referral_reason ) ); ?></p><?php endif; ?>
                        <div class="freedomofassembly-button-row">
                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                                <?php wp_nonce_field( 'freedomofassembly_review_nomination_' . $nomination->id ); ?>
                                <input type="hidden" name="action" value="freedomofassembly_review_nomination"><input type="hidden" name="referral_id" value="<?php echo esc_attr( $nomination->id ); ?>"><input type="hidden" name="decision" value="approve">
                                <label class="freedomofassembly-checkbox-label"><input type="checkbox" name="send_invitation" value="1" checked> Send invitation email through WordPress when approved</label>
                                <button class="button button-primary">Approve &amp; add invitee</button>
                            </form>
                            <?php if ( in_array( $current_event_access, array( 'event_admin', 'events_coordinator' ), true ) ) : ?>
                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Decline this nomination? No invitation will be sent.');">
                                <?php wp_nonce_field( 'freedomofassembly_review_nomination_' . $nomination->id ); ?>
                                <input type="hidden" name="action" value="freedomofassembly_review_nomination"><input type="hidden" name="referral_id" value="<?php echo esc_attr( $nomination->id ); ?>"><input type="hidden" name="decision" value="decline">
                                <button class="button">Decline nomination</button>
                            </form>
                            <?php endif; ?>
                        </div>
                        <?php if ( 'event_contributor' === $current_event_access ) : ?><p class="description">You may approve this nomination because it originated from an attendee attributed to you. For major changes or removal after invitation, contact an Event Coordinator or Event Admin. <?php echo esc_html( $this->event_contact_summary( $event_id ) ); ?></p><?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </section>
            <?php endif; ?>
            <section class="freedomofassembly-admin-card freedomofassembly-invitee-status-section freedomofassembly-collapsible-card" data-default-open="true" id="freedomofassembly-invitee-status">
                <h2>Guest list</h2>
                <?php $quick_counts=$this->counts($event_id); ?>
                <div class="foa-guest-filters" role="group" aria-label="Quick RSVP filters">
                <?php foreach(array(''=>'All guests','attending'=>'Attending','not_attending'=>'Not attending','no_response'=>'No response') as $quick=>$label): $quick_args=array_merge($page_args,array('status'=>$quick,'freedomofassembly_list_page'=>1)); ?>
                    <a class="foa-guest-filter<?php echo $status===$quick?' is-active':''; ?>" <?php echo $status===$quick?'aria-current="true"':''; ?> href="<?php echo esc_url(add_query_arg($quick_args,admin_url('admin.php'))); ?>"><span><?php echo esc_html($label); ?></span><strong><?php echo esc_html($quick_counts[$quick?:'total']??0); ?></strong></a>
                <?php endforeach; ?>
                </div><p class="description">Totals include all active guests. Additional filters below apply to the displayed list.</p>
                <p class="freedomofassembly-context-help-row"><?php $this->guide_context_link( 'find-guests', $event_id ); ?></p>
            <form method="get" class="freedomofassembly-filter-bar">
                <input type="hidden" name="page" value="freedomofassembly-invitees"><input type="hidden" name="event_id" value="<?php echo esc_attr( $event_id ); ?>"><input type="hidden" name="orderby" value="<?php echo esc_attr( $orderby ); ?>"><input type="hidden" name="order" value="<?php echo esc_attr( strtolower( $order ) ); ?>">
                <select name="status" aria-label="RSVP status"><option value="">All RSVP statuses</option><option value="attending" <?php selected( $status, 'attending' ); ?>>Attending</option><option value="not_attending" <?php selected( $status, 'not_attending' ); ?>>Not attending</option><option value="no_response" <?php selected( $status, 'no_response' ); ?>>No response</option></select>
                <select name="invite_status" aria-label="Invitation status"><option value="">All invitation statuses</option><option value="unsent" <?php selected( $invite_status, 'unsent' ); ?>>Not sent</option><option value="queued" <?php selected( $invite_status, 'queued' ); ?>>Queued for WordPress</option><option value="sent_wordpress" <?php selected( $invite_status, 'sent_wordpress' ); ?>>Sent via WordPress</option><option value="sent_outlook" <?php selected( $invite_status, 'sent_outlook' ); ?>>Sent via Outlook</option><option value="failed" <?php selected( $invite_status, 'failed' ); ?>>Send failed</option></select>
                <select name="reminder_status" aria-label="Reminder status"><option value="">All reminder statuses</option><option value="sent" <?php selected( $reminder_status, 'sent' ); ?>>Reminder sent</option><option value="not_sent" <?php selected( $reminder_status, 'not_sent' ); ?>>No reminder sent</option><option value="failed" <?php selected( $reminder_status, 'failed' ); ?>>Reminder failed</option></select>
                <input name="host" aria-label="Invited by" value="<?php echo esc_attr( $host ); ?>" placeholder="Invited by">
                <input type="search" name="s" aria-label="Search guests" value="<?php echo esc_attr( $search ); ?>" placeholder="Search name, email or organization">
                <label>Rows per page <select name="freedomofassembly_rows" class="freedomofassembly-page-size"><?php foreach ( $page_sizes as $size ) : ?><option value="<?php echo esc_attr( $size ); ?>" <?php selected( $page_size, $size ); ?>><?php echo esc_html( $size ); ?></option><?php endforeach; ?></select></label>
                <button class="button">Filter</button>
                <a class="button" href="<?php echo esc_url( $this->admin_url_for( 'freedomofassembly-invitees', array( 'event_id' => $event_id, 'freedomofassembly_rows' => $page_size ) ) ); ?>">Reset</a>
            </form>
            <form id="freedomofassembly-bulk-invitees" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="freedomofassembly-filter-bar" onsubmit="var a=this.elements['bulk_action']; if(a && a.value==='delete_selected'){return window.confirm('Permanently delete the selected invitees and their RSVP and reminder history? This cannot be undone.');} return true;">
                <?php wp_nonce_field( 'freedomofassembly_bulk_invitee_action' ); ?>
                <input type="hidden" name="action" value="freedomofassembly_bulk_invitee_action"><input type="hidden" name="event_id" value="<?php echo esc_attr( $event_id ); ?>">
                <?php if ( $can_manage || $can_remind ) : ?>
                <select name="bulk_action"><option value="">Bulk action</option><?php if ( $can_remind ) : ?><option value="send_reminder">Prepare reminder email for selected</option><option value="export_reminder">Download selected for reminder mail merge</option><option value="mark_reminder_external">Mark selected reminder sent externally</option><?php endif; ?><?php if ( $can_manage ) : ?><option value="queue_selected">Queue selected for WordPress sending</option><option value="unqueue_selected">Remove selected from WordPress queue</option><option value="send_now">Send selected invitation now (maximum 10)</option><option value="mark_outlook">Mark selected invitation as sent via Outlook</option><option value="reset_unsent">Reset selected invitation to not sent</option><option value="delete_selected">Delete selected invitees</option><?php endif; ?></select>
                <button class="button">Apply to selected</button>
                <?php endif; ?>
                <?php if ( $can_export ) : ?><button class="button" name="export_selected" value="1">Export selected</button><?php endif; ?>
                <?php if ( $can_remind ) : ?><span class="description">Reminder actions apply only to the checked records.<?php echo $can_manage ? ' Invitation sending remains separate; use the queue for a larger invitation group.' : ''; ?></span><?php else : ?><span class="description">Select one or more records to download only those invitees.</span><?php endif; ?>
            </form>
            <?php $render_pagination(); ?>
            <p class="description">Select all selects only this page. Export current view includes all matching records (up to the existing export limit of 10,000). To select a larger group, increase Rows per page before selecting.</p>
            <div class="freedomofassembly-invitee-display-tools" data-user="<?php echo esc_attr( get_current_user_id() ); ?>" hidden></div>
            <div class="freedomofassembly-table-wrap freedomofassembly-invitee-scroll" tabindex="0" aria-label="Invitee table, scroll horizontally or vertically">
                <table class="widefat striped freedomofassembly-invitees-table"><thead><tr><th class="check-column"><input type="checkbox" id="freedomofassembly-select-all-invitees" aria-label="Select all invitees on this page"></th><th><a href="<?php echo esc_url( $sort_url( 'name' ) ); ?>"><?php echo esc_html( $sort_label( 'Name', 'name' ) ); ?></a></th><th><a href="<?php echo esc_url( $sort_url( 'email' ) ); ?>"><?php echo esc_html( $sort_label( 'Email', 'email' ) ); ?></a></th><th><a href="<?php echo esc_url( $sort_url( 'organization' ) ); ?>"><?php echo esc_html( $sort_label( 'Organization', 'organization' ) ); ?></a></th><th><a href="<?php echo esc_url( $sort_url( 'invited_by' ) ); ?>"><?php echo esc_html( $sort_label( 'Invited by', 'invited_by' ) ); ?></a></th><th><a href="<?php echo esc_url( $sort_url( 'rsvp_status' ) ); ?>"><?php echo esc_html( $sort_label( 'RSVP status', 'rsvp_status' ) ); ?></a></th><th><a href="<?php echo esc_url( $sort_url( 'invitation_status' ) ); ?>"><?php echo esc_html( $sort_label( 'Invitation status', 'invitation_status' ) ); ?></a></th><th><a href="<?php echo esc_url( $sort_url( 'flags' ) ); ?>"><?php echo esc_html( $sort_label( 'Flags', 'flags' ) ); ?></a></th><th><a href="<?php echo esc_url( $sort_url( 'reminder' ) ); ?>"><?php echo esc_html( $sort_label( 'Reminder', 'reminder' ) ); ?></a></th><th><a href="<?php echo esc_url( $sort_url( 'created_at' ) ); ?>"><?php echo esc_html( $sort_label( 'Added date', 'created_at' ) ); ?></a></th><th><a href="<?php echo esc_url( $sort_url( 'response_at' ) ); ?>"><?php echo esc_html( $sort_label( 'RSVP date', 'response_at' ) ); ?></a></th><th><?php echo $can_manage ? 'Actions' : ''; ?></th></tr></thead><tbody>
                <?php if ( ! $invitees ) : ?><tr><td colspan="12">No invitees found.</td></tr><?php endif; ?>
                <?php foreach ( $invitees as $invitee ) :
                    $hosts = json_decode( (string) $invitee->invited_by, true ); if ( ! is_array( $hosts ) ) { $hosts = array(); }
                    $source_details = $this->invited_by_details( $invitee );
                    $source_emails = array_values( array_unique( array_filter( array_map( static function( $item ) { return sanitize_email( $item['email'] ?? '' ); }, $source_details ) ) ) );
                    $display_first = $invitee->updated_first_name ? $invitee->updated_first_name : $invitee->first_name;
                    $display_last = $invitee->updated_last_name ? $invitee->updated_last_name : $invitee->last_name;
                    $display_org = $invitee->updated_organization ? $invitee->updated_organization : $invitee->organization;
                    $delivery_key = $this->invitation_delivery_key( $invitee );
                    $globally_suppressed = $suppression_lookup_ok ? isset( $suppressed[ $this->normalize_email( $invitee->email ) ] ) : $this->is_globally_suppressed( $invitee->email );
                    ?>
                    <tr>
                        <th class="check-column"><input form="freedomofassembly-bulk-invitees" type="checkbox" class="freedomofassembly-invitee-select" name="invitee_ids[]" value="<?php echo esc_attr( $invitee->id ); ?>" aria-label="Select <?php echo esc_attr( trim( $display_first . ' ' . $display_last ) ); ?>"></th>
                        <td><strong><?php echo esc_html( trim( $display_first . ' ' . $display_last ) ); ?></strong><?php if ( $invitee->data_change_flag ) : ?><br><small>Original: <?php echo esc_html( trim( $invitee->first_name . ' ' . $invitee->last_name ) ); ?></small><?php endif; ?></td>
                        <td><?php echo esc_html( $invitee->email ); ?></td>
                        <td><?php echo esc_html( $display_org ); ?><?php if ( $invitee->data_change_flag && $invitee->organization !== $display_org ) : ?><br><small>Original: <?php echo esc_html( $invitee->organization ); ?></small><?php endif; ?></td>
                        <td><?php echo esc_html( implode( ', ', $hosts ) ); ?><?php if ( $source_emails ) : ?><br><small><?php echo esc_html( implode( '; ', $source_emails ) ); ?></small><?php endif; ?><?php if ( 'attendee_referral' === ( $invitee->invitation_source ?? '' ) ) : ?><br><small><strong>Attendee referral:</strong> <?php echo esc_html( $invitee->referred_by_name ?: 'Invited attendee' ); ?><?php echo is_email( $invitee->referred_by_email ) ? ' &lt;' . esc_html( $invitee->referred_by_email ) . '&gt;' : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></small><?php endif; ?></td>
                        <td><span class="freedomofassembly-status freedomofassembly-status-<?php echo esc_attr( $invitee->rsvp_status ); ?>"><?php echo esc_html( str_replace( '_', ' ', $invitee->rsvp_status ) ); ?></span></td>
                        <td><span class="freedomofassembly-status freedomofassembly-delivery-<?php echo esc_attr( $delivery_key ); ?>"><?php echo esc_html( $this->invitation_delivery_label( $invitee ) ); ?></span><?php if ( $invitee->invitation_sent_at ) : ?><br><small><?php echo esc_html( mysql2date( 'j M Y, g:i a', $invitee->invitation_sent_at ) ); ?></small><?php endif; ?><?php if ( $invitee->invitation_last_error ) : ?><br><small><?php echo esc_html( $invitee->invitation_last_error ); ?></small><?php endif; ?></td>
                        <td><?php if ( $invitee->multiple_host_flag ) : ?><span class="freedomofassembly-flag">Multiple hosts</span><?php endif; ?><?php if ( $invitee->data_change_flag ) : ?><span class="freedomofassembly-flag">Data change</span><?php endif; ?><?php if ( $invitee->conflict_flag ) : ?><span class="freedomofassembly-flag">Conflict</span><?php endif; ?><?php if ( $globally_suppressed ) : ?><span class="freedomofassembly-flag">Globally unsubscribed</span><?php endif; ?></td>
                        <td><?php if ( (int) $invitee->reminder_count > 0 ) : ?><strong><?php echo esc_html( (int) $invitee->reminder_count ); ?> sent</strong><br><small><?php echo esc_html( $invitee->reminder_sent_at ? mysql2date( 'j M Y, g:i a', $invitee->reminder_sent_at ) : '' ); ?><?php echo $invitee->reminder_sent_method ? ' via ' . esc_html( ucfirst( $invitee->reminder_sent_method ) ) : ''; ?></small><?php else : ?><span aria-hidden="true">—</span><span class="screen-reader-text">No reminder sent</span><?php endif; ?><?php if ( $invitee->reminder_last_error ) : ?><br><small><?php echo esc_html( $invitee->reminder_last_error ); ?></small><?php endif; ?></td>
                        <td><?php echo esc_html( mysql2date( 'j M Y', $invitee->created_at ) ); ?></td>
                        <td><?php echo $invitee->response_at ? esc_html( mysql2date( 'j M Y, g:i a', $invitee->response_at ) ) : '<span aria-hidden="true">—</span><span class="screen-reader-text">No response date</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
                        <td><?php if ( $can_manage ) : ?><details><summary>Manage</summary><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="freedomofassembly-manage-invitee"><?php wp_nonce_field( 'freedomofassembly_update_invitee_' . $invitee->id ); ?><input type="hidden" name="action" value="freedomofassembly_update_invitee"><input type="hidden" name="event_id" value="<?php echo esc_attr( $event_id ); ?>"><input type="hidden" name="invitee_id" value="<?php echo esc_attr( $invitee->id ); ?>"><?php $this->render_invitee_edit_fields( $invitee ); ?><label>Status<select name="rsvp_status" class="freedomofassembly-manual-rsvp-status"><option value="no_response" <?php selected( $invitee->rsvp_status, 'no_response' ); ?>>No response</option><option value="attending" <?php selected( $invitee->rsvp_status, 'attending' ); ?>>Attending</option><option value="not_attending" <?php selected( $invitee->rsvp_status, 'not_attending' ); ?>>Not attending</option></select></label><label class="freedomofassembly-checkbox-label freedomofassembly-manual-confirmation-option" <?php echo 'attending' === $invitee->rsvp_status ? '' : 'hidden'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>><input type="checkbox" name="send_confirmation" value="1"> Send attending confirmation email after saving</label><label>Internal note<textarea name="internal_note" rows="3"><?php echo esc_textarea( $invitee->internal_note ); ?></textarea></label><button class="button button-primary button-small">Save Changes</button></form><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:8px"><?php wp_nonce_field( 'freedomofassembly_send_invitation_' . $invitee->id ); ?><input type="hidden" name="action" value="freedomofassembly_send_invitation"><input type="hidden" name="event_id" value="<?php echo esc_attr( $event_id ); ?>"><input type="hidden" name="invitee_id" value="<?php echo esc_attr( $invitee->id ); ?>"><button class="button button-small" <?php disabled( $globally_suppressed ); ?>><?php echo $globally_suppressed ? 'Globally unsubscribed' : 'Send invitation now'; ?></button></form></details><?php else : ?><span aria-hidden="true">—</span><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody></table>
            </div>
            <?php $render_pagination(); ?>
            </section>
            <?php if ( $can_manage ) : ?>
            <section class="freedomofassembly-admin-card freedomofassembly-collapsible-card" data-default-open="false" id="freedomofassembly-import-invitees">
                <h2>Import invitation list — <?php echo esc_html( $event_title ); ?></h2>
                <p class="freedomofassembly-context-help-row"><?php $this->guide_context_link( 'import', $event_id ); ?></p>
                <p>Upload a CSV containing these logical fields: <strong>First name, Last Name, Organizations, Email, Invited By, Invited By Email</strong>. An optional <strong>Send Invite</strong> column may contain Yes, Y, True, 1, Send or Queue to queue only those rows for WordPress sending. Minor header variations are accepted. Email is the unique identifier. A later upload updates or adds records and never removes existing invitees.</p>
                <p><a class="button" href="<?php echo esc_url( $sample_invitees_url ); ?>" download>Download sample invitee CSV</a></p>
                <p class="description">This upload creates new invitees and updates existing records matched by email address. Unrecognized columns are ignored.</p>
                <form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="freedomofassembly-inline-form">
                    <?php wp_nonce_field( 'freedomofassembly_import_csv' ); ?>
                    <input type="hidden" name="action" value="freedomofassembly_import_csv"><input type="hidden" name="event_id" value="<?php echo esc_attr( $event_id ); ?>">
                    <input type="file" name="csv_file" accept=".csv,text/csv" required>
                    <label class="freedomofassembly-checkbox-label"><input type="checkbox" name="queue_imported" value="1"> Queue every valid imported row for WordPress invitation</label>
                    <button class="button button-primary">Import invitation list</button>
                </form>
                <p>Leave the checkbox clear for the main Outlook mail-merge list. Use it when uploading a small file of late additions that should be invited through WordPress.</p>
            </section>
            <?php endif; ?>
            <?php if ( $can_add ) : ?>
            <section class="freedomofassembly-admin-card freedomofassembly-collapsible-card" data-default-open="false" id="freedomofassembly-add-invitee">
                <h2>Add one invitee — <?php echo esc_html( $event_title ); ?></h2>
                <p class="freedomofassembly-context-help-row"><?php $this->guide_context_link( 'add-guest', $event_id ); ?></p>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="freedomofassembly-inline-form freedomofassembly-add-invitee-form">
                    <?php wp_nonce_field( 'freedomofassembly_add_invitee' ); ?>
                    <input type="hidden" name="action" value="freedomofassembly_add_invitee"><input type="hidden" name="event_id" value="<?php echo esc_attr( $event_id ); ?>">
                    <input name="first_name" placeholder="First name" required><input name="last_name" placeholder="Last name" required><input name="organization" placeholder="Organization"><input type="email" name="email" placeholder="Email" required><input name="invited_by" placeholder="Invited by name" value="<?php echo esc_attr( $contributor_invited_by ); ?>" <?php echo $contributor_invited_by ? 'readonly aria-readonly="true" title="Automatically assigned from your Freedom of Assembly user profile"' : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>><input type="email" name="invited_by_email" placeholder="Invited by email" value="<?php echo esc_attr( $contributor_invited_by_email ); ?>" <?php echo $contributor_invited_by_email ? 'readonly aria-readonly="true" title="Automatically assigned from your Freedom of Assembly user profile"' : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>><?php if ( $can_manage ) : ?><label>RSVP status <select name="new_rsvp_status" class="freedomofassembly-new-rsvp-status"><option value="no_response">No response</option><option value="attending">Attending</option><option value="not_attending">Not attending</option></select></label><label class="freedomofassembly-checkbox-label freedomofassembly-new-invite-option"><input type="checkbox" name="send_invite" value="1"> Send invitation through WordPress after saving</label><label class="freedomofassembly-checkbox-label freedomofassembly-new-confirmation-option" hidden><input type="checkbox" name="send_confirmation" value="1" disabled> Send attending confirmation email after saving</label><?php endif; ?><button class="button button-primary">Add invitee</button>
                </form>
            </section>
            <?php endif; ?>
            <?php if ( $can_manage ) : ?>
            <section class="freedomofassembly-admin-card freedomofassembly-collapsible-card" data-default-open="false" id="freedomofassembly-merge-recipients">
                <h2>Outlook mail merge recipients — <?php echo esc_html( $event_title ); ?></h2>
                <p class="freedomofassembly-context-help-row"><?php $this->guide_context_link( 'outlook', $event_id ); ?></p>
                <p>Download the current event's recipient list for Outlook mail merge. The formatted Word invitation is generated from the saved invitation design on the <strong>Emails</strong> tab.</p>
                <p class="freedomofassembly-button-row"><a class="button button-primary" href="<?php echo esc_url( $merge_url ); ?>">Download recipient CSV</a> <a class="button" href="<?php echo esc_url( $this->admin_url_for( 'freedomofassembly-emails', array( 'event_id' => $event_id ) ) ); ?>">Open mail-merge document tools</a></p>
                <p class="description">After the merge is sent, select the applicable records below and mark them as sent via Outlook.</p>
            </section>
            <section class="freedomofassembly-admin-card freedomofassembly-collapsible-card" data-default-open="false" id="freedomofassembly-record-outlook">
                <h2>Record Outlook Invitations — <?php echo esc_html( $event_title ); ?></h2>
                <p class="freedomofassembly-context-help-row"><?php $this->guide_context_link( 'outlook', $event_id ); ?></p>
                <p>Upload a CSV containing an <strong>Email</strong> column to mark matching existing invitees as <strong>Sent via Outlook</strong>. This status-only upload never creates new invitees. An optional <strong>Invitation Sent Date</strong> column may contain a date and time; otherwise the upload time is used.</p>
                <p><a class="button" href="<?php echo esc_url( $sample_outlook_url ); ?>" download>Download sample Outlook invitation CSV</a></p>
                <p class="description">This upload updates the Outlook invitation status only, matches by email address, and does not add new invitees. Unrecognized columns are ignored.</p>
                <form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="freedomofassembly-inline-form">
                    <?php wp_nonce_field( 'freedomofassembly_import_outlook_status' ); ?>
                    <input type="hidden" name="action" value="freedomofassembly_import_outlook_status"><input type="hidden" name="event_id" value="<?php echo esc_attr( $event_id ); ?>">
                    <input type="file" name="csv_file" accept=".csv,text/csv" required>
                    <button class="button">Record Outlook invitations</button>
                </form>
            </section>
            <section class="freedomofassembly-admin-card freedomofassembly-collapsible-card" data-default-open="false" id="freedomofassembly-bulk-update">
                <h2>Bulk Update Invitees — <?php echo esc_html( $event_title ); ?></h2>
                <p class="freedomofassembly-context-help-row"><?php $this->guide_context_link( 'manage-records', $event_id ); ?></p>
                <p>Upload a CSV to update existing invitees matched by <strong>Email</strong>. Include only the columns you want to change. Supported fields are <strong>First Name, Last Name, Organization or Company, Invited By, RSVP Status, RSVP Date, Invitation Status, Invitation Sent Date</strong> and <strong>Internal Note</strong>. Blank cells leave current information unchanged.</p>
                <p><a class="button" href="<?php echo esc_url( $sample_bulk_update_url ); ?>" download>Download sample bulk-update CSV</a></p>
                <p class="description">Accepted RSVP values include Accepted/Attending/Yes, Declined/Not Attending/No and No Response. Invitation status values include Sent via Outlook, Sent via WordPress, Queued, Not Sent and Failed. This upload does not create invitees or send invitation, reminder or confirmation emails.</p>
                <form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="freedomofassembly-inline-form">
                    <?php wp_nonce_field( 'freedomofassembly_bulk_update_invitees' ); ?>
                    <input type="hidden" name="action" value="freedomofassembly_bulk_update_invitees"><input type="hidden" name="event_id" value="<?php echo esc_attr( $event_id ); ?>">
                    <input type="file" name="csv_file" accept=".csv,text/csv" required>
                    <button class="button">Update existing invitees</button>
                </form>
            </section>
            <?php endif; ?>
        </div>
        <script>
        document.addEventListener('DOMContentLoaded', function () {
            var selectAll = document.getElementById('freedomofassembly-select-all-invitees');
            if (!selectAll) return;
            selectAll.addEventListener('change', function () {
                document.querySelectorAll('.freedomofassembly-invitee-select').forEach(function (box) { box.checked = selectAll.checked; });
            });
        });
        </script>
        <?php
    }

    public function admin_import() {
        $this->require_attendee_access();
        $event_id = $this->active_event_id();
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-invitees', array( 'event_id' => $event_id ) ) );
        exit;
    }

    public function admin_user_access() {
        if ( ! current_user_can( self::USER_ACCESS_CAPABILITY ) ) { wp_die( 'You do not have permission to manage event users.' ); }
        $actor = wp_get_current_user();
        $actor_access = $this->event_access_for_user( $actor );
        $allowed_roles = $this->allowed_event_roles_for_actor( $actor );
        $assignment_events = $this->coordinator_assignment_choices_for_actor( $actor );
        $sample_url = wp_nonce_url( add_query_arg( array( 'action' => 'freedomofassembly_download_sample_csv', 'sample' => 'event-users' ), admin_url( 'admin-post.php' ) ), 'freedomofassembly_download_sample_csv' );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only user-specific preview selection.
        $preview_token = isset( $_GET['preview_token'] ) ? sanitize_key( wp_unslash( $_GET['preview_token'] ) ) : '';
        $preview = $preview_token ? get_transient( $this->event_user_preview_key( $preview_token ) ) : false;

        $event_users = array();
        foreach ( get_users( array( 'fields' => 'all' ) ) as $user ) {
            $source = '';
            $access = $this->event_access_for_user( $user, $source );
            if ( 'none' === $access ) { continue; }
            $event_users[] = array( 'user' => $user, 'access' => $access, 'source' => $source );
        }
        usort( $event_users, static function( $a, $b ) {
            return strcasecmp( (string) $a['user']->display_name, (string) $b['user']->display_name );
        } );
        ?>
        <div class="wrap freedomofassembly-admin-wrap">
            <h1>User Access</h1>
            <?php $this->notice(); ?>

            <section class="freedomofassembly-admin-card" id="freedomofassembly-add-event-user">
                <h2>Add Event User</h2>
                <p class="freedomofassembly-context-help-row"><?php $this->guide_context_link( 'user-access', 0 ); ?></p>
                <p>Create a new event-only user or add Freedom of Assembly access to an existing WordPress user who does not already have Event access. New WordPress accounts are always created as <strong>Subscriber</strong>. Existing WordPress roles are never changed.</p>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <?php wp_nonce_field( 'freedomofassembly_add_event_user' ); ?>
                    <input type="hidden" name="action" value="freedomofassembly_add_event_user">
                    <div class="freedomofassembly-admin-form-grid">
                        <p><label>First name<input name="first_name"></label></p>
                        <p><label>Last name<input name="last_name"></label></p>
                        <p><label>Email address<input type="email" name="email" required></label></p>
                        <p><label>Freedom of Assembly role<select name="event_role" id="freedomofassembly-add-event-role" required>
                            <?php foreach ( $allowed_roles as $slug => $label ) : ?><option value="<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( $label ); ?></option><?php endforeach; ?>
                        </select></label></p>
                    </div>
                    <?php if ( $assignment_events ) : ?>
                    <fieldset class="freedomofassembly-coordinator-assignments">
                        <legend><strong>Coordinator event assignment</strong></legend>
                        <p class="description">Required when adding an Events Coordinator. Event Admins may assign any event; Coordinators may assign a new Coordinator only to events they themselves manage.</p>
                        <?php foreach ( $assignment_events as $event ) : ?>
                            <label style="display:block;margin:5px 0"><input type="checkbox" name="coordinator_event_ids[]" value="<?php echo esc_attr( $event->id ); ?>"> <?php echo esc_html( $event->title ); ?></label>
                        <?php endforeach; ?>
                    </fieldset>
                    <?php endif; ?>
                    <p><label><input type="checkbox" name="send_user_notification" value="1" checked> Send WordPress account-setup notification for a newly created user</label></p>
                    <p class="description">If the email already belongs to a WordPress user with no Freedom of Assembly role, only Freedom of Assembly access is added. Existing profile information, WordPress role and password are left unchanged and no account-setup notification is sent.</p>
                    <p><button class="button button-primary">Add Event User</button></p>
                </form>
            </section>

            <section class="freedomofassembly-admin-card">
                <h2>Current Freedom of Assembly users</h2>
                <div class="freedomofassembly-table-wrap">
                    <table class="widefat striped">
                        <thead><tr><th>User</th><th>Email</th><th>WordPress role</th><th>Freedom of Assembly access</th><th>Coordinator events</th><th>Management</th></tr></thead>
                        <tbody>
                        <?php if ( ! $event_users ) : ?>
                            <tr><td colspan="6">No Freedom of Assembly users found.</td></tr>
                        <?php else : foreach ( $event_users as $item ) :
                            $user = $item['user'];
                            $access = $item['access'];
                            $source = $item['source'];
                            $labels = $this->event_access_labels();
                            $assigned_names = array();
                            if ( 'events_coordinator' === $access ) {
                                foreach ( $this->coordinator_event_ids( $user ) as $assigned_id ) {
                                    $assigned_event = $this->get_event( $assigned_id );
                                    if ( $assigned_event ) { $assigned_names[] = $assigned_event->title; }
                                }
                            }
                            $can_manage = $this->actor_can_manage_event_user( $user, $actor );
                            ?>
                            <tr>
                                <td><strong><?php echo esc_html( $user->display_name ?: trim( get_user_meta( $user->ID, 'first_name', true ) . ' ' . get_user_meta( $user->ID, 'last_name', true ) ) ); ?></strong></td>
                                <td><?php echo esc_html( $user->user_email ); ?></td>
                                <td><?php echo esc_html( $this->primary_wordpress_role_label( $user ) ); ?></td>
                                <td><?php echo esc_html( $labels[ $access ] ?? $access ); ?><?php echo 'assigned' === $source ? ' <span class="description">(assigned)</span>' : ' <span class="description">(inherited)</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
                                <td><?php echo $assigned_names ? esc_html( implode( ', ', $assigned_names ) ) : ( 'events_coordinator' === $access ? '<span class="description">Not assigned</span>' : '—' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></td>
                                <td>
                                <?php if ( $can_manage ) : ?>
                                    <details><summary class="button button-small">Manage</summary>
                                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:10px;min-width:280px">
                                            <?php wp_nonce_field( 'freedomofassembly_update_event_user_' . $user->ID ); ?>
                                            <input type="hidden" name="action" value="freedomofassembly_update_event_user">
                                            <input type="hidden" name="user_id" value="<?php echo esc_attr( $user->ID ); ?>">
                                            <?php if ( 'event_admin' === $actor_access ) : ?>
                                                <p><label>Freedom of Assembly role<br><select name="event_role">
                                                    <option value="event_admin" <?php selected( $access, 'event_admin' ); ?>>Event Admin</option>
                                                    <option value="events_coordinator" <?php selected( $access, 'events_coordinator' ); ?>>Events Coordinator</option>
                                                    <option value="event_contributor" <?php selected( $access, 'event_contributor' ); ?>>Event Contributor</option>
                                                    <option value="none">Remove Freedom of Assembly access</option>
                                                </select></label></p>
                                                <fieldset><legend><strong>Coordinator event assignments</strong></legend>
                                                <?php foreach ( $this->get_events() as $event ) : ?>
                                                    <label style="display:block;margin:4px 0"><input type="checkbox" name="coordinator_event_ids[]" value="<?php echo esc_attr( $event->id ); ?>" <?php checked( in_array( (int) $event->id, $this->coordinator_event_ids( $user ), true ) ); ?>> <?php echo esc_html( $event->title ); ?></label>
                                                <?php endforeach; ?>
                                                <p class="description">Assignments apply only when the user is an Events Coordinator.</p></fieldset>
                                            <?php else : ?>
                                                <input type="hidden" name="event_role" value="none">
                                                <p>This removes the Contributor’s Freedom of Assembly access. Coordinators cannot modify another Coordinator or Event Admin.</p>
                                            <?php endif; ?>
                                            <p><button class="button button-primary button-small"><?php echo 'event_admin' === $actor_access ? 'Save access' : 'Remove Contributor access'; ?></button></p>
                                        </form>
                                    </details>
                                <?php else : ?>
                                    <span class="description"><?php
                                        if ( in_array( 'administrator', (array) $user->roles, true ) ) {
                                            echo 'Managed by WordPress';
                                        } elseif ( 'events_coordinator' === $actor_access && in_array( $access, array( 'event_admin', 'events_coordinator' ), true ) ) {
                                            echo 'Protected';
                                        } else {
                                            echo 'No management action';
                                        }
                                    ?></span>
                                <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="freedomofassembly-admin-card">
                <h2>Bulk add Freedom of Assembly users</h2>
                <p>Upload a CSV with <strong>First Name, Last Name, Email, Event Role, Password</strong> and <strong>Send User Notification</strong>. This import is an add-only workflow: an existing WordPress user may be included only when that user currently has <strong>no Freedom of Assembly access</strong>.</p>
                <p>Accepted Event Role values depend on your own access. New users are created as WordPress Subscribers. Existing WordPress roles and passwords are never changed.</p>
                <p><a class="button" href="<?php echo esc_url( $sample_url ); ?>" download>Download sample event-user CSV</a></p>
                <form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="freedomofassembly-inline-form">
                    <?php wp_nonce_field( 'freedomofassembly_preview_event_users' ); ?>
                    <input type="hidden" name="action" value="freedomofassembly_preview_event_users">
                    <?php if ( $assignment_events ) : ?>
                    <label>Coordinator assignment event
                        <select name="event_id" required>
                            <?php foreach ( $assignment_events as $event ) : ?><option value="<?php echo esc_attr( $event->id ); ?>"><?php echo esc_html( $event->title ); ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <?php endif; ?>
                    <input type="file" name="csv_file" accept=".csv,text/csv" required>
                    <button class="button button-primary">Preview event-user import</button>
                </form>
                <p class="description">Any Coordinator added by CSV is assigned to the event selected above. Additional event assignments can be added by an Event Admin afterward.</p>
            </section>

            <?php if ( is_array( $preview ) ) : ?>
            <section class="freedomofassembly-admin-card">
                <h2>Import preview</h2>
                <p><strong><?php echo esc_html( count( $preview['valid'] ) ); ?></strong> valid row(s) are ready. <strong><?php echo esc_html( count( $preview['invalid'] ) ); ?></strong> row(s) will be skipped.</p>
                <?php if ( ! empty( $preview['assignment_event_title'] ) ) : ?><p>Coordinator assignment event: <strong><?php echo esc_html( $preview['assignment_event_title'] ); ?></strong></p><?php endif; ?>
                <?php if ( ! empty( $preview['valid'] ) ) : ?>
                <table class="widefat striped"><thead><tr><th>Email</th><th>WordPress role</th><th>Current Freedom of Assembly access</th><th>Freedom of Assembly role to add</th><th>Action</th><th>User notification</th></tr></thead><tbody>
                <?php foreach ( $preview['valid'] as $item ) : ?>
                    <tr>
                        <td><?php echo esc_html( $item['email'] ); ?></td>
                        <td><?php echo esc_html( $item['wordpress_role_label'] ); ?></td>
                        <td><?php echo esc_html( $item['current_access_label'] ); ?></td>
                        <td><?php echo esc_html( $item['role_label'] ); ?></td>
                        <td><?php echo $item['existing'] ? 'Add event access to existing user' : 'Create Subscriber'; ?></td>
                        <td><?php echo $item['existing'] ? 'Not applicable' : ( $item['notify'] ? 'Send' : 'Do not send' ); ?></td>
                    </tr>
                <?php endforeach; ?></tbody></table>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:12px">
                    <?php wp_nonce_field( 'freedomofassembly_import_event_users' ); ?>
                    <input type="hidden" name="action" value="freedomofassembly_import_event_users">
                    <input type="hidden" name="preview_token" value="<?php echo esc_attr( $preview_token ); ?>">
                    <button class="button button-primary">Confirm import</button>
                </form>
                <?php endif; ?>
                <?php if ( ! empty( $preview['invalid'] ) ) : ?>
                    <h3>Rows that will be skipped</h3>
                    <table class="widefat striped"><thead><tr><th>Row</th><th>Email</th><th>Reason</th></tr></thead><tbody><?php foreach ( $preview['invalid'] as $item ) : ?><tr><td><?php echo esc_html( $item['row'] ); ?></td><td><?php echo esc_html( $item['email'] ); ?></td><td><?php echo esc_html( $item['reason'] ); ?></td></tr><?php endforeach; ?></tbody></table>
                <?php endif; ?>
            </section>
            <?php endif; ?>
        </div>
        <?php
    }

    public function admin_legal_settings() {
        $this->require_admin();
        $settings = $this->legal_settings();
        ?>
        <div class="wrap freedomofassembly-admin-wrap">
            <h1>Legal &amp; Disclaimer</h1>
            <?php $this->notice(); ?>
            <div class="notice notice-info inline"><p>These settings are global. Saving changes updates the privacy acknowledgment on existing event forms and all future invitation, confirmation, test and Word mail-merge communications. Previously sent emails and previously downloaded Word documents cannot be changed.</p></div>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="freedomofassembly-settings-form">
                <?php wp_nonce_field( 'freedomofassembly_save_legal_settings' ); ?>
                <input type="hidden" name="action" value="freedomofassembly_save_legal_settings">
                <section class="freedomofassembly-admin-card">
                    <h2>Legal links</h2>
                    <div class="freedomofassembly-admin-form-grid">
                        <p><label>Privacy URL<input type="url" name="privacy_url" value="<?php echo esc_attr( $settings['privacy_url'] ); ?>" required></label></p>
                        <p><label>Privacy link text<input name="privacy_link_text" value="<?php echo esc_attr( $settings['privacy_link_text'] ); ?>" required></label></p>
                        <p><label>Terms URL<input type="url" name="terms_url" value="<?php echo esc_attr( $settings['terms_url'] ); ?>" required></label></p>
                        <p><label>Terms link text<input name="terms_link_text" value="<?php echo esc_attr( $settings['terms_link_text'] ); ?>" required></label></p>
                        <p><label>Freedom of Assembly group website URL<input type="url" name="group_website_url" value="<?php echo esc_attr( $settings['group_website_url'] ); ?>" required></label></p>
                        <p><label>Website display text<input name="group_website_link_text" value="<?php echo esc_attr( $settings['group_website_link_text'] ); ?>" required></label></p>
                    </div>
                </section>
                <section class="freedomofassembly-admin-card">
                    <h2>Global unsubscribe</h2>
                    <p><label><input type="checkbox" name="unsubscribe_enabled" value="1" <?php checked( $settings['unsubscribe_enabled'] ); ?>> Include an unsubscribe link in event invitations and mail-merge templates</label></p>
                    <div class="freedomofassembly-admin-form-grid">
                        <p class="freedomofassembly-field-wide"><label>Unsubscribe link text<input name="unsubscribe_link_text" value="<?php echo esc_attr( $settings['unsubscribe_link_text'] ); ?>" required></label></p>
                        <p class="freedomofassembly-field-wide"><label>Unsubscribe page heading<input name="unsubscribe_heading" value="<?php echo esc_attr( $settings['unsubscribe_heading'] ); ?>" required></label></p>
                        <p class="freedomofassembly-field-wide"><label>Unsubscribe page introduction<textarea name="unsubscribe_intro" rows="4" required><?php echo esc_textarea( $settings['unsubscribe_intro'] ); ?></textarea></label></p>
                        <p><label>Administrator notification email<input type="email" name="unsubscribe_notification_to" value="<?php echo esc_attr( $settings['unsubscribe_notification_to'] ); ?>" required></label></p>
                    </div>
                    <p><a class="button" href="<?php echo esc_url( $this->admin_url_for( 'freedomofassembly-suppressions' ) ); ?>">Manage suppression list</a> <a class="button" href="<?php echo esc_url( $this->unsubscribe_page_url() ); ?>" target="_blank" rel="noopener">View unsubscribe page</a></p>
                </section>
                <section class="freedomofassembly-admin-card">
                    <h2>External email disclaimer</h2>
                    <p>This disclaimer is appended to guest-facing invitations and confirmations sent through WordPress and to newly generated Word mail-merge invitations. It is not added to internal response notifications or WordPress account emails.</p>
                    <p><label>Disclaimer text<textarea class="large-text" rows="12" name="email_disclaimer" required><?php echo esc_textarea( $settings['email_disclaimer'] ); ?></textarea></label></p>
                    <p><strong>Legal tokens:</strong> <code>{privacy_notice}</code> and <code>{terms_of_use}</code> remain linked; <code>{group_website}</code> is rendered as plain text in email disclaimers.</p>
                    <div class="freedomofassembly-email-legal-preview" style="padding:18px;background:#eef1f3;color:#576672;font-size:11px;line-height:1.5"><?php echo $this->global_email_disclaimer_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div>
                </section>
                <p class="submit"><button class="button button-primary button-hero">Save legal settings</button></p>
            </form>
        </div>
        <?php
    }

    public function admin_suppressions() {
        $this->require_admin();
        global $wpdb;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filter in an access-checked admin view.
        $search = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
        if ( $search ) {
            $like = '%' . $wpdb->esc_like( $search ) . '%';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Authorized export or roster selection uses current plugin-owned records; avoid persisting attendee data or stale consent in an object cache.
            $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE active = 1 AND (email LIKE %s OR reason_text LIKE %s) ORDER BY unsubscribed_at DESC LIMIT 2000", $this->suppressions_table, $like, $like ) );
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Authorized export or roster selection uses current plugin-owned records; avoid persisting attendee data or stale consent in an object cache.
            $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE active = 1 ORDER BY unsubscribed_at DESC LIMIT 2000", $this->suppressions_table ) );
        }
        $reasons = $this->unsubscribe_reason_options();
        $export_url = wp_nonce_url( add_query_arg( 'action', 'freedomofassembly_export_suppressions', admin_url( 'admin-post.php' ) ), 'freedomofassembly_export_suppressions' );
        ?>
        <div class="wrap freedomofassembly-admin-wrap"><h1>Global Suppression List</h1><?php $this->notice(); ?>
            <div class="notice notice-info inline"><p>Addresses on this list are blocked from WordPress invitation sends, invitation queues and Outlook mail-merge recipient downloads for every event. Historical event records remain available, but suppressed email addresses are blanked in attendee/report exports.</p></div>
            <section class="freedomofassembly-admin-card"><h2>Add an address</h2><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="freedomofassembly-admin-form-grid"><?php wp_nonce_field( 'freedomofassembly_add_suppression' ); ?><input type="hidden" name="action" value="freedomofassembly_add_suppression"><p><label>Email<input type="email" name="email" required></label></p><p><label>Reason<select name="reason_code"><option value="">Not specified</option><?php foreach ( $reasons as $key=>$label ) : ?><option value="<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></option><?php endforeach; ?></select></label></p><p class="freedomofassembly-field-wide"><label>Administrative note<textarea name="reason_text" rows="3"></textarea></label></p><p><button class="button button-primary">Add to suppression list</button></p></form></section>
            <section class="freedomofassembly-admin-card"><h2>Suppressed addresses</h2><form method="get" class="freedomofassembly-filter-bar"><input type="hidden" name="page" value="freedomofassembly-suppressions"><input name="s" value="<?php echo esc_attr($search); ?>" placeholder="Search email or comments"><button class="button">Search</button><a class="button" href="<?php echo esc_url($this->admin_url_for('freedomofassembly-suppressions')); ?>">Reset</a><a class="button" href="<?php echo esc_url($export_url); ?>">Export suppression list</a></form>
                <div class="freedomofassembly-table-wrap"><table class="widefat striped"><thead><tr><th>Email</th><th>Date</th><th>Source event</th><th>Method</th><th>Reason</th><th>Comments</th><th>Action</th></tr></thead><tbody>
                <?php if ( ! $rows ) : ?><tr><td colspan="7">No active suppressions found.</td></tr><?php endif; ?>
                <?php foreach ( $rows as $row ) : $event = $row->source_event_id ? $this->get_event((int)$row->source_event_id) : null; ?>
                    <tr><td><strong><?php echo esc_html($row->email); ?></strong></td><td><?php echo esc_html(mysql2date('j M Y, g:i a',$row->unsubscribed_at)); ?></td><td><?php echo esc_html($event ? $event->title : '—'); ?></td><td><?php echo esc_html(str_replace('_',' ',$row->method)); ?></td><td><?php echo esc_html($reasons[$row->reason_code] ?? ($row->reason_code ?: '—')); ?></td><td><?php echo esc_html($row->reason_text ?: '—'); ?></td><td><form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('Restore this address for future event invitations?');"><?php wp_nonce_field('freedomofassembly_restore_suppression_'.$row->id); ?><input type="hidden" name="action" value="freedomofassembly_restore_suppression"><input type="hidden" name="suppression_id" value="<?php echo esc_attr($row->id); ?>"><input name="restore_note" placeholder="Reason for restoration" required><button class="button button-small">Restore</button></form></td></tr>
                <?php endforeach; ?></tbody></table></div>
            </section>
        </div><?php
    }

    public function handle_add_suppression() {
        $this->require_admin(); check_admin_referer( 'freedomofassembly_add_suppression' );
        $record = $this->record_suppression( sanitize_email( wp_unslash( $_POST['email'] ?? '' ) ), array( 'method'=>'admin', 'reason_code'=>sanitize_key( wp_unslash( $_POST['reason_code'] ?? '' ) ), 'reason_text'=>sanitize_textarea_field( wp_unslash( $_POST['reason_text'] ?? '' ) ) ) );
        $args = is_wp_error($record) ? array('freedomofassembly_message'=>$record->get_error_message(),'freedomofassembly_error'=>1) : array('freedomofassembly_message'=>'Address added to the global suppression list.');
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-suppressions', $args ) ); exit;
    }

    public function handle_restore_suppression() {
        $this->require_admin();
        $id = absint( $_POST['suppression_id'] ?? 0 );
        check_admin_referer( 'freedomofassembly_restore_suppression_' . $id );
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Consent and suppression decisions must reflect current records, including immediately after updates.
        $record = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d", $this->suppressions_table, $id ) );
        if ( ! $record ) {
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-suppressions', array( 'freedomofassembly_message' => 'Suppression record not found.', 'freedomofassembly_error' => 1 ) ) );
            exit;
        }
        $now = current_time( 'mysql' );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Consent and suppression decisions must reflect current records, including immediately after updates.
        $wpdb->update(
            $this->suppressions_table,
            array( 'active' => 0, 'restored_at' => $now, 'restored_by' => get_current_user_id(), 'restore_note' => sanitize_textarea_field( wp_unslash( $_POST['restore_note'] ?? '' ) ), 'updated_at' => $now ),
            array( 'id' => $id ),
            array( '%d', '%s', '%d', '%s', '%s' ),
            array( '%d' )
        );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Consent and suppression decisions must reflect current records, including immediately after updates.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET invitation_last_error = NULL, updated_at = %s WHERE email_normalized = %s AND invitation_last_error = %s", $this->invitees_table, $now, $record->email_normalized, 'Globally unsubscribed' ) );
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-suppressions', array( 'freedomofassembly_message' => 'Address restored for future event invitations.' ) ) );
        exit;
    }

    public function handle_export_suppressions() {
        $this->require_admin(); check_admin_referer('freedomofassembly_export_suppressions'); global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Authorized export or roster selection uses current plugin-owned records; avoid persisting attendee data or stale consent in an object cache.
        $rows = $wpdb->get_results($wpdb->prepare( "SELECT * FROM %i WHERE active = 1 ORDER BY unsubscribed_at DESC", $this->suppressions_table ));
        nocache_headers(); header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="freedomofassembly-events-global-suppression-list.csv"');
        $out = self::foa_open_csv_output(); self::foa_write_row($out,array('Email','Unsubscribed Date','Source Event ID','Method','Reason','Comments'));
        foreach($rows as $row){self::foa_write_row($out,array($row->email,$row->unsubscribed_at,$row->source_event_id,$row->method,$row->reason_code,$row->reason_text));} self::foa_close_csv( $out ); exit;
    }

    public function admin_emails() {
        $this->require_attendee_access();
        $can_edit_email_settings = current_user_can( self::CAPABILITY );
        $event_id = $this->active_event_id();
        $event = $this->get_event( $event_id );
        if ( ! $event ) {
            return;
        }

        $logo_url = $event->email_logo_id ? wp_get_attachment_image_url( (int) $event->email_logo_id, 'full' ) : '';
        $invitation_banner_id = (int) ( $event->invitation_banner_id ?? ( $event->email_banner_id ?? 0 ) );
        $confirmation_banner_id = (int) ( $event->confirmation_banner_id ?? ( $event->email_banner_id ?? 0 ) );
        $reminder_banner_id = (int) ( $event->reminder_banner_id ?? ( $event->email_banner_id ?? 0 ) );
        $invitation_banner_url = $invitation_banner_id ? wp_get_attachment_image_url( $invitation_banner_id, 'full' ) : '';
        $confirmation_banner_url = $confirmation_banner_id ? wp_get_attachment_image_url( $confirmation_banner_id, 'full' ) : '';
        $reminder_banner_url = $reminder_banner_id ? wp_get_attachment_image_url( $reminder_banner_id, 'full' ) : '';
        $merge_url = wp_nonce_url(
            add_query_arg( array( 'action' => 'freedomofassembly_export_mail_merge', 'event_id' => $event_id ), admin_url( 'admin-post.php' ) ),
            'freedomofassembly_export_mail_merge'
        );
        $mail_merge_template_url = wp_nonce_url(
            add_query_arg( array( 'action' => 'freedomofassembly_download_mail_merge_template', 'event_id' => $event_id ), admin_url( 'admin-post.php' ) ),
            'freedomofassembly_download_mail_merge_template'
        );
        $reminder_mail_merge_template_url = wp_nonce_url(
            add_query_arg( array( 'action' => 'freedomofassembly_download_reminder_mail_merge_template', 'event_id' => $event_id ), admin_url( 'admin-post.php' ) ),
            'freedomofassembly_download_reminder_mail_merge_template_event'
        );
        $mail_merge_subject = $this->mail_merge_subject_preview( $event, 'invitation' );
        $reminder_mail_merge_subject = $this->mail_merge_subject_preview( $event, 'reminder' );
        $legal_settings = $this->legal_settings();
        $mail_merge_subject_has_recipient_fields = false !== strpos( $mail_merge_subject, '«' );
        $reminder_mail_merge_subject_has_recipient_fields = false !== strpos( $reminder_mail_merge_subject, '«' );

        if ( ! $can_edit_email_settings ) {
            ?>
            <div class="wrap freedomofassembly-admin-wrap">
                <h1>Email mail-merge documents</h1>
                <?php $this->notice(); ?>
                <?php $this->admin_event_selector( $event_id ); ?>
                <section class="freedomofassembly-admin-card" id="freedomofassembly-word-documents">
                    <h2>Download Word-formatted messages — <?php echo esc_html( $event->title ); ?></h2>
                    <p class="freedomofassembly-context-help-row"><?php $this->guide_context_link( 'outlook', $event_id ); ?></p>
                    <p>Download the saved Word-formatted invitation or reminder for the selected event. Email-template settings remain available only to Event Admins.</p>
                    <p class="freedomofassembly-button-row"><a class="button button-primary" href="<?php echo esc_url( $mail_merge_template_url ); ?>">Download invitation for mail merge</a> <a class="button" href="<?php echo esc_url( $reminder_mail_merge_template_url ); ?>">Download reminder for mail merge</a></p>
                    <div class="freedomofassembly-admin-form-grid">
                        <p><label><strong>Invitation subject to paste into Word</strong><input type="text" readonly value="<?php echo esc_attr( $mail_merge_subject ); ?>" onclick="this.select();"></label></p>
                        <p><label><strong>Reminder subject to paste into Word</strong><input type="text" readonly value="<?php echo esc_attr( $reminder_mail_merge_subject ); ?>" onclick="this.select();"></label></p>
                    </div>
                    <?php if ( $mail_merge_subject_has_recipient_fields || $reminder_mail_merge_subject_has_recipient_fields ) : ?><p class="notice notice-warning inline"><strong>Use a static subject:</strong> Word's standard email-merge dialog sends one subject to all recipients. Remove any displayed recipient field before sending.</p><?php endif; ?>
                    <p class="description">Invitation recipient CSVs remain available on Invitees. Reminder recipient CSVs are created from the selected records on Reminders.</p>
                </section>
            </div>
            <?php
            return;
        }
        $preview_data = array(
            'eventName'    => $event->title,
            'eventDate'    => $this->format_event_date( $event ),
            'eventTime'    => $this->format_event_time( $event ),
            'venue'        => $event->venue,
            'eventAddress' => $event->address,
            'eventLink'    => $this->event_page_url( $event ),
            'privacyLink'  => $legal_settings['privacy_url'],
            'privacyLinkText' => $legal_settings['privacy_link_text'],
            'termsLink' => $legal_settings['terms_url'],
            'termsLinkText' => $legal_settings['terms_link_text'],
            'groupWebsite' => $legal_settings['group_website_url'],
            'groupWebsiteText' => $legal_settings['group_website_link_text'],
            'legalDisclaimer' => $legal_settings['email_disclaimer'],
            'replyToEmail' => ! empty( $event->reply_to_email ) ? $event->reply_to_email : '',
            'mapsUrl'      => ! empty( $event->maps_url ) ? $event->maps_url : '',
            'googleCalendarLink' => $this->google_calendar_url( $event ),
            'outlookCalendarLink' => $this->outlook_calendar_url( $event ),
            'icsLink' => $this->ics_url( $event ),
            'manageLink' => $this->event_page_url( $event ),
            'unsubscribeLink' => $this->unsubscribe_page_url(),
            'unsubscribeLinkText' => $legal_settings['unsubscribe_link_text'],
            'unsubscribeEnabled' => ! empty( $legal_settings['unsubscribe_enabled'] ),
        );
        $tokens = array(
            '{first_name}'     => 'First name',
            '{last_name}'      => 'Last name',
            '{full_name}'      => 'Full name',
            '{organization}'   => 'Organization',
            '{email}'          => 'Email address',
            '{event_name}'     => 'Event name',
            '{event_date}'     => 'Event date',
            '{event_time}'     => 'Event time',
            '{venue}'          => 'Venue',
            '{event_address}'  => 'Venue address',
            '{rsvp_link}'      => 'RSVP page URL',
            '{event_link}'            => 'Event page URL',
            '{manage_rsvp_link}'      => 'Secure RSVP-management URL',
            '{unsubscribe_link}'       => 'Personal unsubscribe URL',
            '{google_calendar_link}'  => 'Google Calendar URL',
            '{outlook_calendar_link}' => 'Outlook Calendar URL',
            '{ics_link}'              => 'Downloadable calendar file URL',
            '{privacy_link}'          => 'Linked Privacy Notice',
            '{privacy_notice}'        => 'Linked Privacy Notice text',
            '{terms_of_use}'          => 'Linked Terms text',
            '{group_website}'         => 'Linked Freedom of Assembly group website text',
            '{reply_to_email}' => 'Reply-To email',
        );
        ?>
        <div class="wrap freedomofassembly-admin-wrap">
            <div class="foa-page-header"><h1>Email designer</h1><div class="foa-header-actions"><a class="button" href="#foa-email-save">Edit message design</a><a class="button" href="#foa-email-test">Send test email</a><a class="button" href="#freedomofassembly-word-documents">Mail-merge files</a></div></div>
            <?php $this->notice(); ?>
            <?php $this->admin_event_selector( $event_id ); ?>

            <section class="freedomofassembly-admin-card freedomofassembly-collapsible-card" data-default-open="false">
                <h2>WordPress mail connector</h2>
                <p>This event plugin sends through WordPress <code>wp_mail()</code>. The configured event identity is <strong>your configured WordPress mail sender</strong>, with replies directed to the separate Reply-To mailbox below. A tested SMTP or Microsoft 365 connector still controls authenticated delivery.</p>
            </section>

            <section class="freedomofassembly-admin-card freedomofassembly-collapsible-card" data-default-open="false" id="freedomofassembly-word-documents">
                <h2>Outlook mail-merge documents</h2>
                <p class="freedomofassembly-context-help-row"><?php $this->guide_context_link( 'outlook', $event_id ); ?></p>
                <p>Save the email settings below, then download either the Word-formatted invitation or reminder generated from the corresponding saved design. The Word documents now contain the event RSVP and unsubscribe links directly; the recipient CSV is used for contact personalization and automatically excludes globally unsubscribed addresses.</p>
                <p class="freedomofassembly-button-row"><a class="button button-primary" href="<?php echo esc_url( $mail_merge_template_url ); ?>">Download invitation for mail merge</a> <a class="button" href="<?php echo esc_url( $reminder_mail_merge_template_url ); ?>">Download reminder for mail merge</a> <a class="button" href="<?php echo esc_url( $merge_url ); ?>">Download invitation recipient CSV</a></p>
                <div class="freedomofassembly-admin-form-grid">
                    <p><label><strong>Invitation subject to paste into Word</strong><input type="text" readonly value="<?php echo esc_attr( $mail_merge_subject ); ?>" onclick="this.select();"></label></p>
                    <p><label><strong>Reminder subject to paste into Word</strong><input type="text" readonly value="<?php echo esc_attr( $reminder_mail_merge_subject ); ?>" onclick="this.select();"></label></p>
                </div>
                <?php if ( $mail_merge_subject_has_recipient_fields || $reminder_mail_merge_subject_has_recipient_fields ) : ?><p class="notice notice-warning inline"><strong>Use a static subject:</strong> Word's standard email-merge dialog sends one subject to all recipients. Remove any displayed recipient field before sending.</p><?php endif; ?>
                <ol>
                    <li>Open the selected Word document in the desktop version of Microsoft Word.</li>
                    <li>Choose <strong>Mailings &gt; Select Recipients &gt; Use an Existing List</strong>, then select the matching recipient CSV downloaded from Invitees or Reminders.</li>
                    <li>Choose <strong>Mailings &gt; Preview Results</strong> and confirm the greeting, links, logo and banner for several recipients.</li>
                    <li>Choose <strong>Finish &amp; Merge &gt; Send Email Messages</strong>, select <strong>Email Address</strong> for To, paste the corresponding subject above, and select HTML format.</li>
                </ol>
                <p class="description">Word and Outlook may make minor spacing or font substitutions, but each generated document is designed to closely follow its saved Freedom of Assembly email template.</p>
            </section>

            <?php $this->foa_event_workflow($event_id,'freedomofassembly-emails'); if(current_user_can('manage_options')) $this->foa_event_media_form($event,'header'); ?>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="freedomofassembly-settings-form freedomofassembly-email-designer-form" id="foa-email-save">
                <?php $this->foa_workflow_input(); ?>
                <?php wp_nonce_field( 'freedomofassembly_save_email_settings' ); ?>
                <input type="hidden" name="action" value="freedomofassembly_save_email_settings">
                <input type="hidden" name="event_id" value="<?php echo esc_attr( $event_id ); ?>">

                <div class="foa-editor-section-tabs" id="foa-email-tabs" hidden>
                    <nav aria-label="Email editor sections"><?php foreach(array('invitation'=>'Invitation','confirmation'=>'Confirmation','reminder'=>'Reminder','branding'=>'Branding & images','style'=>'Typography & colors','shared'=>'Signoff & footer','delivery'=>'Delivery') as $key=>$label): ?><button class="button" type="button" data-foa-email-tab="<?php echo esc_attr($key); ?>" aria-pressed="false"><?php echo esc_html($label); ?></button><?php endforeach; ?></nav>
                    <button type="button" class="button" id="foa-email-preview-toggle" aria-controls="foa-email-live-preview" aria-expanded="true">Hide live preview</button>
                </div>
                <section class="freedomofassembly-admin-card" data-foa-email-panel="delivery" data-default-open="true">
                    <h2>Delivery and replies</h2>
                    <div class="freedomofassembly-admin-form-grid">
                        <p><label>From name<input value="WordPress mail configuration" readonly></label></p>
                        <p><label>From email<input type="text" value="<?php echo esc_attr( 'Managed by WordPress' ); ?>" readonly></label></p>
                        <p><label>Reply-To name<input name="reply_to_name" value="<?php echo esc_attr( $event->reply_to_name ); ?>" placeholder="Freedom of Assembly"></label></p>
                        <p><label>Reply-To email<input type="email" name="reply_to_email" value="<?php echo esc_attr( $event->reply_to_email ); ?>" placeholder="the event organizer"></label></p>
                        <p><label>Invitation batch size<input type="number" min="1" max="100" name="batch_size" value="<?php echo esc_attr( (int) $event->batch_size ); ?>"></label><small>Number handed to WordPress during each batch run.</small></p>
                        <p><label>Minutes between batches<input type="number" min="1" max="1440" name="batch_interval_minutes" value="<?php echo esc_attr( (int) $event->batch_interval_minutes ); ?>"></label><small>Used only for invitations sent through WordPress.</small></p>
                        <p><label>Maximum invitations in any rolling 24 hours<input type="number" min="1" max="2000" name="batch_daily_limit" value="<?php echo esc_attr( (int) $event->batch_daily_limit ); ?>"></label><small>Leave headroom for confirmations and other website mail.</small></p>
                    </div>
                    <p><strong>Important:</strong> WordPress and the active mail connector control the sender. Freedom of Assembly supplies an optional Reply-To address.</p>
                </section>

                <div id="freedomofassembly-email-designer" class="freedomofassembly-email-designer" data-preview="<?php echo esc_attr( wp_json_encode( $preview_data ) ); ?>">
                    <div class="freedomofassembly-email-controls">
                        <section class="freedomofassembly-admin-card" data-foa-email-panel="branding" data-default-open="true">
                            <h2>Email branding</h2>
                            <p>The email renders at 600 px wide. Prepare the banner at <strong>1200 × 400 px</strong> for crisp display and the combined logo at approximately <strong>500 × 150 px</strong>, preferably exported at 96 ppi; it will be scaled proportionally for Outlook and mobile devices.</p>
                            <div class="freedomofassembly-logo-settings">
                                <div>
                                    <h3>Header logo</h3>
                                    <input type="hidden" id="email_logo_id" name="email_logo_id" value="<?php echo esc_attr( (int) $event->email_logo_id ); ?>" data-url="<?php echo esc_url( $logo_url ); ?>">
                                    <button type="button" class="button freedomofassembly-select-logo" data-target="#email_logo_id" data-preview="#email-logo-preview" data-title="Select email header logo" data-button="Use this logo">Select or replace logo</button>
                                    <button type="button" class="button-link-delete freedomofassembly-clear-logo" data-target="#email_logo_id" data-preview="#email-logo-preview">Clear</button>
                                    <div id="email-logo-preview" class="freedomofassembly-logo-preview"><?php if ( $event->email_logo_id ) { echo wp_get_attachment_image( (int) $event->email_logo_id, 'medium' ); } ?></div>
                                    <p><label>Rendered logo width (px)<input type="number" name="email_logo_max_width" min="80" max="400" value="<?php echo esc_attr( (int) ( $event->email_logo_max_width ?: 250 ) ); ?>"></label></p>
                                </div>
                                <div>
                                    <h3>Invitation banner</h3>
                                    <input type="hidden" id="invitation_banner_id" name="invitation_banner_id" value="<?php echo esc_attr( $invitation_banner_id ); ?>" data-url="<?php echo esc_url( $invitation_banner_url ); ?>">
                                    <button type="button" class="button freedomofassembly-select-logo" data-target="#invitation_banner_id" data-preview="#invitation-banner-preview" data-title="Select invitation banner image" data-button="Use this banner">Select or replace banner</button>
                                    <button type="button" class="button-link-delete freedomofassembly-clear-logo" data-target="#invitation_banner_id" data-preview="#invitation-banner-preview">Clear</button>
                                    <div id="invitation-banner-preview" class="freedomofassembly-logo-preview freedomofassembly-banner-preview"><?php if ( $invitation_banner_id ) { echo wp_get_attachment_image( $invitation_banner_id, 'medium' ); } ?></div>
                                    <p><label>Alternative text<input name="invitation_banner_alt_text" value="<?php echo esc_attr( $event->invitation_banner_alt_text ?? ( $event->email_banner_alt_text ?? '' ) ); ?>" placeholder="Optional description"></label></p>
                                </div>
                                <div>
                                    <h3>Attending confirmation banner</h3>
                                    <input type="hidden" id="confirmation_banner_id" name="confirmation_banner_id" value="<?php echo esc_attr( $confirmation_banner_id ); ?>" data-url="<?php echo esc_url( $confirmation_banner_url ); ?>">
                                    <button type="button" class="button freedomofassembly-select-logo" data-target="#confirmation_banner_id" data-preview="#confirmation-banner-preview" data-title="Select confirmation banner image" data-button="Use this banner">Select or replace banner</button>
                                    <button type="button" class="button-link-delete freedomofassembly-clear-logo" data-target="#confirmation_banner_id" data-preview="#confirmation-banner-preview">Clear</button>
                                    <div id="confirmation-banner-preview" class="freedomofassembly-logo-preview freedomofassembly-banner-preview"><?php if ( $confirmation_banner_id ) { echo wp_get_attachment_image( $confirmation_banner_id, 'medium' ); } ?></div>
                                    <p><label>Alternative text<input name="confirmation_banner_alt_text" value="<?php echo esc_attr( $event->confirmation_banner_alt_text ?? ( $event->email_banner_alt_text ?? '' ) ); ?>" placeholder="Optional description"></label></p>
                                </div>
                                <div>
                                    <h3>Reminder banner</h3>
                                    <input type="hidden" id="reminder_banner_id" name="reminder_banner_id" value="<?php echo esc_attr( $reminder_banner_id ); ?>" data-url="<?php echo esc_url( $reminder_banner_url ); ?>">
                                    <button type="button" class="button freedomofassembly-select-logo" data-target="#reminder_banner_id" data-preview="#reminder-banner-preview" data-title="Select reminder banner image" data-button="Use this banner">Select or replace banner</button>
                                    <button type="button" class="button-link-delete freedomofassembly-clear-logo" data-target="#reminder_banner_id" data-preview="#reminder-banner-preview">Clear</button>
                                    <div id="reminder-banner-preview" class="freedomofassembly-logo-preview freedomofassembly-banner-preview"><?php if ( $reminder_banner_id ) { echo wp_get_attachment_image( $reminder_banner_id, 'medium' ); } ?></div>
                                    <p><label>Alternative text<input name="reminder_banner_alt_text" value="<?php echo esc_attr( $event->reminder_banner_alt_text ?? ( $event->email_banner_alt_text ?? '' ) ); ?>" placeholder="Optional description"></label></p>
                                </div>
                            </div>
                        </section>

                <section class="freedomofassembly-admin-card freedomofassembly-token-card" data-default-open="false">
                    <h2>Reusable email tokens</h2>
                    <p>Use these placeholders in subjects, headings, bodies, button text, the signoff or the legal footer. Click a token to insert it into the field you most recently selected.</p>
                    <div class="freedomofassembly-token-list">
                        <?php foreach ( $tokens as $token => $label ) : ?>
                            <button type="button" class="freedomofassembly-token-chip" data-token="<?php echo esc_attr( $token ); ?>" title="<?php echo esc_attr( $label ); ?>"><?php echo esc_html( $token ); ?></button>
                        <?php endforeach; ?>
                    </div>
                    <p><small>Example preview data uses Alex Morgan of Example Aviation. Tokens are supported in subjects, headings, greetings, body copy, buttons, signoff and legal text. Unsupported placeholders are removed from live emails.</small></p>
                </section>

                        <section class="freedomofassembly-admin-card freedomofassembly-template-card" data-template="invitation" data-foa-email-panel="invitation" data-default-open="true">
                            <h2>Invitation email</h2>
                            <p>The event date, time, plain-text venue and RSVP button are added automatically.</p>
                            <div class="freedomofassembly-admin-form-grid">
                                <p class="freedomofassembly-field-wide"><label>Subject<input name="invitation_subject" value="<?php echo esc_attr( $event->invitation_subject ); ?>" required></label><small>Reusable tokens may be used in the subject.</small></p>
                                <p class="freedomofassembly-field-wide"><label>Heading<input name="invitation_heading" value="<?php echo esc_attr( $event->invitation_heading ); ?>" required></label><small>Reusable tokens may be used in the heading.</small></p>
                                <p><label>Greeting<select name="invitation_greeting_mode"><option value="none" <?php selected( $event->invitation_greeting_mode ?? 'first_name', 'none' ); ?>>No greeting</option><option value="first_name" <?php selected( $event->invitation_greeting_mode ?? 'first_name', 'first_name' ); ?>>First name only</option><option value="custom" <?php selected( $event->invitation_greeting_mode ?? 'first_name', 'custom' ); ?>>Custom greeting</option></select></label></p>
                                <p class="freedomofassembly-field-wide"><label>Custom greeting<input name="invitation_greeting" value="<?php echo esc_attr( $event->invitation_greeting ?? '{first_name},' ); ?>" placeholder="Hello {first_name},"></label><small>Used only when Custom greeting is selected.</small></p>
                                <p class="freedomofassembly-field-wide"><label>Body<textarea name="invitation_body" rows="8" required><?php echo esc_textarea( $event->invitation_body ); ?></textarea><small>Basic HTML links and formatting are supported.</small></label></p>
                                <p class="freedomofassembly-field-wide"><label>Button text<input name="invitation_button_text" value="<?php echo esc_attr( $event->invitation_button_text ?: 'RSVP' ); ?>" required></label></p>
                                <p class="freedomofassembly-field-wide"><label>Optional message below RSVP button<textarea name="invitation_post_rsvp" rows="4"><?php echo esc_textarea( $event->invitation_post_rsvp ?? '' ); ?></textarea><small>Appears after the RSVP button and before the shared signoff. Leave blank to omit it.</small></label></p>
                            </div>
                        </section>

                        <section class="freedomofassembly-admin-card freedomofassembly-template-card" data-template="confirmation" data-foa-email-panel="confirmation" data-default-open="true">
                            <h2>Attending confirmation email</h2>
                            <p>The event date, time, plain-text venue, Add to Calendar links and secure RSVP-management button are added automatically.</p>
                            <div class="freedomofassembly-admin-form-grid">
                                <p class="freedomofassembly-field-wide"><label>Subject<input name="confirmation_subject" value="<?php echo esc_attr( $event->confirmation_subject ); ?>" required></label><small>Reusable tokens may be used in the subject.</small></p>
                                <p class="freedomofassembly-field-wide"><label>Heading<input name="confirmation_heading" value="<?php echo esc_attr( $event->confirmation_heading ); ?>" required></label><small>Reusable tokens may be used in the heading.</small></p>
                                <p><label>Greeting<select name="confirmation_greeting_mode"><option value="none" <?php selected( $event->confirmation_greeting_mode ?? 'none', 'none' ); ?>>No greeting</option><option value="first_name" <?php selected( $event->confirmation_greeting_mode ?? 'none', 'first_name' ); ?>>First name only</option><option value="custom" <?php selected( $event->confirmation_greeting_mode ?? 'none', 'custom' ); ?>>Custom greeting</option></select></label></p>
                                <p class="freedomofassembly-field-wide"><label>Custom greeting<input name="confirmation_greeting" value="<?php echo esc_attr( $event->confirmation_greeting ?? '{first_name},' ); ?>" placeholder="Hello {first_name},"></label><small>Used only when Custom greeting is selected.</small></p>
                                <p class="freedomofassembly-field-wide"><label>Body<textarea name="confirmation_body" rows="8" required><?php echo esc_textarea( $event->confirmation_body ); ?></textarea><small>Basic HTML links and formatting are supported.</small></label></p>
                                <p class="freedomofassembly-field-wide"><label>RSVP-management button text<input name="confirmation_button_text" value="<?php echo esc_attr( $event->confirmation_button_text ?: 'View or change RSVP' ); ?>" required></label></p>
                                <p class="freedomofassembly-field-wide"><label>Confirmation instructions<textarea name="confirmation_instructions" rows="4"><?php echo esc_textarea( $event->confirmation_instructions ?? '' ); ?></textarea><small>Appears below the calendar and RSVP-management buttons. This replaces the formerly hard-coded calendar/plans-change sentence.</small></label></p>
                                <p class="freedomofassembly-field-wide"><label>Optional additional message below confirmation actions<textarea name="confirmation_post_rsvp" rows="4"><?php echo esc_textarea( $event->confirmation_post_rsvp ?? '' ); ?></textarea><small>Appears after the instructions and before the shared signoff. Leave blank to omit it.</small></label></p>
                            </div>
                        </section>

                        <section class="freedomofassembly-admin-card freedomofassembly-template-card" data-template="reminder" data-foa-email-panel="reminder" data-default-open="true">
                            <h2>Reminder email</h2>
                            <p>Reminder emails are never scheduled automatically. An authorized user selects recipients from Invitees and manually sends the reminder or downloads those selected records for mail merge.</p>
                            <div class="freedomofassembly-admin-form-grid">
                                <p class="freedomofassembly-field-wide"><label>Subject<input name="reminder_subject" value="<?php echo esc_attr( $event->reminder_subject ?? 'Reminder: {event_name} — {event_date}' ); ?>" required></label><small>The default renders dynamically as “Reminder: &lt;&lt;event name&gt;&gt; — &lt;&lt;date&gt;&gt;.”</small></p>
                                <p class="freedomofassembly-field-wide"><label>Heading<input name="reminder_heading" value="<?php echo esc_attr( $event->reminder_heading ?? 'A reminder about {event_name}' ); ?>" required></label></p>
                                <p class="freedomofassembly-field-wide"><label>Body<textarea name="reminder_body" rows="8" required><?php echo esc_textarea( $event->reminder_body ?? '' ); ?></textarea><small>The event date, time, plain-text venue, calendar links and secure RSVP-management button are added automatically.</small></label></p>
                                <p class="freedomofassembly-field-wide"><label>RSVP-management button text<input name="reminder_button_text" value="<?php echo esc_attr( $event->reminder_button_text ?? 'View or change RSVP' ); ?>" required></label></p>
                            </div>
                        </section>

                        <section class="freedomofassembly-admin-card" data-foa-email-panel="shared" data-default-open="true">
                            <h2>Shared signoff and global legal footer</h2>
                            <div class="freedomofassembly-admin-form-grid">
                                <p class="freedomofassembly-field-wide"><label>Signoff<textarea name="email_signoff" rows="4"><?php echo esc_textarea( $event->email_signoff ); ?></textarea></label></p>
                                <div class="freedomofassembly-field-wide"><strong>Global legal disclaimer</strong><div style="margin-top:8px;padding:14px;background:#eef1f3;color:#576672;font-size:11px;line-height:1.5"><?php echo $this->global_email_disclaimer_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></div><p><small>Managed under <a href="<?php echo esc_url( $this->admin_url_for( 'freedomofassembly-legal' ) ); ?>">Legal &amp; Disclaimer</a>. Changes apply to every event and all future guest-facing communications.</small></p></div>
                            </div>
                        </section>

                        <section class="freedomofassembly-admin-card" data-foa-email-panel="style" data-default-open="true">
                            <h2>Email typography</h2>
                            <p>These email-safe font stacks are designed to render predictably in Outlook, Gmail, Apple Mail and mobile clients.</p>
                            <div class="freedomofassembly-admin-form-grid">
                                <p><label>Heading font<select name="email_heading_font"><?php foreach ( $this->font_presets() as $key => $font ) : if ( 'site' === $key ) continue; ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $event->email_heading_font ?? 'sans', $key ); ?>><?php echo esc_html( $font['label'] ); ?></option><?php endforeach; ?></select></label></p>
                                <p><label>Body font<select name="email_body_font"><?php foreach ( $this->font_presets() as $key => $font ) : if ( 'site' === $key ) continue; ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $event->email_body_font ?? 'sans', $key ); ?>><?php echo esc_html( $font['label'] ); ?></option><?php endforeach; ?></select></label></p>
                                <p><label>Button font<select name="email_button_font"><?php foreach ( $this->font_presets() as $key => $font ) : if ( 'site' === $key ) continue; ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $event->email_button_font ?? 'sans', $key ); ?>><?php echo esc_html( $font['label'] ); ?></option><?php endforeach; ?></select></label></p>
                            </div>
                        </section>

                        <section class="freedomofassembly-admin-card" data-foa-email-panel="style" data-default-open="true">
                            <h2>Email colors</h2>
                            <div class="freedomofassembly-admin-form-grid freedomofassembly-color-grid">
                                <p><label>Outer background<input type="color" name="email_outer_background_color" value="<?php echo esc_attr( $event->email_outer_background_color ); ?>"></label></p>
                                <p><label>Content background<input type="color" name="email_card_background_color" value="<?php echo esc_attr( $event->email_card_background_color ); ?>"></label></p>
                                <p><label>Header background<input type="color" name="email_header_background_color" value="<?php echo esc_attr( $event->email_header_background_color ); ?>"></label></p>
                                <p><label>Header text<input type="color" name="email_header_text_color" value="<?php echo esc_attr( $event->email_header_text_color ); ?>"></label></p>
                                <p><label>Heading text<input type="color" name="email_heading_color" value="<?php echo esc_attr( $event->email_heading_color ); ?>"></label></p>
                                <p><label>Body text<input type="color" name="email_body_text_color" value="<?php echo esc_attr( $event->email_body_text_color ); ?>"></label></p>
                                <p><label>Button background<input type="color" name="email_button_background_color" value="<?php echo esc_attr( $event->email_button_background_color ); ?>"></label></p>
                                <p><label>Button hover<input type="color" name="email_button_hover_color" value="<?php echo esc_attr( $event->email_button_hover_color ?: '#008fa8' ); ?>"></label></p>
                                <p><label>Button text<input type="color" name="email_button_text_color" value="<?php echo esc_attr( $event->email_button_text_color ); ?>"></label></p>
                                <p><label>Divider<input type="color" name="email_divider_color" value="<?php echo esc_attr( $event->email_divider_color ?: '#d9e1e5' ); ?>"></label></p>
                                <p><label>Footer background<input type="color" name="email_footer_background_color" value="<?php echo esc_attr( $event->email_footer_background_color ); ?>"></label></p>
                                <p><label>Footer text<input type="color" name="email_footer_text_color" value="<?php echo esc_attr( $event->email_footer_text_color ); ?>"></label></p>
                            </div>
                        </section>
                    </div>

                    <aside class="freedomofassembly-email-preview-panel" id="foa-email-live-preview">
                        <div class="freedomofassembly-email-preview-toolbar">
                            <label for="freedomofassembly-email-preview-type">Preview</label>
                            <select id="freedomofassembly-email-preview-type">
                                <option value="invitation">Invitation</option>
                                <option value="confirmation">Attending confirmation</option><option value="reminder">Reminder</option>
                            </select>
                        </div>
                        <div class="freedomofassembly-email-preview-subject"><strong>Subject:</strong> <span id="freedomofassembly-email-preview-subject"></span></div>
                        <iframe id="freedomofassembly-email-preview-frame" title="Live email preview"></iframe>
                        <p><small>The preview switches automatically to the template you are editing and updates as fields change. Email clients may render fonts and spacing slightly differently.</small></p>
                    </aside>
                </div>

                <div class="foa-save-bar"><span class="foa-save-state" aria-live="polite">Saved settings</span><button class="button button-primary" type="submit">Save email settings</button></div>
            </form>

            <?php
            global $wpdb;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue and capacity statistics must be current for administrators making operational decisions.
            $queue_counts = $wpdb->get_row( $wpdb->prepare(
                "SELECT COUNT(*) AS total, SUM(CASE WHEN invitation_sent = 1 THEN 1 ELSE 0 END) AS sent, SUM(CASE WHEN invitation_queued = 1 AND invitation_sent = 0 THEN 1 ELSE 0 END) AS queued, SUM(CASE WHEN invitation_sent = 0 THEN 1 ELSE 0 END) AS unsent, SUM(CASE WHEN invitation_attempts >= 3 AND invitation_sent = 0 THEN 1 ELSE 0 END) AS failed FROM %i WHERE event_id = %d AND active = 1",
                $this->invitees_table, $event_id
            ) );
            $since = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - DAY_IN_SECONDS );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Queue and capacity statistics must be current for administrators making operational decisions.
            $sent_24 = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE event_id = %d AND invitation_sent = 1 AND (invitation_sent_method <> 'outlook' OR invitation_sent_method IS NULL) AND invitation_sent_at >= %s", $this->invitees_table, $event_id, $since ) );
            ?>
            <section class="freedomofassembly-admin-card" id="freedomofassembly-invitation-queue">
                <h2>Invitation batch queue</h2>
                <p class="freedomofassembly-context-help-row"><?php $this->guide_context_link( 'wordpress-invitations', $event_id ); ?></p>
                <p>Status: <strong><?php echo esc_html( ucwords( str_replace( '_', ' ', $event->invitation_queue_status ) ) ); ?></strong></p>
                <p><?php echo esc_html( sprintf( 'Total: %d | Marked sent: %d | Queued: %d | Unsent: %d | Failed after 3 attempts: %d | WordPress invitations sent in the last 24 hours: %d', (int) $queue_counts->total, (int) $queue_counts->sent, (int) $queue_counts->queued, (int) $queue_counts->unsent, (int) $queue_counts->failed, $sent_24 ) ); ?></p>
                <p>The queue processes one recipient per message. WordPress cron must run reliably; for staging and production, a server cron calling <code>wp-cron.php</code> every five minutes is preferred.</p>
                <div class="freedomofassembly-inline-form">
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'freedomofassembly_queue_invitations' ); ?><input type="hidden" name="action" value="freedomofassembly_queue_invitations"><input type="hidden" name="event_id" value="<?php echo esc_attr( $event_id ); ?>"><button class="button button-primary">Queue all unsent invitations and start</button></form>
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'freedomofassembly_run_invitation_batch' ); ?><input type="hidden" name="action" value="freedomofassembly_run_invitation_batch"><input type="hidden" name="event_id" value="<?php echo esc_attr( $event_id ); ?>"><button class="button">Run next batch now</button></form>
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'freedomofassembly_pause_invitation_queue' ); ?><input type="hidden" name="action" value="freedomofassembly_pause_invitation_queue"><input type="hidden" name="event_id" value="<?php echo esc_attr( $event_id ); ?>"><button class="button">Pause</button></form>
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'freedomofassembly_resume_invitation_queue' ); ?><input type="hidden" name="action" value="freedomofassembly_resume_invitation_queue"><input type="hidden" name="event_id" value="<?php echo esc_attr( $event_id ); ?>"><button class="button">Resume</button></form>
                    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Clear all queued invitations? Already sent invitations will remain marked sent.');"><?php wp_nonce_field( 'freedomofassembly_clear_invitation_queue' ); ?><input type="hidden" name="action" value="freedomofassembly_clear_invitation_queue"><input type="hidden" name="event_id" value="<?php echo esc_attr( $event_id ); ?>"><button class="button">Clear queue</button></form>
                </div>
            </section>

            <section class="freedomofassembly-admin-card" id="foa-email-test" data-default-open="true">
                <h2>Send test email</h2>
                <p>Save the email settings first. The test uses sample token values and the currently configured WordPress mail transport.</p>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="freedomofassembly-inline-form">
                    <?php wp_nonce_field( 'freedomofassembly_send_test_email' ); ?>
                    <input type="hidden" name="action" value="freedomofassembly_send_test_email"><input type="hidden" name="event_id" value="<?php echo esc_attr( $event_id ); ?>">
                    <input type="email" name="test_email" placeholder="Test recipient" required><select name="email_type" id="freedomofassembly-test-email-type"><option value="invitation">Invitation</option><option value="confirmation">Attending confirmation</option><option value="reminder">Reminder</option></select><button class="button button-primary">Send test</button>
                </form>
            </section>
        </div>
        <?php
    }

    private function report_rows( $event_id, $status = 'all', $host = '', $search = '', $invite_status = 'all' ) {
        global $wpdb;
        $where = array( 'event_id = %d', 'active = 1' );
        $where_args = array( $this->invitees_table, $event_id );
        if ( in_array( $status, array( 'attending', 'not_attending', 'no_response' ), true ) ) {
            $where[] = 'rsvp_status = %s'; $where_args[] = $status;
        }
        if ( 'unsent' === $invite_status ) {
            $where[] = 'invitation_sent = 0 AND invitation_queued = 0 AND invitation_attempts < 3';
        } elseif ( 'queued' === $invite_status ) {
            $where[] = 'invitation_sent = 0 AND invitation_queued = 1';
        } elseif ( 'sent_wordpress' === $invite_status ) {
            $where[] = "invitation_sent = 1 AND (invitation_sent_method = 'wordpress' OR invitation_sent_method IS NULL OR invitation_sent_method = '')";
        } elseif ( 'sent_outlook' === $invite_status ) {
            $where[] = "invitation_sent = 1 AND invitation_sent_method = 'outlook'";
        } elseif ( 'failed' === $invite_status ) {
            $where[] = 'invitation_sent = 0 AND invitation_attempts >= 3';
        }
        if ( $host ) {
            $where[] = 'invited_by LIKE %s'; $where_args[] = '%' . $wpdb->esc_like( $host ) . '%';
        }
        if ( $search ) {
            $like = '%' . $wpdb->esc_like( $search ) . '%';
            $where[] = '(first_name LIKE %s OR last_name LIKE %s OR updated_first_name LIKE %s OR updated_last_name LIKE %s OR email LIKE %s OR organization LIKE %s OR updated_organization LIKE %s)'; array_push($where_args, $like, $like, $like, $like, $like, $like, $like);
        }
        $where_sql = implode( ' AND ', $where );
        // WHERE fragments are fixed SQL with values bound once, including LIKE parameters.
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Authorized export or roster selection uses current plugin-owned records; avoid persisting attendee data or stale consent in an object cache. SQL fragments are selected from literal whitelists or generated solely as repeated placeholders; all request values are separately bound by prepare().
        return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$where_sql} ORDER BY last_name ASC, first_name ASC", $where_args ) );
    }

    public function admin_registration_fields() {
        $this->require_admin();
        $event_id = $this->active_event_id();
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-event', array( 'event_id' => $event_id ) ) . '#freedomofassembly-additional-registration-fields' );
        exit;
    }

    public function admin_reports() {
        $this->require_export_access();
        $event_id = $this->active_event_id();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only report filters in an access-checked admin view.
        $status = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : 'all';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only report filters in an access-checked admin view.
        $invite_status = isset( $_GET['invite_status'] ) ? sanitize_key( $_GET['invite_status'] ) : 'all';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only report filters in an access-checked admin view.
        $host = isset( $_GET['host'] ) ? sanitize_text_field( wp_unslash( $_GET['host'] ) ) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only report filters in an access-checked admin view.
        $search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
        if ( ! in_array( $status, array( 'all', 'attending', 'not_attending', 'no_response' ), true ) ) {
            $status = 'all';
        }
        if ( ! in_array( $invite_status, array( 'all', 'unsent', 'queued', 'sent_wordpress', 'sent_outlook', 'failed' ), true ) ) {
            $invite_status = 'all';
        }
        $rows = $this->report_rows( $event_id, $status, $host, $search, $invite_status );
        $filtered_counts=array('attending'=>0,'not_attending'=>0,'no_response'=>0);
        foreach($rows as $entry){if(isset($filtered_counts[$entry->rsvp_status])) $filtered_counts[$entry->rsvp_status]++;}
        $export_args = array(
            'action'        => 'freedomofassembly_export_csv',
            'event_id'      => $event_id,
            'status'        => $status,
            'invite_status' => $invite_status,
            'host'          => $host,
            's'             => $search,
        );
        $export_url = wp_nonce_url( add_query_arg( $export_args, admin_url( 'admin-post.php' ) ), 'freedomofassembly_export_csv' );
        ?>
        <div class="wrap freedomofassembly-admin-wrap">
            <div class="foa-page-header"><h1>Reports &amp; exports</h1><div class="foa-header-actions"><a class="button button-primary" href="<?php echo esc_url($export_url); ?>">Download filtered CSV</a></div></div>
            <?php $this->notice(); ?>
            <?php $this->admin_event_selector( $event_id ); ?>
            <div class="foa-dashboard-stats foa-report-stats">
                <?php foreach(array('total'=>'Matching records','attending'=>'Positive responses','not_attending'=>'Declined','no_response'=>'No response') as $key=>$label): ?>
                <div class="foa-dashboard-stat"><span><?php echo esc_html($label); ?></span><strong><?php echo esc_html(number_format_i18n($key==='total'?count($rows):$filtered_counts[$key])); ?></strong></div>
                <?php endforeach; ?>
            </div>
            <section class="freedomofassembly-admin-card" data-default-open="true">
                <h2>Filter and export</h2>
                <form method="get" class="freedomofassembly-filter-bar">
                    <input type="hidden" name="page" value="freedomofassembly-reports"><input type="hidden" name="event_id" value="<?php echo esc_attr( $event_id ); ?>">
                    <select name="status" aria-label="RSVP status"><option value="all" <?php selected( $status, 'all' ); ?>>All RSVP statuses</option><option value="attending" <?php selected( $status, 'attending' ); ?>>Attending</option><option value="not_attending" <?php selected( $status, 'not_attending' ); ?>>Not attending</option><option value="no_response" <?php selected( $status, 'no_response' ); ?>>No response</option></select>
                    <select name="invite_status" aria-label="Invitation status"><option value="all" <?php selected( $invite_status, 'all' ); ?>>All invitation statuses</option><option value="unsent" <?php selected( $invite_status, 'unsent' ); ?>>Not sent</option><option value="queued" <?php selected( $invite_status, 'queued' ); ?>>Queued for WordPress</option><option value="sent_wordpress" <?php selected( $invite_status, 'sent_wordpress' ); ?>>Sent via WordPress</option><option value="sent_outlook" <?php selected( $invite_status, 'sent_outlook' ); ?>>Sent via Outlook</option><option value="failed" <?php selected( $invite_status, 'failed' ); ?>>Send failed</option></select>
                    <input aria-label="Invited by" name="host" value="<?php echo esc_attr( $host ); ?>" placeholder="Invited by">
                    <input aria-label="Search guests" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="Search name, email or organization">
                    <button class="button">Show report</button>
                    <a class="button" href="<?php echo esc_url( $this->admin_url_for( 'freedomofassembly-reports', array( 'event_id' => $event_id ) ) ); ?>">Reset</a>

                </form>
                <p><strong><?php echo esc_html( count( $rows ) ); ?></strong> record<?php echo 1 === count( $rows ) ? '' : 's'; ?> shown. The download contains the same filtered records and columns displayed below, plus internal notes.</p>
                <div class="freedomofassembly-table-wrap">
                    <table class="widefat striped freedomofassembly-report-table"><thead><tr><th>Name</th><th>Email</th><th>Organization</th><th>Invited by</th><th>RSVP status</th><th>Invitation status</th><th>Response date</th><th>Flags</th></tr></thead><tbody>
                    <?php if ( ! $rows ) : ?><tr><td colspan="8">No records match the selected report filters.</td></tr><?php endif; ?>
                    <?php foreach ( $rows as $row ) :
                        $hosts = json_decode( (string) $row->invited_by, true );
                        if ( ! is_array( $hosts ) ) { $hosts = array(); }
                        $first = $row->updated_first_name ?: $row->first_name;
                        $last = $row->updated_last_name ?: $row->last_name;
                        $organization = $row->updated_organization ?: $row->organization;
                        $flags = array();
                        if ( $row->data_change_flag ) { $flags[] = 'Data change'; }
                        if ( $row->multiple_host_flag ) { $flags[] = 'Multiple hosts'; }
                        if ( $row->conflict_flag ) { $flags[] = 'Conflict'; }
                        ?>
                        <tr>
                            <td><?php echo esc_html( trim( $first . ' ' . $last ) ); ?></td>
                            <td><?php echo esc_html( $row->email ); ?></td>
                            <td><?php echo esc_html( $organization ); ?></td>
                            <td><?php echo esc_html( implode( ', ', $hosts ) ); ?></td>
                            <td><span class="freedomofassembly-status freedomofassembly-status-<?php echo esc_attr( $row->rsvp_status ); ?>"><?php echo esc_html( str_replace( '_', ' ', $row->rsvp_status ) ); ?></span></td>
                            <td><?php echo esc_html( $this->invitation_delivery_label( $row ) ); ?></td>
                            <td><?php echo $row->response_at ? esc_html( mysql2date( 'j M Y, g:i a', $row->response_at ) ) : '—'; ?></td>
                            <td><?php echo $flags ? esc_html( implode( ', ', $flags ) ) : '—'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody></table>
                </div>
            </section>
        </div>
        <?php
    }

    public function handle_save_event() {
        $this->require_admin();
        check_admin_referer( 'freedomofassembly_save_event' );
        $event_id = absint( isset( $_POST['event_id'] ) && is_string( $_POST['event_id'] ) ? wp_unslash( $_POST['event_id'] ) : '0' );
        $event = $this->get_event( $event_id );
        if ( ! $event || !$this->user_can_access_event(wp_get_current_user(),$event_id) ) {
            wp_die( 'Event not found.' );
        }
        if (trim(sanitize_text_field(wp_unslash($_POST['title']??'')))==='' || sanitize_title(wp_unslash($_POST['slug']??''))==='') {
            wp_die('Enter an event name and valid URL slug. Use Back to recover your edits.', 'Missing event details', array('back_link'=>true));
        }
        // A location is optional (including for virtual and not-yet-finalized events).
        $registration_open  = $this->sanitize_event_datetime( isset($_POST['registration_open']) && is_string($_POST['registration_open']) ? sanitize_text_field(wp_unslash($_POST['registration_open'])) : '' );
        $registration_close = $this->sanitize_event_datetime( isset($_POST['registration_close']) && is_string($_POST['registration_close']) ? sanitize_text_field(wp_unslash($_POST['registration_close'])) : '' );
        if ( $registration_open && $registration_close && strtotime( $registration_close ) <= strtotime( $registration_open ) ) {
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-event', array( 'event_id' => $event_id, 'freedomofassembly_message' => 'Registration closing time must be later than the opening time.', 'freedomofassembly_error' => 1 ) ) );
            exit;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- The dedicated field sanitizer unslashes and sanitizes each allowed field.
        $registration_fields = $this->sanitize_registration_fields_request( $_POST['fields'] ?? array() );
        $registration_fields = $this->apply_registration_field_compliance( $event, $registration_fields );
        if ( is_wp_error( $registration_fields ) ) { wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-event', array( 'event_id'=>$event_id, 'freedomofassembly_message'=>$registration_fields->get_error_message(), 'freedomofassembly_error'=>1 ) ) . '#freedomofassembly-additional-registration-fields' ); exit; }
        $image_ids = isset( $_POST['hero_image_ids'] ) ? array_filter( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_POST['hero_image_ids'] ) ) ) ) ) : array();
        if ( count( $image_ids ) > 12 ) {
            $image_ids = array_slice( $image_ids, 0, 12 );
        }
        $data = array(
            'title'                 => sanitize_text_field( wp_unslash( $_POST['title'] ) ),
            'slug'                  => $this->unique_event_slug( isset($_POST['slug']) && is_string($_POST['slug']) ? sanitize_text_field(wp_unslash($_POST['slug'])) : '', $event_id ),
            'event_date'            => sanitize_text_field( isset( $_POST['event_date'] ) && is_string( $_POST['event_date'] ) ? wp_unslash( $_POST['event_date'] ) : '' ),
            'start_time'            => sanitize_text_field( isset( $_POST['start_time'] ) && is_string( $_POST['start_time'] ) ? wp_unslash( $_POST['start_time'] ) : '' ) . ':00',
            'end_time'              => sanitize_text_field( isset( $_POST['end_time'] ) && is_string( $_POST['end_time'] ) ? wp_unslash( $_POST['end_time'] ) : '' ) . ':00',
            'timezone'              => sanitize_text_field( isset( $_POST['timezone'] ) && is_string( $_POST['timezone'] ) ? wp_unslash( $_POST['timezone'] ) : '' ),
            'date_display_mode'     => in_array( (isset($_POST['date_display_mode']) && is_string($_POST['date_display_mode']) ? sanitize_key(wp_unslash($_POST['date_display_mode'])) : ''), array( 'exact', 'custom', 'hide' ), true ) ? sanitize_key( $_POST['date_display_mode'] ) : 'exact',
            'custom_date_text'      => sanitize_text_field( wp_unslash( $_POST['custom_date_text'] ?? '' ) ),
            'time_display_mode'     => in_array( (isset($_POST['time_display_mode']) && is_string($_POST['time_display_mode']) ? sanitize_key(wp_unslash($_POST['time_display_mode'])) : ''), array( 'exact', 'custom', 'hide' ), true ) ? sanitize_key( $_POST['time_display_mode'] ) : 'exact',
            'custom_time_text'      => sanitize_text_field( wp_unslash( $_POST['custom_time_text'] ?? '' ) ),
            'venue'                 => sanitize_text_field( isset( $_POST['venue'] ) && is_string( $_POST['venue'] ) ? wp_unslash( $_POST['venue'] ) : '' ),
            'address'               => sanitize_textarea_field( isset( $_POST['address'] ) && is_string( $_POST['address'] ) ? wp_unslash( $_POST['address'] ) : '' ),
            'maps_url'              => esc_url_raw( isset( $_POST['maps_url'] ) && is_string( $_POST['maps_url'] ) ? wp_unslash( $_POST['maps_url'] ) : '' ),
            'maps_embed_url'        => esc_url_raw( isset( $_POST['maps_embed_url'] ) && is_string( $_POST['maps_embed_url'] ) ? wp_unslash( $_POST['maps_embed_url'] ) : '' ),
            'description'           => wp_kses_post( isset( $_POST['description'] ) && is_string( $_POST['description'] ) ? wp_unslash( $_POST['description'] ) : '' ),
            'capacity'              => max( 1, min(1000000,absint( isset( $_POST['capacity'] ) && is_string( $_POST['capacity'] ) ? wp_unslash( $_POST['capacity'] ) : '0' )) ),
            'guest_referral_mode'   => in_array( (isset($_POST['guest_referral_mode']) && is_string($_POST['guest_referral_mode']) ? sanitize_key(wp_unslash($_POST['guest_referral_mode'])) : ''), array( 'neither', 'nominate', 'invite' ), true ) ? sanitize_key( $_POST['guest_referral_mode'] ) : 'neither',
            'referral_reason_enabled'=> ! empty( $_POST['referral_reason_enabled'] ) ? 1 : 0,
            'referral_reason_required'=> ! empty( $_POST['referral_reason_required'] ) ? 1 : 0,
            'referral_reason_question'=> sanitize_text_field( wp_unslash( $_POST['referral_reason_question'] ?? '' ) ),
            'registration_open'     => $registration_open,
            'registration_close'    => $registration_close,
            'registration_not_open_message' => sanitize_textarea_field( wp_unslash( $_POST['registration_not_open_message'] ?? '' ) ),
            'registration_closed_message'   => sanitize_textarea_field( wp_unslash( $_POST['registration_closed_message'] ?? '' ) ),
            'registration_access'   => in_array( (isset($_POST['registration_access']) && is_string($_POST['registration_access']) ? sanitize_key(wp_unslash($_POST['registration_access'])) : ''), array( 'invitation_only', 'public' ), true ) ? sanitize_key( $_POST['registration_access'] ) : 'invitation_only',
            'response_mode'         => in_array( (isset($_POST['response_mode']) && is_string($_POST['response_mode']) ? sanitize_key(wp_unslash($_POST['response_mode'])) : ''), array( 'rsvp', 'interest', 'connect', 'custom' ), true ) ? sanitize_key( $_POST['response_mode'] ) : 'rsvp',
            'response_prompt'       => sanitize_text_field( wp_unslash( $_POST['response_prompt'] ?? '' ) ),
            'positive_response_label' => sanitize_text_field( wp_unslash( $_POST['positive_response_label'] ?? '' ) ),
            'negative_response_label' => sanitize_text_field( wp_unslash( $_POST['negative_response_label'] ?? '' ) ),
            'response_submit_label' => sanitize_text_field( wp_unslash( $_POST['response_submit_label'] ?? '' ) ),
            'privacy_acknowledgment_enabled' => ! empty( $_POST['privacy_acknowledgment_enabled'] ) ? 1 : 0,
            'privacy_acknowledgment_text' => sanitize_textarea_field( wp_unslash( $_POST['privacy_acknowledgment_text'] ?? '' ) ),
            'hero_action_label'     => sanitize_text_field( wp_unslash( $_POST['hero_action_label'] ?? '' ) ),
            'show_calendar_links'   => ! empty( $_POST['show_calendar_links'] ) ? 1 : 0,
            'notification_to'       => sanitize_email( wp_unslash( $_POST['notification_to'] ?? '' ) ),
            'notification_cc'       => sanitize_text_field( wp_unslash( $_POST['notification_cc'] ?? '' ) ),
            'notification_bcc'      => sanitize_text_field( wp_unslash( $_POST['notification_bcc'] ?? '' ) ),
            'gatherflow_logo_id'           => isset( $_POST['freedomofassembly_logo_id'] ) ? absint( $_POST['freedomofassembly_logo_id'] ) : 0,
            'lr_logo_id'            => isset( $_POST['lr_logo_id'] ) ? absint( $_POST['lr_logo_id'] ) : 0,
            'hero_image_ids'        => wp_json_encode( $image_ids ),
            'hero_background_mode'   => in_array( (isset($_POST['hero_background_mode']) && is_string($_POST['hero_background_mode']) ? sanitize_key(wp_unslash($_POST['hero_background_mode'])) : ''), array( 'slideshow', 'static', 'solid' ), true ) ? sanitize_key( $_POST['hero_background_mode'] ) : 'slideshow',
            'hero_static_image_id'   => absint( $_POST['hero_static_image_id'] ?? 0 ),
            'hero_solid_color'       => sanitize_hex_color( wp_unslash( $_POST['hero_solid_color'] ?? '' ) ) ?: '#061c2b',
            'details_background_mode'=> in_array( (isset($_POST['details_background_mode']) && is_string($_POST['details_background_mode']) ? sanitize_key(wp_unslash($_POST['details_background_mode'])) : ''), array( 'color', 'image', 'none' ), true ) ? sanitize_key( $_POST['details_background_mode'] ) : 'color',
            'details_background_image_id' => absint( $_POST['details_background_image_id'] ?? 0 ),
            'details_overlay_color'  => sanitize_hex_color( wp_unslash( $_POST['details_overlay_color'] ?? '' ) ) ?: '#061c2b',
            'details_overlay_opacity'=> min( 1, max( 0, (float) ( isset($_POST['details_overlay_opacity']) && is_string($_POST['details_overlay_opacity']) && is_numeric($_POST['details_overlay_opacity']) ? sanitize_text_field(wp_unslash($_POST['details_overlay_opacity'])) : 0.15 ) ) ),
            'rsvp_background_mode'   => in_array( (isset($_POST['rsvp_background_mode']) && is_string($_POST['rsvp_background_mode']) ? sanitize_key(wp_unslash($_POST['rsvp_background_mode'])) : ''), array( 'color', 'image', 'none' ), true ) ? sanitize_key( $_POST['rsvp_background_mode'] ) : 'color',
            'rsvp_background_image_id' => absint( $_POST['rsvp_background_image_id'] ?? 0 ),
            'rsvp_overlay_color'     => sanitize_hex_color( wp_unslash( $_POST['rsvp_overlay_color'] ?? '' ) ) ?: '#061c2b',
            'rsvp_overlay_opacity'   => min( 1, max( 0, (float) ( isset($_POST['rsvp_overlay_opacity']) && is_string($_POST['rsvp_overlay_opacity']) && is_numeric($_POST['rsvp_overlay_opacity']) ? sanitize_text_field(wp_unslash($_POST['rsvp_overlay_opacity'])) : 0.55 ) ) ),
            'overlay_color'         => sanitize_hex_color( isset( $_POST['overlay_color'] ) && is_string( $_POST['overlay_color'] ) ? wp_unslash( $_POST['overlay_color'] ) : '' ) ?: '#061c2b',
            'overlay_opacity'       => min( 1, max( 0, (float) ( isset($_POST['overlay_opacity']) && is_string($_POST['overlay_opacity']) && is_numeric($_POST['overlay_opacity']) ? sanitize_text_field(wp_unslash($_POST['overlay_opacity'])) : 0.0 ) ) ),
            'hero_text_color'       => sanitize_hex_color( isset( $_POST['hero_text_color'] ) && is_string( $_POST['hero_text_color'] ) ? wp_unslash( $_POST['hero_text_color'] ) : '' ) ?: '#ffffff',
            'heading_color'         => sanitize_hex_color( isset( $_POST['heading_color'] ) && is_string( $_POST['heading_color'] ) ? wp_unslash( $_POST['heading_color'] ) : '' ) ?: '#061c2b',
            'body_text_color'       => sanitize_hex_color( isset( $_POST['body_text_color'] ) && is_string( $_POST['body_text_color'] ) ? wp_unslash( $_POST['body_text_color'] ) : '' ) ?: '#263746',
            'accent_color'          => sanitize_hex_color( isset( $_POST['accent_color'] ) && is_string( $_POST['accent_color'] ) ? wp_unslash( $_POST['accent_color'] ) : '' ) ?: '#00aacc',
            'details_background_color' => sanitize_hex_color( isset( $_POST['details_background_color'] ) && is_string( $_POST['details_background_color'] ) ? wp_unslash( $_POST['details_background_color'] ) : '' ) ?: '#f6f2eb',
            'card_background_color' => sanitize_hex_color( isset( $_POST['card_background_color'] ) && is_string( $_POST['card_background_color'] ) ? wp_unslash( $_POST['card_background_color'] ) : '' ) ?: '#ffffff',
            'rsvp_background_color' => sanitize_hex_color( isset( $_POST['rsvp_background_color'] ) && is_string( $_POST['rsvp_background_color'] ) ? wp_unslash( $_POST['rsvp_background_color'] ) : '' ) ?: '#061c2b',
            'rsvp_text_color'       => sanitize_hex_color( isset( $_POST['rsvp_text_color'] ) && is_string( $_POST['rsvp_text_color'] ) ? wp_unslash( $_POST['rsvp_text_color'] ) : '' ) ?: '#ffffff',
            'footer_background_color' => sanitize_hex_color( isset( $_POST['footer_background_color'] ) && is_string( $_POST['footer_background_color'] ) ? wp_unslash( $_POST['footer_background_color'] ) : '' ) ?: '#eef1f3',
            'footer_text_color'     => sanitize_hex_color( isset( $_POST['footer_text_color'] ) && is_string( $_POST['footer_text_color'] ) ? wp_unslash( $_POST['footer_text_color'] ) : '' ) ?: '#5e6c76',
            'slide_interval'        => max( 3000, absint( isset( $_POST['slide_interval'] ) && is_string( $_POST['slide_interval'] ) ? wp_unslash( $_POST['slide_interval'] ) : '0' ) ),
            'transition_duration'   => max( 400, absint( isset( $_POST['transition_duration'] ) && is_string( $_POST['transition_duration'] ) ? wp_unslash( $_POST['transition_duration'] ) : '0' ) ),
            'hero_eyebrow'          => sanitize_text_field( isset( $_POST['hero_eyebrow'] ) && is_string( $_POST['hero_eyebrow'] ) ? wp_unslash( $_POST['hero_eyebrow'] ) : '' ),
            'hero_heading'          => sanitize_text_field( isset( $_POST['hero_heading'] ) && is_string( $_POST['hero_heading'] ) ? wp_unslash( $_POST['hero_heading'] ) : '' ),
            'hero_subheading'       => sanitize_textarea_field( isset( $_POST['hero_subheading'] ) && is_string( $_POST['hero_subheading'] ) ? wp_unslash( $_POST['hero_subheading'] ) : '' ),
            'hero_eyebrow_color'    => sanitize_hex_color( wp_unslash( $_POST['hero_eyebrow_color'] ?? '' ) ) ?: '#ffffff',
            'hero_eyebrow_font_size'=> max( 8, min( 30, absint( $_POST['hero_eyebrow_font_size'] ?? 12 ) ) ),
            'hero_eyebrow_font_weight'=> in_array( absint( $_POST['hero_eyebrow_font_weight'] ?? 700 ), array( 400, 600, 700 ), true ) ? absint( $_POST['hero_eyebrow_font_weight'] ) : 700,
            'hero_title_color'      => sanitize_hex_color( wp_unslash( $_POST['hero_title_color'] ?? '' ) ) ?: '#ffffff',
            'hero_title_font_size'  => max( 36, min( 120, absint( $_POST['hero_title_font_size'] ?? 94 ) ) ),
            'hero_title_mobile_size'=> max( 28, min( 72, absint( $_POST['hero_title_mobile_size'] ?? 52 ) ) ),
            'hero_title_font_weight'=> in_array( absint( $_POST['hero_title_font_weight'] ?? 400 ), array( 400, 600, 700 ), true ) ? absint( $_POST['hero_title_font_weight'] ) : 400,
            'details_eyebrow'       => sanitize_text_field( wp_unslash( $_POST['details_eyebrow'] ?? '' ) ),
            'details_heading'       => sanitize_text_field( wp_unslash( $_POST['details_heading'] ?? '' ) ),
            'rsvp_kicker'           => sanitize_text_field( wp_unslash( $_POST['rsvp_kicker'] ?? '' ) ),
            'rsvp_heading'          => sanitize_text_field( wp_unslash( $_POST['rsvp_heading'] ?? '' ) ),
            'rsvp_intro'            => sanitize_textarea_field( wp_unslash( $_POST['rsvp_intro'] ?? '' ) ),
            'rsvp_kicker_color'     => sanitize_hex_color( wp_unslash( $_POST['rsvp_kicker_color'] ?? '' ) ) ?: '#ffffff',
            'rsvp_kicker_font_size' => max( 8, min( 30, absint( $_POST['rsvp_kicker_font_size'] ?? 12 ) ) ),
            'rsvp_kicker_font_weight'=> in_array( absint( $_POST['rsvp_kicker_font_weight'] ?? 700 ), array( 400, 600, 700 ), true ) ? absint( $_POST['rsvp_kicker_font_weight'] ) : 700,
            'rsvp_heading_color'    => sanitize_hex_color( wp_unslash( $_POST['rsvp_heading_color'] ?? '' ) ) ?: '#ffffff',
            'rsvp_heading_font_size'=> max( 28, min( 80, absint( $_POST['rsvp_heading_font_size'] ?? 60 ) ) ),
            'rsvp_intro_color'      => sanitize_hex_color( wp_unslash( $_POST['rsvp_intro_color'] ?? '' ) ) ?: '#ffffff',
            'rsvp_intro_font_size'  => max( 12, min( 30, absint( $_POST['rsvp_intro_font_size'] ?? 18 ) ) ),
            'page_heading_font'     => array_key_exists( (isset($_POST['page_heading_font']) && is_string($_POST['page_heading_font']) ? sanitize_key(wp_unslash($_POST['page_heading_font'])) : ''), $this->font_presets() ) ? sanitize_key( $_POST['page_heading_font'] ) : 'serif',
            'page_body_font'        => array_key_exists( (isset($_POST['page_body_font']) && is_string($_POST['page_body_font']) ? sanitize_key(wp_unslash($_POST['page_body_font'])) : ''), $this->font_presets() ) ? sanitize_key( $_POST['page_body_font'] ) : 'sans',
            'post_rsvp_content'     => wp_kses_post( wp_unslash( $_POST['post_rsvp_content'] ?? '' ) ),
            'unrecognized_message'  => sanitize_textarea_field( isset( $_POST['unrecognized_message'] ) && is_string( $_POST['unrecognized_message'] ) ? wp_unslash( $_POST['unrecognized_message'] ) : '' ),
            'confirmation_message'  => sanitize_textarea_field( isset( $_POST['confirmation_message'] ) && is_string( $_POST['confirmation_message'] ) ? wp_unslash( $_POST['confirmation_message'] ) : '' ),
            'decline_message'       => sanitize_textarea_field( isset( $_POST['decline_message'] ) && is_string( $_POST['decline_message'] ) ? wp_unslash( $_POST['decline_message'] ) : '' ),
            'additional_fields_enabled' => ! empty( $_POST['additional_fields_enabled'] ) ? 1 : 0,
            'registration_fields'   => wp_json_encode( $registration_fields ),
            'updated_at'            => current_time( 'mysql' ),
        );
        global $wpdb;
        $lock=$this->foa_event_lock($event_id);
        if(!$lock) wp_die('Registration is busy. Please retry saving the event.');
        $policy=$this->admission($event_id);
        $edit_policy=isset($_POST['policy_version']);
        if($edit_policy && hash('sha256',wp_json_encode($policy))!==$_POST['policy_version']){
            $this->foa_event_unlock($lock);wp_die('Admission settings changed in another window. Refresh the event before saving.');
        }
        if($edit_policy)$policy=array_replace($policy,$this->read_policy());
        if($policy['mode']==='ticket'&&$data['response_mode']!=='rsvp'){
            $this->foa_event_unlock($lock);wp_die('Choose Attendance RSVP for tickets or change Admission to registration without tickets. Use Back to return.');
        }
        // An explicit choice wins; no database migration or forced rewrite of custom headlines.
        $heading_mode=(isset($_POST['foa_heading_display']) && is_string($_POST['foa_heading_display']) ? sanitize_key(wp_unslash($_POST['foa_heading_display'])) : '');
        if($heading_mode==='dynamic') $data['hero_heading']='{event_name}';
        elseif($heading_mode!=='custom' && $data['title']!==$event->title && $data['hero_heading']===$event->title && $event->hero_heading===$event->title) $data['hero_heading']='{event_name}';
        $previous_full=$this->foa_open_rsvp($event) && $this->event_capacity_reached($event);
        if($this->safety_policy($event_id)['ack'] && empty($data['privacy_acknowledgment_enabled'])){
            $this->foa_event_unlock($lock);wp_die('Turn off required acknowledgment in Privacy & system health before hiding the notice.');
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
        $saved=$wpdb->update( $this->events_table, $data, array( 'id' => $event_id ) );
        if(false!==$saved)$this->audit48('Event settings saved',$event_id);
        if(false!==$saved&&$edit_policy)$this->wl_settings($event_id);
        if(false!==$saved&&$edit_policy)update_option('foa_admission_'.$event_id,$policy,false);
        $this->foa_event_unlock($lock);
        if(false === $saved) wp_die('Event settings could not be saved. Use Back to recover your edits.');
        update_option('foa_capacity_threshold_'.(int)$event_id,max(1,min(99,absint($_POST['foa_capacity_threshold']??90))),false);
        if(isset($_POST['foa_capacity_preferences_present'])) {
            $prefs=array(); foreach(array('approach','full','reopen') as $type) $prefs[$type]=!empty($_POST['foa_capacity_notice'][$type])?1:0;
            update_option('foa_capacity_preferences_'.(int)$event_id,$prefs,false);
        }
        $coordinator_user_ids = isset( $_POST['event_coordinator_user_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['event_coordinator_user_ids'] ) ) : array();
        $this->set_event_coordinators( $event_id, $coordinator_user_ids );
        $page_id = $this->create_or_update_event_page( $event_id, false );
        $this->foa_capacity_alert($this->get_event($event_id),$previous_full);
        if ($event->page_id && !$page_id) {
            wp_safe_redirect($this->admin_url_for('freedomofassembly-event',array('event_id'=>$event_id,'freedomofassembly_error'=>1,'freedomofassembly_message'=>'Event settings saved, but the linked WordPress page could not be updated. Check its status and retry.'))); exit;
        }
        $actual=$this->get_event($event_id);
        $message='Event settings saved.';
        if($actual && $actual->slug !== $data['slug']) $message.=' WordPress assigned the available URL slug: '.$actual->slug.'.';
        wp_safe_redirect($this->foa_continue_destination($event_id,'freedomofassembly-event',array('freedomofassembly_message'=>$message)));
        exit;
    }

    public function handle_create_preset() {
        $this->require_admin(); check_admin_referer( 'freedomofassembly_create_preset' );
        $name = sanitize_text_field( wp_unslash( $_POST['preset_name'] ?? '' ) );
        $description = sanitize_textarea_field( wp_unslash( $_POST['preset_description'] ?? '' ) );
        $event = $this->get_event( absint( $_POST['event_id'] ?? 0 ) );
        if ( '' === $name || ! $event ) { wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-presets', array( 'freedomofassembly_message'=>'Enter a name and choose a source event.', 'freedomofassembly_error'=>1 ) ) ); exit; }
        $id = $this->unique_preset_id( $name ); $presets = $this->custom_presets(); $now = current_time( 'mysql' );
        $presets[$id] = array( 'id'=>$id, 'name'=>$name, 'description'=>$description, 'type'=>'custom', 'status'=>'active', 'settings'=>$this->preset_settings_from_event($event), 'created_at'=>$now, 'updated_at'=>$now );
        $this->save_custom_presets($presets);
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-presets', array( 'freedomofassembly_message'=>'Preset created.' ) ) ); exit;
    }

    public function handle_duplicate_preset() {
        $this->require_admin(); $id=(isset($_POST['preset_id']) && is_string($_POST['preset_id']) ? sanitize_key(wp_unslash($_POST['preset_id'])) : ''); check_admin_referer('freedomofassembly_duplicate_preset_'.$id);
        $source=$this->get_preset($id); if(!$source){wp_die('Preset not found.');}
        $name=sanitize_text_field(wp_unslash($_POST['preset_name']??($source['name'].' Copy'))); $new_id=$this->unique_preset_id($name); $presets=$this->custom_presets(); $now=current_time('mysql');
        $presets[$new_id]=array('id'=>$new_id,'name'=>$name,'description'=>$source['description']??'','type'=>'custom','status'=>'active','settings'=>$source['settings'],'created_at'=>$now,'updated_at'=>$now);
        $this->save_custom_presets($presets); wp_safe_redirect($this->admin_url_for('freedomofassembly-presets',array('freedomofassembly_message'=>'Preset duplicated.'))); exit;
    }

    public function handle_update_preset() {
        $this->require_admin(); $id=(isset($_POST['preset_id']) && is_string($_POST['preset_id']) ? sanitize_key(wp_unslash($_POST['preset_id'])) : ''); check_admin_referer('freedomofassembly_update_preset_'.$id); $presets=$this->custom_presets();
        if(!isset($presets[$id])){wp_die('Custom preset not found.');}
        $presets[$id]['name']=sanitize_text_field(wp_unslash($_POST['preset_name']??$presets[$id]['name']));
        $presets[$id]['description']=sanitize_textarea_field(wp_unslash($_POST['preset_description']??($presets[$id]['description']??'')));
        $event_id=absint($_POST['event_id']??0); if($event_id){$event=$this->get_event($event_id); if($event){$presets[$id]['settings']=$this->preset_settings_from_event($event);}}
        $presets[$id]['updated_at']=current_time('mysql'); $this->save_custom_presets($presets);
        wp_safe_redirect($this->admin_url_for('freedomofassembly-presets',array('freedomofassembly_message'=>'Preset updated.'))); exit;
    }

    public function handle_save_preset_settings() {
        $this->require_admin();
        $id = (isset($_POST['preset_id']) && is_string($_POST['preset_id']) ? sanitize_key(wp_unslash($_POST['preset_id'])) : '');
        check_admin_referer( 'freedomofassembly_save_preset_settings_' . $id );
        $presets = $this->custom_presets();
        if ( ! isset( $presets[ $id ] ) ) { wp_die( 'Custom preset not found.' ); }

        $presets[ $id ]['name'] = sanitize_text_field( wp_unslash( $_POST['preset_name'] ?? $presets[ $id ]['name'] ) );
        $presets[ $id ]['description'] = sanitize_textarea_field( wp_unslash( $_POST['preset_description'] ?? ( $presets[ $id ]['description'] ?? '' ) ) );
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only allowlisted preset settings are individually sanitized before storage.
        $incoming = isset( $_POST['preset_settings'] ) && is_array( $_POST['preset_settings'] ) ? wp_unslash( $_POST['preset_settings'] ) : array();
        $settings = isset( $presets[ $id ]['settings'] ) && is_array( $presets[ $id ]['settings'] ) ? $presets[ $id ]['settings'] : array();

        $plain_text = array( 'registration_access','response_mode','date_display_mode','custom_date_text','time_display_mode','custom_time_text','venue','address','hero_eyebrow','hero_heading','details_eyebrow','details_heading','rsvp_kicker','rsvp_heading','response_prompt','positive_response_label','negative_response_label','response_submit_label','hero_action_label','hero_background_mode','details_background_mode','rsvp_background_mode','page_heading_font','page_body_font','invitation_subject','invitation_heading','invitation_greeting_mode','invitation_greeting','invitation_button_text','confirmation_subject','confirmation_heading','confirmation_greeting_mode','confirmation_greeting','confirmation_button_text','reminder_subject','reminder_heading','reminder_button_text','reply_to_email','reply_to_name','notification_to','notification_cc','notification_bcc' );
        $textarea = array( 'hero_subheading','description','rsvp_intro','privacy_acknowledgment_text','confirmation_message','decline_message','registration_not_open_message','registration_closed_message','invitation_body','confirmation_body','confirmation_instructions','reminder_body','email_signoff' );
        $colors = array( 'overlay_color','hero_text_color','heading_color','body_text_color','accent_color','details_background_color','rsvp_background_color','rsvp_text_color' );
        foreach ( $plain_text as $key ) { if ( isset( $incoming[ $key ] ) && is_string( $incoming[ $key ] ) ) { $settings[ $key ] = sanitize_text_field( $incoming[ $key ] ); } }
        foreach ( $textarea as $key ) { if ( isset( $incoming[ $key ] ) && is_string( $incoming[ $key ] ) ) { $settings[ $key ] = wp_kses_post( $incoming[ $key ] ); } }
        foreach ( $colors as $key ) { if ( isset( $incoming[ $key ] ) && is_string( $incoming[ $key ] ) ) { $settings[ $key ] = sanitize_hex_color( $incoming[ $key ] ) ?: ( $settings[ $key ] ?? '#ffffff' ); } }
        foreach ( array( 'show_calendar_links','additional_fields_enabled','privacy_acknowledgment_enabled' ) as $key ) { if ( isset( $incoming[ $key ] ) && is_string( $incoming[ $key ] ) ) { $settings[ $key ] = empty( $incoming[ $key ] ) ? 0 : 1; } }

        $presets[ $id ]['settings'] = $settings;
        $presets[ $id ]['updated_at'] = current_time( 'mysql' );
        $this->save_custom_presets( $presets );
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-presets', array( 'edit_preset'=>$id, 'freedomofassembly_message'=>'Preset settings saved. Future events created from this preset will use the updated defaults.' ) ) );
        exit;
    }

    public function handle_preset_status() {
        $this->require_admin(); $id=(isset($_POST['preset_id']) && is_string($_POST['preset_id']) ? sanitize_key(wp_unslash($_POST['preset_id'])) : ''); check_admin_referer('freedomofassembly_preset_status_'.$id); $presets=$this->custom_presets(); if(!isset($presets[$id])){wp_die('Custom preset not found.');}
        $presets[$id]['status']='restore'===(isset($_POST['preset_status_action']) && is_string($_POST['preset_status_action']) ? sanitize_key(wp_unslash($_POST['preset_status_action'])) : '')?'active':'archived'; $presets[$id]['updated_at']=current_time('mysql'); $this->save_custom_presets($presets);
        wp_safe_redirect($this->admin_url_for('freedomofassembly-presets',array('freedomofassembly_message'=>'Preset status updated.'))); exit;
    }

    public function handle_delete_preset() {
        $this->require_admin(); $id=(isset($_POST['preset_id']) && is_string($_POST['preset_id']) ? sanitize_key(wp_unslash($_POST['preset_id'])) : ''); check_admin_referer('freedomofassembly_delete_preset_'.$id); $presets=$this->custom_presets(); if(isset($presets[$id])){unset($presets[$id]);$this->save_custom_presets($presets);}
        wp_safe_redirect($this->admin_url_for('freedomofassembly-presets',array('freedomofassembly_message'=>'Preset deleted.'))); exit;
    }

    public function handle_add_event() {
        $this->require_admin();
        check_admin_referer( 'freedomofassembly_add_event' );

        $title      = sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) );
        $event_date = sanitize_text_field( wp_unslash( $_POST['event_date'] ?? '' ) );
        $start_time = sanitize_text_field( wp_unslash( $_POST['start_time'] ?? '17:00' ) );
        $end_time   = sanitize_text_field( wp_unslash( $_POST['end_time'] ?? '20:00' ) );
        $timezone   = sanitize_text_field( wp_unslash( $_POST['timezone'] ?? wp_timezone_string() ) );

        if ( '' === $title || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $event_date ) ) {
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly', array( 'freedomofassembly_message' => 'Enter an event title and valid event date.', 'freedomofassembly_error' => 1 ) ) );
            exit;
        }
        try {
            new DateTimeZone( $timezone );
        } catch ( Exception $e ) {
            $timezone = wp_timezone_string() ?: 'UTC';
        }

        global $wpdb;
        $data = $this->blank_event_data( $title, $event_date, $start_time, $end_time, $timezone );
        $preset_id = sanitize_key( wp_unslash( $_POST['preset_id'] ?? 'custom-event' ) );
        $data = $this->apply_preset_to_event_data( $data, $preset_id );
        $key=sanitize_key($_POST['new_place']??get_option('foa_default_place',''));
        $data=array_replace($data,$this->place_copy($key));
        $policy=$this->new_policy($data['response_mode']);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
        $inserted = $wpdb->insert( $this->events_table, $data );
        if ( false === $inserted ) {
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly', array( 'freedomofassembly_message' => 'The new event could not be created.', 'freedomofassembly_error' => 1 ) ) );
            exit;
        }

        $new_id = (int) $wpdb->insert_id;
        $this->audit48('Draft created',$new_id);
        update_option('foa_admission_'.$new_id,$policy,false);
        $visual = (isset($_POST['foa_visual']) && is_string($_POST['foa_visual']) ? sanitize_key(wp_unslash($_POST['foa_visual'])) : '');
        if('suggested'===$visual){$recommended=array('invitation-only-reception'=>'reception','public-rsvp'=>'corporate','connect-with-us'=>'corporate','indicate-interest'=>'minimal','custom-event'=>'minimal');$visual=$recommended[$preset_id]??'';}
        $visual_ok = !$visual || (current_user_can('upload_files') && $this->foa_set_visual($new_id,$visual,'complete'));
        update_option( self::OPTION_ACTIVE_EVENT, $new_id );
        $page_id = $this->create_or_update_event_page( $new_id, true );
        $message = $page_id ? 'New event created with a linked draft WordPress page.' : 'New event created, but its WordPress page could not be created.'; if (!$visual_ok) $message .= ' Visual template could not be applied; retry in Event settings.';
        if($data['response_mode']!=='rsvp'&&(isset($_POST['foa_mode']) && is_string($_POST['foa_mode']) && sanitize_key(wp_unslash($_POST['foa_mode']))==='ticket'))$message.=' Tickets were skipped for this response purpose.';
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-event', array( 'event_id' => $new_id, 'foa_step'=>'details', 'freedomofassembly_message' => $message, 'freedomofassembly_error' => ($page_id && $visual_ok) ? 0 : 1 ) ) );
        exit;
    }

    public function handle_duplicate_event() {
        $this->require_admin();
        check_admin_referer( 'freedomofassembly_duplicate_event' );

        $event_id = absint( $_POST['event_id'] ?? 0 );
        $source   = $this->get_event( $event_id );
        if ( ! $source ) {
            wp_die( 'Event not found.' );
        }

        $title      = sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) );
        $event_date = sanitize_text_field( wp_unslash( $_POST['event_date'] ?? '' ) );
        $start_time = sanitize_text_field( wp_unslash( $_POST['start_time'] ?? substr( $source->start_time, 0, 5 ) ) );
        $end_time   = sanitize_text_field( wp_unslash( $_POST['end_time'] ?? substr( $source->end_time, 0, 5 ) ) );
        $timezone   = sanitize_text_field( wp_unslash( $_POST['timezone'] ?? $source->timezone ) );

        if ( '' === $title || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $event_date ) ) {
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly', array( 'event_id' => $event_id, 'freedomofassembly_message' => 'Enter a title and valid date for the duplicated event.', 'freedomofassembly_error' => 1 ) ) );
            exit;
        }
        try {
            new DateTimeZone( $timezone );
        } catch ( Exception $e ) {
            $timezone = $source->timezone ?: 'UTC';
        }

        $data = $this->blank_event_data( $title, $event_date, $start_time, $end_time, $timezone );
        $source_data = (array) $source;

        $groups = array(
            'copy_details' => array(
                'venue', 'address', 'maps_url', 'maps_embed_url', 'description', 'capacity',
                'hero_eyebrow', 'hero_heading', 'hero_subheading', 'details_eyebrow', 'details_heading',
                'rsvp_kicker', 'rsvp_heading', 'rsvp_intro', 'post_rsvp_content', 'unrecognized_message',
                'confirmation_message', 'decline_message', 'registration_not_open_message',
                'registration_closed_message', 'registration_access', 'response_mode', 'response_prompt',
                'positive_response_label', 'negative_response_label', 'response_submit_label', 'privacy_acknowledgment_enabled', 'privacy_acknowledgment_text', 'hero_action_label',
                'show_calendar_links', 'notification_to', 'notification_cc', 'notification_bcc', 'date_display_mode',
                'custom_date_text', 'time_display_mode', 'custom_time_text',
            ),
            'copy_design' => array(
                'gatherflow_logo_id', 'lr_logo_id', 'hero_image_ids','hero_background_mode','hero_static_image_id', 'overlay_color', 'overlay_opacity',
                'hero_text_color', 'heading_color', 'body_text_color', 'accent_color',
                'details_background_color', 'card_background_color', 'rsvp_background_color',
                'rsvp_text_color', 'footer_background_color', 'footer_text_color', 'slide_interval',
                'transition_duration', 'hero_eyebrow_color', 'hero_eyebrow_font_size',
                'hero_eyebrow_font_weight', 'hero_title_color', 'hero_title_font_size',
                'hero_title_mobile_size', 'hero_title_font_weight', 'rsvp_kicker_color',
                'rsvp_kicker_font_size', 'rsvp_kicker_font_weight', 'rsvp_heading_color',
                'rsvp_heading_font_size', 'rsvp_intro_color', 'rsvp_intro_font_size',
                'page_heading_font', 'page_body_font',
            ),
            'copy_emails' => array(
                'invitation_subject', 'invitation_heading', 'invitation_greeting_mode', 'invitation_greeting', 'invitation_body', 'invitation_post_rsvp',
                'confirmation_subject', 'confirmation_heading', 'confirmation_greeting_mode', 'confirmation_greeting', 'confirmation_body',
                'confirmation_instructions', 'confirmation_post_rsvp', 'reminder_subject', 'reminder_heading', 'reminder_body', 'reminder_button_text', 'email_logo_id',
                'email_banner_id', 'invitation_banner_id', 'confirmation_banner_id', 'reminder_banner_id', 'email_outer_background_color', 'email_card_background_color',
                'email_header_background_color', 'email_header_text_color', 'email_heading_color',
                'email_body_text_color', 'email_button_background_color', 'email_button_hover_color',
                'email_button_text_color', 'email_divider_color', 'email_footer_background_color',
                'email_footer_text_color', 'email_heading_font', 'email_body_font', 'email_button_font',
                'email_logo_max_width', 'email_banner_alt_text', 'invitation_banner_alt_text', 'confirmation_banner_alt_text', 'reminder_banner_alt_text', 'invitation_button_text',
                'confirmation_button_text', 'email_signoff',
                'reply_to_email', 'reply_to_name', 'batch_size', 'batch_interval_minutes',
                'batch_daily_limit',
            ),
            'copy_fields' => array( 'additional_fields_enabled', 'registration_fields' ),
        );

        foreach ( $groups as $checkbox => $columns ) {
            if ( empty( $_POST[ $checkbox ] ) ) {
                continue;
            }
            foreach ( $columns as $column ) {
                if ( array_key_exists( $column, $source_data ) ) {
                    $data[ $column ] = $source_data[ $column ];
                }
            }
        }

        $data['title']             = $title;
        $data['slug']              = $this->unique_event_slug( sanitize_title( $title ) );
        $data['event_date']        = $event_date;
        $data['start_time']        = substr( $start_time, 0, 5 ) . ':00';
        $data['end_time']          = substr( $end_time, 0, 5 ) . ':00';
        $data['timezone']          = $timezone;
        $data['registration_open'] = null;
        $data['registration_close']= null;
        $data['page_id']           = 0;
        $data['status']            = 'draft';
        $data['duplicated_from']   = $event_id;
        $data['invitation_queue_status'] = 'idle';
        $data['invitation_queue_started_at'] = null;
        $data['created_at']        = current_time( 'mysql' );
        $data['updated_at']        = current_time( 'mysql' );

        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
        $wpdb->query( 'START TRANSACTION' );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
        $inserted = $wpdb->insert( $this->events_table, $data );
        if ( false === $inserted ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
            $wpdb->query( 'ROLLBACK' );
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly', array( 'event_id' => $event_id, 'freedomofassembly_message' => 'The duplicated event could not be created.', 'freedomofassembly_error' => 1 ) ) );
            exit;
        }

        $new_id = (int) $wpdb->insert_id;
        $copied_invitees = 0;
        if ( ! empty( $_POST['copy_invitees'] ) ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
            $invitees = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE event_id = %d AND active = 1 ORDER BY id ASC", $this->invitees_table, $event_id ) );
            foreach ( $invitees as $invitee ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
                $result = $wpdb->insert(
                    $this->invitees_table,
                    array(
                        'event_id'          => $new_id,
                        'first_name'        => $invitee->first_name,
                        'last_name'         => $invitee->last_name,
                        'organization'      => $invitee->organization,
                        'email'             => $invitee->email,
                        'email_normalized'  => $invitee->email_normalized,
                        'invited_by'        => $invitee->invited_by,
                        'rsvp_status'       => 'no_response',
                        'multiple_host_flag'=> (int) $invitee->multiple_host_flag,
                        'active'            => 1,
                        'created_at'        => current_time( 'mysql' ),
                        'updated_at'        => current_time( 'mysql' ),
                    )
                );
                if ( false === $result ) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
                    $wpdb->query( 'ROLLBACK' );
                    wp_safe_redirect( $this->admin_url_for( 'freedomofassembly', array( 'event_id' => $event_id, 'freedomofassembly_message' => 'The event was not duplicated because the invitee list could not be copied safely.', 'freedomofassembly_error' => 1 ) ) );
                    exit;
                }
                $copied_invitees++;
            }
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
        $wpdb->query( 'COMMIT' );

        $policy=!empty($_POST['copy_admission'])?$this->admission($event_id):$this->initial_policy();
        $policy['staff']=[];
        if($data['response_mode']!=='rsvp'&&$policy['mode']==='ticket')$policy['mode']='rsvp';
        update_option('foa_admission_'.$new_id,$policy,false);
        foreach(['copy_brand'=>'gatherflow_brand_snapshot_', 'copy_sponsors'=>'foa_sponsors_'] as $flag=>$prefix){
            if(!empty($_POST[$flag])&&($saved=get_option($prefix.$event_id)))update_option($prefix.$new_id,$saved,false);
        }
        update_option( self::OPTION_ACTIVE_EVENT, $new_id );
        $page_id = $this->create_or_update_event_page( $new_id, true );
        $message = 'Event duplicated. RSVP responses and send history were not copied.';
        if ( $copied_invitees ) {
            $message .= ' ' . $copied_invitees . ' invitee record(s) were copied as unsent with no response.';
        }
        if ( ! $page_id ) {
            $message .= ' The linked WordPress page could not be created.';
        }
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-event', array( 'event_id' => $new_id, 'freedomofassembly_message' => $message, 'freedomofassembly_error' => ($page_id) ? 0 : 1 ) ) );
        exit;
    }

    public function handle_event_status() {
        $this->require_admin();
        $event_id = absint( $_POST['event_id'] ?? 0 );
        check_admin_referer( 'freedomofassembly_event_status_' . $event_id );
        $event = $this->get_event( $event_id );
        if ( ! $event || !$this->user_can_access_event(wp_get_current_user(),$event_id) ) {
            wp_die( 'Event not found.' );
        }

        $action = sanitize_key( wp_unslash( $_POST['event_status_action'] ?? '' ) );
        if ( ! in_array( $action, array( 'publish', 'archive', 'restore' ), true ) ) {
            wp_die( 'Invalid event status action.' );
        }

        global $wpdb;
        $page_id = (int) $event->page_id;
        if ( 'publish' === $action ) {
            $placeholder_ids=array((int)$event->gatherflow_logo_id,(int)$event->email_logo_id);
            $sponsor_config=$this->foa_sponsors($event);
            foreach(($sponsor_config['rows']??array()) as $row){$placeholder_ids[]=absint($row['image']??0);$placeholder_ids[]=absint($row['reverse']??0);}
            $has_placeholder=false;
            foreach(array_filter($placeholder_ids) as $attachment){
                if(strpos((string)get_post_meta($attachment,'_foa_starter_asset',true),'-placeholder-')!==false){$has_placeholder=true;break;}
            }
            if($has_placeholder && empty($_POST['foa_ack_placeholder'])){
                $confirmation = '<p>One or more company or sponsor logos are demonstration placeholders. Replace them before publishing a real event.</p><form action="'.esc_url(admin_url('admin-post.php')).'" method="post">'.wp_nonce_field('freedomofassembly_event_status_'.$event_id,'_wpnonce',true,false).'<input type="hidden" name="event_id" value="'.(int)$event_id.'"><input type="hidden" name="action" value="freedomofassembly_event_status"><input type="hidden" name="event_status_action" value="publish"><input type="hidden" name="foa_ack_placeholder" value="1"><button type="submit">Publish demonstration event with placeholders</button></form>';
                wp_die(wp_kses($confirmation, array(
                    'p' => array(),
                    'form' => array('action' => true, 'method' => true),
                    'input' => array('type' => true, 'name' => true, 'value' => true, 'id' => true),
                    'button' => array('type' => true),
                )), 'Placeholder logos', array('back_link'=>true,'response'=>200));
            }
            $page_id = $this->create_or_update_event_page( $event_id, true );
            if ( ! $page_id ) {
                wp_safe_redirect( $this->admin_url_for( 'freedomofassembly', array( 'event_id' => $event_id, 'freedomofassembly_message' => 'The event could not be published because its WordPress page could not be created.', 'freedomofassembly_error' => 1 ) ) );
                exit;
            }
            $post_result = wp_update_post( array( 'ID' => $page_id, 'post_status' => 'publish' ), true );
            if ( is_wp_error( $post_result ) || !$post_result || !$this->foa_sync_page_slug($event_id,$page_id) ) {
                wp_safe_redirect( $this->admin_url_for( 'freedomofassembly', array( 'event_id' => $event_id, 'freedomofassembly_message' => 'WordPress could not publish the event page.', 'freedomofassembly_error' => 1 ) ) );
                exit;
            }
            $status  = 'published';
            $message = 'Event published. Its linked WordPress page is now public.';
        } elseif ( 'archive' === $action ) {
            if ( $page_id && get_post( $page_id ) ) {
                wp_update_post( array( 'ID' => $page_id, 'post_status' => 'draft' ) );
            }
            $this->clear_scheduled_queue_run( $event_id );
            $status  = 'archived';
            $message = 'Event archived. Its linked WordPress page was returned to draft and all event data was preserved.';
        } else {
            if ( $page_id && get_post( $page_id ) ) {
                wp_update_post( array( 'ID' => $page_id, 'post_status' => 'draft' ) );
            }
            $status  = 'draft';
            $message = 'Event restored as a draft. Publish it when it is ready to be public.';
        }

        $status_update = array( 'status' => $status, 'updated_at' => current_time( 'mysql' ) );
        if ( 'archive' === $action && 'running' === (string) $event->invitation_queue_status ) {
            $status_update['invitation_queue_status'] = 'paused';
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
        $status_saved=$wpdb->update( $this->events_table, $status_update, array( 'id' => $event_id ) );
        if(false!==$status_saved)$this->audit48('Status changed to '.$status,$event_id);
        if(false!==$status_saved && 'published'===$status) $this->foa_capacity_alert($this->get_event($event_id));
        update_option( self::OPTION_ACTIVE_EVENT, $event_id );
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly', array( 'event_id' => $event_id, 'freedomofassembly_message' => $message ) ) );
        exit;
    }

    public function handle_purge_event() {
        $this->require_admin();
        $event_id = absint( $_POST['event_id'] ?? 0 );
        check_admin_referer( 'freedomofassembly_purge_event_' . $event_id );
        $event = $this->get_event( $event_id );
        if ( ! $event || !$this->user_can_access_event(wp_get_current_user(),$event_id) ) {
            wp_die( 'Event not found.' );
        }
        $confirmation = trim( sanitize_text_field( wp_unslash( $_POST['confirmation'] ?? '' ) ) );
        if ( 0 !== strcasecmp( $confirmation, 'PURGE' ) && 0 !== strcasecmp( $confirmation, $event->title ) ) {
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly', array( 'event_id' => $event_id, 'freedomofassembly_confirm' => 'purge', 'confirm_event_id' => $event_id, 'freedomofassembly_message' => 'The confirmation text did not match. No attendee data was removed.', 'freedomofassembly_error' => 1 ) ) );
            exit;
        }

        global $wpdb;
        $prior_full=$this->foa_open_rsvp($event) && $this->event_capacity_reached($event);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
        $wpdb->query( 'START TRANSACTION' );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
        $reminders48=$wpdb->delete($this->reminders_table,['event_id'=>$event_id]);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
        $deleted_responses = $wpdb->delete( $this->responses_table, array( 'event_id' => $event_id ), array( '%d' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
        $deleted_referrals = $wpdb->delete( $this->referrals_table, array( 'event_id' => $event_id ), array( '%d' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
        $deleted_invitees  = $wpdb->delete( $this->invitees_table, array( 'event_id' => $event_id ), array( '%d' ) );
        if ( false === $reminders48 || false === $deleted_responses || false === $deleted_referrals || false === $deleted_invitees ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
            $wpdb->query( 'ROLLBACK' );
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly', array( 'event_id' => $event_id, 'freedomofassembly_message' => 'Attendee data could not be purged safely. No changes were committed.', 'freedomofassembly_error' => 1 ) ) );
            exit;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
        $wpdb->update(
            $this->events_table,
            array( 'invitation_queue_status' => 'idle', 'invitation_queue_started_at' => null, 'updated_at' => current_time( 'mysql' ) ),
            array( 'id' => $event_id )
        );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
        $wpdb->query( 'COMMIT' );
        delete_option('foa_ack_'.$event_id);$this->audit48('Roster purged',$event_id);
        $this->wl_clear($event_id,false);
        $this->clear_door_data($event_id,false);
        $this->foa_capacity_alert($event,$prior_full);
        $this->set_event_coordinators( $event_id, array() );
        $this->clear_scheduled_queue_run( $event_id );

        $message = sprintf( 'Attendee data purged: %d invitee record(s), %d response-history record(s) and %d referral/nomination record(s) removed. Event settings and the WordPress page were preserved.', (int) $deleted_invitees, (int) $deleted_responses, (int) $deleted_referrals );
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly', array( 'event_id' => $event_id, 'freedomofassembly_message' => $message ) ) );
        exit;
    }

    public function handle_delete_event() {
        $this->require_admin();
        $event_id = absint( $_POST['event_id'] ?? 0 );
        check_admin_referer( 'freedomofassembly_delete_event_' . $event_id );
        $event = $this->get_event( $event_id );
        if ( ! $event ) {
            wp_die( 'Event not found.' );
        }
        $confirmation = trim( sanitize_text_field( wp_unslash( $_POST['confirmation'] ?? '' ) ) );
        if ( 'published' === $event->status || !hash_equals('DELETE '.$event_id,$confirmation) ) {
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly', array( 'event_id' => $event_id, 'freedomofassembly_confirm' => 'delete', 'confirm_event_id' => $event_id, 'freedomofassembly_message' => 'Archive or unpublish first and type DELETE followed by the event number.', 'freedomofassembly_error' => 1 ) ) );
            exit;
        }

        global $wpdb;
        $page_id = (int) $event->page_id;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
        $wpdb->query( 'START TRANSACTION' );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
        $reminders48=$wpdb->delete($this->reminders_table,['event_id'=>$event_id]);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
        $responses_deleted = $wpdb->delete( $this->responses_table, array( 'event_id' => $event_id ), array( '%d' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
        $referrals_deleted = $wpdb->delete( $this->referrals_table, array( 'event_id' => $event_id ), array( '%d' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
        $invitees_deleted  = $wpdb->delete( $this->invitees_table, array( 'event_id' => $event_id ), array( '%d' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
        $event_deleted     = $wpdb->delete( $this->events_table, array( 'id' => $event_id ), array( '%d' ) );
        if ( false === $reminders48 || false === $responses_deleted || false === $referrals_deleted || false === $invitees_deleted || false === $event_deleted ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
            $wpdb->query( 'ROLLBACK' );
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly', array( 'event_id' => $event_id, 'freedomofassembly_message' => 'The event could not be deleted safely. No changes were committed.', 'freedomofassembly_error' => 1 ) ) );
            exit;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
        $wpdb->query( 'COMMIT' );
        foreach(['foa_ack_','foa_protect_','foa_aggregate_'] as $k)delete_option($k.$event_id);$this->audit48('Event deleted',$event_id);
        $this->wl_clear($event_id,true);
        $this->clear_door_data($event_id,true);
        $this->clear_scheduled_queue_run( $event_id );
        if ( $page_id && get_post( $page_id ) ) {
            wp_delete_post( $page_id, true );
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
        $next_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i ORDER BY event_date DESC, id DESC LIMIT 1", $this->events_table ) );
        update_option( self::OPTION_ACTIVE_EVENT, $next_id );
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly', array( 'event_id' => $next_id, 'freedomofassembly_message' => 'Event and all associated data were permanently deleted.' ) ) );
        exit;
    }

    /**
     * Move plugin-managed event pages away from Divi's Blank Page template so
     * the site's global footer can render. Only the specific blank template
     * previously assigned by Freedom of Assembly is changed; any deliberately selected
     * custom template is preserved.
     */
    private function migrate_event_pages_to_footer_template() {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned schema or default-data migration; requires current database state, not cached rows.
        $page_ids = $wpdb->get_col( $wpdb->prepare( "SELECT page_id FROM %i WHERE page_id IS NOT NULL AND page_id > 0", $this->events_table ) );
        foreach ( (array) $page_ids as $page_id ) {
            $page_id = absint( $page_id );
            if ( ! $page_id || 'page-template-blank.php' !== (string) get_post_meta( $page_id, '_wp_page_template', true ) ) {
                continue;
            }
            update_post_meta( $page_id, '_wp_page_template', 'default' );
            
        }
    }

    private function create_or_update_event_page( $event_id, $create_if_missing ) {
        global $wpdb;
        $event = $this->get_event( $event_id );
        if ( ! $event ) {
            return 0;
        }
        $page_id = (int) $event->page_id;
        $post = $page_id ? get_post( $page_id ) : null;
        $post_data = array(
            'post_title'   => $event->title,
            'post_name'    => $event->slug,
            'post_content' => '[freedomofassembly_event event_id="' . $event_id . '"]',
            'post_type'    => 'page',
            'post_status'  => $post ? $post->post_status : 'draft',
        );
        if ( $post ) {
            $post_data['ID'] = $page_id;
            unset( $post_data['post_content'] );
            if ($post->post_type !== 'page' || $post->post_status === 'trash') return 0;
            $old_url = $post->post_status==='publish' ? get_permalink($page_id) : '';
            $result=wp_update_post( wp_slash( $post_data ), true );
            if (is_wp_error($result) || !$result) return 0;
            if (!$this->foa_sync_page_slug($event_id,$page_id)) return 0;
            if($old_url) $this->foa_remember_old_url($page_id,$old_url);
            return $page_id;
        }
        if ( ! $create_if_missing ) {
            return 0;
        }
        $page_id = wp_insert_post( wp_slash( $post_data ), true );
        if ( ! is_wp_error( $page_id ) && $page_id ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
            if(false===$wpdb->update( $this->events_table, array( 'page_id' => (int) $page_id ), array( 'id' => $event_id ), array( '%d' ), array( '%d' ) )) return 0;
            if(!$this->foa_sync_page_slug($event_id,$page_id)) return 0;
            update_post_meta( $page_id, '_wp_page_template', 'default' );
            
            return (int) $page_id;
        }
        return 0;
    }

    public function handle_create_event_page() {
        $this->require_admin();
        check_admin_referer( 'freedomofassembly_create_event_page' );
        $event_id = absint( isset( $_POST['event_id'] ) && is_string( $_POST['event_id'] ) ? wp_unslash( $_POST['event_id'] ) : '0' );
        if(!$this->user_can_access_event(wp_get_current_user(),$event_id)) wp_die('Access denied.');
        $page_id = $this->create_or_update_event_page( $event_id, true );
        $message = $page_id ? 'Event page synchronized.' : 'Could not create the event page.';
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-event', array( 'event_id' => $event_id, 'freedomofassembly_message' => $message, 'freedomofassembly_error' => $page_id ? 0 : 1 ) ) );
        exit;
    }

    public function handle_add_invitee() {
        $event_id = absint( $_POST['event_id'] ?? 0 );
        $this->require_add_access( $event_id );
        check_admin_referer( 'freedomofassembly_add_invitee' );
        $event = $this->get_event( $event_id );
        if ( ! $event_id || ! $event ) { wp_die( 'Event not found.' ); }
        $can_manage = current_user_can( self::ATTENDEE_CAPABILITY );
        $status = 'no_response';
        if ( $can_manage ) {
            $this->require_attendee_access( $event_id );
            $status = !isset($_POST['new_rsvp_status']) ? 'no_response' : (is_string($_POST['new_rsvp_status']) ? sanitize_text_field(wp_unslash($_POST['new_rsvp_status'])) : '');
            if ( ! is_string( $status ) || ! in_array( $status, array( 'no_response', 'attending', 'not_attending' ), true ) ) {
                $this->invitee_edit_redirect( $event_id, 'Select a valid RSVP status.', true );
            }
        }
        global $wpdb;
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- normalize_email() validates the complete address without rewriting invalid addresses.
        $email = $this->normalize_email( isset($_POST['email']) && is_string($_POST['email']) ? wp_unslash($_POST['email']) : '' );
        if ( ! is_email( $email ) ) {
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-invitees', array( 'event_id' => $event_id, 'freedomofassembly_message' => 'Enter a valid email address.', 'freedomofassembly_error' => 1 ) ) );
            exit;
        }
        $submitted_host = isset( $_POST['invited_by'] ) ? sanitize_text_field( wp_unslash( $_POST['invited_by'] ) ) : '';
        $submitted_host_email = isset( $_POST['invited_by_email'] ) ? sanitize_email( wp_unslash( $_POST['invited_by_email'] ) ) : '';
        $actor = wp_get_current_user();
        $actor_source = $this->event_source_contact_for_user( $actor );
        $source_user_id = 0;
        $source_detail_name = $submitted_host;
        if ( 'event_contributor' === $this->event_access_for_user( $actor ) ) {
            // Enforce contributor attribution on the server so the value cannot be
            // removed or replaced by altering the browser form.
            $contributor_code = $this->contributor_invited_by_code( $actor );
            if ( '' !== $contributor_code ) { $submitted_host = $contributor_code; }
            $submitted_host_email = $actor_source['email'] ?? '';
            $source_user_id = (int) ( $actor_source['user_id'] ?? 0 );
            $source_detail_name = $actor_source['name'] ?? $submitted_host;
        } elseif ( '' === $submitted_host ) {
            // When no other Freedom of Assembly source is named, identify the Freedom of Assembly user who
            // actually added the invitee through the tool.
            $submitted_host = $actor_source['name'] ?? '';
            $submitted_host_email = $actor_source['email'] ?? '';
            $source_user_id = (int) ( $actor_source['user_id'] ?? 0 );
            $source_detail_name = $actor_source['name'] ?? $submitted_host;
        } elseif ( is_email( $submitted_host_email ) ) {
            $source_user = get_user_by( 'email', $submitted_host_email );
            $source_user_id = $source_user ? (int) $source_user->ID : 0;
            if ( $source_user && '' === $source_detail_name ) { $source_detail_name = $source_user->display_name ?: $submitted_host; }
        }
        // Individual additions must not overwrite an existing guest or their response.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
        $existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE event_id = %d AND email_normalized = %s", $this->invitees_table, $event_id, $email ) );
        if ( $existing ) { $this->invitee_edit_redirect( $event_id, 'This email already belongs to an invitee for this event. Search for the existing record instead.', true ); }
        $first_name = sanitize_text_field( wp_unslash( $_POST['first_name'] ?? '' ) );
        $last_name = sanitize_text_field( wp_unslash( $_POST['last_name'] ?? '' ) );
        $organization = sanitize_text_field( wp_unslash( $_POST['organization'] ?? '' ) );
        if ( ! $first_name || ! $last_name || ! $this->invitee_edit_fits( $first_name, 190 ) || ! $this->invitee_edit_fits( $last_name, 190 ) || ! $this->invitee_edit_fits( $organization, 255 ) || ! $this->invitee_edit_fits( $email, 255 ) ) {
            $this->invitee_edit_redirect( $event_id, 'Enter valid guest details within the field length limits.', true );
        }
        $now = current_time( 'mysql' );
        $details = is_email( $submitted_host_email ) ? array( array( 'name' => $source_detail_name ?: $submitted_host_email, 'email' => strtolower( $submitted_host_email ), 'user_id' => $source_user_id ) ) : array();
        // A single INSERT, protected by the existing unique event/email index, avoids racing an existing RSVP.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
        $saved = $wpdb->insert( $this->invitees_table, array(
            'event_id' => $event_id, 'first_name' => $first_name, 'last_name' => $last_name,
            'organization' => $organization, 'email' => $email, 'email_normalized' => $email,
            'invited_by' => wp_json_encode( $submitted_host ? array( $submitted_host ) : array() ),
            'invited_by_details' => wp_json_encode( $details ), 'rsvp_status' => $status,
            'response_at' => 'no_response' === $status ? null : $now,
            'active' => 1, 'created_at' => $now, 'updated_at' => $now,
        ) );
        if ( 1 !== $saved ) { $this->invitee_edit_redirect( $event_id, 'The invitee could not be added. Check for an existing email or database error. No email was sent.', true ); }
        $invitee_id = (int) $wpdb->insert_id;
        if('attending'===$status) $this->foa_capacity_alert($event);
        $response_id = 0;
        $message = 'Invitee added.';
        if ( 'no_response' !== $status ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
            $history = $wpdb->insert( $this->responses_table, array(
                'event_id' => $event_id, 'invitee_id' => $invitee_id, 'rsvp_status' => $status,
                'submitted_first_name' => $first_name, 'submitted_last_name' => $last_name,
                'submitted_organization' => $organization, 'source' => 'admin',
                'confirmation_email_sent' => 0, 'created_at' => $now,
            ) );
            if ( false === $history ) { $this->invitee_edit_redirect( $event_id, 'Invitee and RSVP saved, but response history could not be recorded. No email was sent. Verify the record.', true ); }
            $response_id = (int) $wpdb->insert_id;
            $message .= ' RSVP recorded as ' . str_replace( '_', ' ', $status ) . '.';
        }
        $send_invite = $can_manage && 'no_response' === $status && ! empty( $_POST['send_invite'] );
        $send_confirmation = $can_manage && 'attending' === $status && ! empty( $_POST['send_confirmation'] );
        if ( $send_invite || $send_confirmation ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
            $invitee = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d AND event_id = %d AND active = 1", $this->invitees_table, $invitee_id, $event_id ) );
            if ( ! $invitee || $invitee->rsvp_status !== $status || $invitee->email_normalized !== $email || $this->is_globally_suppressed( $email ) ) {
                $this->invitee_edit_redirect( $event_id, $message . ' Email not sent: record changed, unavailable or globally unsubscribed.', true );
            }
            $sent = $send_invite ? $this->send_invitation_email( $event, $invitee ) : $this->send_confirmation_email( $event, $invitee, $first_name, $last_name, $organization );
            if ( ! $sent ) { $disabled = 'disabled' === $this->alpha_mail_mode(); $this->invitee_edit_redirect( $event_id, $message . ( $disabled ? ' Email notifications are disabled.' : ' The email could not be handed to the WordPress mailer.' ), ! $disabled ); }
            if ( $send_confirmation && $response_id ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
                $logged = $wpdb->update( $this->responses_table, array( 'confirmation_email_sent' => 1 ), array( 'id' => $response_id, 'event_id' => $event_id, 'invitee_id' => $invitee_id ) );
                if ( false === $logged ) { $this->invitee_edit_redirect( $event_id, $message . ' Confirmation sent, but history flag could not be updated. Do not resend automatically.', true ); }
            }
            $message .= $send_invite ? ' Invitation handed to the WordPress mailer.' : ' Confirmation handed to the WordPress mailer.';
        } else { $message .= ' No email was sent.'; }
        $this->invitee_edit_redirect( $event_id, $message );
    }

    private function upsert_invitee( $event_id, $first_name, $last_name, $organization, $email, $host, $host_email = '', $host_user_id = 0, $host_name = '' ) {
        global $wpdb;
        $normalized = $this->normalize_email( $email );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
        $existing = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE event_id = %d AND email_normalized = %s", $this->invitees_table, $event_id, $normalized ) );
        $now = current_time( 'mysql' );
        $host_email = sanitize_email( $host_email );
        $new_detail = is_email( $host_email ) ? array(
            'name' => sanitize_text_field( $host_name ?: $host ?: $host_email ),
            'email' => strtolower( $host_email ),
            'user_id' => absint( $host_user_id ),
        ) : array();
        if ( $existing ) {
            $hosts = json_decode( (string) $existing->invited_by, true );
            if ( ! is_array( $hosts ) ) {
                $hosts = array();
            }
            if ( $host && ! in_array( $host, $hosts, true ) ) {
                $hosts[] = $host;
            }
            $details = $this->invited_by_details( $existing );
            if ( $new_detail ) {
                $detail_emails = array_map( static function( $item ) { return strtolower( sanitize_email( $item['email'] ?? '' ) ); }, $details );
                if ( ! in_array( strtolower( $new_detail['email'] ), $detail_emails, true ) ) { $details[] = $new_detail; }
            }
            $conflict = 0;
            if ( $first_name && $existing->first_name && strcasecmp( $first_name, $existing->first_name ) !== 0 ) { $conflict = 1; }
            if ( $last_name && $existing->last_name && strcasecmp( $last_name, $existing->last_name ) !== 0 ) { $conflict = 1; }
            if ( $organization && $existing->organization && strcasecmp( $organization, $existing->organization ) !== 0 ) { $conflict = 1; }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
            $wpdb->update(
                $this->invitees_table,
                array(
                    'first_name'        => $existing->first_name ? $existing->first_name : $first_name,
                    'last_name'         => $existing->last_name ? $existing->last_name : $last_name,
                    'organization'      => $existing->organization ? $existing->organization : $organization,
                    'email'             => $existing->email ? $existing->email : $email,
                    'invited_by'        => wp_json_encode( array_values( array_unique( array_filter( $hosts ) ) ) ),
                    'invited_by_details'=> wp_json_encode( array_values( $details ) ),
                    'multiple_host_flag'=> count( array_unique( array_filter( $hosts ) ) ) > 1 ? 1 : 0,
                    'conflict_flag'     => max( (int) $existing->conflict_flag, $conflict ),
                    'active'            => 1,
                    'updated_at'        => $now,
                ),
                array( 'id' => $existing->id )
            );
            return 'updated';
        }
        $hosts = $host ? array( $host ) : array();
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
        $wpdb->insert(
            $this->invitees_table,
            array(
                'event_id'         => $event_id,
                'first_name'       => $first_name,
                'last_name'        => $last_name,
                'organization'     => $organization,
                'email'            => $email,
                'email_normalized' => $normalized,
                'invited_by'       => wp_json_encode( $hosts ),
                'invited_by_details'=> wp_json_encode( $new_detail ? array( $new_detail ) : array() ),
                'rsvp_status'      => 'no_response',
                'active'           => 1,
                'created_at'       => $now,
                'updated_at'       => $now,
            )
        );
        return 'created';
    }

    public function handle_review_nomination() {
        if ( ! is_user_logged_in() ) { wp_die( 'You must be logged in to review a nomination.' ); }
        $referral_id = absint( $_POST['referral_id'] ?? 0 );
        check_admin_referer( 'freedomofassembly_review_nomination_' . $referral_id );
        $referral = $this->get_referral( $referral_id );
        if ( ! $referral || ! $this->can_review_nomination( $referral ) ) {
            wp_die( 'You do not have permission to review this nomination, or it is no longer pending.' );
        }
        $event = $this->get_event( (int) $referral->event_id );
        if ( ! $event ) { wp_die( 'Event not found.' ); }
        $decision = (isset($_POST['decision']) && is_string($_POST['decision']) ? sanitize_key(wp_unslash($_POST['decision'])) : '');
        $actor = wp_get_current_user();
        $access = $this->event_access_for_user( $actor );
        global $wpdb;
        if ( 'decline' === $decision ) {
            if ( ! in_array( $access, array( 'event_admin', 'events_coordinator' ), true ) ) {
                wp_die( 'Contributors may approve nominations attributed to them, but declining a nomination requires an Event Coordinator or Event Admin.' );
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Registration and referral operations require current event-scoped guest data for identity, duplicate checks and RSVP updates.
            $wpdb->update( $this->referrals_table, array(
                'status'      => 'declined',
                'reviewed_by' => (int) $actor->ID,
                'reviewed_at' => current_time( 'mysql' ),
                'review_note' => 'Nomination declined in Freedom of Assembly.',
                'updated_at'  => current_time( 'mysql' ),
            ), array( 'id' => $referral_id ) );
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-invitees', array( 'event_id' => (int) $event->id, 'freedomofassembly_message' => 'Nomination declined. No invitation was sent.' ) ) );
            exit;
        }
        if ( 'approve' !== $decision ) { wp_die( 'Invalid nomination action.' ); }
        $send_invitation = ! empty( $_POST['send_invitation'] );
        $created = $this->create_invitee_from_referral( $event, $referral, $send_invitation );
        if ( is_wp_error( $created ) ) {
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-invitees', array( 'event_id' => (int) $event->id, 'nomination_id' => $referral_id, 'freedomofassembly_message' => $created->get_error_message(), 'freedomofassembly_error' => 1 ) ) . '#freedomofassembly-pending-nominations' );
            exit;
        }
        $invitee = $created['invitee'];
        $email_sent = ! empty( $created['email_sent'] );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Registration and referral operations require current event-scoped guest data for identity, duplicate checks and RSVP updates.
        $wpdb->update( $this->referrals_table, array(
            'status'                   => 'approved',
            'reviewed_by'              => (int) $actor->ID,
            'reviewed_at'              => current_time( 'mysql' ),
            'review_note'              => $send_invitation ? ( $email_sent ? 'Approved; invitation email sent through WordPress.' : 'Approved; WordPress did not confirm invitation email delivery.' ) : 'Approved; invitation email intentionally not sent at approval.',
            'created_invitee_id'       => $invitee ? (int) $invitee->id : 0,
            'invitation_email_sent'    => $email_sent ? 1 : 0,
            'invitation_email_sent_at' => $email_sent ? current_time( 'mysql' ) : null,
            'updated_at'               => current_time( 'mysql' ),
        ), array( 'id' => $referral_id ) );
        if ( $send_invitation && $email_sent ) {
            $message = 'Nomination approved. The invitee was added and the invitation email was sent through WordPress.';
            $error = 0;
        } elseif ( $send_invitation ) {
            $message = 'Nomination approved and the invitee was added, but WordPress did not confirm that the invitation email was accepted for delivery. The invitation can be sent later from Invitees.';
            $error = 1;
        } else {
            $message = 'Nomination approved and the invitee was added. The invitation email was intentionally not sent and can be sent later from Invitees.';
            $error = 0;
        }
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-invitees', array( 'event_id' => (int) $event->id, 'freedomofassembly_message' => $message, 'freedomofassembly_error' => $error ) ) );
        exit;
    }

    private function normalize_header( $header ) {
        $header = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $header );
        return preg_replace( '/[^a-z0-9]/', '', strtolower( $header ) );
    }

    private function map_csv_headers( $headers ) {
        $aliases = array(
            'first_name'   => array( 'firstname', 'first' ),
            'last_name'    => array( 'lastname', 'last', 'surname' ),
            'organization' => array( 'organization', 'organizations', 'company', 'companyname', 'organisation' ),
            'email'        => array( 'email', 'emailaddress', 'emailaddresses' ),
            'invited_by'   => array( 'invitedby', 'host', 'nominatedby' ),
            'invited_by_email' => array( 'invitedbyemail', 'hostemail', 'nominatedbyemail' ),
            'send_invite'  => array( 'sendinvite', 'sendinvitation', 'send', 'queueinvite', 'queue' ),
        );
        $map = array();
        foreach ( $headers as $index => $header ) {
            $normalized = $this->normalize_header( $header );
            foreach ( $aliases as $field => $valid ) {
                if ( in_array( $normalized, $valid, true ) ) {
                    $map[ $field ] = $index;
                }
            }
        }
        return $map;
    }

    private function csv_truthy( $value ) {
        return in_array( strtolower( trim( (string) $value ) ), array( '1', 'yes', 'y', 'true', 'send', 'queue', 'x' ), true );
    }

    public function handle_download_sample_csv() {
        check_admin_referer( 'freedomofassembly_download_sample_csv' );
        $sample = isset( $_GET['sample'] ) ? sanitize_key( wp_unslash( $_GET['sample'] ) ) : '';
        if ( 'event-users' === $sample ) {
            if ( ! current_user_can( self::USER_ACCESS_CAPABILITY ) ) { wp_die( 'You do not have permission to manage event users.' ); }
        } else {
            $this->require_view_access();
        }

        $files = array(
            'invitees' => array(
                'path'     => plugin_dir_path( __FILE__ ) . 'sample-invitees.csv',
                'filename' => 'freedomofassembly-events-sample-invitees.csv',
            ),
            'outlook-status' => array(
                'path'     => plugin_dir_path( __FILE__ ) . 'sample-outlook-status.csv',
                'filename' => 'freedomofassembly-events-sample-outlook-invitations.csv',
            ),
            'bulk-update' => array(
                'path'     => plugin_dir_path( __FILE__ ) . 'sample-bulk-update-invitees.csv',
                'filename' => 'freedomofassembly-events-sample-bulk-update-invitees.csv',
            ),
            'event-users' => array(
                'path'     => plugin_dir_path( __FILE__ ) . 'sample-event-users.csv',
                'filename' => 'freedomofassembly-events-sample-event-users.csv',
            ),
        );

        if ( ! isset( $files[ $sample ] ) || ! is_readable( $files[ $sample ]['path'] ) ) {
            wp_die( esc_html__( 'The requested sample CSV is unavailable.', 'freedomofassembly' ), 404 );
        }

        $contents = file_get_contents( $files[ $sample ]['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        if ( false === $contents ) {
            wp_die( esc_html__( 'The requested sample CSV could not be read.', 'freedomofassembly' ), 500 );
        }

        if ( 0 !== strncmp( $contents, "\xEF\xBB\xBF", 3 ) ) {
            $contents = "\xEF\xBB\xBF" . $contents;
        }

        while ( ob_get_level() ) {
            ob_end_clean();
        }
        nocache_headers();
        header( 'Content-Type: text/csv; charset=UTF-8' );
        header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $files[ $sample ]['filename'] ) . '"' );
        header( 'Content-Length: ' . strlen( $contents ) );
        header( 'X-Content-Type-Options: nosniff' );
        echo $contents; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    }

    public function handle_import_csv() {
        global $wpdb;
        check_admin_referer( 'freedomofassembly_import_csv' );
        $event_id = absint( isset( $_POST['event_id'] ) && is_string( $_POST['event_id'] ) ? wp_unslash( $_POST['event_id'] ) : '0' );
        $this->require_attendee_access( $event_id );
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact server-generated temporary path is checked with is_uploaded_file() before reading; text sanitization must not rewrite a filesystem path.
        if ( ! isset( $_FILES['csv_file']['tmp_name'] ) || ! is_string( $_FILES['csv_file']['tmp_name'] ) || ! is_uploaded_file( $_FILES['csv_file']['tmp_name'] ) ) {
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-invitees', array( 'event_id' => $event_id, 'freedomofassembly_message' => 'No CSV file was uploaded.', 'freedomofassembly_error' => 1 ) ) );
            exit;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact server-generated temporary path is checked with is_uploaded_file() before reading; text sanitization must not rewrite a filesystem path.
        $handle = self::foa_open_uploaded_csv( $_FILES['csv_file']['tmp_name'] );
        if ( ! $handle ) {
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-invitees', array( 'event_id' => $event_id, 'freedomofassembly_message' => 'Could not read the CSV file.', 'freedomofassembly_error' => 1 ) ) );
            exit;
        }
        $headers = fgetcsv( $handle, 0, ',', '"', '' );
        $map = $this->map_csv_headers( $headers ? $headers : array() );
        if ( ! isset( $map['email'] ) ) {
            self::foa_close_csv( $handle );
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-invitees', array( 'event_id' => $event_id, 'freedomofassembly_message' => 'The CSV must contain an Email column.', 'freedomofassembly_error' => 1 ) ) );
            exit;
        }
        $created = 0; $updated = 0; $invalid = 0; $rows = 0; $queued = 0; $missing_source_email = 0;
        $queue_all_imported = ! empty( $_POST['queue_imported'] );
        while ( ( $row = fgetcsv( $handle, 0, ',', '"', '' ) ) !== false ) {
            $rows++;
            $get = function( $field ) use ( $row, $map ) {
                return isset( $map[ $field ], $row[ $map[ $field ] ] ) ? trim( (string) $row[ $map[ $field ] ] ) : '';
            };
            $email = $this->normalize_email( $get( 'email' ) );
            if ( ! is_email( $email ) ) {
                $invalid++;
                continue;
            }
            $host_name = sanitize_text_field( $get( 'invited_by' ) );
            $host_email = sanitize_email( $get( 'invited_by_email' ) );
            if ( '' !== $host_name && ! is_email( $host_email ) ) { $missing_source_email++; }
            $host_user = is_email( $host_email ) ? get_user_by( 'email', $host_email ) : false;
            $result = $this->upsert_invitee( $event_id, sanitize_text_field( $get( 'first_name' ) ), sanitize_text_field( $get( 'last_name' ) ), sanitize_text_field( $get( 'organization' ) ), $email, $host_name, $host_email, $host_user ? (int) $host_user->ID : 0, $host_name );
            if ( 'created' === $result ) { $created++; } else { $updated++; }
            if ( ( $queue_all_imported || $this->csv_truthy( $get( 'send_invite' ) ) ) && ! $this->is_globally_suppressed( $email ) ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
                $invitee_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE event_id = %d AND email_normalized = %s AND invitation_sent = 0", $this->invitees_table, $event_id, $email ) );
                if ( $invitee_id ) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
                    $wpdb->update( $this->invitees_table, array( 'invitation_queued' => 1, 'invitation_attempts' => 0, 'invitation_last_error' => null, 'updated_at' => current_time( 'mysql' ) ), array( 'id' => $invitee_id ) );
                    $queued++;
                }
            }
        }
        self::foa_close_csv( $handle );
        if ( $queued > 0 ) {
            $this->start_invitation_queue( $event_id );
        }
        $message = sprintf( 'Import complete: %d rows read, %d added, %d updated/merged, %d invalid email rows skipped, %d queued for WordPress invitation.', $rows, $created, $updated, $invalid, $queued );
        if ( $missing_source_email ) {
            $message .= sprintf( ' %d row(s) named an Invited By person without a valid Invited By Email; attendee-referral notifications for those records may fall back to assigned Event Coordinators/Event Admins unless the source can be matched to a Freedom of Assembly user.', $missing_source_email );
        }
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-invitees', array( 'event_id' => $event_id, 'freedomofassembly_message' => $message ) ) );
        exit;
    }

    public function handle_import_outlook_status() {
        $this->require_attendee_access();
        global $wpdb;
        check_admin_referer( 'freedomofassembly_import_outlook_status' );
        $event_id = absint( isset( $_POST['event_id'] ) && is_string( $_POST['event_id'] ) ? wp_unslash( $_POST['event_id'] ) : '0' );
        $this->require_attendee_access($event_id);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact server-generated temporary path is checked with is_uploaded_file() before reading; text sanitization must not rewrite a filesystem path.
        if ( ! isset( $_FILES['csv_file']['tmp_name'] ) || ! is_string( $_FILES['csv_file']['tmp_name'] ) || ! is_uploaded_file( $_FILES['csv_file']['tmp_name'] ) ) {
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-invitees', array( 'event_id' => $event_id, 'freedomofassembly_message' => 'No CSV file was uploaded.', 'freedomofassembly_error' => 1 ) ) );
            exit;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact server-generated temporary path is checked with is_uploaded_file() before reading; text sanitization must not rewrite a filesystem path.
        $handle = self::foa_open_uploaded_csv( $_FILES['csv_file']['tmp_name'] );
        if ( ! $handle ) {
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-invitees', array( 'event_id' => $event_id, 'freedomofassembly_message' => 'Could not read the CSV file.', 'freedomofassembly_error' => 1 ) ) );
            exit;
        }
        $headers = fgetcsv( $handle, 0, ',', '"', '' );
        $email_index = null;
        $date_index  = null;
        foreach ( (array) $headers as $index => $header ) {
            $normalized = $this->normalize_header( $header );
            if ( in_array( $normalized, array( 'email', 'emailaddress', 'emailaddresses' ), true ) ) {
                $email_index = $index;
            }
            if ( in_array( $normalized, array( 'invitationsentdate', 'sentdate', 'inviteddate', 'outlooksentdate' ), true ) ) {
                $date_index = $index;
            }
        }
        if ( null === $email_index ) {
            self::foa_close_csv( $handle );
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-invitees', array( 'event_id' => $event_id, 'freedomofassembly_message' => 'The CSV must contain an Email column.', 'freedomofassembly_error' => 1 ) ) );
            exit;
        }
        $rows = 0; $matched = 0; $already = 0; $not_found = 0; $invalid = 0; $duplicates = 0;
        $seen = array();
        while ( ( $row = fgetcsv( $handle, 0, ',', '"', '' ) ) !== false ) {
            $rows++;
            $email = isset( $row[ $email_index ] ) ? $this->normalize_email( $row[ $email_index ] ) : '';
            if ( ! is_email( $email ) ) { $invalid++; continue; }
            if ( isset( $seen[ $email ] ) ) { $duplicates++; continue; }
            $seen[ $email ] = true;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
            $invitee = $wpdb->get_row( $wpdb->prepare( "SELECT id, invitation_sent, invitation_sent_method FROM %i WHERE event_id = %d AND email_normalized = %s AND active = 1", $this->invitees_table, $event_id, $email ) );
            if ( ! $invitee ) { $not_found++; continue; }
            if ( (int) $invitee->invitation_sent === 1 && 'outlook' === $invitee->invitation_sent_method ) { $already++; continue; }
            $sent_at = current_time( 'mysql' );
            if ( null !== $date_index && ! empty( $row[ $date_index ] ) ) {
                $timestamp = strtotime( trim( (string) $row[ $date_index ] ) );
                if ( false !== $timestamp ) { $sent_at = wp_date( 'Y-m-d H:i:s', $timestamp ); }
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
            $updated = $wpdb->update(
                $this->invitees_table,
                array( 'invitation_sent' => 1, 'invitation_sent_at' => $sent_at, 'invitation_sent_method' => 'outlook', 'invitation_queued' => 0, 'invitation_last_error' => null, 'updated_at' => current_time( 'mysql' ) ),
                array( 'id' => (int) $invitee->id, 'event_id' => $event_id ),
                array( '%d', '%s', '%s', '%d', '%s', '%s' ),
                array( '%d', '%d' )
            );
            if ( false !== $updated ) { $matched++; }
        }
        self::foa_close_csv( $handle );
        $message = sprintf( 'Outlook status update complete: %d rows read, %d marked as sent via Outlook, %d already marked, %d not found, %d invalid email rows, and %d duplicate rows skipped.', $rows, $matched, $already, $not_found, $invalid, $duplicates );
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-invitees', array( 'event_id' => $event_id, 'freedomofassembly_message' => $message ) ) );
        exit;
    }

    public function handle_bulk_update_invitees() {
        $this->require_attendee_access();
        global $wpdb;
        check_admin_referer( 'freedomofassembly_bulk_update_invitees' );
        $event_id = absint( isset( $_POST['event_id'] ) && is_string( $_POST['event_id'] ) ? wp_unslash( $_POST['event_id'] ) : '0' );
        $this->require_attendee_access($event_id);
        $capacity_event=$this->get_event($event_id);
        $prior_full=$this->foa_open_rsvp($capacity_event) && $this->event_capacity_reached($capacity_event);
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact server-generated temporary path is checked with is_uploaded_file() before reading; text sanitization must not rewrite a filesystem path.
        if ( ! isset( $_FILES['csv_file']['tmp_name'] ) || ! is_string( $_FILES['csv_file']['tmp_name'] ) || ! is_uploaded_file( $_FILES['csv_file']['tmp_name'] ) ) {
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-invitees', array( 'event_id' => $event_id, 'freedomofassembly_message' => 'No CSV file was uploaded.', 'freedomofassembly_error' => 1 ) ) );
            exit;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact server-generated temporary path is checked with is_uploaded_file() before reading; text sanitization must not rewrite a filesystem path.
        $handle = self::foa_open_uploaded_csv( $_FILES['csv_file']['tmp_name'] );
        if ( ! $handle ) {
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-invitees', array( 'event_id' => $event_id, 'freedomofassembly_message' => 'Could not read the CSV file.', 'freedomofassembly_error' => 1 ) ) );
            exit;
        }
        $headers = fgetcsv( $handle, 0, ',', '"', '' );
        $map = array();
        $aliases = array(
            'email' => array( 'email', 'emailaddress', 'emailaddresses' ),
            'first_name' => array( 'firstname', 'first' ),
            'last_name' => array( 'lastname', 'last', 'surname' ),
            'organization' => array( 'organization', 'organisation', 'company', 'companyname' ),
            'invited_by' => array( 'invitedby', 'host', 'hosts' ),
            'rsvp_status' => array( 'rsvpstatus', 'response', 'responsestatus', 'attendance' ),
            'response_at' => array( 'rsvpdate', 'responsedate', 'responseat' ),
            'invitation_status' => array( 'invitationstatus', 'invitestatus', 'deliverystatus' ),
            'invitation_sent_at' => array( 'invitationsentdate', 'sentdate', 'inviteddate' ),
            'internal_note' => array( 'internalnote', 'note', 'notes' ),
        );
        foreach ( (array) $headers as $index => $header ) {
            $normalized = $this->normalize_header( $header );
            foreach ( $aliases as $field => $accepted ) {
                if ( in_array( $normalized, $accepted, true ) ) { $map[ $field ] = $index; break; }
            }
        }
        if ( ! isset( $map['email'] ) ) {
            self::foa_close_csv( $handle );
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-invitees', array( 'event_id' => $event_id, 'freedomofassembly_message' => 'The CSV must contain an Email column.', 'freedomofassembly_error' => 1 ) ) );
            exit;
        }
        $rows = 0; $updated_count = 0; $not_found = 0; $invalid = 0; $duplicates = 0; $unchanged = 0; $bad_values = 0;
        $seen = array();
        while ( ( $row = fgetcsv( $handle, 0, ',', '"', '' ) ) !== false ) {
            $rows++;
            $get = static function( $field ) use ( $row, $map ) {
                return isset( $map[ $field ], $row[ $map[ $field ] ] ) ? trim( (string) $row[ $map[ $field ] ] ) : '';
            };
            $email = $this->normalize_email( $get( 'email' ) );
            if ( ! is_email( $email ) ) { $invalid++; continue; }
            if ( isset( $seen[ $email ] ) ) { $duplicates++; continue; }
            $seen[ $email ] = true;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
            $invitee = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE event_id = %d AND email_normalized = %s AND active = 1", $this->invitees_table, $event_id, $email ) );
            if ( ! $invitee ) { $not_found++; continue; }
            $data = array();
            $formats = array();
            $first = $get( 'first_name' );
            $last = $get( 'last_name' );
            $org = $get( 'organization' );
            if ( '' !== $first ) { $data['updated_first_name'] = sanitize_text_field( $first ); $formats[] = '%s'; $data['data_change_flag'] = 1; $formats[] = '%d'; }
            if ( '' !== $last ) { $data['updated_last_name'] = sanitize_text_field( $last ); $formats[] = '%s'; if ( ! isset( $data['data_change_flag'] ) ) { $data['data_change_flag'] = 1; $formats[] = '%d'; } }
            if ( '' !== $org ) { $data['updated_organization'] = sanitize_text_field( $org ); $formats[] = '%s'; if ( ! isset( $data['data_change_flag'] ) ) { $data['data_change_flag'] = 1; $formats[] = '%d'; } }
            $host = $get( 'invited_by' );
            if ( '' !== $host ) {
                $hosts = preg_split( '/\s*[;|]\s*/', sanitize_text_field( $host ) );
                $hosts = array_values( array_unique( array_filter( array_map( 'trim', $hosts ) ) ) );
                $data['invited_by'] = wp_json_encode( $hosts ); $formats[] = '%s';
                $data['multiple_host_flag'] = count( $hosts ) > 1 ? 1 : 0; $formats[] = '%d';
            }
            $rsvp = strtolower( preg_replace( '/[^a-z]+/', '_', $get( 'rsvp_status' ) ) );
            if ( '' !== $rsvp ) {
                $rsvp_map = array( 'accepted' => 'attending', 'attending' => 'attending', 'yes' => 'attending', 'declined' => 'not_attending', 'not_attending' => 'not_attending', 'no' => 'not_attending', 'no_response' => 'no_response', 'pending' => 'no_response' );
                if ( isset( $rsvp_map[ $rsvp ] ) ) {
                    $data['rsvp_status'] = $rsvp_map[ $rsvp ]; $formats[] = '%s';
                    if ( 'no_response' === $rsvp_map[ $rsvp ] ) { $data['response_at'] = null; $formats[] = '%s'; }
                    elseif ( '' === $get( 'response_at' ) ) { $data['response_at'] = current_time( 'mysql' ); $formats[] = '%s'; }
                } else { $bad_values++; }
            }
            if ( '' !== $get( 'response_at' ) ) {
                $ts = strtotime( $get( 'response_at' ) );
                if ( false !== $ts ) { $data['response_at'] = wp_date( 'Y-m-d H:i:s', $ts ); $formats[] = '%s'; } else { $bad_values++; }
            }
            $invite_status = strtolower( preg_replace( '/[^a-z]+/', '_', $get( 'invitation_status' ) ) );
            if ( '' !== $invite_status ) {
                $status_map = array( 'sent_via_outlook' => 'sent_outlook', 'outlook' => 'sent_outlook', 'invited' => 'sent_outlook', 'sent_outlook' => 'sent_outlook', 'sent_via_wordpress' => 'sent_wordpress', 'wordpress' => 'sent_wordpress', 'sent_wordpress' => 'sent_wordpress', 'queued' => 'queued', 'not_sent' => 'unsent', 'unsent' => 'unsent', 'failed' => 'failed' );
                if ( isset( $status_map[ $invite_status ] ) ) {
                    $normalized_status = $status_map[ $invite_status ];
                    if ( 'sent_outlook' === $normalized_status || 'sent_wordpress' === $normalized_status ) {
                        $data['invitation_sent'] = 1; $formats[] = '%d';
                        $data['invitation_queued'] = 0; $formats[] = '%d';
                        $data['invitation_sent_method'] = 'sent_outlook' === $normalized_status ? 'outlook' : 'wordpress'; $formats[] = '%s';
                        if ( '' === $get( 'invitation_sent_at' ) ) { $data['invitation_sent_at'] = current_time( 'mysql' ); $formats[] = '%s'; }
                        $data['invitation_last_error'] = null; $formats[] = '%s';
                    } elseif ( 'queued' === $normalized_status ) {
                        $data['invitation_sent'] = 0; $formats[] = '%d'; $data['invitation_queued'] = 1; $formats[] = '%d'; $data['invitation_sent_method'] = null; $formats[] = '%s';
                    } elseif ( 'unsent' === $normalized_status ) {
                        $data['invitation_sent'] = 0; $formats[] = '%d'; $data['invitation_queued'] = 0; $formats[] = '%d'; $data['invitation_sent_at'] = null; $formats[] = '%s'; $data['invitation_sent_method'] = null; $formats[] = '%s'; $data['invitation_last_error'] = null; $formats[] = '%s';
                    } elseif ( 'failed' === $normalized_status ) {
                        $data['invitation_sent'] = 0; $formats[] = '%d'; $data['invitation_queued'] = 0; $formats[] = '%d'; $data['invitation_last_error'] = 'Marked failed by bulk update'; $formats[] = '%s';
                    }
                } else { $bad_values++; }
            }
            if ( '' !== $get( 'invitation_sent_at' ) ) {
                $ts = strtotime( $get( 'invitation_sent_at' ) );
                if ( false !== $ts ) { $data['invitation_sent_at'] = wp_date( 'Y-m-d H:i:s', $ts ); $formats[] = '%s'; } else { $bad_values++; }
            }
            if ( '' !== $get( 'internal_note' ) ) { $data['internal_note'] = sanitize_textarea_field( $get( 'internal_note' ) ); $formats[] = '%s'; }
            if ( ! $data ) { $unchanged++; continue; }
            if ( ! empty( $data['invitation_queued'] ) && $this->is_globally_suppressed( $invitee->email ) ) {
                $data['invitation_queued'] = 0;
                $data['invitation_last_error'] = 'Globally unsubscribed';
                $formats[] = '%s';
            }
            $data['updated_at'] = current_time( 'mysql' ); $formats[] = '%s';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
            $result = $wpdb->update( $this->invitees_table, $data, array( 'id' => (int) $invitee->id, 'event_id' => $event_id ), $formats, array( '%d', '%d' ) );
            if ( false !== $result ) { $updated_count++; }
        }
        self::foa_close_csv( $handle );
        if($updated_count) $this->foa_capacity_alert($capacity_event,$prior_full);
        $message = sprintf( 'Bulk update complete: %d rows read, %d invitees updated, %d unchanged, %d not found, %d invalid email rows, %d duplicate rows skipped, and %d invalid field values ignored.', $rows, $updated_count, $unchanged, $not_found, $invalid, $duplicates, $bad_values );
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-invitees', array( 'event_id' => $event_id, 'freedomofassembly_message' => $message ) ) );
        exit;
    }

    public function handle_bulk_invitee_action() {
        $this->require_view_access();
        check_admin_referer( 'freedomofassembly_bulk_invitee_action' );
        $event_id = absint( isset( $_POST['event_id'] ) && is_string( $_POST['event_id'] ) ? wp_unslash( $_POST['event_id'] ) : '0' );
        $this->require_view_access($event_id);
        $action = isset( $_POST['bulk_action'] ) ? sanitize_key( wp_unslash( $_POST['bulk_action'] ) ) : '';
        $ids = isset( $_POST['invitee_ids'] ) ? array_values( array_filter( array_map( 'absint', (array) $_POST['invitee_ids'] ) ) ) : array();
        if ( ! $ids ) {
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-invitees', array( 'event_id' => $event_id, 'freedomofassembly_message' => 'Select at least one invitee.', 'freedomofassembly_error' => 1 ) ) );
            exit;
        }
        if ( ! empty( $_POST['export_selected'] ) ) {
            $this->require_export_access();
            $this->output_invitee_csv_by_ids( $event_id, $ids, 'selected' );
        }
        global $wpdb;
        $processed = 0;
        $failed = 0;
        $event = $this->get_event( $event_id );

        if ( in_array( $action, array( 'send_reminder', 'export_reminder', 'mark_reminder_external' ), true ) ) { $this->require_reminder_access(); }

        if ( 'send_reminder' === $action ) {
            $token = sanitize_key( wp_generate_password( 24, false, false ) );
            set_transient( 'freedomofassembly_reminder_selection_' . $token, array( 'event_id' => $event_id, 'ids' => $ids, 'user_id' => get_current_user_id() ), HOUR_IN_SECONDS );
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-reminders', array( 'event_id' => $event_id, 'token' => $token ) ) );
            exit;
        }
        if ( 'export_reminder' === $action ) {
            $this->require_export_access();
            $this->output_reminder_mail_merge_csv( $event_id, $ids );
        }
        if ( 'mark_reminder_external' === $action ) {
            $result = $this->mark_reminders_external( $event_id, $ids );
            $message = sprintf( '%d reminder record(s) marked as sent externally; %d globally unsubscribed address(es) skipped.', (int) $result['processed'], (int) $result['suppressed'] );
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-invitees', array( 'event_id' => $event_id, 'freedomofassembly_message' => $message ) ) );
            exit;
        }

        $this->require_attendee_access($event_id);
        if ( 'send_now' === $action ) {
            $ids = array_slice( $ids, 0, 10 );
            foreach ( $ids as $id ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
                $invitee = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d AND event_id = %d AND active = 1", $this->invitees_table, $id, $event_id ) );
                if ( $invitee && $event && $this->send_invitation_email( $event, $invitee ) ) {
                    $processed++;
                } else {
                    $failed++;
                }
            }
            $message = sprintf( '%d selected invitation(s) handed to the WordPress mailer; %d failed.', $processed, $failed );
        } elseif ( 'queue_selected' === $action ) {
            $suppressed = 0;
            foreach ( $ids as $id ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
                $invitee = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d AND event_id = %d AND active = 1 AND invitation_sent = 0", $this->invitees_table, $id, $event_id ) );
                if ( ! $invitee ) { continue; }
                if ( $this->is_globally_suppressed( $invitee->email ) ) {
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
                    $wpdb->update( $this->invitees_table, array( 'invitation_queued'=>0, 'invitation_last_error'=>'Globally unsubscribed', 'updated_at'=>current_time('mysql') ), array( 'id'=>(int)$invitee->id ) );
                    $suppressed++;
                    continue;
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
                $updated = $wpdb->update(
                    $this->invitees_table,
                    array( 'invitation_queued' => 1, 'invitation_attempts' => 0, 'invitation_last_error' => null, 'updated_at' => current_time( 'mysql' ) ),
                    array( 'id' => $id, 'event_id' => $event_id, 'active' => 1, 'invitation_sent' => 0 )
                );
                if ( false !== $updated ) { $processed++; }
            }
            if ( $processed > 0 ) { $this->start_invitation_queue( $event_id ); }
            $message = sprintf( '%d invitee record(s) queued for WordPress sending; %d globally unsubscribed address(es) excluded.', $processed, $suppressed );
        } elseif ( 'unqueue_selected' === $action ) {
            foreach ( $ids as $id ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
                $updated = $wpdb->update(
                    $this->invitees_table,
                    array( 'invitation_queued' => 0, 'invitation_attempts' => 0, 'invitation_last_attempt_at' => null, 'invitation_last_error' => null, 'updated_at' => current_time( 'mysql' ) ),
                    array( 'id' => $id, 'event_id' => $event_id, 'active' => 1, 'invitation_sent' => 0 )
                );
                if ( false !== $updated ) { $processed++; }
            }
            $message = sprintf( '%d invitee record(s) removed from the WordPress invitation queue.', $processed );
        } elseif ( 'mark_outlook' === $action ) {
            foreach ( $ids as $id ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
                $updated = $wpdb->update(
                    $this->invitees_table,
                    array( 'invitation_sent' => 1, 'invitation_sent_at' => current_time( 'mysql' ), 'invitation_sent_method' => 'outlook', 'invitation_queued' => 0, 'invitation_last_error' => null, 'updated_at' => current_time( 'mysql' ) ),
                    array( 'id' => $id, 'event_id' => $event_id, 'active' => 1 )
                );
                if ( false !== $updated ) { $processed++; }
            }
            $message = sprintf( '%d invitee record(s) marked as sent via Outlook.', $processed );
        } elseif ( 'reset_unsent' === $action ) {
            foreach ( $ids as $id ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
                $updated = $wpdb->update(
                    $this->invitees_table,
                    array( 'invitation_sent' => 0, 'invitation_sent_at' => null, 'invitation_sent_method' => null, 'invitation_queued' => 0, 'invitation_attempts' => 0, 'invitation_last_attempt_at' => null, 'invitation_last_error' => null, 'updated_at' => current_time( 'mysql' ) ),
                    array( 'id' => $id, 'event_id' => $event_id, 'active' => 1 )
                );
                if ( false !== $updated ) { $processed++; }
            }
            $message = sprintf( '%d invitee record(s) reset to not sent.', $processed );
        } elseif ( 'delete_selected' === $action ) {
            $prior_full=$this->foa_open_rsvp($event) && $this->event_capacity_reached($event);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
            $wpdb->query( 'START TRANSACTION' );
            $delete_failed = false;
            foreach ( $ids as $id ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
                $invitee_exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE id = %d AND event_id = %d", $this->invitees_table, $id, $event_id ) );
                if ( ! $invitee_exists ) { continue; }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
                if ( false === $wpdb->delete( $this->responses_table, array( 'invitee_id' => $id, 'event_id' => $event_id ), array( '%d', '%d' ) ) ) { $delete_failed = true; break; }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
                if ( false === $wpdb->delete( $this->reminders_table, array( 'invitee_id' => $id, 'event_id' => $event_id ), array( '%d', '%d' ) ) ) { $delete_failed = true; break; }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
                $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE event_id = %d AND (source_invitee_id = %d OR created_invitee_id = %d)", $this->referrals_table, $event_id, $id, $id ) );
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
                $deleted = $wpdb->delete( $this->invitees_table, array( 'id' => $id, 'event_id' => $event_id ), array( '%d', '%d' ) );
                if ( false === $deleted ) { $delete_failed = true; break; }
                if ( $deleted > 0 ) { $processed++; }
            }
            if ( $delete_failed ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
                $wpdb->query( 'ROLLBACK' );
                $message = 'The selected invitees could not be deleted. No records were removed.';
            } else {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event-scoped attendee records must be updated and verified against the current database; no core CRUD API exists for these tables.
                $wpdb->query( 'COMMIT' );
                if($processed) $this->foa_capacity_alert($event,$prior_full);
                $message = sprintf( '%d invitee record(s), together with their RSVP and reminder history, permanently deleted.', $processed );
            }
        } else {
            $message = 'Choose a valid bulk action.';
        }

        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-invitees', array( 'event_id' => $event_id, 'freedomofassembly_message' => $message ) ) );
        exit;
    }

    private function reminder_selection( $token ) {
        $token = sanitize_key( (string) $token );
        if ( '' === $token ) { return array(); }
        $selection = get_transient( 'freedomofassembly_reminder_selection_' . $token );
        if ( ! is_array( $selection ) || (int) ( $selection['user_id'] ?? 0 ) !== get_current_user_id() ) { return array(); }
        return $selection;
    }

    public function admin_reminders() {
        $this->require_reminder_access();
        global $wpdb;
        $event_id = $this->active_event_id();
        $event = $this->get_event( $event_id );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only event-bound reminder selection.
        $token = isset( $_GET['token'] ) ? sanitize_key( wp_unslash( $_GET['token'] ) ) : '';
        $selection = $this->reminder_selection( $token );
        $ids = ! empty( $selection['ids'] ) ? array_values( array_filter( array_map( 'absint', (array) $selection['ids'] ) ) ) : array();
        if ( $selection && (int) $selection['event_id'] !== $event_id ) { $ids = array(); }
        $rows = array();
        if ( $ids ) {
            $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Authorized export or roster selection uses current plugin-owned records; avoid persisting attendee data or stale consent in an object cache. SQL fragments are selected from literal whitelists or generated solely as repeated placeholders; all request values are separately bound by prepare().
            $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE event_id = %d AND active = 1 AND id IN ({$placeholders}) ORDER BY last_name ASC, first_name ASC", array_merge( array( $this->invitees_table, $event_id ), $ids ) ) );
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Authorized export or roster selection uses current plugin-owned records; avoid persisting attendee data or stale consent in an object cache.
        $history = $wpdb->get_results( $wpdb->prepare( "SELECT r.*, i.first_name, i.last_name, i.updated_first_name, i.updated_last_name FROM %i r LEFT JOIN %i i ON i.id = r.invitee_id WHERE r.event_id = %d ORDER BY r.sent_at DESC, r.id DESC LIMIT 100", $this->reminders_table, $this->invitees_table, $event_id ) );
        ?>
        <div class="wrap freedomofassembly-admin-wrap freedomofassembly-reminder-admin">
            <h1>Reminder Emails</h1>
            <?php $this->notice(); ?>
            <?php $this->admin_event_selector( $event_id ); ?>
            <section class="freedomofassembly-admin-card" id="freedomofassembly-reminder-workflow">
                <h2>Manual reminder workflow</h2>
                <p class="freedomofassembly-context-help-row"><?php $this->guide_context_link( 'reminders', $event_id ); ?></p>
                <p>Reminders are never scheduled. Select invitees on the <a href="<?php echo esc_url( $this->admin_url_for( 'freedomofassembly-invitees', array( 'event_id' => $event_id ) ) ); ?>">Invitees</a> page, then choose <strong>Prepare reminder email for selected</strong>, <strong>Download selected for reminder mail merge</strong>, or <strong>Mark selected reminder sent externally</strong>.</p>
                <p><strong>From:</strong> your configured WordPress mail sender<br><strong>Reply-To:</strong> <?php echo esc_html( $event && ! empty( $event->reply_to_email ) ? $event->reply_to_email : '' ); ?></p>
            </section>
            <?php if ( ! $ids || ! $event ) : ?>
                <section class="freedomofassembly-admin-card"><p>No recipient selection is currently open. Return to Invitees and select the records you want to contact.</p></section>
            <?php else : ?>
                <section class="freedomofassembly-admin-card">
                    <h2>Selected recipients</h2>
                    <p><strong><?php echo esc_html( count( $rows ) ); ?></strong> active record(s) selected. Globally unsubscribed addresses will be skipped by WordPress sending and excluded from the mail-merge download.</p>
                    <div class="freedomofassembly-table-wrap"><table class="widefat striped"><thead><tr><th>Name</th><th>Email</th><th>RSVP</th><th>Last reminder</th></tr></thead><tbody>
                    <?php foreach ( $rows as $row ) : $name = trim( ( $row->updated_first_name ?: $row->first_name ) . ' ' . ( $row->updated_last_name ?: $row->last_name ) ); ?>
                        <tr><td><?php echo esc_html( $name ); ?></td><td><?php echo esc_html( $row->email ); ?></td><td><?php echo esc_html( str_replace( '_', ' ', $row->rsvp_status ) ); ?></td><td><?php echo $row->reminder_sent_at ? esc_html( mysql2date( 'j M Y, g:i a', $row->reminder_sent_at ) . ' (' . (int) $row->reminder_count . ')' ) : '—'; ?></td></tr>
                    <?php endforeach; ?></tbody></table></div>
                </section>
                <section class="freedomofassembly-admin-card">
                    <h2>Review and send</h2>
                    <p>The stored template uses dynamic event fields. For this event, the default subject previews as:</p>
                    <p><input id="freedomofassembly-reminder-subject-preview" type="text" class="large-text" readonly value="<?php echo esc_attr( $this->replace_email_tokens( $event->reminder_subject ?? 'Reminder: {event_name} — {event_date}', $event, null, 'text' ) ); ?>" onclick="this.select();"></p>
                    <p><label><strong>Subject template</strong><input id="freedomofassembly-reminder-subject" type="text" class="large-text" value="<?php echo esc_attr( $event->reminder_subject ?? 'Reminder: {event_name} — {event_date}' ); ?>"></label></p>
                    <p><label><strong>Body</strong><textarea id="freedomofassembly-reminder-body" class="large-text" rows="8"><?php echo esc_textarea( $event->reminder_body ?? '' ); ?></textarea></label></p>
                    <p><button id="freedomofassembly-start-reminder-send" type="button" class="button button-primary button-large" data-token="<?php echo esc_attr( $token ); ?>">Send reminder to selected recipients</button></p>
                    <div id="freedomofassembly-reminder-progress" hidden><div class="freedomofassembly-reminder-progress-bar"><span></span></div><p class="freedomofassembly-reminder-progress-text"></p><div class="freedomofassembly-reminder-errors"></div></div>
                    <hr>
                    <?php $reminder_merge_subject = $this->mail_merge_subject_preview( $event, 'reminder' ); ?>
                    <h3>Outlook mail merge</h3>
                    <p>Download the reminder-specific Word document and the matching selected-recipient CSV. The document uses the saved reminder heading, body, banner, RSVP-management button, calendar links, signoff, unsubscribe link and legal footer.</p>
                    <p><label><strong>Subject to paste into Word</strong><br><input type="text" class="regular-text" readonly value="<?php echo esc_attr( $reminder_merge_subject ); ?>" onclick="this.select();"></label></p>
                    <?php if ( false !== strpos( $reminder_merge_subject, '«' ) ) : ?><p class="notice notice-warning inline"><strong>Use a static subject:</strong> Word's standard email-merge dialog sends one subject to all recipients. Remove the displayed recipient field before sending.</p><?php endif; ?>
                    <div class="freedomofassembly-inline-form">
                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'freedomofassembly_download_reminder_mail_merge_template' ); ?><input type="hidden" name="action" value="freedomofassembly_download_reminder_mail_merge_template"><input type="hidden" name="token" value="<?php echo esc_attr( $token ); ?>"><button class="button button-primary">Download reminder mail-merge document</button></form>
                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><?php wp_nonce_field( 'freedomofassembly_export_reminder_mail_merge' ); ?><input type="hidden" name="action" value="freedomofassembly_export_reminder_mail_merge"><input type="hidden" name="token" value="<?php echo esc_attr( $token ); ?>"><button class="button">Download selected reminder recipients CSV</button></form>
                        <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm('Mark the selected records as having received a reminder externally?');"><?php wp_nonce_field( 'freedomofassembly_mark_reminders_external' ); ?><input type="hidden" name="action" value="freedomofassembly_mark_reminders_external"><input type="hidden" name="token" value="<?php echo esc_attr( $token ); ?>"><button class="button">Mark reminder sent externally</button></form>
                    </div>
                </section>
            <?php endif; ?>
            <section class="freedomofassembly-admin-card" id="freedomofassembly-reminder-history">
                <h2>Reminder history</h2>
                <p class="freedomofassembly-context-help-row"><?php $this->guide_context_link( 'reminders', $event_id ); ?></p>
                <p>The most recent 100 WordPress and externally recorded reminder actions for this event are shown below.</p>
                <div class="freedomofassembly-table-wrap"><table class="widefat striped"><thead><tr><th>Date</th><th>Recipient</th><th>Email</th><th>Method</th><th>Status</th><th>Sent by</th><th>Subject / error</th></tr></thead><tbody>
                <?php if ( ! $history ) : ?><tr><td colspan="7">No reminder activity has been recorded.</td></tr><?php endif; ?>
                <?php foreach ( $history as $item ) : $user = $item->sent_by ? get_userdata( (int) $item->sent_by ) : null; $name = trim( ( $item->updated_first_name ?: $item->first_name ) . ' ' . ( $item->updated_last_name ?: $item->last_name ) ); ?>
                    <tr><td><?php echo esc_html( mysql2date( 'j M Y, g:i a', $item->sent_at ) ); ?></td><td><?php echo esc_html( $name ?: '—' ); ?></td><td><?php echo esc_html( $item->email ); ?></td><td><?php echo esc_html( ucfirst( $item->method ) ); ?></td><td><?php echo esc_html( str_replace( '_', ' ', $item->status ) ); ?></td><td><?php echo esc_html( $user ? $user->display_name : 'System' ); ?></td><td><?php echo esc_html( $item->error_message ?: $item->subject ); ?></td></tr>
                <?php endforeach; ?></tbody></table></div>
            </section>
        </div>
        <?php
    }

    public function ajax_send_reminder_one() {
        $this->require_reminder_access();
        check_ajax_referer( 'freedomofassembly_send_reminder', 'nonce' );
        $token = isset( $_POST['token'] ) ? sanitize_key( wp_unslash( $_POST['token'] ) ) : '';
        $index = isset( $_POST['index'] ) ? absint( $_POST['index'] ) : 0;
        $selection = $this->reminder_selection( $token );
        $ids = ! empty( $selection['ids'] ) ? array_values( array_filter( array_map( 'absint', (array) $selection['ids'] ) ) ) : array();
        $total = count( $ids );
        if ( ! $selection || $index >= $total ) { wp_send_json_error( array( 'message' => 'The reminder selection has expired or is invalid.' ) ); }
        $this->require_reminder_access( absint( $selection['event_id'] ) );
        $event = $this->get_event( absint( $selection['event_id'] ) );
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
        $invitee = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d AND event_id = %d AND active = 1", $this->invitees_table, $ids[ $index ], absint( $selection['event_id'] ) ) );
        $subject = isset( $_POST['subject'] ) ? sanitize_text_field( wp_unslash( $_POST['subject'] ) ) : '';
        $body = isset( $_POST['body'] ) ? wp_kses_post( wp_unslash( $_POST['body'] ) ) : '';
        $result = $this->send_reminder_email( $event, $invitee, $subject, $body );
        $next = $index + 1;
        if ( is_wp_error( $result ) ) {
            wp_send_json_success( array( 'sent' => false, 'message' => $result->get_error_message(), 'next' => $next, 'total' => $total ) );
        }
        wp_send_json_success( array( 'sent' => true, 'message' => 'Sent to ' . sanitize_email( $invitee->email ), 'next' => $next, 'total' => $total ) );
    }

    private function output_reminder_mail_merge_csv( $event_id, $ids ) {
        $this->require_export_access( $event_id );
        global $wpdb;
        $event = $this->get_event( $event_id );
        if ( ! $event || ! $ids ) { wp_die( 'No reminder recipients were selected.' ); }
        $ids = array_values( array_filter( array_map( 'absint', (array) $ids ) ) );
        $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Authorized export or roster selection uses current plugin-owned records; avoid persisting attendee data or stale consent in an object cache. SQL fragments are selected from literal whitelists or generated solely as repeated placeholders; all request values are separately bound by prepare().
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT i.* FROM %i i WHERE i.event_id = %d AND i.active = 1 AND i.id IN ({$placeholders}) AND NOT EXISTS (SELECT 1 FROM %i s WHERE s.email_normalized = i.email_normalized AND s.active = 1) ORDER BY i.last_name ASC, i.first_name ASC", array_merge( array( $this->invitees_table, $event_id ), $ids, array( $this->suppressions_table ) ) ) );
        nocache_headers();
        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="freedomofassembly-' . sanitize_file_name( $event->slug ?: 'event' ) . '-reminder-mail-merge.csv"' );
        $out = self::foa_open_csv_output();
        self::foa_write_row( $out, array( 'First Name', 'Last Name', 'Email Address', 'Organizations', 'RSVP_URL', 'Manage_RSVP_URL', 'Unsubscribe_URL', 'RSVP Status', 'Event Name', 'Event Date', 'Event Time', 'Venue', 'Venue Address', 'Map URL', 'Google Calendar URL', 'Outlook Calendar URL', 'ICS URL', 'Reminder Subject', 'Last Reminder Sent', 'Reminder Count' ) );
        foreach ( $rows as $row ) {
            $first = $row->updated_first_name ?: $row->first_name; $last = $row->updated_last_name ?: $row->last_name;
            self::foa_write_row( $out, array( $first, $last, $row->email, $row->updated_organization ?: $row->organization, $this->event_page_url( $event ), $this->manage_rsvp_url( $event, $row ), $this->unsubscribe_page_url( $row ), $row->rsvp_status, $event->title, $this->format_event_date( $event ), $this->format_event_time( $event ), $event->venue, $event->address, $event->maps_url, $this->google_calendar_url( $event ), $this->outlook_calendar_url( $event ), $this->ics_url( $event ), $this->replace_email_tokens( $event->reminder_subject ?? 'Reminder: {event_name} — {event_date}', $event, $row, 'text' ), $row->reminder_sent_at, (int) $row->reminder_count ) );
        }
        self::foa_close_csv( $out ); exit;
    }

    private function mark_reminders_external( $event_id, $ids ) {
        $this->require_reminder_access( $event_id );
        global $wpdb;
        $event = $this->get_event( $event_id );
        $now = current_time( 'mysql' );
        $processed = 0;
        $suppressed = 0;
        foreach ( array_values( array_filter( array_map( 'absint', (array) $ids ) ) ) as $id ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
            $invitee = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d AND event_id = %d AND active = 1", $this->invitees_table, $id, $event_id ) );
            if ( ! $invitee ) { continue; }
            if ( $this->is_globally_suppressed( $invitee->email ) ) { $suppressed++; continue; }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
            $updated = $wpdb->query( $wpdb->prepare( "UPDATE %i SET reminder_sent_at = %s, reminder_count = reminder_count + 1, reminder_sent_method = 'outlook', reminder_last_status = 'sent_external', reminder_last_error = NULL, updated_at = %s WHERE id = %d AND event_id = %d", $this->invitees_table, $now, $now, $id, $event_id ) );
            if ( false === $updated ) { continue; }
            $subject = $event ? $this->replace_email_tokens( $event->reminder_subject ?? 'Reminder: {event_name} — {event_date}', $event, $invitee, 'text' ) : '';
            $this->record_reminder_history( $event_id, $invitee, 'outlook', 'sent_external', $subject );
            $processed++;
        }
        return array( 'processed' => $processed, 'suppressed' => $suppressed );
    }

    public function handle_export_reminder_mail_merge() {
        $this->require_export_access(); check_admin_referer( 'freedomofassembly_export_reminder_mail_merge' );
        $this->audit48('Export requested',$this->event_id_for_permission_from_request());
        $selection = $this->reminder_selection( sanitize_key( wp_unslash( $_POST['token'] ?? '' ) ) );
        if ( ! $selection ) { wp_die( 'The reminder selection has expired.' ); }
        $this->require_export_access( absint( $selection['event_id'] ) );
        $this->output_reminder_mail_merge_csv( absint( $selection['event_id'] ), $selection['ids'] );
    }

    public function handle_mark_reminders_external() {
        $this->require_reminder_access(); check_admin_referer( 'freedomofassembly_mark_reminders_external' );
        $token = sanitize_key( wp_unslash( $_POST['token'] ?? '' ) );
        $selection = $this->reminder_selection( $token );
        if ( ! $selection ) { wp_die( 'The reminder selection has expired.' ); }
        $this->require_reminder_access( absint( $selection['event_id'] ) );
        $result = $this->mark_reminders_external( absint( $selection['event_id'] ), $selection['ids'] );
        $message = sprintf( '%d reminder record(s) marked as sent externally; %d globally unsubscribed address(es) skipped.', (int) $result['processed'], (int) $result['suppressed'] );
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-invitees', array( 'event_id' => absint( $selection['event_id'] ), 'freedomofassembly_message' => $message ) ) ); exit;
    }

    public function handle_export_mail_merge() {
        $this->require_export_access();
        check_admin_referer( 'freedomofassembly_export_mail_merge' );
        $this->audit48('Export requested',$this->event_id_for_permission_from_request());
        $event_id = isset( $_GET['event_id'] ) ? absint( $_GET['event_id'] ) : 0;
        $this->require_export_access($event_id);
        $event = $this->get_event( $event_id );
        if ( ! $event ) {
            wp_die( 'Event not found.' );
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Authorized export or roster selection uses current plugin-owned records; avoid persisting attendee data or stale consent in an object cache.
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT i.* FROM %i i WHERE i.event_id = %d AND i.active = 1 AND i.invitation_sent = 0 AND NOT EXISTS (SELECT 1 FROM %i s WHERE s.email_normalized = i.email_normalized AND s.active = 1) ORDER BY last_name ASC, first_name ASC", $this->invitees_table, $event_id, $this->suppressions_table ) );
        nocache_headers();
        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="freedomofassembly-' . sanitize_file_name( $event->slug ?: 'event' ) . '-outlook-mail-merge.csv"' );
        $out = self::foa_open_csv_output();
        self::foa_write_row( $out, array( 'First Name', 'Last Name', 'Email Address', 'Organizations', 'Invited By', 'RSVP_URL', 'Manage_RSVP_URL', 'Unsubscribe_URL' ) );
        foreach ( $rows as $row ) {
            $hosts = json_decode( (string) $row->invited_by, true );
            if ( ! is_array( $hosts ) ) { $hosts = array(); }
            self::foa_write_row( $out, array(
                $row->updated_first_name ?: $row->first_name,
                $row->updated_last_name ?: $row->last_name,
                $row->email,
                $row->updated_organization ?: $row->organization,
                implode( '; ', $hosts ),
                $this->event_page_url( $event ),
                $this->manage_rsvp_url( $event, $row ),
                $this->unsubscribe_page_url( $row ),
            ) );
        }
        self::foa_close_csv( $out );
        exit;
    }


    /**
     * Resolve the configured invitation subject for Outlook's final mail-merge
     * dialog. Recipient-specific fields are shown as Word-style field labels;
     * Word's standard email-merge subject remains a single static value.
     */
    private function mail_merge_subject_preview( $event, $email_type = 'invitation' ) {
        if ( ! $event ) {
            return '';
        }
        $email_type = 'reminder' === sanitize_key( $email_type ) ? 'reminder' : 'invitation';
        $subject = 'reminder' === $email_type
            ? (string) ( $event->reminder_subject ?? 'Reminder: {event_name} — {event_date}' )
            : (string) $event->invitation_subject;
        $subject = strtr( $subject, array(
            '{first_name}'            => '«First Name»',
            '{last_name}'             => '«Last Name»',
            '{full_name}'             => '«First Name» «Last Name»',
            '{organization}'          => '«Organizations»',
            '{email}'                 => '«Email Address»',
            '{rsvp_link}'             => $this->event_page_url( $event ),
            '{event_link}'            => $this->event_page_url( $event ),
            '{manage_rsvp_link}'      => $this->event_page_url( $event ),
            '{event_name}'            => (string) $event->title,
            '{event_date}'            => $this->format_event_date( $event ),
            '{event_time}'            => $this->format_event_time( $event ),
            '{venue}'                 => (string) $event->venue,
            '{event_address}'         => (string) $event->address,
            '{google_calendar_link}'  => $this->google_calendar_url( $event ),
            '{outlook_calendar_link}' => $this->outlook_calendar_url( $event ),
            '{ics_link}'              => $this->ics_url( $event ),
            '{privacy_link}'          => $this->legal_settings()['privacy_url'],
            '{privacy_notice}'        => $this->legal_settings()['privacy_link_text'],
            '{terms_of_use}'          => $this->legal_settings()['terms_link_text'],
            '{terms_link}'            => $this->legal_settings()['terms_url'],
            '{group_website}'         => $this->legal_settings()['group_website_link_text'],
            '{website_link}'          => $this->legal_settings()['group_website_url'],
            '{reply_to_email}'        => ! empty( $event->reply_to_email ) ? (string) $event->reply_to_email : '',
        ) );
        $subject = preg_replace( '/\{[a-zA-Z0-9_]+\}/', '', $subject );
        return trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $subject ) ) );
    }

    public function handle_download_mail_merge_template() {
        $this->require_attendee_access();
        check_admin_referer( 'freedomofassembly_download_mail_merge_template' );
        $event_id = isset( $_GET['event_id'] ) ? absint( $_GET['event_id'] ) : 0;
        $event = $this->get_event( $event_id );
        if ( ! $event ) {
            wp_die( 'Event not found.' );
        }

        $document = $this->build_mail_merge_docx( $event, 'invitation' );
        if ( is_wp_error( $document ) ) {
            wp_die( esc_html( $document->get_error_message() ) );
        }

        while ( ob_get_level() ) {
            ob_end_clean();
        }
        nocache_headers();
        header( 'Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document' );
        header( 'Content-Disposition: attachment; filename="freedomofassembly-' . sanitize_file_name( $event->slug ?: 'event' ) . '-invitation-outlook-email-template.docx"' );
        header( 'Content-Length: ' . strlen( $document ) );
        echo $document; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    }

    public function handle_download_reminder_mail_merge_template() {
        $token = isset( $_POST['token'] ) ? sanitize_key( wp_unslash( $_POST['token'] ) ) : '';
        if ( $token ) {
            $this->require_export_access();
            check_admin_referer( 'freedomofassembly_download_reminder_mail_merge_template' );
            $selection = $this->reminder_selection( $token );
            if ( ! $selection ) {
                wp_die( 'The reminder selection has expired.' );
            }
            $event_id = absint( $selection['event_id'] );
            $this->require_export_access( $event_id );
        } else {
            $this->require_attendee_access();
            check_admin_referer( 'freedomofassembly_download_reminder_mail_merge_template_event' );
            $event_id = isset( $_GET['event_id'] ) ? absint( $_GET['event_id'] ) : 0;
        }
        $event = $this->get_event( $event_id );
        if ( ! $event ) {
            wp_die( 'Event not found.' );
        }

        $document = $this->build_mail_merge_docx( $event, 'reminder' );
        if ( is_wp_error( $document ) ) {
            wp_die( esc_html( $document->get_error_message() ) );
        }

        while ( ob_get_level() ) {
            ob_end_clean();
        }
        nocache_headers();
        header( 'Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document' );
        header( 'Content-Disposition: attachment; filename="freedomofassembly-' . sanitize_file_name( $event->slug ?: 'event' ) . '-reminder-outlook-email-template.docx"' );
        header( 'Content-Length: ' . strlen( $document ) );
        echo $document; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    }

    private function docx_xml_escape( $value ) {
        return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_XML1, 'UTF-8' );
    }

    private function docx_color_value( $value, $fallback ) {
        $color = sanitize_hex_color( (string) $value );
        if ( ! $color ) {
            $color = $fallback;
        }
        return strtoupper( ltrim( $color, '#' ) );
    }

    private function docx_run_properties_xml( $font, $size, $color, $bold = false, $italic = false, $underline = false ) {
        $xml = '<w:rPr><w:rFonts w:ascii="' . $this->docx_xml_escape( $font ) . '" w:hAnsi="' . $this->docx_xml_escape( $font ) . '" w:eastAsia="' . $this->docx_xml_escape( $font ) . '"/>';
        if ( $bold ) { $xml .= '<w:b/><w:bCs/>'; }
        if ( $italic ) { $xml .= '<w:i/><w:iCs/>'; }
        if ( $underline ) { $xml .= '<w:u w:val="single"/>'; }
        $xml .= '<w:color w:val="' . $this->docx_xml_escape( $color ) . '"/><w:sz w:val="' . absint( $size ) . '"/><w:szCs w:val="' . absint( $size ) . '"/></w:rPr>';
        return $xml;
    }

    private function docx_text_run_xml( $text, $font, $size, $color, $bold = false, $italic = false, $underline = false ) {
        if ( '' === (string) $text ) {
            return '';
        }
        return '<w:r>' . $this->docx_run_properties_xml( $font, $size, $color, $bold, $italic, $underline ) . '<w:t xml:space="preserve">' . $this->docx_xml_escape( $text ) . '</w:t></w:r>';
    }

    private function docx_merge_field_xml( $field_name, $display, $font, $size, $color, $bold = false, $italic = false, $underline = false ) {
        $props = $this->docx_run_properties_xml( $font, $size, $color, $bold, $italic, $underline );
        $instruction = ' MERGEFIELD &quot;' . $this->docx_xml_escape( $field_name ) . '&quot; \\* MERGEFORMAT ';
        return '<w:r>' . $props . '<w:fldChar w:fldCharType="begin"/></w:r>'
            . '<w:r>' . $props . '<w:instrText xml:space="preserve">' . $instruction . '</w:instrText></w:r>'
            . '<w:r>' . $props . '<w:fldChar w:fldCharType="separate"/></w:r>'
            . '<w:r>' . $props . '<w:t>' . $this->docx_xml_escape( $display ) . '</w:t></w:r>'
            . '<w:r>' . $props . '<w:fldChar w:fldCharType="end"/></w:r>';
    }

    private function docx_token_runs_xml( $text, $event, $font, $size, $color, $bold = false, $italic = false, $underline = false ) {
        $parts = preg_split( '/(\{[a-zA-Z0-9_]+\})/', html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), -1, PREG_SPLIT_DELIM_CAPTURE );
        if ( ! is_array( $parts ) ) {
            $parts = array( (string) $text );
        }
        $static = array(
            '{event_name}'            => (string) $event->title,
            '{event_date}'            => $this->format_event_date( $event ),
            '{event_time}'            => $this->format_event_time( $event ),
            '{venue}'                 => (string) $event->venue,
            '{event_address}'         => (string) $event->address,
            '{google_calendar_link}'  => $this->google_calendar_url( $event ),
            '{outlook_calendar_link}' => $this->outlook_calendar_url( $event ),
            '{ics_link}'              => $this->ics_url( $event ),
            '{privacy_link}'          => $this->legal_settings()['privacy_url'],
            '{privacy_notice}'        => $this->legal_settings()['privacy_link_text'],
            '{terms_of_use}'          => $this->legal_settings()['terms_link_text'],
            '{terms_link}'            => $this->legal_settings()['terms_url'],
            '{group_website}'         => $this->legal_settings()['group_website_link_text'],
            '{website_link}'          => $this->legal_settings()['group_website_url'],
            '{reply_to_email}'        => ! empty( $event->reply_to_email ) ? (string) $event->reply_to_email : '',
        );
        $fields = array(
            '{first_name}'       => array( 'First Name', '«First Name»' ),
            '{last_name}'        => array( 'Last Name', '«Last Name»' ),
            '{organization}'     => array( 'Organizations', '«Organizations»' ),
            '{email}'            => array( 'Email Address', '«Email Address»' ),
            '{rsvp_link}'        => array( 'RSVP_URL', '«RSVP_URL»' ),
            '{event_link}'       => array( 'RSVP_URL', '«RSVP_URL»' ),
            '{manage_rsvp_link}' => array( 'Manage_RSVP_URL', '«Manage_RSVP_URL»' ),
            '{unsubscribe_link}'  => array( 'Unsubscribe_URL', '«Unsubscribe_URL»' ),
        );
        $xml = '';
        foreach ( $parts as $part ) {
            if ( isset( $fields[ $part ] ) ) {
                $xml .= $this->docx_merge_field_xml( $fields[ $part ][0], $fields[ $part ][1], $font, $size, $color, $bold, $italic, $underline );
            } elseif ( '{full_name}' === $part ) {
                $xml .= $this->docx_merge_field_xml( 'First Name', '«First Name»', $font, $size, $color, $bold, $italic, $underline );
                $xml .= $this->docx_text_run_xml( ' ', $font, $size, $color, $bold, $italic, $underline );
                $xml .= $this->docx_merge_field_xml( 'Last Name', '«Last Name»', $font, $size, $color, $bold, $italic, $underline );
            } elseif ( isset( $static[ $part ] ) ) {
                $xml .= $this->docx_text_run_xml( $static[ $part ], $font, $size, $color, $bold, $italic, $underline );
            } elseif ( preg_match( '/^\{[a-zA-Z0-9_]+\}$/', $part ) ) {
                continue;
            } else {
                $xml .= $this->docx_text_run_xml( $part, $font, $size, $color, $bold, $italic, $underline );
            }
        }
        return $xml;
    }

    private function docx_paragraph_xml( $runs, $align = 'left', $before = 0, $after = 160, $line = 300, $keep_next = false ) {
        $keep = $keep_next ? '<w:keepNext/>' : '';
        return '<w:p><w:pPr>' . $keep . '<w:jc w:val="' . $this->docx_xml_escape( $align ) . '"/><w:spacing w:before="' . absint( $before ) . '" w:after="' . absint( $after ) . '" w:line="' . absint( $line ) . '" w:lineRule="auto"/></w:pPr>' . $runs . '</w:p>';
    }

    private function docx_plain_paragraphs( $html ) {
        $text = (string) $html;
        $text = preg_replace( '/<\s*br\s*\/?\s*>/i', "\n", $text );
        $text = preg_replace( '/<\s*li[^>]*>/i', "\n• ", $text );
        $text = preg_replace( '/<\/\s*(p|div|li|h[1-6])\s*>/i', "\n", $text );
        $text = wp_strip_all_tags( $text );
        $text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $lines = preg_split( '/\R+/', $text );
        $paragraphs = array();
        foreach ( (array) $lines as $line ) {
            $line = trim( preg_replace( '/[ \t]+/', ' ', $line ) );
            if ( '' !== $line ) {
                $paragraphs[] = $line;
            }
        }
        return $paragraphs;
    }

    private function docx_add_relationship( &$relationships, &$next_relationship_id, $type, $target, $external = false ) {
        $id = 'rId' . absint( $next_relationship_id );
        $next_relationship_id++;
        $relationships[] = '<Relationship Id="' . $this->docx_xml_escape( $id ) . '" Type="' . $this->docx_xml_escape( $type ) . '" Target="' . $this->docx_xml_escape( $target ) . '"' . ( $external ? ' TargetMode="External"' : '' ) . '/>';
        return $id;
    }

    private function docx_static_hyperlink_xml( $text, $url, $font, $size, $color, &$relationships, &$next_relationship_id, $bold = false, $italic = false ) {
        $url = trim( (string) $url );
        if ( '' === $url ) {
            return $this->docx_text_run_xml( $text, $font, $size, $color, $bold, $italic, true );
        }
        $relationship_id = $this->docx_add_relationship(
            $relationships,
            $next_relationship_id,
            'http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink',
            $url,
            true
        );
        return '<w:hyperlink r:id="' . $this->docx_xml_escape( $relationship_id ) . '" w:history="1">' . $this->docx_text_run_xml( $text, $font, $size, $color, $bold, $italic, true ) . '</w:hyperlink>';
    }

    private function docx_dynamic_hyperlink_xml( $field_name, $display, $font, $size, $color, $bold = false, $italic = false, $underline = true ) {
        $props = $this->docx_run_properties_xml( $font, $size, $color, $bold, $italic, $underline );
        $safe_field = $this->docx_xml_escape( $field_name );

        // Word requires a complete nested MERGEFIELD inside the HYPERLINK field,
        // including the inner separator and result placeholder. Otherwise Outlook
        // can retain the visible label while discarding the personalized URL.
        return '<w:r>' . $props . '<w:fldChar w:fldCharType="begin" w:dirty="true"/></w:r>'
            . '<w:r>' . $props . '<w:instrText xml:space="preserve"> HYPERLINK &quot;</w:instrText></w:r>'
            . '<w:r>' . $props . '<w:fldChar w:fldCharType="begin" w:dirty="true"/></w:r>'
            . '<w:r>' . $props . '<w:instrText xml:space="preserve"> MERGEFIELD &quot;' . $safe_field . '&quot; \\* MERGEFORMAT </w:instrText></w:r>'
            . '<w:r>' . $props . '<w:fldChar w:fldCharType="separate"/></w:r>'
            . $this->docx_text_run_xml( '«' . $field_name . '»', $font, $size, $color, $bold, $italic, $underline )
            . '<w:r>' . $props . '<w:fldChar w:fldCharType="end"/></w:r>'
            . '<w:r>' . $props . '<w:instrText xml:space="preserve">&quot; </w:instrText></w:r>'
            . '<w:r>' . $props . '<w:fldChar w:fldCharType="separate"/></w:r>'
            . $this->docx_text_run_xml( $display, $font, $size, $color, $bold, $italic, $underline )
            . '<w:r>' . $props . '<w:fldChar w:fldCharType="end"/></w:r>';
    }

    private function docx_static_token_values( $event ) {
        return array(
            '{event_name}'            => (string) $event->title,
            '{event_date}'            => $this->format_event_date( $event ),
            '{event_time}'            => $this->format_event_time( $event ),
            '{venue}'                 => (string) $event->venue,
            '{event_address}'         => (string) $event->address,
            '{google_calendar_link}'  => $this->google_calendar_url( $event ),
            '{outlook_calendar_link}' => $this->outlook_calendar_url( $event ),
            '{ics_link}'              => $this->ics_url( $event ),
            '{privacy_link}'          => $this->legal_settings()['privacy_url'],
            '{privacy_notice}'        => $this->legal_settings()['privacy_url'],
            '{terms_of_use}'          => $this->legal_settings()['terms_url'],
            '{terms_link}'            => $this->legal_settings()['terms_url'],
            '{group_website}'         => $this->legal_settings()['group_website_url'],
            '{website_link}'          => $this->legal_settings()['group_website_url'],
            '{reply_to_email}'        => ! empty( $event->reply_to_email ) ? (string) $event->reply_to_email : '',
            '{rsvp_link}'             => $this->event_page_url( $event ),
            '{event_link}'            => $this->event_page_url( $event ),
            '{manage_rsvp_link}'      => $this->event_page_url( $event ),
            '{unsubscribe_link}'      => $this->unsubscribe_page_url(),
        );
    }

    private function docx_token_runs_linked_xml( $text, $event, $font, $size, $color, &$relationships, &$next_relationship_id, $bold = false, $italic = false, $underline = false ) {
        $parts = preg_split( '/(\{[a-zA-Z0-9_]+\})/', html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), -1, PREG_SPLIT_DELIM_CAPTURE );
        if ( ! is_array( $parts ) ) {
            $parts = array( (string) $text );
        }
        $static = $this->docx_static_token_values( $event );
        $fields = array(
            '{first_name}'       => array( 'First Name', '«First Name»', false ),
            '{last_name}'        => array( 'Last Name', '«Last Name»', false ),
            '{organization}'     => array( 'Organizations', '«Organizations»', false ),
            '{email}'            => array( 'Email Address', '«Email Address»', false ),
        );
        $xml = '';
        foreach ( $parts as $part ) {
            if ( isset( $fields[ $part ] ) ) {
                if ( $fields[ $part ][2] ) {
                    $xml .= $this->docx_dynamic_hyperlink_xml( $fields[ $part ][0], $fields[ $part ][1], $font, $size, $color, $bold, $italic, true );
                } else {
                    $xml .= $this->docx_merge_field_xml( $fields[ $part ][0], $fields[ $part ][1], $font, $size, $color, $bold, $italic, $underline );
                }
            } elseif ( '{full_name}' === $part ) {
                $xml .= $this->docx_merge_field_xml( 'First Name', '«First Name»', $font, $size, $color, $bold, $italic, $underline );
                $xml .= $this->docx_text_run_xml( ' ', $font, $size, $color, $bold, $italic, $underline );
                $xml .= $this->docx_merge_field_xml( 'Last Name', '«Last Name»', $font, $size, $color, $bold, $italic, $underline );
            } elseif ( in_array( $part, array( '{rsvp_link}', '{event_link}', '{manage_rsvp_link}', '{unsubscribe_link}' ), true ) ) {
                $url = $static[ $part ] ?? '';
                $xml .= $this->docx_static_hyperlink_xml( $url, $url, $font, $size, $color, $relationships, $next_relationship_id, $bold, $italic );
            } elseif ( in_array( $part, array( '{privacy_link}', '{privacy_notice}' ), true ) ) {
                $xml .= $this->docx_static_hyperlink_xml( $this->legal_settings()['privacy_link_text'], $this->legal_settings()['privacy_url'], $font, $size, $color, $relationships, $next_relationship_id, $bold, $italic );
            } elseif ( in_array( $part, array( '{terms_of_use}', '{terms_link}' ), true ) ) {
                $xml .= $this->docx_static_hyperlink_xml( $this->legal_settings()['terms_link_text'], $this->legal_settings()['terms_url'], $font, $size, $color, $relationships, $next_relationship_id, $bold, $italic );
            } elseif ( in_array( $part, array( '{group_website}', '{website_link}' ), true ) ) {
                $website_text = '{website_link}' === $part ? $this->legal_settings()['group_website_url'] : $this->legal_settings()['group_website_link_text'];
                $xml .= $this->docx_text_run_xml( $website_text, $font, $size, $color, $bold, $italic, $underline );
            } elseif ( isset( $static[ $part ] ) ) {
                $value = $static[ $part ];
                if ( in_array( $part, array( '{google_calendar_link}', '{outlook_calendar_link}', '{ics_link}' ), true ) ) {
                    $xml .= $this->docx_static_hyperlink_xml( $value, $value, $font, $size, $color, $relationships, $next_relationship_id, $bold, $italic );
                } else {
                    $xml .= $this->docx_text_run_xml( $value, $font, $size, $color, $bold, $italic, $underline );
                }
            } elseif ( preg_match( '/^\{[a-zA-Z0-9_]+\}$/', $part ) ) {
                continue;
            } else {
                $xml .= $this->docx_text_run_xml( $part, $font, $size, $color, $bold, $italic, $underline );
            }
        }
        return $xml;
    }

    private function docx_html_inline_xml( $node, $event, $font, $size, $color, &$relationships, &$next_relationship_id, $bold = false, $italic = false, $underline = false ) {
        if ( XML_TEXT_NODE === $node->nodeType ) {
            return $this->docx_token_runs_linked_xml( $node->nodeValue, $event, $font, $size, $color, $relationships, $next_relationship_id, $bold, $italic, $underline );
        }
        if ( XML_ELEMENT_NODE !== $node->nodeType ) {
            return '';
        }
        $tag = strtolower( $node->nodeName );
        if ( 'br' === $tag ) {
            return '<w:r><w:br/></w:r>';
        }
        $bold = $bold || in_array( $tag, array( 'strong', 'b' ), true );
        $italic = $italic || in_array( $tag, array( 'em', 'i' ), true );
        $underline = $underline || 'u' === $tag;
        if ( 'a' === $tag ) {
            $href = $node->hasAttribute( 'href' ) ? trim( (string) $node->getAttribute( 'href' ) ) : '';
            $label = trim( (string) $node->textContent );
            if ( '' === $label ) {
                $label = $href;
            }
            $href = strtr( $href, $this->docx_static_token_values( $event ) );
            return $this->docx_static_hyperlink_xml( $label, $href, $font, $size, $color, $relationships, $next_relationship_id, $bold, $italic );
        }
        $xml = '';
        foreach ( $node->childNodes as $child ) {
            $xml .= $this->docx_html_inline_xml( $child, $event, $font, $size, $color, $relationships, $next_relationship_id, $bold, $italic, $underline );
        }
        return $xml;
    }

    private function docx_html_blocks_xml( $html, $event, $font, $size, $color, &$relationships, &$next_relationship_id, $before = 0, $after = 180, $line = 320 ) {
        $html = trim( (string) $html );
        if ( '' === $html ) {
            return '';
        }
        if ( false === stripos( $html, '<' ) && false !== strpos( $html, "\n" ) ) {
            $html = nl2br( $html );
        }
        if ( ! class_exists( 'DOMDocument' ) ) {
            $xml = '';
            foreach ( $this->docx_plain_paragraphs( $html ) as $paragraph ) {
                $xml .= $this->docx_paragraph_xml( $this->docx_token_runs_linked_xml( $paragraph, $event, $font, $size, $color, $relationships, $next_relationship_id ), 'left', $before, $after, $line );
            }
            return $xml;
        }
        $dom = new DOMDocument( '1.0', 'UTF-8' );
        $previous = libxml_use_internal_errors( true );
        $loaded = $dom->loadHTML( '<?xml encoding="UTF-8"><div id="freedomofassembly-docx-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
        libxml_clear_errors();
        libxml_use_internal_errors( $previous );
        if ( ! $loaded ) {
            return '';
        }
        $root = $dom->getElementById( 'freedomofassembly-docx-root' );
        if ( ! $root ) {
            return '';
        }
        $xml = '';
        foreach ( $root->childNodes as $child ) {
            if ( XML_TEXT_NODE === $child->nodeType ) {
                if ( '' !== trim( $child->nodeValue ) ) {
                    $xml .= $this->docx_paragraph_xml( $this->docx_token_runs_linked_xml( trim( $child->nodeValue ), $event, $font, $size, $color, $relationships, $next_relationship_id ), 'left', $before, $after, $line );
                }
                continue;
            }
            if ( XML_ELEMENT_NODE !== $child->nodeType ) {
                continue;
            }
            $tag = strtolower( $child->nodeName );
            if ( in_array( $tag, array( 'ul', 'ol' ), true ) ) {
                $index = 1;
                foreach ( $child->childNodes as $item ) {
                    if ( XML_ELEMENT_NODE !== $item->nodeType || 'li' !== strtolower( $item->nodeName ) ) {
                        continue;
                    }
                    $prefix = 'ol' === $tag ? $index . '. ' : '• ';
                    $runs = $this->docx_text_run_xml( $prefix, $font, $size, $color );
                    foreach ( $item->childNodes as $inline ) {
                        $runs .= $this->docx_html_inline_xml( $inline, $event, $font, $size, $color, $relationships, $next_relationship_id );
                    }
                    $xml .= $this->docx_paragraph_xml( $runs, 'left', $before, 100, $line );
                    $index++;
                }
                continue;
            }
            $runs = $this->docx_html_inline_xml( $child, $event, $font, $size, $color, $relationships, $next_relationship_id );
            if ( '' !== $runs ) {
                $xml .= $this->docx_paragraph_xml( $runs, 'left', $before, $after, $line );
            }
        }
        return $xml;
    }

    private function docx_attachment_image_xml( $attachment_id, $label, $alt_text, $max_width_px, $max_height_px, &$package_files, &$relationships, &$next_relationship_id, &$image_content_types, &$drawing_id ) {
        $attachment_id = absint( $attachment_id );
        if ( ! $attachment_id || ! function_exists( 'get_attached_file' ) ) {
            return '';
        }
        $path = get_attached_file( $attachment_id );
        if ( ! $path || ! is_readable( $path ) ) {
            return '';
        }
        $image_info = @getimagesize( $path );
        if ( ! is_array( $image_info ) || empty( $image_info[0] ) || empty( $image_info[1] ) || empty( $image_info['mime'] ) ) {
            return '';
        }
        $mime_map = array(
            'image/jpeg' => array( 'jpg', 'image/jpeg' ),
            'image/png'  => array( 'png', 'image/png' ),
        );
        if ( ! isset( $mime_map[ $image_info['mime'] ] ) ) {
            return '';
        }
        $binary = file_get_contents( $path );
        if ( false === $binary ) {
            return '';
        }
        $extension = $mime_map[ $image_info['mime'] ][0];
        $image_content_types[ $extension ] = $mime_map[ $image_info['mime'] ][1];
        $safe_label = preg_replace( '/[^a-z0-9_-]+/i', '-', strtolower( (string) $label ) );
        $media_name = trim( $safe_label, '-' ) . '-' . $attachment_id . '.' . $extension;
        $package_files[ 'word/media/' . $media_name ] = $binary;
        $relationship_id = $this->docx_add_relationship(
            $relationships,
            $next_relationship_id,
            'http://schemas.openxmlformats.org/officeDocument/2006/relationships/image',
            'media/' . $media_name,
            false
        );
        $width = (float) $image_info[0];
        $height = (float) $image_info[1];
        $scale = min( 1, $max_width_px > 0 ? $max_width_px / $width : 1, $max_height_px > 0 ? $max_height_px / $height : 1 );
        $width = max( 1, (int) round( $width * $scale ) );
        $height = max( 1, (int) round( $height * $scale ) );
        $cx = $width * 9525;
        $cy = $height * 9525;
        $current_drawing_id = absint( $drawing_id );
        $drawing_id++;
        return '<w:r><w:drawing><wp:inline distT="0" distB="0" distL="0" distR="0">'
            . '<wp:extent cx="' . $cx . '" cy="' . $cy . '"/><wp:effectExtent l="0" t="0" r="0" b="0"/>'
            . '<wp:docPr id="' . $current_drawing_id . '" name="' . $this->docx_xml_escape( $label ) . '" descr="' . $this->docx_xml_escape( $alt_text ) . '"/>'
            . '<wp:cNvGraphicFramePr><a:graphicFrameLocks xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" noChangeAspect="1"/></wp:cNvGraphicFramePr>'
            . '<a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
            . '<pic:pic xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:nvPicPr><pic:cNvPr id="0" name="' . $this->docx_xml_escape( $media_name ) . '"/><pic:cNvPicPr/></pic:nvPicPr>'
            . '<pic:blipFill><a:blip r:embed="' . $this->docx_xml_escape( $relationship_id ) . '"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
            . '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
            . '</pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r>';
    }

    private function docx_zip_binary( $files ) {
        $data = '';
        $central = '';
        $offset = 0;
        foreach ( $files as $name => $contents ) {
            $name = str_replace( '\\', '/', (string) $name );
            $contents = (string) $contents;
            $compressed = gzdeflate( $contents, 9 );
            if ( false === $compressed ) {
                return new WP_Error( 'docx_compress', 'The Word template could not be compressed.' );
            }
            $crc = crc32( $contents );
            $name_len = strlen( $name );
            $compressed_len = strlen( $compressed );
            $uncompressed_len = strlen( $contents );
            $local = pack( 'VvvvvvVVVvv', 0x04034b50, 20, 0, 8, 0, 0, $crc, $compressed_len, $uncompressed_len, $name_len, 0 ) . $name . $compressed;
            $data .= $local;
            $central .= pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 8, 0, 0, $crc, $compressed_len, $uncompressed_len, $name_len, 0, 0, 0, 0, 0, $offset ) . $name;
            $offset += strlen( $local );
        }
        $count = count( $files );
        $end = pack( 'VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen( $central ), strlen( $data ), 0 );
        return $data . $central . $end;
    }

    private function build_mail_merge_docx( $event, $email_type = 'invitation' ) {
        if ( ! function_exists( 'gzdeflate' ) ) {
            return new WP_Error( 'docx_zlib', 'The server does not provide the compression support required to create a Word template.' );
        }

        $email_type = 'reminder' === sanitize_key( $email_type ) ? 'reminder' : 'invitation';
        $is_reminder = 'reminder' === $email_type;
        $document_label = $is_reminder ? 'reminder' : 'invitation';
        $heading_template = $is_reminder ? (string) ( $event->reminder_heading ?? 'A reminder about {event_name}' ) : (string) $event->invitation_heading;
        $body_template = $is_reminder ? (string) ( $event->reminder_body ?? '' ) : (string) $event->invitation_body;
        $button_label = $is_reminder
            ? ( ! empty( $event->reminder_button_text ) ? (string) $event->reminder_button_text : 'View or change RSVP' )
            : ( ! empty( $event->invitation_button_text ) ? (string) $event->invitation_button_text : 'RSVP' );
        $button_url = $this->event_page_url( $event );
        $banner_id = $is_reminder
            ? ( $event->reminder_banner_id ?? ( $event->email_banner_id ?? 0 ) )
            : ( $event->invitation_banner_id ?? ( $event->email_banner_id ?? 0 ) );
        $banner_alt = $is_reminder
            ? ( ! empty( $event->reminder_banner_alt_text ) ? (string) $event->reminder_banner_alt_text : ( ! empty( $event->email_banner_alt_text ) ? (string) $event->email_banner_alt_text : 'Event reminder image' ) )
            : ( ! empty( $event->invitation_banner_alt_text ) ? (string) $event->invitation_banner_alt_text : ( ! empty( $event->email_banner_alt_text ) ? (string) $event->email_banner_alt_text : 'Event invitation image' ) );

        $heading_font = $this->email_font_face( $event->email_heading_font ?? 'sans', 'sans' );
        $body_font = $this->email_font_face( $event->email_body_font ?? 'sans', 'sans' );
        $button_font = $this->email_font_face( $event->email_button_font ?? 'sans', 'sans' );
        $outer_bg = $this->docx_color_value( $event->email_outer_background_color ?? '', '#f2f4f6' );
        $card_bg = $this->docx_color_value( $event->email_card_background_color ?? '', '#ffffff' );
        $header_bg = $this->docx_color_value( $event->email_header_background_color ?? '', '#061c2b' );
        $header_text = $this->docx_color_value( $event->email_header_text_color ?? '', '#ffffff' );
        $heading_color = $this->docx_color_value( $event->email_heading_color ?? '', '#061c2b' );
        $body_color = $this->docx_color_value( $event->email_body_text_color ?? '', '#263746' );
        $button_bg = $this->docx_color_value( $event->email_button_background_color ?? '', '#00aacc' );
        $button_text_color = $this->docx_color_value( $event->email_button_text_color ?? '', '#ffffff' );
        $divider_color = $this->docx_color_value( $event->email_divider_color ?? '', '#d9e1e5' );
        $footer_bg = $this->docx_color_value( $event->email_footer_background_color ?? '', '#eef1f3' );
        $footer_text = $this->docx_color_value( $event->email_footer_text_color ?? '', '#576672' );

        $relationships = array(
            '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>',
            '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/settings" Target="settings.xml"/>',
        );
        $next_relationship_id = 3;
        $package_files = array();
        $image_content_types = array();
        $drawing_id = 1;

        $logo_width = isset( $event->email_logo_max_width ) ? max( 80, min( 400, (int) $event->email_logo_max_width ) ) : 250;
        $logo_runs = $this->docx_attachment_image_xml(
            $event->email_logo_id ?? 0,
            'Freedom of Assembly email logo',
            'the event organizer',
            $logo_width,
            90,
            $package_files,
            $relationships,
            $next_relationship_id,
            $image_content_types,
            $drawing_id
        );
        if ( '' === $logo_runs ) {
            $logo_runs = $this->docx_text_run_xml( 'EVENT ORGANIZER', $heading_font, 28, $header_text, true );
        }

        $banner_runs = $this->docx_attachment_image_xml(
            $banner_id,
            'Freedom of Assembly ' . $document_label . ' email banner',
            $banner_alt,
            600,
            0,
            $package_files,
            $relationships,
            $next_relationship_id,
            $image_content_types,
            $drawing_id
        );

        $content = '';
        $heading_runs = $this->docx_token_runs_linked_xml( $heading_template, $event, $heading_font, 42, $heading_color, $relationships, $next_relationship_id, true );
        $content .= $this->docx_paragraph_xml( $heading_runs, 'left', 0, 240, 380, true );

        if ( ! $is_reminder ) {
            $mode = ! empty( $event->invitation_greeting_mode ) ? sanitize_key( $event->invitation_greeting_mode ) : 'first_name';
            if ( 'none' !== $mode ) {
                $greeting = 'custom' === $mode ? (string) $event->invitation_greeting : '{first_name},';
                $content .= $this->docx_paragraph_xml( $this->docx_token_runs_linked_xml( $greeting, $event, $body_font, 24, $body_color, $relationships, $next_relationship_id ), 'left', 0, 180, 320 );
            }
        }

        $content .= $this->docx_html_blocks_xml( $body_template, $event, $body_font, 24, $body_color, $relationships, $next_relationship_id, 0, 180, 360 );
        $content .= '<w:p><w:pPr><w:spacing w:before="220" w:after="220"/><w:pBdr><w:bottom w:val="single" w:sz="6" w:space="1" w:color="' . $divider_color . '"/></w:pBdr></w:pPr></w:p>';

        $date = $this->format_event_date( $event );
        $time = $this->format_event_time( $event );
        if ( $date ) {
            $content .= $this->docx_paragraph_xml( $this->docx_text_run_xml( $date, $body_font, 24, $body_color, true ), 'left', 0, 20, 320 );
        }
        if ( $time ) {
            $content .= $this->docx_paragraph_xml( $this->docx_text_run_xml( $time, $body_font, 24, $body_color, true ), 'left', 0, 80, 320 );
        }
        $venue = trim( (string) $event->venue . ( $event->venue && $event->address ? ', ' : '' ) . (string) $event->address );
        if ( $venue ) {
            // Keep the venue and address visible, but do not add a map hyperlink.
            $content .= $this->docx_paragraph_xml( $this->docx_text_run_xml( $venue, $body_font, 24, $body_color ), 'left', 0, 260, 320 );
        }

        if ( $is_reminder && ( ! isset( $event->show_calendar_links ) || (int) $event->show_calendar_links ) ) {
            $calendar_runs = $this->docx_text_run_xml( 'Add to calendar: ', $body_font, 20, $body_color, true );
            $calendar_runs .= $this->docx_static_hyperlink_xml( 'Google Calendar', $this->google_calendar_url( $event ), $body_font, 20, $body_color, $relationships, $next_relationship_id );
            $calendar_runs .= $this->docx_text_run_xml( '  |  ', $body_font, 20, $body_color );
            $calendar_runs .= $this->docx_static_hyperlink_xml( 'Outlook / Microsoft 365', $this->outlook_calendar_url( $event ), $body_font, 20, $body_color, $relationships, $next_relationship_id );
            $calendar_runs .= $this->docx_text_run_xml( '  |  ', $body_font, 20, $body_color );
            $calendar_runs .= $this->docx_static_hyperlink_xml( 'Download .ics', $this->ics_url( $event ), $body_font, 20, $body_color, $relationships, $next_relationship_id );
            $content .= $this->docx_paragraph_xml( $calendar_runs, 'left', 0, 260, 300 );
        }

        $button_runs = $this->docx_static_hyperlink_xml( $button_label, $button_url, $button_font, 22, $button_text_color, $relationships, $next_relationship_id, true, false );
        $content .= '<w:tbl><w:tblPr><w:tblW w:w="3600" w:type="dxa"/><w:tblBorders><w:top w:val="nil"/><w:left w:val="nil"/><w:bottom w:val="nil"/><w:right w:val="nil"/><w:insideH w:val="nil"/><w:insideV w:val="nil"/></w:tblBorders></w:tblPr><w:tblGrid><w:gridCol w:w="3600"/></w:tblGrid><w:tr><w:tc><w:tcPr><w:tcW w:w="3600" w:type="dxa"/><w:shd w:val="clear" w:color="auto" w:fill="' . $button_bg . '"/><w:tcMar><w:top w:w="190" w:type="dxa"/><w:left w:w="250" w:type="dxa"/><w:bottom w:w="190" w:type="dxa"/><w:right w:w="250" w:type="dxa"/></w:tcMar></w:tcPr>' . $this->docx_paragraph_xml( $button_runs, 'center', 0, 0, 280 ) . '</w:tc></w:tr></w:tbl>';

        if ( ! $is_reminder ) {
            $content .= $this->docx_html_blocks_xml( (string) ( $event->invitation_post_rsvp ?? '' ), $event, $body_font, 21, $body_color, $relationships, $next_relationship_id, 280, 160, 320 );
        }
        $signoff = ! empty( $event->email_signoff ) ? (string) $event->email_signoff : "Sincerely,\nThe team at the event organizer";
        $content .= $this->docx_html_blocks_xml( $signoff, $event, $body_font, 24, $body_color, $relationships, $next_relationship_id, 280, 100, 320 );

        $unsubscribe_settings = $this->legal_settings();
        if ( ! empty( $unsubscribe_settings['unsubscribe_enabled'] ) ) {
            $content .= $this->docx_paragraph_xml( $this->docx_static_hyperlink_xml( $unsubscribe_settings['unsubscribe_link_text'], $this->unsubscribe_page_url(), $body_font, 18, $body_color, $relationships, $next_relationship_id, false, false ), 'left', 180, 80, 260 );
        }

        $legal = $this->legal_settings()['email_disclaimer'];
        $legal_xml = $this->docx_html_blocks_xml( $legal, $event, $body_font, 17, $footer_text, $relationships, $next_relationship_id, 0, 70, 240 );

        $header_row = '<w:tr><w:tc><w:tcPr><w:tcW w:w="9000" w:type="dxa"/><w:shd w:val="clear" w:color="auto" w:fill="' . $header_bg . '"/><w:tcMar><w:top w:w="360" w:type="dxa"/><w:left w:w="480" w:type="dxa"/><w:bottom w:w="360" w:type="dxa"/><w:right w:w="480" w:type="dxa"/></w:tcMar></w:tcPr>' . $this->docx_paragraph_xml( $logo_runs, 'center', 0, 0, 280 ) . '</w:tc></w:tr>';
        $banner_row = '';
        if ( '' !== $banner_runs ) {
            $banner_row = '<w:tr><w:tc><w:tcPr><w:tcW w:w="9000" w:type="dxa"/><w:tcMar><w:top w:w="0" w:type="dxa"/><w:left w:w="0" w:type="dxa"/><w:bottom w:w="0" w:type="dxa"/><w:right w:w="0" w:type="dxa"/></w:tcMar></w:tcPr>' . $this->docx_paragraph_xml( $banner_runs, 'center', 0, 0, 240 ) . '</w:tc></w:tr>';
        }
        $content_row = '<w:tr><w:tc><w:tcPr><w:tcW w:w="9000" w:type="dxa"/><w:shd w:val="clear" w:color="auto" w:fill="' . $card_bg . '"/><w:tcMar><w:top w:w="540" w:type="dxa"/><w:left w:w="480" w:type="dxa"/><w:bottom w:w="540" w:type="dxa"/><w:right w:w="480" w:type="dxa"/></w:tcMar></w:tcPr>' . $content . '</w:tc></w:tr>';
        $footer_row = '<w:tr><w:tc><w:tcPr><w:tcW w:w="9000" w:type="dxa"/><w:shd w:val="clear" w:color="auto" w:fill="' . $footer_bg . '"/><w:tcMar><w:top w:w="270" w:type="dxa"/><w:left w:w="480" w:type="dxa"/><w:bottom w:w="270" w:type="dxa"/><w:right w:w="480" w:type="dxa"/></w:tcMar></w:tcPr>' . $legal_xml . '</w:tc></w:tr>';
        $card = '<w:tbl><w:tblPr><w:tblW w:w="9000" w:type="dxa"/><w:tblLayout w:type="fixed"/><w:tblBorders><w:top w:val="nil"/><w:left w:val="nil"/><w:bottom w:val="nil"/><w:right w:val="nil"/><w:insideH w:val="nil"/><w:insideV w:val="nil"/></w:tblBorders></w:tblPr><w:tblGrid><w:gridCol w:w="9000"/></w:tblGrid>' . $header_row . $banner_row . $content_row . $footer_row . '</w:tbl>';
        $body = '<w:tbl><w:tblPr><w:tblW w:w="10200" w:type="dxa"/><w:tblLayout w:type="fixed"/><w:jc w:val="center"/><w:tblBorders><w:top w:val="nil"/><w:left w:val="nil"/><w:bottom w:val="nil"/><w:right w:val="nil"/><w:insideH w:val="nil"/><w:insideV w:val="nil"/></w:tblBorders></w:tblPr><w:tblGrid><w:gridCol w:w="10200"/></w:tblGrid><w:tr><w:tc><w:tcPr><w:tcW w:w="10200" w:type="dxa"/><w:shd w:val="clear" w:color="auto" w:fill="' . $outer_bg . '"/><w:tcMar><w:top w:w="420" w:type="dxa"/><w:left w:w="600" w:type="dxa"/><w:bottom w:w="420" w:type="dxa"/><w:right w:w="600" w:type="dxa"/></w:tcMar></w:tcPr>' . $card . '</w:tc></w:tr></w:tbl>';

        $created = gmdate( 'Y-m-d\TH:i:s\Z' );
        $document_xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"><w:body>' . $body . '<w:sectPr><w:pgSz w:w="12240" w:h="24480"/><w:pgMar w:top="540" w:right="720" w:bottom="540" w:left="720" w:header="360" w:footer="360" w:gutter="0"/><w:cols w:space="720"/><w:docGrid w:linePitch="360"/></w:sectPr></w:body></w:document>';
        $styles_xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="' . $this->docx_xml_escape( $body_font ) . '" w:hAnsi="' . $this->docx_xml_escape( $body_font ) . '"/><w:sz w:val="24"/><w:szCs w:val="24"/></w:rPr></w:rPrDefault><w:pPrDefault><w:pPr><w:spacing w:after="160" w:line="320" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults><w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:qFormat/></w:style></w:styles>';
        $settings_xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:settings xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:mailMerge><w:mainDocumentType w:val="email"/><w:linkToQuery w:val="false"/></w:mailMerge><w:updateFields w:val="true"/><w:compat><w:compatSetting w:name="compatibilityMode" w:uri="http://schemas.microsoft.com/office/word" w:val="15"/></w:compat></w:settings>';
        $content_type_defaults = '';
        foreach ( $image_content_types as $extension => $mime_type ) {
            $content_type_defaults .= '<Default Extension="' . $this->docx_xml_escape( $extension ) . '" ContentType="' . $this->docx_xml_escape( $mime_type ) . '"/>';
        }
        $content_types = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>' . $content_type_defaults . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/><Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/><Override PartName="/word/settings.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.settings+xml"/><Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/><Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/></Types>';
        $root_rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/><Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/></Relationships>';
        $document_rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . implode( '', $relationships ) . '</Relationships>';
        $core_xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:dcmitype="http://purl.org/dc/dcmitype/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><dc:title>' . $this->docx_xml_escape( $event->title . ' Outlook mail merge ' . $document_label ) . '</dc:title><dc:creator>the event organizer</dc:creator><cp:lastModifiedBy>the event organizer</cp:lastModifiedBy><dcterms:created xsi:type="dcterms:W3CDTF">' . $created . '</dcterms:created><dcterms:modified xsi:type="dcterms:W3CDTF">' . $created . '</dcterms:modified></cp:coreProperties>';
        $app_xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties" xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes"><Application>Freedom of Assembly</Application><AppVersion>1.4</AppVersion></Properties>';

        $package_files = array_merge(
            array(
                '[Content_Types].xml'          => $content_types,
                '_rels/.rels'                  => $root_rels,
                'docProps/core.xml'            => $core_xml,
                'docProps/app.xml'             => $app_xml,
                'word/document.xml'            => $document_xml,
                'word/styles.xml'              => $styles_xml,
                'word/settings.xml'            => $settings_xml,
                'word/_rels/document.xml.rels' => $document_rels,
            ),
            $package_files
        );
        return $this->docx_zip_binary( $package_files );
    }

    public function handle_save_legal_settings() {
        $this->require_admin();
        check_admin_referer( 'freedomofassembly_save_legal_settings' );
        $defaults = $this->default_legal_settings();
        $settings = array(
            'privacy_url'             => esc_url_raw( wp_unslash( $_POST['privacy_url'] ?? '' ) ),
            'privacy_link_text'       => sanitize_text_field( wp_unslash( $_POST['privacy_link_text'] ?? '' ) ),
            'terms_url'               => esc_url_raw( wp_unslash( $_POST['terms_url'] ?? '' ) ),
            'terms_link_text'         => sanitize_text_field( wp_unslash( $_POST['terms_link_text'] ?? '' ) ),
            'group_website_url'       => esc_url_raw( wp_unslash( $_POST['group_website_url'] ?? '' ) ),
            'group_website_link_text' => sanitize_text_field( wp_unslash( $_POST['group_website_link_text'] ?? '' ) ),
            'unsubscribe_enabled'      => ! empty( $_POST['unsubscribe_enabled'] ) ? 1 : 0,
            'unsubscribe_link_text'    => sanitize_text_field( wp_unslash( $_POST['unsubscribe_link_text'] ?? '' ) ),
            'unsubscribe_heading'      => sanitize_text_field( wp_unslash( $_POST['unsubscribe_heading'] ?? '' ) ),
            'unsubscribe_intro'        => sanitize_textarea_field( wp_unslash( $_POST['unsubscribe_intro'] ?? '' ) ),
            'unsubscribe_notification_to' => sanitize_email( wp_unslash( $_POST['unsubscribe_notification_to'] ?? '' ) ),
            'email_disclaimer'        => sanitize_textarea_field( wp_unslash( $_POST['email_disclaimer'] ?? '' ) ),
        );
        foreach ( array( 'privacy_url', 'terms_url', 'group_website_url', 'privacy_link_text', 'terms_link_text', 'group_website_link_text', 'unsubscribe_link_text', 'unsubscribe_heading', 'unsubscribe_intro', 'unsubscribe_notification_to', 'email_disclaimer' ) as $key ) {
            if ( '' === $settings[ $key ] ) {
                $settings[ $key ] = $defaults[ $key ];
            }
        }
        update_option( self::OPTION_LEGAL_SETTINGS, $settings, false );
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-legal', array( 'freedomofassembly_message' => 'Global legal settings saved. Existing event-form privacy acknowledgments and future guest-facing communications now use the updated links and disclaimer.' ) ) );
        exit;
    }

    public function handle_save_email_settings() {
        $this->require_admin();
        check_admin_referer( 'freedomofassembly_save_email_settings' );
        $this->ensure_reminder_schema();
        $this->ensure_email_post_button_columns();
        $this->ensure_email_banner_columns();
        $this->ensure_multi_event_columns();
        $event_id = absint( isset( $_POST['event_id'] ) && is_string( $_POST['event_id'] ) ? wp_unslash( $_POST['event_id'] ) : '0' );
        $data = array(
            'email_logo_id'                   => isset( $_POST['email_logo_id'] ) ? absint( $_POST['email_logo_id'] ) : 0,
            'email_banner_id'                 => isset( $_POST['invitation_banner_id'] ) ? absint( $_POST['invitation_banner_id'] ) : 0,
            'invitation_banner_id'              => isset( $_POST['invitation_banner_id'] ) ? absint( $_POST['invitation_banner_id'] ) : 0,
            'confirmation_banner_id'            => isset( $_POST['confirmation_banner_id'] ) ? absint( $_POST['confirmation_banner_id'] ) : 0,
            'reminder_banner_id'                => isset( $_POST['reminder_banner_id'] ) ? absint( $_POST['reminder_banner_id'] ) : 0,
            'email_logo_max_width'             => isset( $_POST['email_logo_max_width'] ) ? max( 80, min( 400, absint( $_POST['email_logo_max_width'] ) ) ) : 250,
            'email_banner_alt_text'            => isset( $_POST['invitation_banner_alt_text'] ) ? sanitize_text_field( wp_unslash( $_POST['invitation_banner_alt_text'] ) ) : '',
            'invitation_banner_alt_text'       => isset( $_POST['invitation_banner_alt_text'] ) ? sanitize_text_field( wp_unslash( $_POST['invitation_banner_alt_text'] ) ) : '',
            'confirmation_banner_alt_text'     => isset( $_POST['confirmation_banner_alt_text'] ) ? sanitize_text_field( wp_unslash( $_POST['confirmation_banner_alt_text'] ) ) : '',
            'reminder_banner_alt_text'         => isset( $_POST['reminder_banner_alt_text'] ) ? sanitize_text_field( wp_unslash( $_POST['reminder_banner_alt_text'] ) ) : '',
            'invitation_subject'              => sanitize_text_field( isset( $_POST['invitation_subject'] ) && is_string( $_POST['invitation_subject'] ) ? wp_unslash( $_POST['invitation_subject'] ) : '' ),
            'invitation_heading'              => sanitize_text_field( isset( $_POST['invitation_heading'] ) && is_string( $_POST['invitation_heading'] ) ? wp_unslash( $_POST['invitation_heading'] ) : '' ),
            'invitation_greeting_mode'        => in_array( (isset($_POST['invitation_greeting_mode']) && is_string($_POST['invitation_greeting_mode']) ? sanitize_key(wp_unslash($_POST['invitation_greeting_mode'])) : ''), array( 'none', 'first_name', 'custom' ), true ) ? sanitize_key( $_POST['invitation_greeting_mode'] ) : 'first_name',
            'invitation_greeting'             => sanitize_text_field( wp_unslash( $_POST['invitation_greeting'] ?? '{first_name},' ) ),
            'invitation_body'                 => wp_kses_post( isset( $_POST['invitation_body'] ) && is_string( $_POST['invitation_body'] ) ? wp_unslash( $_POST['invitation_body'] ) : '' ),
            'invitation_post_rsvp'            => wp_kses_post( wp_unslash( $_POST['invitation_post_rsvp'] ?? '' ) ),
            'invitation_button_text'           => isset( $_POST['invitation_button_text'] ) ? sanitize_text_field( wp_unslash( $_POST['invitation_button_text'] ) ) : 'RSVP',
            'confirmation_subject'            => sanitize_text_field( isset( $_POST['confirmation_subject'] ) && is_string( $_POST['confirmation_subject'] ) ? wp_unslash( $_POST['confirmation_subject'] ) : '' ),
            'confirmation_heading'            => sanitize_text_field( isset( $_POST['confirmation_heading'] ) && is_string( $_POST['confirmation_heading'] ) ? wp_unslash( $_POST['confirmation_heading'] ) : '' ),
            'confirmation_greeting_mode'      => in_array( (isset($_POST['confirmation_greeting_mode']) && is_string($_POST['confirmation_greeting_mode']) ? sanitize_key(wp_unslash($_POST['confirmation_greeting_mode'])) : ''), array( 'none', 'first_name', 'custom' ), true ) ? sanitize_key( $_POST['confirmation_greeting_mode'] ) : 'none',
            'confirmation_greeting'           => sanitize_text_field( wp_unslash( $_POST['confirmation_greeting'] ?? '{first_name},' ) ),
            'confirmation_body'               => wp_kses_post( isset( $_POST['confirmation_body'] ) && is_string( $_POST['confirmation_body'] ) ? wp_unslash( $_POST['confirmation_body'] ) : '' ),
            'confirmation_instructions'       => wp_kses_post( wp_unslash( $_POST['confirmation_instructions'] ?? '' ) ),
            'confirmation_post_rsvp'          => wp_kses_post( wp_unslash( $_POST['confirmation_post_rsvp'] ?? '' ) ),
            'confirmation_button_text'         => isset( $_POST['confirmation_button_text'] ) ? sanitize_text_field( wp_unslash( $_POST['confirmation_button_text'] ) ) : 'View or change RSVP',
            'reminder_subject'                 => isset( $_POST['reminder_subject'] ) ? sanitize_text_field( wp_unslash( $_POST['reminder_subject'] ) ) : 'Reminder: {event_name} — {event_date}',
            'reminder_heading'                 => isset( $_POST['reminder_heading'] ) ? sanitize_text_field( wp_unslash( $_POST['reminder_heading'] ) ) : 'A reminder about {event_name}',
            'reminder_body'                    => isset( $_POST['reminder_body'] ) ? wp_kses_post( wp_unslash( $_POST['reminder_body'] ) ) : '',
            'reminder_button_text'             => isset( $_POST['reminder_button_text'] ) ? sanitize_text_field( wp_unslash( $_POST['reminder_button_text'] ) ) : 'View or change RSVP',
            'email_signoff'                   => wp_kses_post( isset( $_POST['email_signoff'] ) && is_string( $_POST['email_signoff'] ) ? wp_unslash( $_POST['email_signoff'] ) : '' ),
            'reply_to_email'                   => isset( $_POST['reply_to_email'] ) ? sanitize_email( wp_unslash( $_POST['reply_to_email'] ) ) : '',
            'reply_to_name'                    => isset( $_POST['reply_to_name'] ) ? sanitize_text_field( wp_unslash( $_POST['reply_to_name'] ) ) : 'Freedom of Assembly',
            'batch_size'                       => isset( $_POST['batch_size'] ) ? max( 1, min( 100, absint( $_POST['batch_size'] ) ) ) : 20,
            'batch_interval_minutes'           => isset( $_POST['batch_interval_minutes'] ) ? max( 1, min( 1440, absint( $_POST['batch_interval_minutes'] ) ) ) : 10,
            'batch_daily_limit'                => isset( $_POST['batch_daily_limit'] ) ? max( 1, min( 2000, absint( $_POST['batch_daily_limit'] ) ) ) : 300,
            'email_outer_background_color'    => sanitize_hex_color( isset( $_POST['email_outer_background_color'] ) && is_string( $_POST['email_outer_background_color'] ) ? wp_unslash( $_POST['email_outer_background_color'] ) : '' ) ?: '#f2f4f6',
            'email_card_background_color'     => sanitize_hex_color( isset( $_POST['email_card_background_color'] ) && is_string( $_POST['email_card_background_color'] ) ? wp_unslash( $_POST['email_card_background_color'] ) : '' ) ?: '#ffffff',
            'email_header_background_color'   => sanitize_hex_color( isset( $_POST['email_header_background_color'] ) && is_string( $_POST['email_header_background_color'] ) ? wp_unslash( $_POST['email_header_background_color'] ) : '' ) ?: '#061c2b',
            'email_header_text_color'         => sanitize_hex_color( isset( $_POST['email_header_text_color'] ) && is_string( $_POST['email_header_text_color'] ) ? wp_unslash( $_POST['email_header_text_color'] ) : '' ) ?: '#ffffff',
            'email_heading_color'             => sanitize_hex_color( isset( $_POST['email_heading_color'] ) && is_string( $_POST['email_heading_color'] ) ? wp_unslash( $_POST['email_heading_color'] ) : '' ) ?: '#061c2b',
            'email_body_text_color'           => sanitize_hex_color( isset( $_POST['email_body_text_color'] ) && is_string( $_POST['email_body_text_color'] ) ? wp_unslash( $_POST['email_body_text_color'] ) : '' ) ?: '#263746',
            'email_button_background_color'   => sanitize_hex_color( isset( $_POST['email_button_background_color'] ) && is_string( $_POST['email_button_background_color'] ) ? wp_unslash( $_POST['email_button_background_color'] ) : '' ) ?: '#00aacc',
            'email_button_hover_color'        => sanitize_hex_color( isset( $_POST['email_button_hover_color'] ) && is_string( $_POST['email_button_hover_color'] ) ? wp_unslash( $_POST['email_button_hover_color'] ) : '' ) ?: '#008fa8',
            'email_button_text_color'         => sanitize_hex_color( isset( $_POST['email_button_text_color'] ) && is_string( $_POST['email_button_text_color'] ) ? wp_unslash( $_POST['email_button_text_color'] ) : '' ) ?: '#ffffff',
            'email_divider_color'             => sanitize_hex_color( isset( $_POST['email_divider_color'] ) && is_string( $_POST['email_divider_color'] ) ? wp_unslash( $_POST['email_divider_color'] ) : '' ) ?: '#d9e1e5',
            'email_footer_background_color'   => sanitize_hex_color( isset( $_POST['email_footer_background_color'] ) && is_string( $_POST['email_footer_background_color'] ) ? wp_unslash( $_POST['email_footer_background_color'] ) : '' ) ?: '#eef1f3',
            'email_footer_text_color'         => sanitize_hex_color( isset( $_POST['email_footer_text_color'] ) && is_string( $_POST['email_footer_text_color'] ) ? wp_unslash( $_POST['email_footer_text_color'] ) : '' ) ?: '#576672',
            'email_heading_font'              => array_key_exists( (isset($_POST['email_heading_font']) && is_string($_POST['email_heading_font']) ? sanitize_key(wp_unslash($_POST['email_heading_font'])) : ''), $this->font_presets() ) && 'site' !== sanitize_key( $_POST['email_heading_font'] ) ? sanitize_key( $_POST['email_heading_font'] ) : 'sans',
            'email_body_font'                 => array_key_exists( (isset($_POST['email_body_font']) && is_string($_POST['email_body_font']) ? sanitize_key(wp_unslash($_POST['email_body_font'])) : ''), $this->font_presets() ) && 'site' !== sanitize_key( $_POST['email_body_font'] ) ? sanitize_key( $_POST['email_body_font'] ) : 'sans',
            'email_button_font'               => array_key_exists( (isset($_POST['email_button_font']) && is_string($_POST['email_button_font']) ? sanitize_key(wp_unslash($_POST['email_button_font'])) : ''), $this->font_presets() ) && 'site' !== sanitize_key( $_POST['email_button_font'] ) ? sanitize_key( $_POST['email_button_font'] ) : 'sans',
            'updated_at'                      => current_time( 'mysql' ),
        );
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
        $updated = $wpdb->update( $this->events_table, $data, array( 'id' => $event_id ) );
        $args = array( 'event_id' => $event_id );
        if ( false === $updated ) {
            $args['freedomofassembly_message'] = 'The email settings could not be saved. Please try again or review the WordPress database error log.';
            $args['freedomofassembly_error']   = 1;
        } else {
            $args['freedomofassembly_message'] = 'Email settings saved.';
        }
        wp_safe_redirect( false === $updated ? $this->admin_url_for('freedomofassembly-emails',$args) : $this->foa_continue_destination($event_id,'freedomofassembly-emails',$args) );
        exit;
    }

    public function handle_send_test_email() {
        $this->require_admin();
        check_admin_referer( 'freedomofassembly_send_test_email' );
        $event_id = absint( isset( $_POST['event_id'] ) && is_string( $_POST['event_id'] ) ? wp_unslash( $_POST['event_id'] ) : '0' );
        $event = $this->get_event( $event_id );
        $email = sanitize_email( isset( $_POST['test_email'] ) && is_string( $_POST['test_email'] ) ? wp_unslash( $_POST['test_email'] ) : '' );
        $type = sanitize_key( isset( $_POST['email_type'] ) && is_string( $_POST['email_type'] ) ? wp_unslash( $_POST['email_type'] ) : '' );
        if ( ! $event || 'published' !== $event->status || ! is_email( $email ) ) {
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-emails', array( 'event_id' => $event_id, 'freedomofassembly_message' => 'Enter a valid test email address.', 'freedomofassembly_error' => 1 ) ) );
            exit;
        }
        $sample_invitee = (object) array(
            'first_name'          => 'Alex',
            'last_name'           => 'Morgan',
            'organization'        => 'Example Aviation',
            'updated_first_name'  => '',
            'updated_last_name'   => '',
            'updated_organization'=> '',
            'email'               => $email,
        );
        if ( 'reminder' === $type ) {
            $calendar_links = array( 'Google Calendar' => $this->google_calendar_url( $event ), 'Outlook / Microsoft 365' => $this->outlook_calendar_url( $event ), 'Download .ics' => $this->ics_url( $event ) );
            $html = $this->email_shell( $event->reminder_heading ?? 'A reminder about {event_name}', $event->reminder_body ?? '', $event, $event->reminder_button_text ?? 'View or change RSVP', $this->event_page_url( $event ), true, $sample_invitee, '', $calendar_links, '', true, 'reminder' );
            $subject = '[TEST] ' . $this->replace_email_tokens( $event->reminder_subject ?? 'Reminder: {event_name} — {event_date}', $event, $sample_invitee, 'text' );
        } elseif ( 'confirmation' === $type ) {
            $button_text = ! empty( $event->confirmation_button_text ) ? $event->confirmation_button_text : 'View or change RSVP';
            $instructions = ! empty( $event->confirmation_instructions ) ? $event->confirmation_instructions : 'Add the event to your calendar below. Should your plans change, use the View or change RSVP link or contact us at {reply_to_email}.';
            $post_actions = wp_kses_post( $instructions );
            if ( ! empty( $event->confirmation_post_rsvp ) ) { $post_actions .= "

" . wp_kses_post( $event->confirmation_post_rsvp ); }
            $calendar_links = array( 'Google Calendar' => $this->google_calendar_url( $event ), 'Outlook / Microsoft 365' => $this->outlook_calendar_url( $event ), 'Download .ics' => $this->ics_url( $event ) );
            $greeting = $this->email_greeting_html( $event, $sample_invitee, 'confirmation' );
            $html = $this->email_shell( $event->confirmation_heading, $event->confirmation_body, $event, $button_text, $this->event_page_url( $event ), true, $sample_invitee, $post_actions, $calendar_links, $greeting, false, 'confirmation' );
            $subject = '[TEST] ' . $this->replace_email_tokens( $event->confirmation_subject, $event, $sample_invitee, 'text' );
        } else {
            $test_body = wp_kses_post( (string) $event->invitation_body );
            $greeting = $this->email_greeting_html( $event, $sample_invitee, 'invitation' );
            $button_text = ! empty( $event->invitation_button_text ) ? $event->invitation_button_text : 'RSVP';
            $html = $this->email_shell( $event->invitation_heading, $test_body, $event, $button_text, $this->event_page_url( $event ), false, $sample_invitee, $event->invitation_post_rsvp ?? '', array(), $greeting, true, 'invitation' );
            $subject = '[TEST] ' . $this->replace_email_tokens( $event->invitation_subject, $event, $sample_invitee, 'text' );
        }
        $sent = $this->alpha_mail( $email, $subject, $html, $this->mail_headers( $event ) );
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-emails', array( 'event_id' => $event_id, 'freedomofassembly_message' => $sent ? 'Test email handed to WordPress mail successfully.' : 'WordPress reported that the test email could not be sent.', 'freedomofassembly_error' => $sent ? 0 : 1 ) ) );
        exit;
    }

    public function handle_send_invitation() {
        $this->require_attendee_access();
        $invitee_id = absint( isset( $_POST['invitee_id'] ) && is_string( $_POST['invitee_id'] ) ? wp_unslash( $_POST['invitee_id'] ) : '0' );
        check_admin_referer( 'freedomofassembly_send_invitation_' . $invitee_id );
        $event_id = absint( isset( $_POST['event_id'] ) && is_string( $_POST['event_id'] ) ? wp_unslash( $_POST['event_id'] ) : '0' );
        $this->require_attendee_access($event_id);
        global $wpdb;
        $event = $this->get_event( $event_id );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
        $invitee = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d AND event_id = %d", $this->invitees_table, $invitee_id, $event_id ) );
        $suppressed = $invitee && $this->is_globally_suppressed( $invitee->email );
        $sent = $event && $invitee && ! $suppressed ? $this->send_invitation_email( $event, $invitee ) : false;
        $message = $sent ? 'Invitation email handed to WordPress mail successfully.' : ( $suppressed ? 'Invitation blocked because this address is globally unsubscribed.' : 'Invitation could not be sent.' );
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-invitees', array( 'event_id' => $event_id, 'freedomofassembly_message' => $message, 'freedomofassembly_error' => $sent ? 0 : 1 ) ) );
        exit;
    }

    private function clear_scheduled_queue_run( $event_id ) {
        wp_clear_scheduled_hook(self::CRON_HOOK, [(int)$event_id]);
    }

    private function schedule_queue_run( $event_id, $delay_seconds = 30 ) {
        $event_id = (int) $event_id;
        if ( ! wp_next_scheduled( self::CRON_HOOK, array( $event_id ) ) ) {
            wp_schedule_single_event( time() + max( 5, (int) $delay_seconds ), self::CRON_HOOK, array( $event_id ) );
        }
    }

    public function handle_queue_invitations() {
        $this->require_attendee_access();
        check_admin_referer( 'freedomofassembly_queue_invitations' );
        $event_id = absint( isset( $_POST['event_id'] ) && is_string( $_POST['event_id'] ) ? wp_unslash( $_POST['event_id'] ) : '0' );
        $this->require_attendee_access($event_id);
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
        $wpdb->query( $wpdb->prepare( "UPDATE %i i SET i.invitation_queued = 1, i.invitation_attempts = 0, i.invitation_last_error = NULL, i.updated_at = %s WHERE i.event_id = %d AND i.active = 1 AND i.invitation_sent = 0 AND NOT EXISTS (SELECT 1 FROM %i s WHERE s.email_normalized = i.email_normalized AND s.active = 1)", $this->invitees_table, current_time( 'mysql' ), $event_id, $this->suppressions_table ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
        $wpdb->update( $this->events_table, array( 'invitation_queue_status' => 'running', 'invitation_queue_started_at' => current_time( 'mysql' ), 'updated_at' => current_time( 'mysql' ) ), array( 'id' => $event_id ) );
        $this->clear_scheduled_queue_run( $event_id );
        $this->schedule_queue_run( $event_id, 5 );
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-emails', array( 'event_id' => $event_id, 'freedomofassembly_message' => 'All unsent active invitees were queued. The first batch is scheduled.' ) ) );
        exit;
    }

    public function handle_pause_invitation_queue() {
        $this->require_attendee_access();
        check_admin_referer( 'freedomofassembly_pause_invitation_queue' );
        $event_id = absint( isset( $_POST['event_id'] ) && is_string( $_POST['event_id'] ) ? wp_unslash( $_POST['event_id'] ) : '0' );
        $this->require_attendee_access($event_id);
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
        $wpdb->update( $this->events_table, array( 'invitation_queue_status' => 'paused', 'updated_at' => current_time( 'mysql' ) ), array( 'id' => $event_id ) );
        $this->clear_scheduled_queue_run( $event_id );
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-emails', array( 'event_id' => $event_id, 'freedomofassembly_message' => 'Invitation queue paused.' ) ) );
        exit;
    }

    public function handle_resume_invitation_queue() {
        $this->require_attendee_access();
        check_admin_referer( 'freedomofassembly_resume_invitation_queue' );
        $event_id = absint( isset( $_POST['event_id'] ) && is_string( $_POST['event_id'] ) ? wp_unslash( $_POST['event_id'] ) : '0' );
        $this->require_attendee_access($event_id);
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
        $wpdb->update( $this->events_table, array( 'invitation_queue_status' => 'running', 'updated_at' => current_time( 'mysql' ) ), array( 'id' => $event_id ) );
        $this->clear_scheduled_queue_run( $event_id );
        $this->schedule_queue_run( $event_id, 5 );
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-emails', array( 'event_id' => $event_id, 'freedomofassembly_message' => 'Invitation queue resumed.' ) ) );
        exit;
    }

    public function handle_clear_invitation_queue() {
        $this->require_attendee_access();
        check_admin_referer( 'freedomofassembly_clear_invitation_queue' );
        $event_id = absint( isset( $_POST['event_id'] ) && is_string( $_POST['event_id'] ) ? wp_unslash( $_POST['event_id'] ) : '0' );
        $this->require_attendee_access($event_id);
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
        $wpdb->query( $wpdb->prepare( "UPDATE %i SET invitation_queued = 0, updated_at = %s WHERE event_id = %d AND invitation_sent = 0", $this->invitees_table, current_time( 'mysql' ), $event_id ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
        $wpdb->update( $this->events_table, array( 'invitation_queue_status' => 'idle', 'updated_at' => current_time( 'mysql' ) ), array( 'id' => $event_id ) );
        $this->clear_scheduled_queue_run( $event_id );
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-emails', array( 'event_id' => $event_id, 'freedomofassembly_message' => 'Invitation queue cleared.' ) ) );
        exit;
    }

    public function handle_run_invitation_batch() {
        $this->require_attendee_access();
        check_admin_referer( 'freedomofassembly_run_invitation_batch' );
        $event_id = absint( isset( $_POST['event_id'] ) && is_string( $_POST['event_id'] ) ? wp_unslash( $_POST['event_id'] ) : '0' );
        $this->require_attendee_access($event_id);
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
        $wpdb->update( $this->events_table, array( 'invitation_queue_status' => 'running', 'updated_at' => current_time( 'mysql' ) ), array( 'id' => $event_id ) );
        $this->clear_scheduled_queue_run( $event_id );
        $result = $this->process_invitation_queue( $event_id, true );
        $message = !empty($result['busy']) ? 'A batch is already running. Please retry later.' : (!empty($result['paused']) ? 'Batch paused. Check Mail Safety and the event status.' : (is_array( $result ) ? sprintf( 'Batch run complete: %d handed to the mailer, %d failed, %d remain queued.', (int) $result['sent'], (int) $result['failed'], (int) $result['remaining'] ) : 'Batch run completed.'));
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-emails', array( 'event_id' => $event_id, 'freedomofassembly_message' => $message ) ) );
        exit;
    }

    public function process_invitation_queue( $event_id, $manual = false ) {
        $event_id = absint($event_id);
        if (!$event_id || 'live' !== $this->alpha_mail_mode()) return ['sent'=>0,'failed'=>0,'remaining'=>0,'paused'=>true];
        global $wpdb;
        $lock = 'foa_mail_' . substr(hash('sha256', $this->events_table . ':' . $event_id),0,48);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Database advisory locks and SQL transactions are connection-scoped operations, not cacheable data.
        if ('1' !== (string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock))) {
            $this->schedule_queue_run($event_id,60);
            return ['sent'=>0,'failed'=>0,'remaining'=>0,'busy'=>true];
        }
        try {
            return $this->foa_run_locked_batch($event_id,$manual);
        } finally {
            $this->foa_event_unlock($lock);
        }
    }

    private function foa_run_locked_batch( $event_id, $manual ) {
        if ( 'live' !== $this->alpha_mail_mode() ) { return array( 'sent'=>0, 'failed'=>0, 'remaining'=>0, 'paused'=>true ); }
        $event_id = absint( $event_id );
        $event = $this->get_event( $event_id );
        if ( ! $event || 'published' !== $event->status || 'running' !== $event->invitation_queue_status ) {
            return array( 'sent' => 0, 'failed' => 0, 'remaining' => 0 );
        }

        global $wpdb;
        $batch_size = max( 1, min( 100, (int) $event->batch_size ) );
        $daily_limit = max( 1, min( 2000, (int) $event->batch_daily_limit ) );
        $interval = max( 1, min( 1440, (int) $event->batch_interval_minutes ) );
        $since = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - DAY_IN_SECONDS );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
        $sent_last_24 = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE event_id = %d AND invitation_sent = 1 AND (invitation_sent_method <> 'outlook' OR invitation_sent_method IS NULL) AND invitation_sent_at >= %s", $this->invitees_table, $event_id, $since ) );
        $allowance = max( 0, $daily_limit - $sent_last_24 );

        if ( 0 === $allowance ) {
            if ( ! $manual ) {
                $this->schedule_queue_run( $event_id, HOUR_IN_SECONDS );
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
            return array( 'sent' => 0, 'failed' => 0, 'remaining' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i i WHERE i.event_id = %d AND i.active = 1 AND i.invitation_queued = 1 AND i.invitation_sent = 0 AND NOT EXISTS (SELECT 1 FROM %i s WHERE s.email_normalized = i.email_normalized AND s.active = 1)", $this->invitees_table, $event_id, $this->suppressions_table ) ) );
        }

        $limit = min( $batch_size, $allowance );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
        $invitees = $wpdb->get_results( $wpdb->prepare( "SELECT i.* FROM %i i WHERE i.event_id = %d AND i.active = 1 AND i.invitation_queued = 1 AND i.invitation_sent = 0 AND i.invitation_attempts < 3 AND NOT EXISTS (SELECT 1 FROM %i s WHERE s.email_normalized = i.email_normalized AND s.active = 1) ORDER BY id ASC LIMIT %d", $this->invitees_table, $event_id, $this->suppressions_table, $limit ) );
        $sent = 0;
        $failed = 0;

        foreach ( $invitees as $invitee ) {
            $current = $this->get_event($event_id);
            if ('live' !== $this->alpha_mail_mode() || !$current || 'published' !== $current->status || 'running' !== $current->invitation_queue_status) break;
            // Honor a recent pause, cancellation, suppression, manual send or removal.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
            $invitee = $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id = %d AND event_id = %d AND active = 1 AND invitation_queued = 1 AND invitation_sent = 0 AND invitation_attempts < 3", $this->invitees_table, $invitee->id,$event_id));
            if (!$invitee || $this->is_globally_suppressed($invitee->email)) continue;
            $attempts = (int) $invitee->invitation_attempts + 1;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
            $wpdb->update( $this->invitees_table, array( 'invitation_attempts' => $attempts, 'invitation_last_attempt_at' => current_time( 'mysql' ), 'updated_at' => current_time( 'mysql' ) ), array( 'id' => (int) $invitee->id ) );
            if ( $this->send_invitation_email( $event, $invitee ) ) {
                $sent++;
            } else {
                $failed++;
                $stop_queueing = $attempts >= 3 ? 0 : 1;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
                $wpdb->update( $this->invitees_table, array( 'invitation_queued' => $stop_queueing, 'invitation_last_error' => 'WordPress mailer reported that the message could not be accepted.', 'updated_at' => current_time( 'mysql' ) ), array( 'id' => (int) $invitee->id ) );
            }
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
        $remaining = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i i WHERE i.event_id = %d AND i.active = 1 AND i.invitation_queued = 1 AND i.invitation_sent = 0 AND i.invitation_attempts < 3 AND NOT EXISTS (SELECT 1 FROM %i s WHERE s.email_normalized = i.email_normalized AND s.active = 1)", $this->invitees_table, $event_id, $this->suppressions_table ) );
        $current = $this->get_event($event_id);
        if ('live' !== $this->alpha_mail_mode() || !$current || 'published' !== $current->status || 'running' !== $current->invitation_queue_status)
            return ['sent'=>$sent,'failed'=>$failed,'remaining'=>$remaining,'paused'=>true];
        if ( $remaining > 0 ) {
            if ( ! $manual ) {
                $this->schedule_queue_run( $event_id, $interval * MINUTE_IN_SECONDS );
            } else {
                $this->schedule_queue_run( $event_id, $interval * MINUTE_IN_SECONDS );
            }
        } else {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
            $failed_remaining = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE event_id = %d AND active = 1 AND invitation_sent = 0 AND invitation_attempts >= 3", $this->invitees_table, $event_id ) );
            $status = $failed_remaining > 0 ? 'completed_with_errors' : 'completed';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Mail delivery and reminder history are written or checked against current plugin-owned guest and queue tables.
            $wpdb->update( $this->events_table, array( 'invitation_queue_status' => $status, 'updated_at' => current_time( 'mysql' ) ), array( 'id' => $event_id, 'invitation_queue_status'=>'running' ) );
            $this->clear_scheduled_queue_run( $event_id );
        }

        return array( 'sent' => $sent, 'failed' => $failed, 'remaining' => $remaining );
    }

    private function registration_field_material_hash( $field ) {
        $material = array(
            'label' => sanitize_text_field( $field['label'] ?? '' ),
            'type' => sanitize_key( $field['type'] ?? 'text' ),
            'help' => sanitize_text_field( $field['help'] ?? '' ),
            'required' => ! empty( $field['required'] ) ? 1 : 0,
            'attending_only' => ! empty( $field['attending_only'] ) ? 1 : 0,
            'options' => isset( $field['options'] ) && is_array( $field['options'] ) ? array_values( $field['options'] ) : array(),
        );
        return hash( 'sha256', wp_json_encode( $material ) );
    }

    private function apply_registration_field_compliance( $event, $fields ) {
        $old = $this->registration_fields( $event );
        $old_by_key = array();
        foreach ( $old as $field ) { if ( 'notice' !== ( $field['type'] ?? '' ) ) { $old_by_key[ sanitize_key( $field['key'] ?? '' ) ] = $field; } }
        $changed = array();
        foreach ( $fields as &$field ) {
            if ( 'notice' === ( $field['type'] ?? '' ) ) { continue; }
            $key = sanitize_key( $field['key'] ?? '' );
            $hash = $this->registration_field_material_hash( $field );
            $prior = $old_by_key[ $key ] ?? null;
            if ( ! $prior || $hash !== $this->registration_field_material_hash( $prior ) ) { $changed[] = $key; }
            elseif ( isset( $prior['compliance'] ) ) { $field['compliance'] = $prior['compliance']; }
        }
        unset( $field );
        if ( ! empty( $changed ) ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only called by the nonce-protected event and field save handlers.
            if ( empty( $_POST['freedomofassembly_field_compliance_confirmed'] ) ) { return new WP_Error( 'compliance_required', 'Confirm the permitted-information checklist before saving new or materially changed registration fields.' ); }
            $user = wp_get_current_user();
            $stamp = array( 'user_id'=>(int)$user->ID, 'user_login'=>$user->user_login, 'display_name'=>$user->display_name, 'confirmed_at'=>current_time('mysql'), 'event_id'=>(int)$event->id );
            foreach ( $fields as &$field ) { if ( in_array( sanitize_key( $field['key'] ?? '' ), $changed, true ) ) { $field['compliance'] = $stamp + array( 'field_hash'=>$this->registration_field_material_hash($field) ); } }
            unset( $field );
            $audit = get_option( 'gatherflow_registration_field_compliance_audit', array() ); if ( ! is_array( $audit ) ) { $audit=array(); }
            foreach ( $fields as $field ) { if ( in_array( sanitize_key( $field['key'] ?? '' ), $changed, true ) ) { $audit[] = $stamp + array( 'field_key'=>$field['key'], 'field_label'=>$field['label'], 'field_type'=>$field['type'], 'field_hash'=>$this->registration_field_material_hash($field) ); } }
            if ( count($audit)>500 ) { $audit=array_slice($audit,-500); } update_option( 'gatherflow_registration_field_compliance_audit', $audit, false );
        }
        return $fields;
    }

    private function sanitize_registration_fields_request( $rows ) {
        $rows = is_array( $rows ) ? wp_unslash( $rows ) : array();
        $fields = array();
        $seen = array();
        foreach ( $rows as $row ) {
            if (!is_array($row)) continue;
            $type = isset($row['type']) && is_string($row['type']) ? sanitize_key($row['type']) : 'text';
            $label = sanitize_text_field( $row['label'] ?? ( 'notice' === $type ? 'Notice' : '' ) );
            if ( ! $label ) { continue; }
            $key = sanitize_key( $row['key'] ?? '' );
            if ( ! $key ) { $key = sanitize_title( $label ); }
            $base = $key;
            $n = 2;
            while ( isset( $seen[ $key ] ) ) { $key = $base . '_' . $n++; }
            $seen[ $key ] = 1;
            $allowed = array( 'text','textarea','email','secondary_email','tel','address','number','date','time','select','radio','checkboxes','notice' );
            if ( ! in_array( $type, $allowed, true ) ) { $type = 'text'; }
            $options = array();
            if ( ! empty( $row['options'] ) ) {
                if ( is_array( $row['options'] ) ) { $options = array_values( array_filter( array_map( 'sanitize_text_field', $row['options'] ) ) ); }
                elseif (is_string($row['options'])) { $options = array_values( array_filter( array_map( 'sanitize_text_field', preg_split( '/\r\n|\r|\n/', $row['options'] ) ) ) ); }
            }
            $notice_names = array();
            if ( 'notice' === $type && ! empty( $row['notice_names'] ) && is_array( $row['notice_names'] ) ) {
                $notice_names = array_values( array_map( 'sanitize_text_field', $row['notice_names'] ) );
                $notice_names = array_slice( $notice_names, 0, count( $options ) );
            }
            $fields[] = array(
                'key' => $key,
                'label' => $label,
                'type' => $type,
                'help' => sanitize_text_field( $row['help'] ?? '' ),
                'required' => ! empty( $row['required'] ) ? 1 : 0,
                'attending_only' => ! empty( $row['attending_only'] ) ? 1 : 0,
                'options' => $options,
                'notice_names' => $notice_names,
            );
        }
        return $fields;
    }

    public function handle_save_registration_fields() {
        $this->require_admin();
        check_admin_referer( 'freedomofassembly_save_registration_fields' );
        $event_id = absint( $_POST['event_id'] ?? 0 );
        $event = $this->get_event( $event_id );
        if ( ! $event ) { wp_die( 'Event not found.' ); }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- The dedicated field sanitizer unslashes and sanitizes each allowed field.
        $fields = $this->sanitize_registration_fields_request( $_POST['fields'] ?? array() );
        $fields = $this->apply_registration_field_compliance( $event, $fields );
        if ( is_wp_error( $fields ) ) { wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-event', array( 'event_id'=>$event_id, 'freedomofassembly_message'=>$fields->get_error_message(), 'freedomofassembly_error'=>1 ) ) . '#freedomofassembly-additional-registration-fields' ); exit; }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
        $wpdb->update(
            $this->events_table,
            array(
                'additional_fields_enabled' => ! empty( $_POST['additional_fields_enabled'] ) ? 1 : 0,
                'registration_fields' => wp_json_encode( $fields ),
                'updated_at' => current_time( 'mysql' ),
            ),
            array( 'id' => $event_id ),
            array( '%d','%s','%s' ),
            array( '%d' )
        );
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-event', array( 'event_id' => $event_id, 'freedomofassembly_message' => 'Registration fields saved.' ) ) . '#freedomofassembly-additional-registration-fields' );
        exit;
    }

    public function handle_add_event_user() {
        if ( ! current_user_can( self::USER_ACCESS_CAPABILITY ) ) { wp_die( 'You do not have permission to manage event users.' ); }
        check_admin_referer( 'freedomofassembly_add_event_user' );

        $actor = wp_get_current_user();
        $allowed_roles = $this->allowed_event_roles_for_actor( $actor );
        $role = isset( $_POST['event_role'] ) ? sanitize_key( wp_unslash( $_POST['event_role'] ) ) : '';
        $email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
        $first_name = isset( $_POST['first_name'] ) && is_string( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['first_name'] ) ) : '';
        $last_name = isset( $_POST['last_name'] ) && is_string( $_POST['last_name'] ) ? sanitize_text_field( wp_unslash( $_POST['last_name'] ) ) : '';
        if ( ! is_email( $email ) || ! isset( $allowed_roles[ $role ] ) ) {
            wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-users', array( 'freedomofassembly_message' => 'Please provide a valid email address and an Event role you are permitted to assign.', 'freedomofassembly_error' => 1 ) ) );
            exit;
        }

        $assignment_ids = isset( $_POST['coordinator_event_ids'] ) ? array_values( array_unique( array_filter( array_map( 'absint', (array) wp_unslash( $_POST['coordinator_event_ids'] ) ) ) ) ) : array();
        if ( 'events_coordinator' === $role ) {
            $allowed_event_ids = array_map( static function( $event ) { return (int) $event->id; }, $this->coordinator_assignment_choices_for_actor( $actor ) );
            $assignment_ids = array_values( array_intersect( $assignment_ids, $allowed_event_ids ) );
            if ( ! $assignment_ids ) {
                wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-users', array( 'freedomofassembly_message' => 'Select at least one event assignment when adding an Events Coordinator.', 'freedomofassembly_error' => 1 ) ) );
                exit;
            }
        } else {
            $assignment_ids = array();
        }

        $user = get_user_by( 'email', $email );
        $created = false;
        if ( $user ) {
            $current_access = $this->event_access_for_user( $user );
            if ( 'none' !== $current_access ) {
                $labels = $this->event_access_labels();
                $label = $labels[ $current_access ] ?? $current_access;
                wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-users', array( 'freedomofassembly_message' => 'This WordPress user already has Freedom of Assembly access as ' . $label . '. Use the management controls instead of Add Event User.', 'freedomofassembly_error' => 1 ) ) );
                exit;
            }
        } else {
            $base = sanitize_user( strstr( $email, '@', true ), true );
            if ( '' === $base ) { $base = 'freedomofassemblyeventuser'; }
            $login = $base;
            $n = 2;
            while ( username_exists( $login ) ) { $login = $base . $n++; }
            $user_id = wp_insert_user( array(
                'user_login' => $login,
                'user_email' => $email,
                'first_name' => $first_name,
                'last_name'  => $last_name,
                'user_pass'  => wp_generate_password( 24, true, true ),
                'role'       => 'subscriber',
            ) );
            if ( is_wp_error( $user_id ) ) {
                wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-users', array( 'freedomofassembly_message' => $user_id->get_error_message(), 'freedomofassembly_error' => 1 ) ) );
                exit;
            }
            $user = get_userdata( $user_id );
            $created = true;
        }

        update_user_meta( $user->ID, self::USER_META_EVENT_ACCESS, $role );
        if ( 'events_coordinator' === $role ) {
            $this->set_coordinator_event_ids( $user->ID, $assignment_ids );
        } else {
            delete_user_meta( $user->ID, self::USER_META_COORDINATOR_EVENTS );
        }

        $notification_sent = false;
        if ( $created && ! empty( $_POST['send_user_notification'] ) ) {
            if ( 'live' === $this->alpha_mail_mode() ) { wp_new_user_notification( $user->ID, null, 'user' ); }
            $notification_sent = true;
        }

        $message = $created
            ? 'Event user created as a WordPress Subscriber with ' . $allowed_roles[ $role ] . ' access' . ( $notification_sent ? '; the account-setup notification was sent.' : '; no account-setup notification was sent.' )
            : 'Freedom of Assembly access was added to the existing WordPress user. Their WordPress role, profile and password were not changed.';
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-users', array( 'freedomofassembly_message' => $message ) ) );
        exit;
    }

    public function handle_update_event_user() {
        if ( ! current_user_can( self::USER_ACCESS_CAPABILITY ) ) { wp_die( 'You do not have permission to manage event users.' ); }
        $user_id = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0;
        check_admin_referer( 'freedomofassembly_update_event_user_' . $user_id );
        $target = $user_id ? get_userdata( $user_id ) : false;
        $actor = wp_get_current_user();
        if ( ! $target || ! $this->actor_can_manage_event_user( $target, $actor ) ) {
            wp_die( 'You do not have permission to change this user’s Freedom of Assembly access.' );
        }

        $actor_access = $this->event_access_for_user( $actor );
        $target_access = $this->event_access_for_user( $target );
        $role = isset( $_POST['event_role'] ) ? sanitize_key( wp_unslash( $_POST['event_role'] ) ) : '';

        if ( 'events_coordinator' === $actor_access ) {
            if ( 'event_contributor' !== $target_access || 'none' !== $role ) {
                wp_die( 'Events Coordinators may remove Contributor access, but may not change another user’s Event role.' );
            }
        } elseif ( 'event_admin' === $actor_access ) {
            if ( ! in_array( $role, array( 'event_admin', 'events_coordinator', 'event_contributor', 'none' ), true ) ) {
                wp_die( 'Unsupported Freedom of Assembly role.' );
            }
        } else {
            wp_die( 'You do not have permission to change Event roles.' );
        }

        if ( 'events_coordinator' === $role ) {
            $assignment_ids = isset( $_POST['coordinator_event_ids'] ) ? array_values( array_unique( array_filter( array_map( 'absint', (array) wp_unslash( $_POST['coordinator_event_ids'] ) ) ) ) ) : array();
            $existing_event_ids = array_map( static function( $event ) { return (int) $event->id; }, $this->get_events() );
            $assignment_ids = array_values( array_intersect( $assignment_ids, $existing_event_ids ) );
            if ( ! $assignment_ids ) {
                wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-users', array( 'freedomofassembly_message' => 'An Events Coordinator must be assigned to at least one event.', 'freedomofassembly_error' => 1 ) ) );
                exit;
            }
            $this->set_coordinator_event_ids( $target->ID, $assignment_ids );
        } else {
            delete_user_meta( $target->ID, self::USER_META_COORDINATOR_EVENTS );
        }

        update_user_meta( $target->ID, self::USER_META_EVENT_ACCESS, $role );
        $labels = $this->event_access_labels();
        $message = 'none' === $role
            ? 'Freedom of Assembly access was removed. The user’s WordPress role was not changed.'
            : 'Freedom of Assembly access was updated to ' . ( $labels[ $role ] ?? $role ) . '. The user’s WordPress role was not changed.';
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-users', array( 'freedomofassembly_message' => $message ) ) );
        exit;
    }

    private function event_user_preview_key( $token ) {
        return 'freedomofassembly_event_users_' . get_current_user_id() . '_' . sanitize_key( $token );
    }

    private function parse_event_user_csv( $path, $assignment_event_id = 0 ) {
        $actor = wp_get_current_user();
        $allowed_roles = $this->allowed_event_roles_for_actor( $actor );
        $assignment_event_id = absint( $assignment_event_id );
        $allowed_assignment_ids = array_map( static function( $event ) { return (int) $event->id; }, $this->coordinator_assignment_choices_for_actor( $actor ) );
        if ( $assignment_event_id && ! in_array( $assignment_event_id, $allowed_assignment_ids, true ) ) {
            return new WP_Error( 'event_assignment', 'You may not assign Coordinators to the selected event.' );
        }

        $handle = self::foa_open_uploaded_csv( $path );
        if ( ! $handle ) { return new WP_Error( 'csv_open', 'The CSV file could not be opened.' ); }
        $headers = fgetcsv( $handle, 0, ',', '"', '' );
        if ( ! $headers ) { self::foa_close_csv( $handle ); return new WP_Error( 'csv_empty', 'The CSV file is empty.' ); }
        $headers[0] = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $headers[0] );
        $normalized = array_map( static function( $value ) {
            $value = preg_replace( '/^\xEF\xBB\xBF/', '', trim( (string) $value ) );
            return preg_replace( '/[^a-z0-9]+/', '', strtolower( $value ) );
        }, $headers );
        $find = static function( $names ) use ( $normalized ) { foreach ( $names as $name ) { $i = array_search( $name, $normalized, true ); if ( false !== $i ) { return $i; } } return false; };
        $first_i = $find( array( 'firstname', 'first' ) );
        $last_i = $find( array( 'lastname', 'last' ) );
        $email_i = $find( array( 'email', 'emailaddress' ) );
        $role_i = $find( array( 'eventrole', 'role' ) );
        $password_i = $find( array( 'password', 'userpassword' ) );
        $notify_i = $find( array( 'sendusernotification', 'sendnotification', 'notification', 'notify' ) );
        if ( false === $email_i || false === $role_i ) { self::foa_close_csv( $handle ); return new WP_Error( 'csv_columns', 'The CSV must include Email and Event Role columns.' ); }

        $role_map = array(
            'eventadmin' => array( 'slug' => 'event_admin', 'label' => 'Event Admin' ),
            'eventscoordinator' => array( 'slug' => 'events_coordinator', 'label' => 'Events Coordinator' ),
            'eventcoordinator' => array( 'slug' => 'events_coordinator', 'label' => 'Events Coordinator' ),
            'eventcontributor' => array( 'slug' => 'event_contributor', 'label' => 'Event Contributor' ),
            'contributor' => array( 'slug' => 'event_contributor', 'label' => 'Event Contributor' ),
        );

        $valid = array(); $invalid = array(); $seen = array(); $row_number = 1;
        while ( ( $row = fgetcsv( $handle, 0, ',', '"', '' ) ) !== false ) {
            $row_number++;
            if ( 1 === count( $row ) && '' === trim( (string) $row[0] ) ) { continue; }
            $email = sanitize_email( $row[ $email_i ] ?? '' );
            $display_email = trim( (string) ( $row[ $email_i ] ?? '' ) );
            if ( ! is_email( $email ) ) { $invalid[] = array( 'row' => $row_number, 'email' => $display_email, 'reason' => 'Invalid email address.' ); continue; }
            $key = strtolower( $email );
            if ( isset( $seen[ $key ] ) ) { $invalid[] = array( 'row' => $row_number, 'email' => $email, 'reason' => 'Duplicate email in this CSV.' ); continue; }
            $seen[ $key ] = true;

            $raw_role = preg_replace( '/[^a-z]+/', '', strtolower( trim( (string) ( $row[ $role_i ] ?? '' ) ) ) );
            if ( ! isset( $role_map[ $raw_role ] ) ) { $invalid[] = array( 'row' => $row_number, 'email' => $email, 'reason' => 'Unsupported Event Role.' ); continue; }
            $role = $role_map[ $raw_role ]['slug'];
            if ( ! isset( $allowed_roles[ $role ] ) ) { $invalid[] = array( 'row' => $row_number, 'email' => $email, 'reason' => 'You are not permitted to assign this Event Role.' ); continue; }
            if ( 'events_coordinator' === $role && ! $assignment_event_id ) { $invalid[] = array( 'row' => $row_number, 'email' => $email, 'reason' => 'Select an event for Coordinator assignment before importing.' ); continue; }

            $user = get_user_by( 'email', $email );
            $current_source = '';
            $current_access = $user ? $this->event_access_for_user( $user, $current_source ) : 'none';
            if ( $user && 'none' !== $current_access ) {
                $labels = $this->event_access_labels();
                $invalid[] = array( 'row' => $row_number, 'email' => $email, 'reason' => 'This WordPress user already has Freedom of Assembly access as ' . ( $labels[ $current_access ] ?? $current_access ) . '; use the management controls instead.' );
                continue;
            }

            $password = false !== $password_i ? (string) ( $row[ $password_i ] ?? '' ) : '';
            if ( ! $user && '' !== $password && strlen( $password ) < 12 ) { $invalid[] = array( 'row' => $row_number, 'email' => $email, 'reason' => 'Provided password must contain at least 12 characters, or leave it blank for automatic generation.' ); continue; }
            $notify_raw = false !== $notify_i ? strtolower( trim( (string) ( $row[ $notify_i ] ?? '' ) ) ) : '';
            if ( '' === $notify_raw ) { $notify = true; }
            elseif ( in_array( $notify_raw, array( '1', 'yes', 'y', 'true' ), true ) ) { $notify = true; }
            elseif ( in_array( $notify_raw, array( '0', 'no', 'n', 'false' ), true ) ) { $notify = false; }
            else { $invalid[] = array( 'row' => $row_number, 'email' => $email, 'reason' => 'Send User Notification must be Yes/No, Y/N, 1/0, true/false or blank.' ); continue; }

            $valid[] = array(
                'first_name' => false !== $first_i ? sanitize_text_field( $row[ $first_i ] ?? '' ) : '',
                'last_name' => false !== $last_i ? sanitize_text_field( $row[ $last_i ] ?? '' ) : '',
                'email' => $email,
                'role' => $role,
                'role_label' => $role_map[ $raw_role ]['label'],
                'password' => $user ? '' : $password,
                'notify' => $user ? false : $notify,
                'existing' => (bool) $user,
                'wordpress_role_label' => $user ? $this->primary_wordpress_role_label( $user ) : 'Subscriber (new account)',
                'current_access_label' => 'None',
            );
        }
        self::foa_close_csv( $handle );
        $assignment_event = $assignment_event_id ? $this->get_event( $assignment_event_id ) : null;
        return array(
            'valid' => $valid,
            'invalid' => $invalid,
            'assignment_event_id' => $assignment_event_id,
            'assignment_event_title' => $assignment_event ? $assignment_event->title : '',
        );
    }

    public function handle_preview_event_users() {
        if ( ! current_user_can( self::USER_ACCESS_CAPABILITY ) ) { wp_die( 'You do not have permission to manage event users.' ); }
        check_admin_referer( 'freedomofassembly_preview_event_users' );
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact server-generated temporary path is checked with is_uploaded_file() before reading; text sanitization must not rewrite a filesystem path.
        if ( ! isset( $_FILES['csv_file']['tmp_name'] ) || ! is_string( $_FILES['csv_file']['tmp_name'] ) || ! is_uploaded_file( $_FILES['csv_file']['tmp_name'] ) ) { wp_die( 'No CSV file was uploaded.' ); }
        $assignment_event_id = isset( $_POST['event_id'] ) && is_string( $_POST['event_id'] ) ? absint( wp_unslash( $_POST['event_id'] ) ) : 0;
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact server-generated temporary path is checked with is_uploaded_file() before reading; text sanitization must not rewrite a filesystem path.
        $preview = $this->parse_event_user_csv( $_FILES['csv_file']['tmp_name'], $assignment_event_id );
        if ( is_wp_error( $preview ) ) { wp_die( esc_html( $preview->get_error_message() ) ); }
        $token = sanitize_key( str_replace( '-', '', wp_generate_uuid4() ) );
        set_transient( $this->event_user_preview_key( $token ), $preview, 30 * MINUTE_IN_SECONDS );
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-users', array( 'preview_token' => $token, 'freedomofassembly_message' => 'Review the import preview below before confirming.' ) ) );
        exit;
    }

    public function handle_import_event_users() {
        if ( ! current_user_can( self::USER_ACCESS_CAPABILITY ) ) { wp_die( 'You do not have permission to manage event users.' ); }
        check_admin_referer( 'freedomofassembly_import_event_users' );
        $token = isset( $_POST['preview_token'] ) ? sanitize_key( wp_unslash( $_POST['preview_token'] ) ) : '';
        $key = $this->event_user_preview_key( $token );
        $preview = $token ? get_transient( $key ) : false;
        if ( ! is_array( $preview ) || empty( $preview['valid'] ) ) { wp_die( 'The event-user import preview has expired or contains no valid rows. Please upload the CSV again.' ); }
        delete_transient( $key );

        $actor = wp_get_current_user();
        $allowed_roles = $this->allowed_event_roles_for_actor( $actor );
        $assignment_event_id = absint( $preview['assignment_event_id'] ?? 0 );
        $allowed_assignment_ids = array_map( static function( $event ) { return (int) $event->id; }, $this->coordinator_assignment_choices_for_actor( $actor ) );

        $created = 0; $added_existing = 0; $failed = 0; $notifications_sent = 0; $notifications_suppressed = 0;
        foreach ( $preview['valid'] as $item ) {
            $role = sanitize_key( $item['role'] ?? '' );
            if ( ! isset( $allowed_roles[ $role ] ) ) { $failed++; continue; }
            if ( 'events_coordinator' === $role && ( ! $assignment_event_id || ! in_array( $assignment_event_id, $allowed_assignment_ids, true ) ) ) { $failed++; continue; }

            $user = get_user_by( 'email', $item['email'] );
            if ( $user ) {
                if ( 'none' !== $this->event_access_for_user( $user ) ) { $failed++; continue; }
                update_user_meta( $user->ID, self::USER_META_EVENT_ACCESS, $role );
                if ( 'events_coordinator' === $role ) { $this->set_coordinator_event_ids( $user->ID, array( $assignment_event_id ) ); }
                else { delete_user_meta( $user->ID, self::USER_META_COORDINATOR_EVENTS ); }
                $added_existing++;
                continue;
            }

            $base = sanitize_user( strstr( $item['email'], '@', true ), true );
            if ( '' === $base ) { $base = 'freedomofassemblyeventuser'; }
            $login = $base; $n = 2;
            while ( username_exists( $login ) ) { $login = $base . $n++; }
            $password = '' !== $item['password'] ? $item['password'] : wp_generate_password( 24, true, true );
            $user_id = wp_insert_user( array(
                'user_login' => $login,
                'user_email' => $item['email'],
                'first_name' => $item['first_name'],
                'last_name' => $item['last_name'],
                'user_pass' => $password,
                'role' => 'subscriber',
            ) );
            if ( is_wp_error( $user_id ) ) { $failed++; continue; }
            update_user_meta( $user_id, self::USER_META_EVENT_ACCESS, $role );
            if ( 'events_coordinator' === $role ) { $this->set_coordinator_event_ids( $user_id, array( $assignment_event_id ) ); }
            if ( ! empty( $item['notify'] ) && 'live' === $this->alpha_mail_mode() ) { wp_new_user_notification( $user_id, null, 'user' ); $notifications_sent++; }
            else { $notifications_suppressed++; }
            $created++;
        }

        $message = sprintf(
            'User import complete: %d new Subscriber account(s) created, %d existing WordPress user(s) given Freedom of Assembly access, %d failed, %d new-user notifications sent and %d suppressed. Existing WordPress roles, profiles and passwords were not changed.',
            $created,
            $added_existing,
            $failed,
            $notifications_sent,
            $notifications_suppressed
        );
        wp_safe_redirect( $this->admin_url_for( 'freedomofassembly-users', array( 'freedomofassembly_message' => $message ) ) );
        exit;
    }

    private function output_invitee_csv_rows( $event_id, $rows, $suffix ) {
        $event = $this->get_event( $event_id ); if ( ! $event ) { wp_die( 'Event not found.' ); }
        nocache_headers();
        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="freedomofassembly-' . sanitize_file_name( $event->slug ?: 'event' ) . '-invitees-' . sanitize_file_name( $suffix ) . '.csv"' );
        $out = self::foa_open_csv_output();
        $fields = array_values( array_filter( $this->registration_fields( $event ), static function( $field ) { return 'notice' !== ( $field['type'] ?? '' ); } ) );
        $headers = array( 'First Name', 'Last Name', 'Email', 'Global Suppression', 'Organization', 'Invited By', 'Invited By Email', 'Invitation Source', 'Referred By Name', 'Referred By Email', 'RSVP Status', 'Invitation Status', 'Invitation Sent Date', 'Reminder Sent Date', 'Reminder Count', 'Reminder Method', 'Reminder Status', 'Response Date', 'Flags', 'Internal Note' );
        foreach ( $fields as $field ) { $headers[] = sanitize_text_field( $field['label'] ?? $field['key'] ?? 'Additional field' ); }
        self::foa_write_row( $out, $headers );
        foreach ( $rows as $row ) {
            $hosts = json_decode( (string) $row->invited_by, true ); if ( ! is_array( $hosts ) ) { $hosts = array(); }
            $flags = array(); if ( $row->data_change_flag ) { $flags[] = 'Data change'; } if ( $row->multiple_host_flag ) { $flags[] = 'Multiple hosts'; } if ( $row->conflict_flag ) { $flags[] = 'Conflict'; }
            $suppressed = $this->is_globally_suppressed( $row->email );
            $source_details = $this->invited_by_details( $row );
            $source_emails = array_values( array_unique( array_filter( array_map( static function( $item ) { return sanitize_email( $item['email'] ?? '' ); }, $source_details ) ) ) );
            $csv = array( $row->updated_first_name ?: $row->first_name, $row->updated_last_name ?: $row->last_name, $suppressed ? '' : $row->email, $suppressed ? 'Yes' : 'No', $row->updated_organization ?: $row->organization, implode( '; ', $hosts ), implode( '; ', $source_emails ), $row->invitation_source ?? 'direct', $row->referred_by_name ?? '', $row->referred_by_email ?? '', $row->rsvp_status, $this->invitation_delivery_label( $row ), $row->invitation_sent_at, $row->reminder_sent_at, (int) $row->reminder_count, $row->reminder_sent_method, $row->reminder_last_status, $row->response_at, implode( '; ', $flags ), $row->internal_note );
            $answers = json_decode( (string) $row->additional_answers, true ); if ( ! is_array( $answers ) ) { $answers = array(); }
            foreach ( $fields as $field ) { $value = $answers[ sanitize_key( $field['key'] ?? '' ) ] ?? ''; if ( is_array( $value ) ) { $value = implode( '; ', array_filter( array_map( 'strval', $value ) ) ); } $csv[] = $value; }
            self::foa_write_row( $out, $csv );
        }
        self::foa_close_csv( $out ); exit;
    }

    private function output_invitee_csv_by_ids( $event_id, $ids, $suffix ) {
        global $wpdb; $ids = array_values( array_filter( array_map( 'absint', $ids ) ) ); if ( ! $ids ) { wp_die( 'No invitees selected.' ); }
        $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        $params = array_merge( array( $this->invitees_table, $event_id ), $ids );
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE event_id = %d AND active = 1 AND id IN ({$placeholders}) ORDER BY last_name ASC, first_name ASC", $params ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Authorized export or roster selection uses current plugin-owned records; avoid persisting attendee data or stale consent in an object cache. SQL fragments are selected from literal whitelists or generated solely as repeated placeholders; all request values are separately bound by prepare().
        $this->output_invitee_csv_rows( $event_id, $rows, $suffix );
    }

    public function handle_export_invitees() {
        $this->require_export_access(); check_admin_referer( 'freedomofassembly_export_invitees' );
        $this->audit48('Export requested',$this->event_id_for_permission_from_request());
        global $wpdb; $event_id = absint( $_GET['event_id'] ?? 0 );
        $this->require_export_access($event_id);
        $status = (isset($_GET['status']) && is_string($_GET['status']) ? sanitize_key(wp_unslash($_GET['status'])) : ''); $invite_status = (isset($_GET['invite_status']) && is_string($_GET['invite_status']) ? sanitize_key(wp_unslash($_GET['invite_status'])) : ''); $reminder_status = (isset($_GET['reminder_status']) && is_string($_GET['reminder_status']) ? sanitize_key(wp_unslash($_GET['reminder_status'])) : ''); $search = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) ); $host = sanitize_text_field( wp_unslash( $_GET['host'] ?? '' ) );
        $where = array( 'event_id = %d', 'active = 1' );
        $where_args = array( $this->invitees_table, $event_id );
        if ( in_array( $status, array( 'attending', 'not_attending', 'no_response' ), true ) ) { $where[] = 'rsvp_status = %s'; $where_args[] = $status; }
        if ( 'unsent' === $invite_status ) { $where[] = 'invitation_sent = 0 AND invitation_queued = 0 AND invitation_attempts < 3'; }
        elseif ( 'queued' === $invite_status ) { $where[] = 'invitation_sent = 0 AND invitation_queued = 1'; }
        elseif ( 'sent_wordpress' === $invite_status ) { $where[] = "invitation_sent = 1 AND (invitation_sent_method = 'wordpress' OR invitation_sent_method IS NULL OR invitation_sent_method = '')"; }
        elseif ( 'sent_outlook' === $invite_status ) { $where[] = "invitation_sent = 1 AND invitation_sent_method = 'outlook'"; }
        elseif ( 'failed' === $invite_status ) { $where[] = 'invitation_sent = 0 AND invitation_attempts >= 3'; }
        if ( 'sent' === $reminder_status ) { $where[] = 'reminder_count > 0'; }
        elseif ( 'not_sent' === $reminder_status ) { $where[] = 'reminder_count = 0'; }
        elseif ( 'failed' === $reminder_status ) { $where[] = "reminder_last_status = 'failed'"; }
        if ( $search ) { $like = '%' . $wpdb->esc_like( $search ) . '%'; $where[] = '(first_name LIKE %s OR last_name LIKE %s OR email LIKE %s OR organization LIKE %s)'; array_push($where_args, $like, $like, $like, $like); }
        if ( $host ) { $where[] = 'invited_by LIKE %s'; $where_args[] = '%' . $wpdb->esc_like( $host ) . '%'; }
        $orderby = (isset($_GET['orderby']) && is_string($_GET['orderby']) ? sanitize_key(wp_unslash($_GET['orderby'])) : 'name'); $order = 'desc' === strtolower( sanitize_text_field( wp_unslash( $_GET['order'] ?? '' ) ) ) ? 'DESC' : 'ASC';
        $sorts = array( 'name' => "COALESCE(NULLIF(updated_last_name, ''), last_name)", 'email' => 'email_normalized', 'organization' => "COALESCE(NULLIF(updated_organization, ''), organization)", 'invited_by' => 'invited_by', 'rsvp_status' => 'rsvp_status', 'invitation_status' => "CASE WHEN invitation_sent = 1 AND invitation_sent_method = 'outlook' THEN 4 WHEN invitation_sent = 1 THEN 3 WHEN invitation_queued = 1 THEN 2 WHEN invitation_attempts >= 3 THEN 1 ELSE 0 END", 'flags' => '(multiple_host_flag + data_change_flag + conflict_flag)', 'reminder' => 'reminder_sent_at', 'created_at' => 'created_at', 'response_at' => 'response_at' );
        if ( ! isset( $sorts[ $orderby ] ) ) { $orderby = 'name'; }
        $secondary = 'name' === $orderby ? ", COALESCE(NULLIF(updated_first_name, ''), first_name) {$order}" : ', last_name ASC, first_name ASC';
        $where_sql = implode( ' AND ', $where );
        // All sort fragments come from the whitelist; search and event values are bound once.
        // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Authorized export or roster selection uses current plugin-owned records; avoid persisting attendee data or stale consent in an object cache. SQL fragments are selected from literal whitelists or generated solely as repeated placeholders; all request values are separately bound by prepare().
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$where_sql} ORDER BY {$sorts[$orderby]} {$order}{$secondary} LIMIT 10000", $where_args ) );
        $this->output_invitee_csv_rows( $event_id, $rows, 'current-view' );
    }

    public function handle_export_csv() {
        $this->require_export_access();
        check_admin_referer( 'freedomofassembly_export_csv' );
        $this->audit48('Export requested',$this->event_id_for_permission_from_request());
        $event_id = isset( $_GET['event_id'] ) ? absint( $_GET['event_id'] ) : 0;
        $this->require_export_access($event_id);
        $status = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : 'all';
        $invite_status = isset( $_GET['invite_status'] ) ? sanitize_key( $_GET['invite_status'] ) : 'all';
        $host = isset( $_GET['host'] ) ? sanitize_text_field( wp_unslash( $_GET['host'] ) ) : '';
        $search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
        if ( ! in_array( $status, array( 'all', 'attending', 'not_attending', 'no_response' ), true ) ) {
            $status = 'all';
        }
        if ( ! in_array( $invite_status, array( 'all', 'unsent', 'queued', 'sent_wordpress', 'sent_outlook', 'failed' ), true ) ) { $invite_status = 'all'; }
        $rows = $this->report_rows( $event_id, $status, $host, $search, $invite_status );
        $event = $this->get_event( $event_id );
        if ( ! $event ) {
            wp_die( 'Event not found.' );
        }
        nocache_headers();
        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="freedomofassembly-' . sanitize_file_name( $event->slug ?: 'event' ) . '-report-' . sanitize_file_name( $status ) . '.csv"' );
        $out = self::foa_open_csv_output();
        $registration_fields = $event ? array_values( array_filter( $this->registration_fields( $event ), static function( $field ) { return 'notice' !== ( $field['type'] ?? '' ); } ) ) : array();
        $headers = array( 'First Name', 'Last Name', 'Email', 'Global Suppression', 'Organization', 'Invited By', 'RSVP Status', 'Invitation Status', 'Invitation Sent Date', 'Response Date', 'Data Change Flag', 'Multiple Host Flag', 'Conflict Flag', 'Internal Note' );
        foreach ( $registration_fields as $field ) { $headers[] = sanitize_text_field( $field['label'] ?? $field['key'] ?? 'Additional field' ); }
        self::foa_write_row( $out, $headers );
        foreach ( $rows as $row ) {
            $hosts = json_decode( (string) $row->invited_by, true );
            if ( ! is_array( $hosts ) ) { $hosts = array(); }
            $suppressed = $this->is_globally_suppressed( $row->email );
            $csv_row = array(
                $row->updated_first_name ?: $row->first_name,
                $row->updated_last_name ?: $row->last_name,
                $suppressed ? '' : $row->email,
                $suppressed ? 'Yes' : 'No',
                $row->updated_organization ?: $row->organization,
                implode( '; ', $hosts ),
                $row->rsvp_status,
                $this->invitation_delivery_label( $row ),
                $row->invitation_sent_at,
                $row->response_at,
                $row->data_change_flag ? 'Yes' : 'No',
                $row->multiple_host_flag ? 'Yes' : 'No',
                $row->conflict_flag ? 'Yes' : 'No',
                $row->internal_note,
            );
            $answers = json_decode( (string) $row->additional_answers, true ); if ( ! is_array( $answers ) ) { $answers = array(); }
            foreach ( $registration_fields as $field ) {
                $value = $answers[ sanitize_key( $field['key'] ?? '' ) ] ?? '';
                if ( is_array( $value ) ) {
                    if ( isset( $value['line1'] ) ) { $value = implode( ', ', array_filter( array( $value['line1'] ?? '', $value['line2'] ?? '', $value['city'] ?? '', $value['region'] ?? '', $value['postal'] ?? '', $value['country'] ?? '' ) ) ); }
                    else { $value = implode( '; ', $value ); }
                }
                $csv_row[] = $value;
            }
            self::foa_write_row( $out, $csv_row );
        }
        self::foa_close_csv( $out );
        exit;
    }
}

FreedomOfAssembly_Plugin::instance();
