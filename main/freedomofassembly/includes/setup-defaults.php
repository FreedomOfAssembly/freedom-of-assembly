<?php
defined('ABSPATH') || exit;
trait FOA_Setup_Defaults {
    private function library_places(){
        $places=(array)get_option('foa_places',[]);
        uasort($places,static fn($a,$b)=>strnatcasecmp($a['venue'],$b['venue']));
        return $places;
    }
    private function place_selector($field,$selected='',$label='Saved venue'){
        echo '<label>'.esc_html($label).' <select name="'.esc_attr($field).'"><option value="">'.($field==='new_place'?'Use preset location or enter later':'None selected').'</option>';
        foreach($this->library_places() as $key=>$v){
            echo '<option value="'.esc_attr($key).'" '.selected($selected,$key,false);
            if($field==='pick_place')echo ' data-place="'.esc_attr(wp_json_encode($v)).'"';
            echo '>'.esc_html($v['venue'].($v['address']?' — '.$v['address']:'')).'</option>';
        }
        echo '</select></label>';
    }
    private function venue_editor(){
        $places=$this->library_places();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only venue selection.
        $edit=(isset($_GET['edit_place']) && is_string($_GET['edit_place']) ? sanitize_key(wp_unslash($_GET['edit_place'])) : '');
        $v=$places[$edit]??[];
        $url=$this->foa_onboarding_url('venues');
        echo '<h2>Venue library</h2><p>Save shared locations for event organizers. Each event keeps its own copy. Changes here leave existing events intact.</p>';
        $this->place_selector('default_place',get_option('foa_default_place',''),'Default for new events');
        echo '<p><button class="button" name="operation" value="default">Save default</button></p>';
        if($places){
            echo '<input id="foa-find-place" type="search" placeholder="Search name or address" aria-label="Search venues"><div class="foa-places">';
            foreach($places as $key=>$item){
                echo '<div><strong>'.esc_html($item['venue']).'</strong><span>'.esc_html($item['address']).'</span><a href="'.esc_url(add_query_arg('edit_place',$key,$url).'#foa-place-fields').'">Edit</a></div>';
            }
            echo '</div>';
        }
        echo '<fieldset id="foa-place-fields"><legend>'.($v?'Edit venue':'Add a venue').'</legend><input type="hidden" name="place_id" value="'.esc_attr($v?$edit:'').'"><div class="foa-fields">';
        foreach(['venue'=>'Venue name','address'=>'Street address, city and country','maps_url'=>'Google Maps link (optional)','maps_embed_url'=>'Google Maps embed URL (optional)'] as $field=>$title){
            echo '<label>'.esc_html($title).'<input maxlength="'.($field==='venue'?255:2000).'" type="'.(str_starts_with($field,'maps')?'url':'text').'" name="place['.esc_attr($field).']" value="'.esc_attr($v[$field]??'').'"></label>';
        }
        echo '</div><p>Leave both links blank to generate a map from the name and address. For an embed, paste the Google Maps URL only.</p><p><label><input type="checkbox" name="make_default" value="1"> Make this venue the default</label></p><button class="button" name="operation" value="place">Save venue &amp; stay here</button>';
        if($v)echo ' <a class="button" href="'.esc_url($url).'">Cancel edit</a> <button type="submit" class="button-link-delete" name="operation" value="remove" formnovalidate>Remove from library</button>';
        echo '</fieldset>';
    }
    private function store_place($operation){
        $places=$this->library_places();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only called by foa_onboarding_save() after capability and nonce verification.
        $key=(isset($_POST['place_id']) && is_string($_POST['place_id']) ? sanitize_key(wp_unslash($_POST['place_id'])) : '');
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only called by foa_onboarding_save() after capability and nonce verification.
        $default=(isset($_POST['default_place']) && is_string($_POST['default_place']) ? sanitize_key(wp_unslash($_POST['default_place'])) : '');
        if($default!==''&&!isset($places[$default]))wp_die('Reload the library and choose a current venue.');
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only called by foa_onboarding_save() after capability and nonce verification. Only individually sanitized allowed venue fields are saved.
        $input=isset($_POST['place']) && is_array($_POST['place']) ? wp_unslash($_POST['place']) : [];
        $input=array_filter($input,'is_string');
        $name=sanitize_text_field($input['venue']??'');
        if($key!==''&&!isset($places[$key]))wp_die('This venue was removed. Reload the library.');
        if($operation==='remove'){
            if(!$key)wp_die('Select a venue first.');
            unset($places[$key]);
            $default=get_option('foa_default_place','');
            if($default===$key)$default='';
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only called by foa_onboarding_save() after capability and nonce verification.
        }elseif($operation!=='default'&&($name!==''||$operation==='place'||array_filter($input)||isset($_POST['make_default']))){
            if(!$name)wp_die('Enter a venue name. Use Back to return.');
            $address=sanitize_text_field($input['address']??'');
            $maps_url=esc_url_raw($input['maps_url']??'',['https']);
            $maps_embed_url=esc_url_raw($input['maps_embed_url']??'',['https']);
            if($maps_embed_url && !preg_match('~^https://(?:www\.|maps\.)?google\.com/maps(?:/|\?)~i',$maps_embed_url))wp_die('Use an HTTPS Google Maps embed URL or leave it blank.');
            $key=$key?:wp_generate_uuid4();
            $places[$key]=['venue'=>$name,'address'=>$address,'maps_url'=>$maps_url,'maps_embed_url'=>$maps_embed_url];
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only called by foa_onboarding_save() after capability and nonce verification.
            if(isset($_POST['make_default']))$default=$key;
        }
        update_option('foa_places',$places,false);
        update_option('foa_default_place',$default,false);
    }
    private function place_copy($key){
        if(!$key)return [];
        $v=$this->library_places()[$key]??null;
        if(!$v)wp_die('This venue is no longer available. Refresh and choose another.');
        if(!$v['maps_url'])$v['maps_url']='https://www.google.com/maps/search/?api=1&query='.rawurlencode(trim($v['venue'].', '.$v['address'],', '));
        return $v;
    }
    private function ticket_labels(){
        return ['rsvp'=>'Registration without tickets','ticket'=>'Complimentary tickets','none'=>'No registration'];
    }
    private function admission_fields($p,$full=true){
        echo '<div class="foa-policy"><label>Admission <select name="foa_mode">';
        foreach($this->ticket_labels() as $key=>$label)echo '<option value="'.esc_attr($key).'" '.selected($p['mode'],$key,false).'>'.esc_html($label).'</option>';
        echo '</select></label>';
        if($full){
            echo '<div class="foa-ticket-options"><label>Transfers <select name="foa_transfer">';
            foreach(['no'=>'Non-transferable','approval'=>'Organizer approval','yes'=>'Allow transfers'] as $key=>$label)echo '<option value="'.esc_attr($key).'" '.selected($p['transfer'],$key,false).'>'.esc_html($label).'</option>';
            echo '</select></label><label><input type="checkbox" name="foa_auto" '.checked($p['auto'],true,false).'> Include a ticket link in confirmation emails</label><label>Admission instructions<textarea name="foa_note" maxlength="400">'.esc_textarea($p['note']).'</textarea></label></div><label><input type="checkbox" name="foa_walk" '.checked($p['walk'],true,false).'> Allow managers to add walk-ins</label>';
        }
        echo '<p class="description">Tickets require Attendance RSVP. Interest and contact forms keep their response purpose. No registration hides the public form.</p></div>';
    }
    private function initial_policy(){
        return array_replace(['mode'=>'rsvp','transfer'=>'no','auto'=>1,'walk'=>0,'note'=>''],(array)get_option('foa_new_policy',[]),['staff'=>[]]);
    }
    private function read_policy(){
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only called from nonce-protected event save or onboarding save.
        $mode=isset($_POST['foa_mode']) && is_string($_POST['foa_mode']) ? sanitize_key(wp_unslash($_POST['foa_mode'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only called from nonce-protected event save or onboarding save.
        $transfer=isset($_POST['foa_transfer']) && is_string($_POST['foa_transfer']) ? sanitize_key(wp_unslash($_POST['foa_transfer'])) : '';
        return ['mode'=>isset($this->ticket_labels()[$mode])?$mode:'rsvp',
        'transfer'=>in_array($transfer,['no','yes','approval'],true)?$transfer:'no',
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only called from nonce-protected event save or onboarding save.
        'auto'=>isset($_POST['foa_auto']),'walk'=>isset($_POST['foa_walk']),'note'=>sanitize_textarea_field(wp_unslash($_POST['foa_note']??''))];
    }
    private function new_policy($purpose){
        $p=$this->initial_policy();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only called by the nonce-protected event creation handler.
        $mode=isset($_POST['foa_mode']) && is_string($_POST['foa_mode']) ? sanitize_key(wp_unslash($_POST['foa_mode'])) : '';
        if(isset($this->ticket_labels()[$mode]))$p['mode']=$mode;
        if($purpose!=='rsvp'&&$p['mode']==='ticket')$p['mode']='rsvp';
        return $p;
    }
    private function clear_door_data($id,$delete){
        global $wpdb;
        foreach(['foa_in_','foa_transfer_','foa_transferred_'] as $prefix){
            $like=$wpdb->esc_like($prefix.(int)$id.'_').'%';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Enumerate option keys for privacy cleanup; use WordPress delete_option() for each actual removal.
            foreach($wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",$like)) as $key)delete_option($key);
        }
        if($delete)foreach(['foa_admission_','foa_sponsors_','foa_visual_category_','gatherflow_brand_snapshot_','foa_capacity_preferences_','foa_capacity_threshold_','foa_series_parent_'] as $prefix)delete_option($prefix.$id);
    }
}
