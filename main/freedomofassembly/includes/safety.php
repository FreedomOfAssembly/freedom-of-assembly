<?php
defined('ABSPATH') || exit;
trait FOA_Safety {
    private function safety_hooks(){
        add_action('admin_post_foa_safety',[$this,'save_safety']);
        add_action('foa_retention_daily',[$this,'retention_daily']);
        add_action('init',[$this,'safety_schedule']);
        add_filter('wp_privacy_personal_data_exporters',[$this,'privacy_exporters']);
        add_filter('wp_privacy_personal_data_erasers',[$this,'privacy_erasers']);
        add_action('template_redirect',[$this,'protect_links'],0);
    }
    public function protect_links(){
        $private_keys = ['foa_manage','freedomofassembly_manage','gatherflow_manage',
            'freedomofassembly_unsubscribe','gatherflow_unsubscribe','freedomofassembly_event_preview_token',
            'gatherflow_event_preview_token','freedomofassembly_verify','gatherflow_verify','freedomofassembly_subscribe_verify','gatherflow_subscribe_verify'];
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Query parameter names are checked solely to prevent caching private pages.
        if(array_intersect($private_keys,array_keys($_GET))){
            // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard cache-plugin interoperability constant.
            if(!defined('DONOTCACHEPAGE'))define('DONOTCACHEPAGE',true);
            nocache_headers();
            if(!headers_sent()){
                header('Referrer-Policy: no-referrer');
                header('X-Robots-Tag: noindex, nofollow');
            }
        }
    }
    public function safety_schedule(){
        if(!wp_next_scheduled('foa_retention_daily'))wp_schedule_event(time()+3600,'daily','foa_retention_daily');
    }
    private function audit48($action,$id=0){
        $log=(array)get_option('foa_audit48',[]);
        array_unshift($log,[gmdate('Y-m-d H:i:s'),get_current_user_id(),(int)$id,$action]);
        update_option('foa_audit48',array_slice($log,0,200),false);
    }
    private function safety_url($id=0){
        return add_query_arg(['page'=>'foa-safety','event_id'=>(int)$id],admin_url('admin.php'));
    }
    private function safety_form($id){
        echo '<form method="post" enctype="multipart/form-data" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="foa_safety"><input type="hidden" name="event_id" value="'.(int)$id.'">';
        wp_nonce_field('foa_safety_'.$id);
    }
    private function safety_policy($id){
        return array_replace(['days'=>0,'ack'=>0,'contributors'=>[]],(array)get_option('foa_protect_'.(int)$id,[]));
    }
    public function safety_page(){
        if(!current_user_can('manage_options'))wp_die('Site administrators only.');
        global $wpdb;
        $events=$this->get_events();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin event selection and status.
        $id=absint($_GET['event_id']??($events[0]->id??0));
        $e=$id?$this->get_event($id):null;
        $legal=$this->legal_settings();
        $last=get_option('foa_retention_run','Pending first run');
        $mail=get_option('gatherflow_mail_activity',[]);
        $latest=$mail?end($mail):[];
        $tables=$this->safety_tables();
        $ok=true;
        foreach(array_merge([$this->events_table],$tables) as $table){
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Database health check must inspect the actual installed schema.
            if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($table)))!==$table)$ok=false;
        }
        $checks=['Plugin'=>'Freedom of Assembly '.self::VERSION,
            'Event time zone'=>function_exists('wp_timezone_string') ? wp_timezone_string().' · Verify local event times and daylight saving changes' : 'Check WordPress time zone',
            'Cron trigger'=>defined('DISABLE_WP_CRON') && DISABLE_WP_CRON ? 'Built-in trigger disabled · Confirm external scheduling for waitlists and cleanup' : 'WordPress trigger enabled · Verify scheduled work on a quiet site',
            'HTTPS'=>is_ssl()?'Active':'Enable HTTPS before registration',
            'Runtime'=>'WordPress '.get_bloginfo('version').' · PHP '.PHP_VERSION,
            'Event tables'=>$ok?'Six tables found':'Review database installation',
            'Mail safety'=>$this->alpha_mail_mode().' · Last handoff '.($latest['status']??'unknown').' (delivery unverified)',
            'Privacy notice'=>!empty($legal['privacy_url'])?'URL configured':'Set a URL in Legal settings',
            'Daily cleanup'=>wp_next_scheduled('foa_retention_daily')?'Scheduled · Last run '.$last:'Check WordPress scheduling',
            'Page cache'=>'Exclude registration pages and private links at the host and CDN',
            'Private backups'=>$this->crypto_ready()?'AES-256-GCM available':'OpenSSL AES-GCM required'];
        echo '<div class="wrap foa-safe"><h1>Privacy &amp; system health</h1>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin event selection and status.
        if(isset($_GET['done']))echo '<div class="notice notice-success"><p>Action completed. Review the activity log below.</p></div>';
        echo '<section><h2>Installation checks</h2><dl>';
        foreach($checks as $k=>$v)echo '<dt>'.esc_html($k).'</dt><dd>'.esc_html($v).'</dd>';
        echo '</dl><a href="'.esc_url(admin_url('admin.php?page=freedomofassembly-legal')).'">Legal settings</a> · <a href="'.esc_url(admin_url('export-personal-data.php')).'">Export personal data</a> · <a href="'.esc_url(admin_url('erase-personal-data.php')).'">Erase personal data</a></section>';
        echo '<section><h2>Site permissions</h2>';
        $this->safety_form($id);
        echo '<label><input type="checkbox" name="coordinator" '.checked(get_option('foa_coord_export',0),1,false).'> Permit assigned coordinators to export guest lists and reports</label><p>Contributors cannot export. For check-in only, select the Freedom of Assembly Check-in role in WordPress Users. Assign the username under Attendance and share that event’s door link.</p><button class="button" name="task" value="access">Save site permissions</button></form></section>';
        if($events){
            echo '<section><form method="get" action="'.esc_url(admin_url('admin.php')).'"><input type="hidden" name="page" value="foa-safety"><label>Event <select name="event_id">';
            foreach($events as $ev)echo '<option value="'.(int)$ev->id.'" '.selected($ev->id,$id,false).'>'.esc_html($ev->title.''.$ev->event_date.' (#'.$ev->id.')').'</option>';
            echo '</select></label> <button class="button">Load event</button></form></section>';
        }
        if($e){
            $p=$this->safety_policy($id);
            echo '<section><h2>'.esc_html($e->title).' · Event safeguards</h2>';
            $this->safety_form($id);
            echo '<label><input type="checkbox" name="ack" '.checked($p['ack'],1,false).'> Require privacy acknowledgment on the RSVP form</label><p>Enable the notice in Event settings and configure the privacy URL first. This does not opt guests into marketing.</p><h3>Assigned contributors</h3>';
            $found=false;
            foreach(get_users() as $user){
                if($this->event_access_for_user($user)!=='event_contributor')continue;
                $found=true;
                echo '<label><input type="checkbox" name="contributors[]" value="'.(int)$user->ID.'" '.checked(in_array((int)$user->ID,$p['contributors'],true),true,false).'> '.esc_html($user->display_name.' (#'.$user->ID.')').'</label> ';
            }
            if(!$found)echo '<p>No contributor accounts found.</p>';
            echo '<h3>Automatic anonymization</h3><label>Days after event end <input type="number" min="0" max="3650" name="days" value="'.(int)$p['days'].'" required></label><p>Zero disables automatic cleanup. Only archived events qualify. A positive value can affect older events on the next daily run. The event and aggregate counts remain. Guest records, responses, nominations, waitlist, attendance and reminder history are permanently removed. Global opt-outs remain. Cleanup resets the timer to zero.</p><button class="button button-primary" name="task" value="policy">Save event safeguards</button></form>';
            $summary=get_option('foa_aggregate_'.$id);
            if($summary)echo '<p>Last anonymization'.esc_html($summary['date'].' UTC'.$summary['total'].' guests'.$summary['confirmed'].' confirmed'.$summary['present'].' checked in').'</p>';
            if($e->status==='archived' && $this->foa_event_is_past($e)){
                $this->safety_form($id);
                echo '<p><label>Type ANONYMIZE to remove guest data now <input name="confirm" required autocomplete="off"></label> <button class="button" name="task" value="clean">Anonymize now</button></p></form>';
            }
            echo '</section><section><h2>Event downloads</h2><p>Private snapshots include the event, guest roster and response history. Restore on this site with the same WordPress salts. Snapshots exclude media files, check-ins, staff, reminders, nominations, private links, waitlists and separate brand or sponsor profiles. Keep a separate full site backup. Portable setup files contain basic settings and venue only. Check the location before sharing.</p>';
            $this->safety_form($id);
            echo '<button class="button" name="task" value="backup">Encrypted snapshot</button> <button class="button" name="task" value="portable">Portable setup</button></form></section>';
        }
        echo '<section><h2>Restore or import</h2><p>Creates a separate draft. Review dates, permissions, branding and page before publishing. No mail is sent. Maximum 8 MiB.</p>';
        $this->safety_form($id);
        echo '<input type="file" name="snapshot" accept=".json" required> <button class="button" name="task" value="restore">Import as draft</button></form></section>';
        echo '<section><h2>Administrative activity</h2><p>Last 200 recorded actions. User 0 indicates a system or public action.</p><table class="widefat striped"><thead><tr><th>UTC</th><th>User ID</th><th>Event ID</th><th>Action</th></tr></thead><tbody>';
        foreach(get_option('foa_audit48',[]) as $row){
            echo '<tr>';foreach($row as $v)echo '<td>'.esc_html($v).'</td>';echo '</tr>';
        }
        echo '</tbody></table></section></div>';
    }
    public function save_safety(){
        if(!current_user_can('manage_options'))wp_die('Site administrators only.');
        $id=absint($_POST['event_id']??0);
        check_admin_referer('foa_safety_'.$id);
        $task=(isset($_POST['task']) && is_string($_POST['task']) ? sanitize_key(wp_unslash($_POST['task'])) : '');
        $e=$id?$this->get_event($id):null;
        if($task==='access'){
            update_option('foa_coord_export',isset($_POST['coordinator'])?1:0,false);
            $this->audit48('Site export permissions saved');
        }elseif($task==='restore'){
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Exact server temporary path is validated by is_uploaded_file() below.
            $file=isset($_FILES['snapshot']) && is_array($_FILES['snapshot']) ? $_FILES['snapshot'] : [];
            $path=$file['tmp_name']??null;
            if(($file['error']??1)!==UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path))wp_die('Choose a readable JSON file up to 8 MiB.');
            $size=filesize($path);
            if(false===$size || $size>8388608)wp_die('Choose a readable JSON file up to 8 MiB.');
            $contents=file_get_contents($path,false,null,0,8388609);
            if(false===$contents || strlen($contents)>8388608)wp_die('Choose a readable JSON file up to 8 MiB.');
            $id=$this->import48($contents);
            $this->audit48('Imported draft',$id);
        }elseif(!$e)wp_die('Choose an event.');
        elseif($task==='policy'){
            $ack=isset($_POST['ack'])?1:0;
            if($ack && (empty($e->privacy_acknowledgment_enabled)||empty($this->legal_settings()['privacy_url'])))wp_die('Enable the event privacy notice and set the legal privacy URL first.');
            $ids=array_map('absint',(array)($_POST['contributors']??[]));
            $p=['ack'=>$ack,'days'=>max(0,min(3650,(int)(isset($_POST['days']) && is_string($_POST['days']) ? sanitize_text_field(wp_unslash($_POST['days'])) : 0))),'contributors'=>array_values(array_filter($ids))];
            update_option('foa_protect_'.$id,$p,false);
            $this->audit48('Event safeguards saved · retention '.$p['days'].' days',$id);
        }elseif($task==='clean'){
            if((isset($_POST['confirm']) && is_string($_POST['confirm']) ? sanitize_text_field(wp_unslash($_POST['confirm'])) : '')!=='ANONYMIZE'||!$this->clean48($id,true))wp_die('Check confirmation and use a completed, archived event. Check database access if this persists.');
        }elseif(in_array($task,['backup','portable'],true))$this->download48($e,$task);
        else wp_die('Unknown action.');
        wp_safe_redirect(add_query_arg('done',1,$this->safety_url($id)));exit;
    }
}
