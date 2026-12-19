<?php
if (!defined('ABSPATH')) exit;
trait FreedomOfAssembly_Workflow {
    private function foa_sync_page_slug($event_id,$page_id) {
        global $wpdb;
        $post=get_post($page_id);
        if(!$post || $post->post_type!=='page') return false;
        if(!$post->post_name) return true; // A draft can have an empty WordPress slug.
        $event=$this->get_event($event_id);
        if($event && $event->slug===$post->post_name) return true;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
        return false!==$wpdb->update($this->events_table,array('slug'=>$post->post_name),array('id'=>(int)$event_id));
    }
    private function foa_remember_old_url($page_id,$old_url) {
        $new=get_permalink($page_id);
        if(!$new || $new===$old_url || wp_parse_url($old_url,PHP_URL_QUERY)) return;
        $path=rtrim((string)wp_parse_url($old_url,PHP_URL_PATH),'/');
        if(!$path || $path===rtrim((string)wp_parse_url($new,PHP_URL_PATH),'/')) return;
        $paths=get_post_meta($page_id,'_foa_old_event_path',false);
        if(!in_array($path,$paths,true)) add_post_meta($page_id,'_foa_old_event_path',$path,false);
        if(count($paths)>=20) delete_post_meta($page_id,'_foa_old_event_path',$paths[0]);
    }
    public function foa_redirect_old_event_url() {
        $method=isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
        if(!is_404() || !in_array($method,array('get','head'),true)) return;
        if(!isset($_SERVER['REQUEST_URI']) || !is_string($_SERVER['REQUEST_URI'])) return;
        // Parse the exact path and compare it with stored paths. No request URI is used as a redirect target.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- wp_parse_url extracts the path for exact matching; wp_safe_redirect uses a stored permalink.
        $path=rtrim((string)wp_parse_url(wp_unslash($_SERVER['REQUEST_URI']),PHP_URL_PATH),'/');
        if(!$path) return;
        $ids=get_posts(array('post_type'=>'page','post_status'=>'publish','has_password'=>false,'fields'=>'ids','numberposts'=>2,'meta_key'=>'_foa_old_event_path','meta_value'=>$path));
        if(count($ids)!==1) return; // Never override existing pages or ambiguous old paths.
        $e=$this->get_event_by_page_id($ids[0]); if(!$e || $e->status!=='published') return;
        $url=get_permalink($ids[0]); if(!$url || $path===rtrim((string)wp_parse_url($url,PHP_URL_PATH),'/')) return;
        $args=array();
        if($token=$this->foa_public_manage_token()) $args['foa_manage']=$token;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect to a verified published event page.
        if(isset($_GET['event_id']) && is_string($_GET['event_id']) && absint(wp_unslash($_GET['event_id']))===(int)$e->id) $args['event_id']=(int)$e->id;
        $this->public_no_cache();
        wp_safe_redirect(add_query_arg($args,$url),302); exit;
    }
    private function foa_workflow_steps() {
        $steps=array('details'=>array('Event details','freedomofassembly-event','details'),'template'=>array('Template & branding','freedomofassembly-event','design'),'design'=>array('Page design','freedomofassembly-event','design'),'registration'=>array('Registration & tickets','freedomofassembly-event','registration'));
        if(current_user_can('manage_options')) $steps['sponsors']=array('Sponsors','foa-sponsors','');
        if(current_user_can(self::ATTENDEE_CAPABILITY)) $steps['emails']=array('Emails','freedomofassembly-emails','');
        $steps['review']=array('Review & publish','foa-review','');
        return $steps;
    }
    private function foa_workflow_url($id,$step,$args=array()) {
        $steps=$this->foa_workflow_steps(); if(!isset($steps[$step])) $step='details';
        $args=array_merge($args,array('event_id'=>(int)$id,'foa_step'=>$step));
        if($steps[$step][2]) $args['foa_tab']=$steps[$step][2];
        return $this->admin_url_for($steps[$step][1],$args);
    }
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only guided navigation.
    private function foa_current_step() { return (isset($_GET['foa_step']) && is_string($_GET['foa_step']) ? sanitize_key(wp_unslash($_GET['foa_step'])) : ''); }
    private function foa_workflow_input() {
        $step=$this->foa_current_step();
        if(isset($this->foa_workflow_steps()[$step])) echo '<input type="hidden" name="foa_guide_step" value="'.esc_attr($step).'">';
    }
    private function foa_next_after_save($id,$args) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Selects the next URL after a nonce-protected save handler; no mutation.
        $step=(isset($_POST['foa_guide_step']) && is_string($_POST['foa_guide_step']) ? sanitize_key(wp_unslash($_POST['foa_guide_step'])) : '');
        $steps=array_keys($this->foa_workflow_steps()); $i=array_search($step,$steps,true);
        if($i===false) return '';
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Selects the next URL after a nonce-protected save handler; no mutation.
        if(!empty($_POST['foa_guide_next']) && isset($steps[$i+1])) return $this->foa_workflow_url($id,$steps[$i+1],$args);
        return $this->foa_workflow_url($id,$step,$args);
    }
    private function foa_event_workflow($id,$page) {
        if(!current_user_can(self::CAPABILITY)) return;
        $steps=$this->foa_workflow_steps(); $step=$this->foa_current_step();
        if(!isset($steps[$step]) || $steps[$step][1]!==$page){
            $saved=get_user_meta(get_current_user_id(),'_foa_guide_step_'.(int)$id,true);
            echo '<p><a class="button" href="'.esc_url($this->foa_workflow_url($id,isset($steps[$saved])?$saved:'details')).'">'.(isset($steps[$saved])?'Resume guided event setup':'Start guided event setup').'</a>';
            if(isset($steps[$saved]) && $saved!=='details') echo ' <a href="'.esc_url($this->foa_workflow_url($id,'details')).'">Start from first step</a>';
            echo '</p>'; return;
        }
        update_user_meta(get_current_user_id(),'_foa_guide_step_'.(int)$id,$step);
        $keys=array_keys($steps); $i=array_search($step,$keys,true); $next=$keys[$i+1]??''; $back=$keys[$i-1]??'';
        $forms=array('details'=>'foa-event-save','design'=>'foa-event-save','registration'=>'foa-event-save','sponsors'=>'foa-sponsor-save','emails'=>'foa-email-save');
        echo '<section class="foa-workflow-card foa-guided-setup"><div class="foa-workflow-head"><strong>Guided event setup · Step '.((int)($i+1)).' of '.count($keys).': '.esc_html($steps[$step][0]).'</strong><a href="'.esc_url($this->admin_url_for($page,array('event_id'=>$id,'foa_tab'=>$steps[$step][2]))).'">Exit guided setup</a></div><nav class="foa-workflow-steps" aria-label="Event setup steps">';
        foreach($steps as $key=>$info) echo '<a class="'.($key===$step?'foa-step-link is-current':'foa-step-link').'" '.($key===$step?'aria-current="step"':'').' href="'.esc_url($this->foa_workflow_url($id,$key)).'">'.esc_html($info[0]).'</a>';
        echo '</nav><div class="foa-workflow-actions"><span class="foa-action-label">Guided setup actions</span>'; 
        if($back) echo '<a class="button" href="'.esc_url($this->foa_workflow_url($id,$back)).'">Back</a> ';
        if($next){
            echo '<a class="button" href="'.esc_url($this->foa_workflow_url($id,$next)).'">'.($step==='template'?'Continue':'Skip step').'</a> ';
            if(isset($forms[$step])) echo '<button type="submit" class="button button-primary" name="foa_guide_next" value="1" form="'.esc_attr($forms[$step]).'">Save &amp; next</button>';
        }
        echo '</div></section>';
    }
    private function foa_saved_preview_url($event) {
        if($event->status==='published' && $event->page_id && get_post_status((int)$event->page_id)==='publish') return $this->event_page_url($event);
        return wp_nonce_url(add_query_arg(array('action'=>'foa_preview_event','event_id'=>(int)$event->id),admin_url('admin-post.php')),'foa_preview_event_'.(int)$event->id);
    }
    public function foa_preview_event() {
        $this->require_admin();
        $id=absint($_GET['event_id']??0); check_admin_referer('foa_preview_event_'.$id);
        $event=$this->get_event($id);
        if(!$event || !$this->user_can_access_event(wp_get_current_user(),$id)) wp_die('Event not found.');
        $this->public_no_cache();
        header('Content-Type: text/html; charset='.get_bloginfo('charset'));
        $token=str_replace('-','',wp_generate_uuid4());
        set_transient($this->event_preview_transient_key($token),array('event_id'=>$id,'user_id'=>get_current_user_id(),'event'=>array(),'state'=>'lookup'),MINUTE_IN_SECONDS);
        $_GET['freedomofassembly_event_preview_token']=$token;
        $html=$this->shortcode(array('event_id'=>$id));
        delete_transient($this->event_preview_transient_key($token));
        echo '<!doctype html><html lang="en"><head><meta charset="'.esc_attr(get_bloginfo('charset')).'"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.esc_html($event->title).' — Saved preview</title>';
        wp_enqueue_style('foa-saved-preview',plugins_url('assets/css/front.css',dirname(__DIR__).'/freedomofassembly.php'),array(),self::VERSION);
        wp_add_inline_style('foa-saved-preview','body{margin:0}.foa-preview-notice{padding:12px;background:#e5eef8;color:#173a5f;font:16px system-ui;text-align:center}');
        wp_print_styles(array('foa-saved-preview'));
        echo '</head><body><div class="foa-preview-notice">Saved preview — registration and links are disabled. Save changes before refreshing.</div><div inert>';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Own event shortcode escapes values as markup is built; filtering here would strip functional forms.
        echo $html;
        echo '</div>';
        wp_enqueue_script('foa-saved-preview',plugins_url('assets/js/front.js',dirname(__DIR__).'/freedomofassembly.php'),array(),self::VERSION,false);
        wp_print_scripts(array('foa-saved-preview'));
        echo '</body></html>';
        exit;
    }
    public function foa_review_page() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only preview selection in an access-checked admin view.
        $this->require_admin(); $id=absint($_GET['event_id']??0); $e=$this->get_event($id);
        if(!$e || !$this->user_can_access_event(wp_get_current_user(),$id)) wp_die('Event not found.');
        $c=$this->foa_sponsors($e); $policy=$this->admission($id);
        echo '<div class="wrap"><h1>Review event</h1>'; $this->notice(); $this->foa_event_workflow($id,'foa-review');
        echo '<section class="foa-workflow-card"><h2>'.esc_html($e->title).'</h2><dl><dt>Schedule</dt><dd>'.esc_html($this->format_event_date($e).' '.$this->format_event_time($e)).'</dd><dt>Venue</dt><dd>'.esc_html(trim($e->venue.' '.$e->address)?:'No venue entered').'</dd><dt>Admission</dt><dd>'.esc_html($this->ticket_labels()[$policy['mode']].($policy['mode']==='ticket'?($policy['auto']?' · Confirmation link enabled':' · Manual delivery'):'')).'</dd><dt>Registration</dt><dd>'.esc_html($policy['mode']==='none'?'Form hidden':(($e->registration_access==='public'?'Public':'Invitation only').' · Capacity '.(int)$e->capacity)).'</dd><dt>Company branding</dt><dd>'.esc_html(get_option('gatherflow_brand_snapshot_'.$id,array())['brand']['name']??'Not applied').'</dd><dt>Sponsors</dt><dd>'.count($c['rows']??array()).'</dd><dt>Mail mode</dt><dd>'.esc_html($this->alpha_mail_mode()).'</dd><dt>Event status</dt><dd>'.esc_html($e->status).'</dd></dl>';
        echo '<p><a class="button" href="'.esc_url($this->door_url($id)).'" target="_blank" rel="noopener">Review admission and staff ↗</a></p>';
        echo '<p><a class="button" href="'.esc_url($this->foa_saved_preview_url($e)).'" target="_blank" rel="noopener noreferrer">Preview saved event</a> <a class="button" href="'.esc_url($this->admin_url_for('freedomofassembly',array('event_id'=>$id))).'">Return to Dashboard</a></p>';
        if($e->status!=='published'){
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">'; wp_nonce_field('freedomofassembly_event_status_'.$id);
            echo '<input type="hidden" name="action" value="freedomofassembly_event_status"><input type="hidden" name="event_id" value="'.(int)$id.'"><input type="hidden" name="event_status_action" value="publish"><p>Publishing makes the event page public. Invitation-only registration remains restricted. Hub listing is separately controlled.</p><button class="button button-primary" type="submit">Publish event</button></form>';
        }
        echo '</section></div>';
    }
    private function foa_event_media_form($event,$field) {
        $c=$this->foa_sponsors($event); $label=$field==='thumbnail'?'Events Hub card thumbnail':'Default email header image';
        echo '<details class="foa-workflow-card"><summary>'.esc_html($label).'</summary><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        wp_nonce_field('foa_event_media'); $this->foa_workflow_input();
        echo '<input type="hidden" name="action" value="foa_event_media"><input type="hidden" name="event_id" value="'.(int)$event->id.'"><input type="hidden" name="media_field" value="'.esc_attr($field).'">';
        $this->foa_media_field('media_id',$c[$field]??0); if($field==='header') echo '<p>Used when an individual email has no header override.</p>';
        echo '<p><button class="button button-primary">Save image</button></p></form></details>';
    }
    public function foa_event_media_save() {
        if(!current_user_can('manage_options')) wp_die('Access denied');
        check_admin_referer('foa_event_media'); $id=absint($_POST['event_id']??0); $e=$this->get_event($id);
        $field=(isset($_POST['media_field']) && is_string($_POST['media_field']) ? sanitize_key(wp_unslash($_POST['media_field'])) : ''); if(!$e || !in_array($field,array('thumbnail','header'),true)) wp_die('Invalid request');
        $c=$this->foa_sponsors($e); $policy=$this->admission($id); $attachment=absint($_POST['media_id']??0); $c[$field]=wp_attachment_is_image($attachment)?$attachment:0;
        update_option('foa_sponsors_'.$id,$c,false);
        $page=$field==='thumbnail'?'freedomofassembly-event':'freedomofassembly-emails';
        $url=$this->foa_next_after_save($id,array('freedomofassembly_message'=>'Image saved.'));
        wp_safe_redirect($url?:$this->admin_url_for($page,array('event_id'=>$id,'foa_tab'=>'design','freedomofassembly_message'=>'Image saved.'))); exit;
    }
    private function foa_onboarding_steps() {
        return array('installation'=>'Website setup','brand'=>'Company branding','mail'=>'Email delivery','exports'=>'Data & exports','access'=>'User access','venues'=>'Venue library','tickets'=>'Admission & tickets','hub'=>'Events Hub','event'=>'Create events','finish'=>'Review');
    }
    private function foa_onboarding_url($step) { return $this->admin_url_for('foa-onboarding',array('step'=>$step)); }
    public function foa_onboarding_page() {
        if(!current_user_can('manage_options')) wp_die('Access denied');
        $state=get_option('foa_onboarding',array()); $steps=$this->foa_onboarding_steps(); $keys=array_keys($steps);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only wizard navigation and status.
        $step=sanitize_key($_GET['step']??(!empty($state['complete'])?'installation':($state['step']??'installation'))); if(!isset($steps[$step]))$step='installation';
        $i=array_search($step,$keys,true);
        echo '<div class="wrap foa-onboarding"><h1>Site &amp; company setup</h1><p><a href="'.esc_url($this->safety_url()).'">Privacy &amp; system health</a> · Assign contributors after creating an event. Review export rights, acknowledgment and retention before publishing.</p><p>Set up your workspace at your own pace. You can return to this guide anytime; nothing is published, sent or assigned automatically.</p>';
        if(!empty($state['complete'])) echo '<div class="notice notice-success inline"><p>Initial setup completed. You may revisit any step.</p></div>';
        echo '<progress aria-label="Current setup step" max="'.count($keys).'" value="'.((int)($i+1)).'"></progress><p><a target="_blank" rel="noopener" href="'.esc_url($this->admin_url_for('freedomofassembly-help',['guide'=>'administrator']).'#guide-onboarding').'">Read the setup guide ↗</a></p>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only wizard navigation and status.
        if(isset($_GET['stored']))echo '<p role="status">Venue library updated.</p>';
        echo '<section class="foa-workflow-card"><strong>Step '.((int)($i+1)).' of '.count($keys).' · '.esc_html($steps[$step]).'</strong><nav class="foa-workflow-steps">';
        foreach($steps as $k=>$label) echo '<a class="button '.($k===$step?'button-primary':'').'" href="'.esc_url($this->foa_onboarding_url($k)).'">'.esc_html($label).(!empty($state['done'][$k])?' ✓':'').'</a>';
        echo '</nav><form class="foa-onboarding-form" method="post" action="'.esc_url(admin_url('admin-post.php')).'">'; wp_nonce_field('foa_onboarding');
        echo '<input type="hidden" name="action" value="foa_onboarding"><input type="hidden" name="step" value="'.esc_attr($step).'">';
        switch($step) {
        case 'installation':
            echo '<h2>Where will your events live?</h2><p>Current WordPress site: <strong>'.esc_html(home_url('/')).'</strong></p><p>A dedicated subdomain is recommended for a standalone event site. An existing site is equally supported through shortcodes. This choice does not create a subdomain or modify your homepage.</p>';
            foreach(array('dedicated'=>'Dedicated event website / subdomain','integrated'=>'Existing WordPress website') as $k=>$label) echo '<p><label><input type="radio" name="installation" value="'.esc_attr($k).'" '.checked(get_option('gatherflow_installation_type','integrated'),$k,false).'> '.esc_html($label).'</label></p>';
            break;
        case 'brand':
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only wizard navigation and status.
            $brands=get_option('gatherflow_brands',array()); $id=sanitize_key($_GET['brand']??($state['brand']??(array_key_first($brands)??'new'))); $b=$brands[$id]??array();
            echo '<h2>Company identity</h2><p>Choose an existing profile or create another company. Profiles are reusable for future events.</p><p>';
            foreach($brands as $key=>$company) echo '<a class="button '.($key===$id?'button-primary':'').'" href="'.esc_url(add_query_arg('brand',$key,$this->foa_onboarding_url('brand'))).'">'.esc_html($company['name']).'</a> ';
            echo '<a class="button" href="'.esc_url(add_query_arg('brand','new',$this->foa_onboarding_url('brand'))).'">Add company</a></p><input type="hidden" name="brand_id" value="'.esc_attr($id).'"><div class="foa-fields">';
            foreach(array('name'=>'Company name','website'=>'Primary website','linkedin'=>'LinkedIn URL','facebook'=>'Facebook URL','instagram'=>'Instagram URL','youtube'=>'YouTube URL','x'=>'X URL','privacy'=>'Privacy URL','reply_name'=>'Reply-to name','reply_email'=>'Reply-to email') as $f=>$label) echo '<p><label>'.esc_html($label).'<input name="'.esc_attr($f).'" value="'.esc_attr($b[$f]??'').'" '.($f==='name'?'required':'').'></label></p>';
            echo '</div><p><label><input type="checkbox" name="social_web" value="1" '.checked($b['social_web']??true,true,false).'> Show configured links on event pages</label> · <label><input type="checkbox" name="social_email" value="1" '.checked($b['social_email']??true,true,false).'> Show links in email</label></p><div class="foa-fields">';
            foreach(array('logo'=>'Primary logo','reverse_logo'=>'Reverse logo') as $f=>$label){echo '<div><h3>'.esc_html($label).'</h3>'; $this->foa_media_field($f,$b[$f]??0); echo '</div>';}
            echo '</div><h3>Colors (HEX or RGB)</h3><div class="foa-fields">';
            $base=$this->foundation_palettes()['corporate']; foreach(array_merge($this->foundation_fields(),array('dark','light_text')) as $j=>$f) echo '<p><label>'.esc_html(ucwords(str_replace('_',' ',$f))).'<input name="colors['.esc_attr($f).']" value="'.esc_attr($b['colors'][$f]??($base[$j]??($f==='dark'?'#193b60':'#ffffff'))).'"></label></p>';
            echo '</div>'; break;
        case 'mail':
            echo '<h2>Choose how WordPress sends messages</h2><p>Freedom of Assembly uses the WordPress mailer, including SMTP or transactional email plugins. Configure a verified sender in your chosen provider; no credentials are collected here.</p><p><label>Provider / plugin (optional) <input name="provider" value="'.esc_attr($state['provider']??'').'" placeholder="e.g. WP Mail SMTP"></label></p><p>Current mail safety mode: <strong>'.esc_html($this->alpha_mail_mode()).'</strong></p><p><a class="button" href="'.esc_url($this->admin_url_for('freedomofassembly-mail-safety')).'" target="_blank" rel="noopener noreferrer">Configure Mail Safety &amp; send controlled test</a></p><p>Check SPF, DKIM and DMARC results in the test inbox. Setup does not change mail safety mode.</p>'; break;
        case 'exports':
            echo '<h2>Plan your data exports</h2><p>CSV and mail-merge exports are available in Invitees and Reports. This preference is for planning; it does not configure a live CRM integration or change the CSV fields.</p><div class="foa-fields"><p><label>Destination / database <input name="export_target" value="'.esc_attr($state['export_target']??'').'" placeholder="e.g. Salesforce, Excel, none"></label></p><p><label>Retention and privacy notes <textarea name="retention" rows="3">'.esc_textarea($state['retention']??'').'</textarea></label></p></div><p>Store only the data necessary for your events. Retention notes do not automatically delete records.</p>'; break;
        case 'access':
            echo '<h2>Who manages your events?</h2><h3>1. WordPress site access</h3><p>WordPress accounts and site roles control sign-in and access to WordPress features. Use the least-privileged role appropriate for each person.</p><p><a class="button" href="'.esc_url(admin_url('users.php')).'" target="_blank" rel="noopener noreferrer">Manage WordPress users</a></p><h3>2. Freedom of Assembly event access</h3><p>Assign plugin capabilities and event-specific responsibilities separately. WordPress administrators retain site-wide privileges.</p><ul><li><strong>Event Admin:</strong> manages events and associated data.</li><li><strong>Events Coordinator:</strong> manages invitations and guests for assigned events.</li><li><strong>Event Contributor:</strong> may add and view guests for events assigned in Privacy &amp; system health. Contributors cannot export or send reminders.</li><li><strong>Check-in staff</strong> use the dedicated WordPress check-in role and an event-specific Attendance assignment.</li><li><strong>WordPress Administrator:</strong> site settings, company branding, Hub and sponsor administration.</li></ul><p><a class="button" href="'.esc_url($this->admin_url_for('freedomofassembly-users')).'" target="_blank" rel="noopener noreferrer">Manage FOA user access</a></p><p>For check-in only, enter WordPress usernames in Attendance → Admission settings &amp; staff access for the specific event. Only grant permissions people need. No account or role is created here.</p>'; break;
        case 'venues':
            $this->venue_editor();break;
        case 'tickets':
            echo '<h2>Should new events have tickets?</h2><p>For public Attendance RSVP events, enable the optional waitlist per event under Registration → Capacity and availability.</p><p>Choose starting settings for new events. Change them for individual events under Registration and tickets. Existing events keep their current settings. Assign staff separately for each event.</p>';
            $this->admission_fields($this->initial_policy());break;
        case 'hub':
            $this->hub_display_fields();
            echo '<h2>How should events be displayed?</h2><p>Use a WordPress page or page builder Shortcode module. Hub listings are opt-in; invitation eligibility is separate.</p><div class="foa-fields"><p><label>Default layout <select name="layout">';
            foreach(array('cards','list','calendar') as $v) echo '<option value="'.esc_attr($v).'" '.selected(get_option('foa_hub_layout','cards'),$v,false).'>'.esc_html(ucfirst($v)).'</option>';
            echo '</select></label></p><p><label>Default event period <select name="period">';
            foreach(array('future'=>'Upcoming & ongoing','past'=>'Previous','all'=>'All dates') as $v=>$label) echo '<option value="'.esc_attr($v).'" '.selected($this->foa_hub_period(),$v,false).'>'.esc_html($label).'</option>';
            echo '</select></label></p></div><p>Use <code>[foa_events]</code> or <code>[foa_calendar period="future"]</code>. For a basic landing page, simply omit the shortcode.</p><p><a href="'.esc_url($this->admin_url_for('foa-hub')).'" target="_blank" rel="noopener noreferrer">Manage public event listings</a></p>'; break;
        case 'event':
            echo '<h2>Create or revisit an event</h2><p>Existing events are retained. Choose your saved venue and admission mode on the dashboard. Check the time zone, then use guided setup. Set recurrence after saving the first date. Review staff access in Attendance before publishing.</p><p><a class="button" href="'.esc_url($this->admin_url_for('freedomofassembly')).'" target="_blank" rel="noopener noreferrer">Open event dashboard</a> <a class="button button-primary" href="'.esc_url($this->admin_url_for('freedomofassembly')).'#freedomofassembly-add-event" target="_blank" rel="noopener noreferrer">Create a new event</a></p>';
            foreach($this->get_events() as $e) echo '<p><a href="'.esc_url($this->foa_workflow_url($e->id,'details')).'" target="_blank" rel="noopener noreferrer">'.esc_html($e->title.' — '.$e->status).'</a></p>'; break;
        case 'finish':
            $default=$this->initial_policy();$places=$this->library_places();
            echo '<p>New events · '.esc_html($this->ticket_labels()[$default['mode']]).' · '.esc_html($places[get_option('foa_default_place','')]['venue']??'No default venue').' · '.count($places).' saved venues</p>';
            echo '<h2>Review your setup</h2><ul>'; foreach($steps as $k=>$label) if($k!=='finish') echo '<li>'.esc_html($label).' — '.(!empty($state['done'][$k])?'Reviewed':'Not completed / skipped').'</li>'; echo '</ul><p>Finish setup whenever ready. Skipped items remain available and your existing settings remain as they are.</p>'; break;
        }
        echo '<div class="foa-workflow-actions">';
        if($i>0) echo '<a class="button" href="'.esc_url($this->foa_onboarding_url($keys[$i-1])).'">Back</a> ';
        if($step!=='finish') echo '<button class="button" name="operation" value="skip" formnovalidate>Skip</button> ';
        echo '<button class="button button-primary" name="operation" value="save">'.($step==='finish'?'Finish setup':'Save &amp; next').'</button> <a href="'.esc_url($this->admin_url_for('freedomofassembly')).'">Exit setup</a></div></form></section></div>';
    }
    public function foa_onboarding_save() {
        if(!current_user_can('manage_options')) wp_die('Access denied');
        check_admin_referer('foa_onboarding'); $steps=$this->foa_onboarding_steps(); $keys=array_keys($steps); $step=(isset($_POST['step']) && is_string($_POST['step']) ? sanitize_key(wp_unslash($_POST['step'])) : '');
        if(!isset($steps[$step])) wp_die('Invalid setup step');
        $state=get_option('foa_onboarding',array()); $i=array_search($step,$keys,true);
        $op=(isset($_POST['operation']) && is_string($_POST['operation']) ? sanitize_key(wp_unslash($_POST['operation'])) : '');
        if($step==='venues'&&in_array($op,['place','default','remove','save'],true)){
            $this->store_place($op);
            if($op!=='save'){wp_safe_redirect(add_query_arg('stored',1,$this->foa_onboarding_url('venues')));exit;}
        }
        if($op==='save'){
            if($step==='tickets')update_option('foa_new_policy',$this->read_policy(),false);
            if($step==='hub')$this->save_hub_display();
            if($step==='installation') update_option('gatherflow_installation_type',(isset($_POST['installation']) && is_string($_POST['installation']) && sanitize_key(wp_unslash($_POST['installation']))==='dedicated')?'dedicated':'integrated',false);
            if($step==='brand') $state['brand']=$this->foa_save_brand_profile();
            if($step==='mail') $state['provider']=sanitize_text_field(wp_unslash($_POST['provider']??''));
            if($step==='exports'){ $state['export_target']=sanitize_text_field(wp_unslash($_POST['export_target']??'')); $state['retention']=sanitize_textarea_field(wp_unslash($_POST['retention']??'')); }
            if($step==='hub') $this->foa_save_hub_defaults(isset($_POST['layout']) && is_string($_POST['layout']) ? sanitize_key(wp_unslash($_POST['layout'])) : 'cards',isset($_POST['period']) && is_string($_POST['period']) ? sanitize_key(wp_unslash($_POST['period'])) : 'future');
            $state['done'][$step]=true;
            if($step==='finish') $state['complete']=true;
        }
        $state['step']=$keys[$i+1]??'finish'; update_option('foa_onboarding',$state,false);
        wp_safe_redirect($step==='finish'?$this->admin_url_for('freedomofassembly',array('freedomofassembly_message'=>'Initial setup completed.')):$this->foa_onboarding_url($state['step'])); exit;
    }
}
