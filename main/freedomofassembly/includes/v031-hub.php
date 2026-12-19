<?php
if (!defined('ABSPATH')) exit;
trait FreedomOfAssembly_Hub {
    private function foa_event_brand_form($event) {
        echo '<section class="freedomofassembly-admin-card"><h2>Company branding</h2><p>Save other event edits before applying branding. This updates page and email colors while retaining the selected hero imagery.</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
        wp_nonce_field('freedomofassembly_foundation'); $this->foa_workflow_input();
        echo '<input type="hidden" name="action" value="freedomofassembly_foundation"><input type="hidden" name="return_event" value="1"><input type="hidden" name="event_id" value="'.(int)$event->id.'"><label>Company <select name="brand_id" required><option value="">Choose company</option>';
        $snapshot=get_option('gatherflow_brand_snapshot_'.(int)$event->id,array()); foreach(get_option('gatherflow_brands',array()) as $id=>$brand) echo '<option value="'.esc_attr($id).'" '.selected($snapshot['brand_id']??($snapshot['brand']['name']??''), isset($snapshot['brand_id'])?$id:$brand['name'],false).'>'.esc_html($brand['name']).'</option>';
        echo '</select></label> <label>Palette <select name="palette"><option value="brand" '.selected($snapshot['palette']??'brand','brand',false).'>Company branding</option>';
        foreach($this->foa_palettes() as $id=>$palette) echo '<option value="'.esc_attr($id).'" '.selected($snapshot['palette']??'brand',$id,false).'>'.esc_html(ucwords(str_replace('_',' ',preg_replace('/^custom_/','',$id)))).'</option>';
        echo '</select></label> <button class="button button-primary" name="operation" value="apply">Apply branding</button></form><p><a href="'.esc_url(admin_url('admin.php?page=freedomofassembly-presets')).'">Event Template Library (Event Presets)</a> · <a href="'.esc_url(admin_url('admin.php?page=foa-hub')).'">Events Hub listing settings</a></p></section>';
    }
    private function foa_hub_period() {
        $period=get_option('foa_hub_period','');
        return in_array($period,array('past','future','all'),true)?$period:(get_option('foa_hub_past',false)?'all':'future');
    }
    private function foa_hub_card_styles() { return array('classic'=>'Classic — image above text','overlay'=>'Full image — text overlay','minimal'=>'Compact — thumbnail and text'); }
    private function foa_hub_card_style() { $style=get_option('foa_hub_card_style','classic'); return isset($this->foa_hub_card_styles()[$style])?$style:'classic'; }
    private function foa_save_hub_defaults($layout,$period) {
        update_option('foa_hub_layout',in_array($layout,array('cards','list','calendar'),true)?$layout:'cards',false);
        $period=in_array($period,array('past','future','all'),true)?$period:'future';
        update_option('foa_hub_period',$period,false);
        update_option('foa_hub_past',$period==='all',false);
    }
    private function save_hub_display(){
        $prefs=[];
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called by foa_hub_save() or foa_onboarding_save(), both checking their admin nonce and capability.
        foreach(['desktop'=>6,'tablet'=>4,'mobile'=>3] as $k=>$v) $prefs[$k]=min(100,absint(isset($_POST[$k])&&is_string($_POST[$k])?wp_unslash($_POST[$k]):$v));
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called by foa_hub_save() or foa_onboarding_save(), both checking their admin nonce and capability.
        foreach(['group','monday','agenda'] as $k) $prefs[$k]=isset($_POST[$k])?1:0;
        update_option('foa_hub_display',$prefs,false);
    }
    private function hub_display_fields(){
        $prefs=get_option('foa_hub_display',['agenda'=>1]);
        echo '<section class="foa-workflow-card"><h2>Cards, lists and calendar</h2><p>Events per batch for cards and lists. Use 0 to show all.</p><div class="foa-fields">';
        foreach(['desktop'=>6,'tablet'=>4,'mobile'=>3] as $k=>$v) echo '<label>'.esc_html(ucfirst($k)).' <input type="number" min="0" max="100" name="'.esc_attr($k).'" value="'.(int)($prefs[$k]??$v).'"></label>';
        echo '</div>';
        foreach(['group'=>'Group recurring dates on cards and lists','monday'=>'Start weeks on Monday','agenda'=>'Show monthly agenda on phones'] as $k=>$label) echo '<p><label><input type="checkbox" name="'.esc_attr($k).'" '.checked(!empty($prefs[$k]),true,false).'> '.esc_html($label).'</label></p>';
        echo '<code>[foa_cards desktop="6" tablet="4" mobile="3" group="1"]</code></section>';
    }
    public function foa_hub_save() {
        if(!current_user_can('manage_options')) wp_die('Access denied');
        check_admin_referer('foa_hub');
        $this->save_hub_display();
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only individually validated event IDs are accepted and stored.
        $ids=array(); $listed=isset($_POST['listed'])&&is_array($_POST['listed'])?wp_unslash($_POST['listed']):array();
        foreach($listed as $id) { if(!is_string($id)||!ctype_digit($id)) continue; $e=$this->get_event(absint($id)); if($e) $ids[]=(int)$e->id; }
        update_option('foa_hub_listed',array_values(array_unique($ids)),false);
        $this->foa_save_hub_defaults((isset($_POST['layout'])&&is_string($_POST['layout'])?sanitize_key(wp_unslash($_POST['layout'])):''),(isset($_POST['period'])&&is_string($_POST['period'])?sanitize_key(wp_unslash($_POST['period'])):''));
        $style=(isset($_POST['card_style'])&&is_string($_POST['card_style'])?sanitize_key(wp_unslash($_POST['card_style'])):''); if(isset($this->foa_hub_card_styles()[$style])) update_option('foa_hub_card_style',$style,false);
        wp_safe_redirect(admin_url('admin.php?page=foa-hub&saved=1')); exit;
    }
    public function foa_hub_admin() {
        if(!current_user_can('manage_options')) wp_die('Access denied');
        $ids=get_option('foa_hub_listed',array());
        echo '<div class="wrap foa-hub-admin"><h1>Events Hub</h1><nav class="foa-section-links" aria-label="Hub settings sections"><a href="#foa-hub-builder">Embed shortcode</a><a href="#foa-hub-defaults">Display defaults</a><a href="#foa-hub-listings">Choose events</a><a href="#foa-hub-preview">Saved preview</a></nav><p>Display event listings on any WordPress page using a Shortcode block or your page builder’s shortcode module. Leave the shortcode off for a basic landing page. Only explicitly listed, published events with public, non-password-protected WordPress pages appear. Unlisted does not mean private; registration eligibility is separate.</p>';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status notice.
        if(isset($_GET['saved'])) echo '<div class="notice notice-success"><p>Saved. Purge page caches after changing listings.</p></div>';
        echo '<section class="foa-workflow-card" id="foa-hub-builder"><h2>Embed shortcode</h2><div class="foa-fields"><p><label>Layout<select id="foa-hub-build-layout">';
        foreach(array('events'=>'Site default','calendar'=>'Calendar','cards'=>'Cards','list'=>'List') as $k=>$v) echo '<option value="'.esc_attr($k).'">'.esc_html($v).'</option>';
        echo '</select></label></p><p><label>Event period<select id="foa-hub-build-period">';
        foreach(array(''=>'Site default','future'=>'Upcoming & ongoing','past'=>'Previous','all'=>'All events') as $k=>$v) echo '<option value="'.esc_attr($k).'">'.esc_html($v).'</option>';
        echo '</select></label></p><p><label>Card style <select id="foa-hub-build-style"><option value="">Site default</option>';
        foreach($this->foa_hub_card_styles() as $k=>$v) echo '<option value="'.esc_attr($k).'">'.esc_html($v).'</option>';
        echo '</select></label></p></div><p><input readonly id="foa-hub-code" class="regular-text" value="[foa_events]" aria-label="Generated shortcode"> <button type="button" class="button" id="foa-hub-copy">Copy shortcode</button> <span id="foa-hub-copy-status" aria-live="polite"></span></p><p>Examples: <code>[foa_calendar period="future"]</code> · <code>[foa_cards period="past"]</code> · <code>[foa_list period="all"]</code></p><p><a href="'.esc_url($this->admin_url_for('freedomofassembly-help',array('guide'=>'administrator'))).'#guide-event-hub">Event Hub instructions</a></p></section>';
        echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="foa_hub">'; wp_nonce_field('foa_hub');
        $this->hub_display_fields();
        echo '<section class="foa-workflow-card" id="foa-hub-defaults"><h2>Default layout &amp; period</h2><div class="foa-fields"><p><label>Default layout <select name="layout">'; foreach(array('cards','list','calendar') as $layout) echo '<option value="'.esc_attr($layout).'" '.selected(get_option('foa_hub_layout','cards'),$layout,false).'>'.esc_html(ucfirst($layout)).'</option>'; echo '</select></label></p><p><label>Event period <select name="period">';
        foreach(array('future'=>'Upcoming & ongoing','past'=>'Previous','all'=>'All events') as $k=>$v) echo '<option value="'.esc_attr($k).'" '.selected($this->foa_hub_period(),$k,false).'>'.esc_html($v).'</option>';
        echo '</select></label></p><p><label>Default card style <select name="card_style">';
        foreach($this->foa_hub_card_styles() as $k=>$v) echo '<option value="'.esc_attr($k).'" '.selected($this->foa_hub_card_style(),$k,false).'>'.esc_html($v).'</option>';
        echo '</select></label></p></div></section><section class="foa-workflow-card" id="foa-hub-listings"><h2>Choose events for public listings</h2><p>Listing reveals event title, date and page link. It does not change registration access. Drafts and archives are never displayed.</p>';
        echo '<div id="foa-hub-listing-tools" class="foa-library-tools" hidden><label>Find an event <input type="search" id="foa-hub-listing-search"></label><span id="foa-hub-listing-count" aria-live="polite"></span></div><div class="foa-hub-listings" id="foa-hub-listing-grid">';
        foreach($this->get_events() as $e) {
            $selected=in_array((int)$e->id,$ids,true);
            $post=$e->page_id?get_post((int)$e->page_id):null;
            $eligible=$e->status==='published' && $post && $post->post_status==='publish' && $post->post_password==='';
            $status=$eligible?($selected?'Selected for listing':'Not listed'):($e->status!=='published'?ucfirst($e->status).' — not visible':'Page unavailable or protected');
            echo '<label class="foa-hub-listing-row" data-search="'.esc_attr($e->title.' '.$e->event_date.' '.$e->status).'"><input type="checkbox" name="listed[]" value="'.(int)$e->id.'" '.checked($selected,true,false).'><span><strong>'.esc_html($e->title).'</strong><small>'.esc_html($this->format_event_date($e)).' · '.esc_html($this->admission($e->id)['mode']==='none'?'No registration':($e->registration_access==='public'?'Open registration':'Invitation only')).'</small></span><span class="foa-status foa-status-'.($eligible&&$selected?'open':'inactive').'">'.esc_html($status).'</span></label>';
        }
        echo '</div><div class="foa-save-bar"><span class="foa-save-state" aria-live="polite">Saved settings</span><button type="submit" class="button button-primary">Save Hub settings</button></div></section></form><section class="foa-workflow-card" id="foa-hub-preview"><h2>Preview: saved default</h2>';
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Own Hub renderer escapes URLs, text and JSON data attributes at construction.
        echo $this->foa_hub_shortcode(array());
        echo '</section></div>';
    }
    public function foa_calendar_shortcode($atts=array()) { return $this->foa_hub_shortcode(array_merge((array)$atts,array('layout'=>'calendar'))); }
    public function foa_cards_shortcode($atts=array()) { return $this->foa_hub_shortcode(array_merge((array)$atts,array('layout'=>'cards'))); }
    public function foa_list_shortcode($atts=array()) { return $this->foa_hub_shortcode(array_merge((array)$atts,array('layout'=>'list'))); }
    private function foa_event_is_past($e) {
        try {
            $tz=new DateTimeZone($e->timezone?:wp_timezone_string());
            $end=new DateTimeImmutable($e->event_date.' '.$e->end_time,$tz);
            if($e->end_time<$e->start_time) $end=$end->modify('+1 day');
            return $end->getTimestamp()<time();
        } catch(Exception $ex) { return $e->event_date<current_time('Y-m-d'); }
    }
    public function foa_hub_shortcode($atts=array()) {
        $raw=(array)$atts; $atts=shortcode_atts(array('layout'=>get_option('foa_hub_layout','cards'),'period'=>$this->foa_hub_period(),'style'=>$this->foa_hub_card_style()),$raw,'foa_events');
        $period=in_array($atts['period'],array('past','future','all'),true)?$atts['period']:$this->foa_hub_period();
        // Also support positional shorthand [foa_calendar past].
        if(isset($raw[0])&&in_array($raw[0],array('past','future','all'),true)&&!isset($raw['period'])) $period=$raw[0];
        $layout=in_array($atts['layout'],array('cards','list','calendar'),true)?$atts['layout']:'cards';
        $style=isset($this->foa_hub_card_styles()[$atts['style']])?$atts['style']:$this->foa_hub_card_style();
        $ids=get_option('foa_hub_listed',array()); $events=array(); $today=current_time('Y-m-d');
        foreach(array_reverse($this->get_events()) as $e) {
            if(!in_array((int)$e->id,$ids,true)||$e->status!=='published'||(!$e->page_id)) continue;
            $page=get_post((int)$e->page_id); if(!$page||$page->post_status!=='publish'||$page->post_password!=='') continue;
            $past=$this->foa_event_is_past($e); if(($period==='past'&&!$past)||($period==='future'&&$past)) continue;
            $events[]=$e;
        }
        if(!$events) return '<p>No events currently listed.</p>';
        if($period==='past') $events=array_reverse($events);
        $prefs=array_replace(['desktop'=>6,'tablet'=>4,'mobile'=>3,'group'=>0,'agenda'=>1,'monday'=>0],(array)get_option('foa_hub_display',[]));
        foreach($prefs as $key=>$value) $prefs[$key]=min(100,absint($raw[$key]??$value));
        $prefs['today']=$today;
        $out='<div data-foa-display="'.esc_attr(wp_json_encode($prefs)).'" class="foa-hub foa-hub-'.esc_attr($layout).($layout==='cards'?' foa-hub-style-'.esc_attr($style):'').'">';
        $groups=[];
        foreach($events as $e) {
            if($layout==='calendar'){
                $out.='<a data-day="'.esc_attr($e->event_date).'" href="'.esc_url($this->event_page_url($e)).'"><time>'.esc_html($e->event_date).'</time> <span>'.esc_html($e->title).'</span></a>';
                continue;
            }
            $groups[$prefs['group']?$this->foa_series_root($e->id):$e->id][]=$e;
        }
        foreach($groups as $dates){
            $e=array_shift($dates); $more='';
            if($dates){
                $more='<details class="foa-dates"><summary>Other dates ('.count($dates).')</summary>';
                foreach($dates as $other) $more.='<p><a href="'.esc_url($this->event_page_url($other)).'">'.esc_html($other->event_date.' · '.$other->title).'</a></p>';
                $more.='</details>';
            }
            if($layout==='list'){
                $out.='<article class="foa-hub-list-item"><h3><a href="'.esc_url($this->event_page_url($e)).'">'.esc_html($e->title).'</a></h3><p>'.esc_html($this->format_event_date($e)).'</p>'.$more.'</article>';
                continue;
            }
            $image=wp_get_attachment_image(absint($this->foa_sponsors($e)['thumbnail']??0),'medium_large',false,array('alt'=>'','loading'=>'lazy','class'=>'foa-hub-card-image'));
            $out.='<article class="foa-hub-card"><a class="foa-hub-card-link" href="'.esc_url($this->event_page_url($e)).'"><div class="foa-hub-card-media'.($image?'':' foa-hub-card-no-image').'">'.$image.'</div><div class="foa-hub-card-text"><h3>'.esc_html($e->title).'</h3><p>'.esc_html($this->format_event_date($e)).'</p></div></a>'.$more.'</article>';
        }
        return $out.'</div>';
    }
}
