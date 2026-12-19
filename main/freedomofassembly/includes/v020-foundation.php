<?php
if (!defined('ABSPATH')) exit;
trait FreedomOfAssembly_Foundation {
    private function foundation_palettes() {
        return array('corporate'=>array('#193b60','#547a9b','#ffffff','#263746','#193b60','#547a9b','#ffffff','#0073aa'), 'cocktail'=>array('#191919','#b89a53','#faf6ed','#292929','#191919','#b89a53','#191919','#806226'), 'holiday'=>array('#8c2031','#c7a35b','#fff8ec','#333333','#8c2031','#214d3b','#ffffff','#8c2031'), 'contemporary'=>array('#244c4a','#529d93','#edf7f5','#263746','#244c4a','#244c4a','#ffffff','#244c4a'), 'minimal'=>array('#242424','#666666','#ffffff','#333333','#242424','#242424','#ffffff','#444444'));
    }
    private function foa_palettes() { return $this->foundation_palettes() + get_option('gatherflow_custom_palettes',array()); }
    private function foundation_fields() { return array('primary','secondary','background','body','headline','button','button_text','link'); }
    private function foundation_color($value) {
        if (!is_string($value)) return null;
        $value=trim($value);
        if(preg_match('/^rgb\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*\)$/i',$value,$m) && max((int)$m[1],(int)$m[2],(int)$m[3])<=255) return sprintf('#%02x%02x%02x',$m[1],$m[2],$m[3]);
        return sanitize_hex_color($value);
    }
    private function foa_save_brand_profile() {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called by foundation_save() or foa_onboarding_save(), both checking their admin nonce and capability.
            $brands=get_option('gatherflow_brands',array()); $id=(isset($_POST['brand_id']) && is_string($_POST['brand_id']) ? sanitize_key(wp_unslash($_POST['brand_id'])) : '');
            if(!$id || !isset($brands[$id])) $id=wp_generate_uuid4();
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called by foundation_save() or foa_onboarding_save(), both checking their admin nonce and capability.
            $b=array(); foreach(array('name','reply_name') as $f) $b[$f]=sanitize_text_field(wp_unslash($_POST[$f]??''));
            if(!$b['name']) wp_die('Company name required.');
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called by foundation_save() or foa_onboarding_save(), both checking their admin nonce and capability.
            foreach(array('website','linkedin','facebook','instagram','youtube','x','privacy') as $f) $b[$f]=esc_url_raw(wp_unslash($_POST[$f]??''),array('http','https'));
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called by foundation_save() or foa_onboarding_save(), both checking their admin nonce and capability.
            $b['social_web']=!empty($_POST['social_web']); $b['social_email']=!empty($_POST['social_email']);
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called by foundation_save() or foa_onboarding_save(), both checking their admin nonce and capability.
            $b['reply_email']=sanitize_email(wp_unslash($_POST['reply_email']??''));
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called by foundation_save() or foa_onboarding_save(), both checking their admin nonce and capability.
            foreach(array('logo','reverse_logo') as $f) { $v=absint($_POST[$f]??0); $b[$f]=wp_attachment_is_image($v)?$v:0; }
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called by foundation_save() or foa_onboarding_save(), both checking their admin nonce and capability.
            $base=$this->foundation_palettes()['corporate']; foreach(array_merge($this->foundation_fields(),array('dark','light_text')) as $i=>$f) { $b['colors'][$f]=$this->foundation_color(sanitize_text_field(isset($_POST['colors'][$f]) && is_string($_POST['colors'][$f]) ? wp_unslash($_POST['colors'][$f]) : '')) ?: ($base[$i]??($f==='dark'?'#193b60':'#ffffff')); }
            $brands[$id]=$b; update_option('gatherflow_brands',$brands,false); return $id;
    }
    public function foundation_save() {
        if(!current_user_can('manage_options')) wp_die('Access denied',403);
        check_admin_referer('freedomofassembly_foundation');
        $op=(isset($_POST['operation']) && is_string($_POST['operation']) ? sanitize_key(wp_unslash($_POST['operation'])) : '');
        if($op==='setup') { update_option('gatherflow_installation_type',(isset($_POST['installation']) && is_string($_POST['installation']) && sanitize_key(wp_unslash($_POST['installation']))==='dedicated')?'dedicated':'integrated',false); }
        if($op==='brand') $id=$this->foa_save_brand_profile();
        if($op==='apply') {
            $event=$this->get_event(absint($_POST['event_id']??0)); if(!$event) wp_die('Invalid event');
            $brands=get_option('gatherflow_brands',array()); $id=(isset($_POST['brand_id']) && is_string($_POST['brand_id']) ? sanitize_key(wp_unslash($_POST['brand_id'])) : ''); $b=$brands[$id]??array();
            $palette=(isset($_POST['palette']) && is_string($_POST['palette']) ? sanitize_key(wp_unslash($_POST['palette'])) : ''); $presets=$this->foa_palettes();
            $colors=$palette==='brand'?($b['colors']??array()):array_combine($this->foundation_fields(),$presets[$palette]??$presets['corporate']);
            if(!$colors) wp_die('Select a brand first.');
            foreach($this->foundation_fields() as $f) { $v=sanitize_text_field(isset($_POST['override'][$f]) && is_string($_POST['override'][$f]) ? wp_unslash($_POST['override'][$f]) : ''); if($v!=='') { $c=$this->foundation_color($v); if(!$c) wp_die('Invalid color: '.esc_html($f)); $colors[$f]=$c; } }
            if(!empty($_POST['palette_name'])) { $name=sanitize_text_field(wp_unslash($_POST['palette_name'])); $custom=get_option('gatherflow_custom_palettes',array()); $key='custom_'.sanitize_key($name); if($key==='custom_' || isset($custom[$key])) wp_die('Choose a unique palette name.'); $custom[$key]=array_map(static function($f) use ($colors){return $colors[$f];},$this->foundation_fields()); update_option('gatherflow_custom_palettes',$custom,false); }
            $map=array('email_header_background_color'=>'primary','email_divider_color'=>'secondary','email_card_background_color'=>'background','email_body_text_color'=>'body','email_heading_color'=>'headline','email_button_background_color'=>'button','email_button_hover_color'=>'button','email_button_text_color'=>'button_text');
            $data=array(); foreach($map as $column=>$f) $data[$column]=$colors[$f];
            $page_map=array('hero_solid_color'=>'primary','heading_color'=>'headline','body_text_color'=>'body','accent_color'=>'button','details_background_color'=>'background','card_background_color'=>'background','rsvp_background_color'=>'primary','footer_background_color'=>'primary');
            foreach($page_map as $column=>$f) $data[$column]=$colors[$f];
            $data['hero_background_mode']=$event->hero_background_mode??'solid';
            $data['hero_text_color']=$data['hero_title_color']=$data['hero_eyebrow_color']=$data['rsvp_text_color']=$data['rsvp_heading_color']=$data['rsvp_kicker_color']=$data['rsvp_intro_color']=$data['footer_text_color']=$data['email_header_text_color']=$this->foa_contrast($colors['primary']);
            $data['details_background_mode']=$data['rsvp_background_mode']='color';
            if($b) $data['gatherflow_logo_id']=$b['reverse_logo']?:$b['logo'];
            if($b) { $data['email_logo_id']=$b['reverse_logo']?:$b['logo']; $data['reply_to_email']=$b['reply_email']; $data['reply_to_name']=$b['reply_name']?:$b['name']; }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
            global $wpdb; if(false===$wpdb->update($this->events_table,$data,array('id'=>$event->id))) wp_die('Could not save event branding.');
            update_option('gatherflow_brand_snapshot_'.(int)$event->id,array('brand_id'=>$id,'brand'=>$b,'palette'=>$palette,'colors'=>$colors),false);
        }
        if($op==='clear_log') delete_option('gatherflow_mail_activity');
        if($op==='apply' && !empty($_POST['return_event'])) { $guided=$this->foa_next_after_save((int)$event->id,array('freedomofassembly_message'=>'Company branding applied.')); wp_safe_redirect($guided?:$this->admin_url_for('freedomofassembly-event',array('event_id'=>(int)$event->id,'foa_tab'=>'design','freedomofassembly_message'=>'Company branding applied.'))); exit; }
        wp_safe_redirect(admin_url(!empty($_POST['return_event']) && $op==='apply' ? 'admin.php?page=freedomofassembly-event&event_id='.(int)$event->id : 'admin.php?page=freedomofassembly-foundation&saved=1'.($op==='brand'?'&brand='.rawurlencode($id):''))); exit;
    }
    private function foa_contrast($hex) { $hex=ltrim($hex,'#'); if(strlen($hex)===3) $hex=preg_replace('/(.)/','$1$1',$hex); $v=array_map(static function($x){$x=hexdec($x)/255;return $x<=.04045?$x/12.92:pow(($x+.055)/1.055,2.4);},str_split($hex,2)); return (.2126*$v[0]+.7152*$v[1]+.0722*$v[2])>.179?'#000000':'#ffffff'; }
    private function foundation_log($mode,$status) {
        $log=get_option('gatherflow_mail_activity',array()); $log=array_values(array_filter($log,static function($r){return ($r['time']??0)>time()-30*DAY_IN_SECONDS;}));
        $log[]=array('time'=>time(),'mode'=>$mode,'status'=>$status); update_option('gatherflow_mail_activity',array_slice($log,-200),false);
    }
    private function foa_foundation_form_open() {
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="freedomofassembly_foundation">';
        wp_nonce_field('freedomofassembly_foundation');
    }
    public function foundation_page() {
        if(!current_user_can('manage_options')) wp_die('Access denied');
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only brand selection and status.
        $brands=get_option('gatherflow_brands',array()); $id=sanitize_key($_GET['brand']??(array_key_first($brands)??'')); $b=$brands[$id]??array();
        echo '<div class="wrap foa-foundation"><h1>Company branding</h1><nav class="foa-section-links" aria-label="Brand settings sections"><a href="#foa-brand-profiles">Companies</a><a href="#foa-apply-brand">Apply branding</a><a href="#foa-installation-preferences">Installation</a><a href="#foa-email-health">Email health</a></nav>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only brand selection and status.
        if(isset($_GET['saved'])) echo '<div class="notice notice-success"><p>Saved.</p></div>';
        echo '<section class="foa-workflow-card" id="foa-brand-profiles"><div class="foa-workflow-head"><h2>Company profiles</h2><a class="button button-primary" href="'.esc_url(admin_url('admin.php?page=freedomofassembly-foundation&brand=new')).'">+ Add company</a></div><p>Select a saved company to edit its branding, or create a new profile.</p><div class="foa-brand-grid">';
        foreach($brands as $key=>$brand) {
            $selected=$key===$id;
            echo '<a class="foa-company-card'.($selected?' is-selected':'').'" '.($selected?'aria-current="true"':'').' href="'.esc_url(add_query_arg('brand',$key,admin_url('admin.php?page=freedomofassembly-foundation'))).'#foa-company-editor"><span class="foa-company-logo">'.(!empty($brand['logo'])?wp_get_attachment_image(absint($brand['logo']),'medium'):'<span class="dashicons dashicons-building" aria-hidden="true"></span>').'</span><strong>'.esc_html($brand['name']).'</strong><span class="foa-company-website">'.esc_html($brand['website']??'').'</span><span class="foa-brand-swatches">';
            foreach(array('primary','secondary','background','headline','link') as $field){$color=$this->foundation_color($brand['colors'][$field]??'');if($color)echo '<span title="'.esc_attr($field.' '.$color).'" style="background:'.esc_attr($color).'"></span>';}
            echo '</span><span class="foa-company-action">'.($selected?'Selected':'Edit company').'</span></a>';
        }
        if(!$brands) echo '<p>No company profiles yet. Add a company below.</p>';
        echo '</div></section><section class="foa-workflow-card" id="foa-company-editor"><h2>'.($b?'Edit '.esc_html($b['name']):'Add company').'</h2>';
        $this->foa_foundation_form_open(); echo '<input type="hidden" name="brand_id" value="'.esc_attr($id).'">';
        echo '<div class="foa-fields">';
        foreach(array('name'=>'Company name','website'=>'Website','linkedin'=>'LinkedIn URL','facebook'=>'Facebook URL','instagram'=>'Instagram URL','youtube'=>'YouTube URL','x'=>'X URL','privacy'=>'Privacy URL','reply_name'=>'Reply-to name','reply_email'=>'Reply-to email') as $f=>$label) echo '<p><label>'.esc_html($label).' <input class="regular-text" name="'.esc_attr($f).'" value="'.esc_attr($b[$f]??'').'" '.($f==='name'?'required':'').'></label></p>';
        echo '</div><h3>Social links</h3><p><label><input type="checkbox" name="social_web" value="1" '.checked($b['social_web']??true,true,false).'> Show configured links on event pages</label> &nbsp; <label><input type="checkbox" name="social_email" value="1" '.checked($b['social_email']??true,true,false).'> Show configured links in event emails</label></p><h3>Company logos</h3><div class="foa-fields">';
        foreach(array('logo'=>'Primary logo','reverse_logo'=>'Reverse logo') as $f=>$label) { $attachment=absint($b[$f]??0); echo '<div class="foa-logo"><strong>'.esc_html($label).'</strong><div class="foa-logo-preview '.($f==='reverse_logo'?'foa-dark':'').'">'.($attachment?wp_get_attachment_image($attachment,'medium'):'No logo selected').'</div><input type="hidden" name="'.esc_attr($f).'" value="'.(int)$attachment.'"><button type="button" class="button foa-choose-logo">Select or upload logo</button> <button type="button" class="button foa-remove-logo">Remove</button></div>'; }
        echo '</div><h3>Brand colors</h3><div class="foa-fields">';
        $base=$this->foundation_palettes()['corporate']; foreach(array_merge($this->foundation_fields(),array('dark','light_text')) as $i=>$f) echo '<p><label>'.esc_html(ucwords(str_replace('_',' ',$f))).' <input class="foa-color" name="colors['.esc_attr($f).']" value="'.esc_attr($b['colors'][$f]??$base[$i]??($f==='dark'?'#193b60':'#ffffff')).'"></label></p>';
        echo '</div><p>Colors accept HEX or rgb(r,g,b). Choose or upload logos using the Media Library.</p><button class="button button-primary" name="operation" value="brand">Save company</button></form></section><section class="foa-workflow-card" id="foa-apply-brand"><h2>Apply branding to an event</h2><p>Applies selected colors to event pages and emails. Blank overrides retain the base palette. System palettes are never edited.</p>'; $this->foa_foundation_form_open(); echo '<div class="foa-fields"><p><label>Event<select name="event_id">'; foreach($this->get_events() as $e) echo '<option value="'.(int)$e->id.'" '.selected($this->active_event_id(),(int)$e->id,false).'>'.esc_html($e->title).'</option>'; echo '</select></label></p><p><label>Company<select name="brand_id"><option value="">No company</option>'; foreach($brands as $key=>$brand) echo '<option value="'.esc_attr($key).'" '.selected($id,$key,false).'>'.esc_html($brand['name']).'</option>'; echo '</select></label></p><p><label>Palette<select name="palette"><option value="brand">Company branding</option>'; foreach($this->foa_palettes() as $key=>$p) echo '<option value="'.esc_attr($key).'">'.esc_html(ucwords(str_replace('_',' ',preg_replace('/^custom_/','',$key)))).'</option>'; echo '</select></label></p></div><details class="foa-palette-overrides"><summary>Customize individual palette colors (optional)</summary><div class="foa-fields">';
        foreach($this->foundation_fields() as $f) echo '<p><label>'.esc_html(ucwords(str_replace('_',' ',$f))).' <input class="foa-color" name="override['.esc_attr($f).']" placeholder="Use palette default"></label></p>';
        echo '</div><p><label>Optional: save these colors as a new palette <input name="palette_name"></label></p></details><p><button class="button button-primary" name="operation" value="apply">Apply to event</button></p></form></section><section class="foa-workflow-card" id="foa-email-health"><h2>Email health</h2><p>Mode: '.esc_html($this->alpha_mail_mode()).'. SMTP is managed by WordPress or your SMTP plugin. Check Gmail Show original for SPF, DKIM and DMARC. Submitted does not mean delivered.</p><p>Activity: up to 200 entries, 30 days; no addresses, subjects, message bodies or tokens stored. Older entries are pruned on new activity.</p><table class="widefat"><thead><tr><th>UTC time</th><th>Mode</th><th>Status</th></tr></thead><tbody>';
        foreach(array_reverse(get_option('gatherflow_mail_activity',array())) as $r) if($r['time']>time()-30*DAY_IN_SECONDS) echo '<tr><td>'.esc_html(gmdate('Y-m-d H:i:s',$r['time'])).'</td><td>'.esc_html($r['mode']).'</td><td>'.esc_html($r['status']).'</td></tr>'; echo '</tbody></table>'; $this->foa_foundation_form_open(); echo '<p><button class="button" name="operation" value="clear_log">Clear activity</button></p></form></section>';
        echo '<section class="foa-workflow-card" id="foa-installation-preferences"><h2>Installation preferences</h2>'; $this->foa_foundation_form_open(); echo '<select name="installation">'; foreach(array('dedicated'=>'Dedicated events website / subdomain','integrated'=>'Existing WordPress website') as $k=>$v) echo '<option value="'.esc_attr($k).'" '.selected(get_option('gatherflow_installation_type','integrated'),$k,false).'>'.esc_html($v).'</option>'; echo '</select> <button class="button" name="operation" value="setup">Save</button></form><p>No homepage changes are made. Use existing registration shortcodes; configure the Events Hub separately.</p></section>';
        echo '</div>';
    }
}
