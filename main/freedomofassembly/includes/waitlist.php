<?php
defined('ABSPATH') || exit;
trait FOA_Waitlist {
    private function wl_config($id){
        return get_option('foa_wait_cfg_'.(int)$id,['enabled'=>0,'hours'=>24]);
    }
    private function wl_active($e){
        return $this->foa_open_rsvp($e) && $this->wl_config($e->id)['enabled']
            && $e->status==='published' && $this->registration_state($e)==='open' && !$this->foa_event_is_past($e);
    }
    private function wl_rows($id){
        return get_option('foa_wait_'.(int)$id,[]);
    }
    // Refresh request-local option caches after acquiring the shared event lock.
    private function wl_refresh($id){
        foreach(['foa_wait_','foa_wait_cfg_'] as $prefix) wp_cache_delete($prefix.(int)$id,'options');
        wp_cache_delete('notoptions','options');
    }
    private function wl_save($id,$rows){
        $key='foa_wait_'.(int)$id;
        return update_option($key,$rows,false) || $this->wl_rows($id)===$rows;
    }
    private function wl_blocked($e,$email=''){
        if($this->event_capacity_reached($e))return true;
        if(!$this->wl_active($e))return false;
        $rows=$this->wl_rows($e->id);
        if(!$rows)return false;
        global $wpdb;
        $free=(int)$e->capacity-$this->confirmed_attendee_count($e->id);
        if($wpdb->last_error)return true;
        foreach($rows as $address=>$row){
            if($row['until'] && $row['until']<=time())continue;
            if($free<=0)return true;
            if($email===$address && $row['until']>time())return false;
            --$free;
        }
        return $free<=0;
    }
    private function wl_fields($id){
        $cfg=$this->wl_config($id);$rows=$this->wl_rows($id);
        echo '<fieldset><legend><strong>Event waitlist</strong></legend><input type="hidden" name="wl_present" value="1"><label><input type="checkbox" name="wl_enable" value="1" '.checked($cfg['enabled'],1,false).'> Offer a waitlist when public attendance registration fills</label><p><label>Hours to accept an offer <input type="number" name="wl_hours" min="1" max="168" value="'.(int)$cfg['hours'].'"></label></p><p>Verified requests receive priority in order. The registration deadline and event end take precedence. Turning this off pauses the queue and releases priority. Existing deadlines continue.</p>';
        if($rows){
            echo '<details><summary>Waitlist entries ('.count($rows).')</summary><p>Check entries to remove on save. After three failures, offers pause. <label><input type="checkbox" name="wl_retry" value="1"> Retry failed offers on save</label></p>';
            foreach($rows as $address=>$row){
                $label=$row['until']?($row['until']<=time()?'Expired':'Offered until '.gmdate('M j, Y H:i',$row['until']).' UTC'):(!empty($row['failed'])?'Mail failed · check mail settings':'Waiting');
                echo '<p><label><input type="checkbox" name="wl_remove[]" value="'.esc_attr($row['id']).'"> Remove '.esc_html($address.' — '.$label).'</label></p>';
            }
            echo '</details>';
        }
        echo '</fieldset>';
    }
    private function wl_settings($id){
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only called by handle_save_event() after nonce and policy edit permission checks.
        if(empty($_POST['wl_present']))return;
        $this->wl_refresh($id);
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only called by handle_save_event() after nonce and policy edit permission checks.
        update_option('foa_wait_cfg_'.$id,['enabled'=>isset($_POST['wl_enable'])?1:0,'hours'=>max(1,min(168,(int)(isset($_POST['wl_hours']) && is_scalar($_POST['wl_hours']) && is_numeric($_POST['wl_hours']) ? sanitize_text_field(wp_unslash($_POST['wl_hours'])) : 24)))],false);
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only called by handle_save_event() after nonce and policy edit permission checks.
        if(!empty($_POST['wl_remove']) || !empty($_POST['wl_retry'])){
            $rows=$this->wl_rows($id);
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only called by handle_save_event() after nonce and policy edit permission checks.
            if(!empty($_POST['wl_retry']))foreach($rows as $a=>$r)$rows[$a]['tries']=0;
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only called by handle_save_event() after nonce and policy edit permission checks.
            foreach($rows as $a=>$r)if(in_array($r['id'],(array)($_POST['wl_remove']??[]),true))unset($rows[$a]);
            $this->wl_save($id,$rows);
        }
    }
    private function wl_link($id,$email,$op,$ttl,$row=''){
        $token=bin2hex(random_bytes(32));
        set_transient('foa_wl_'.hash('sha256',$token),[$id,$email,$op,$row],$ttl);
        return add_query_arg(['action'=>'foa_wait_confirm','proof'=>$token],admin_url('admin-post.php'));
    }
    private function wl_request($e,$email){
        $key='foa_wl_req_'.hash('sha256',$e->id.':'.$email);
        if(get_transient($key))return;
        set_transient($key,1,120);
        $r=$this->wl_rows($e->id)[$email]??null;
        $leave=$r && (!$r['until'] || $r['until']>time());
        $url=$this->wl_link((int)$e->id,$email,$leave?'leave':'join',900,$r['id']??'');
        $title=$leave?'You are already on the waitlist':'Confirm your waitlist request';
        $this->alpha_mail($email,$title.' — '.$e->title,'<h2>'.esc_html($e->title).'</h2><p>'.$title.'. This link expires in 15 minutes. Ignore this email to make no change.</p><p><a href="'.esc_url($url).'">'.($leave?'Leave waitlist':'Confirm my place on the waitlist').'</a></p>', ['Content-Type: text/html; charset=UTF-8']);
    }
    public function wl_confirm(){
        nocache_headers();
        header('Referrer-Policy: no-referrer');
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public emailed one-time bearer proof is validated and consumed by the action; WordPress login nonce is not the authorization mechanism.
        $proof=isset($_GET['proof']) && is_string($_GET['proof']) ? sanitize_text_field(wp_unslash($_GET['proof'])) : '';
        if(!preg_match('/^[a-f0-9]{64}$/D',$proof))wp_die('This link has expired or was already used. Return to the event to request a new link.');
        $key='foa_wl_'.hash('sha256',$proof);
        $data=get_transient($key);
        if(!$data)wp_die('This link has expired or was already used. Return to the event to request a new link.');
        [$id,$email,$op,$row]=$data;
        $e=$this->get_event($id);
        if(!$e)wp_die('Event unavailable.');
        if((isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : 'GET')!=='POST'){
            echo '<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1"><title>Event waitlist</title><main style="max-width:32rem;margin:10vh auto;padding:20px;font:18px system-ui"><h1>'.esc_html($e->title).'</h1><p>Joining the waitlist does not confirm attendance.</p><form method="post"><button style="padding:14px;font:inherit">'.($op==='join'?'Join waitlist':'Leave waitlist').'</button></form></main>';
            exit;
        }
        $lock=$this->foa_event_lock($id);
        if(!$lock)wp_die('Please try again.');
        $message='The waitlist has changed or registration has closed. Please check the event page.';
        try{
            $this->wl_refresh($id);
            $rows=$this->wl_rows($id);
            $e=$this->get_event($id);
            if(get_transient($key)===$data){
                delete_transient($key);
                if($op==='leave' && isset($rows[$email]) && $rows[$email]['id']===$row){
                    unset($rows[$email]);
                    if($this->wl_save($id,$rows))$message='You have left the waitlist.';
                }elseif($op==='join' && $this->wl_active($e) && $this->wl_blocked($e) && $this->wl_eligible($id,$email)){
                    if(isset($rows[$email]) && $rows[$email]['until'] && $rows[$email]['until']<=time())unset($rows[$email]);
                    $rows[$email]??=['id'=>wp_generate_uuid4(),'until'=>0,'joined'=>time()];
                    if($this->wl_save($id,$rows))$message='You are on the waitlist. Watch your inbox for a place offer. Attendance is not yet confirmed.';
                }
            }
        }finally{$this->foa_event_unlock($lock);}
        $this->wl_tick($id);
        wp_die(esc_html($message).' <a href="'.esc_url($this->event_page_url($e)).'">Return to event</a>','Event waitlist',['response'=>200]);
    }
    private function wl_eligible($id,$email){
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Capacity and admission decisions require current guest rows; a cached count could admit too many attendees.
        $guest=$wpdb->get_row($wpdb->prepare("SELECT active,rsvp_status FROM %i WHERE event_id=%d AND email_normalized=%s",$this->invitees_table, $id,$email));
        return !$wpdb->last_error && (!$guest || ($guest->active && $guest->rsvp_status!=='attending'));
    }
    private function wl_schedule($id,$time){
        $args=[(int)$id];
        $next=wp_next_scheduled('foa_wait_tick',$args);
        if(!$next || $next>$time){
            if($next)wp_unschedule_event($next,'foa_wait_tick',$args);
            wp_schedule_single_event($time,'foa_wait_tick',$args);
        }
    }
    public function wl_tick($id){
        $id=(int)$id;
        if(!$this->wl_rows($id))return;
        $lock=$this->foa_event_lock($id);
        if(!$lock){$this->wl_schedule($id,time()+60);return;}
        $send=[];
        try{
            $this->wl_refresh($id);
            $e=$this->get_event($id);
            if(!$this->wl_active($e))return;
            global $wpdb;
            $free=$e->capacity-$this->confirmed_attendee_count($id);
            if($wpdb->last_error){$this->wl_schedule($id,time()+300);return;}
            $rows=$this->wl_rows($id);
            $hours=$this->wl_config($id)['hours'];
            $next=time()+3600;
            foreach($rows as $email=>$r){
                if(!$this->wl_eligible($id,$email)){
                    if($wpdb->last_error){$this->wl_schedule($id,time()+300);return;}
                    unset($rows[$email]);continue;
                }
                if($r['until']){
                    if($r['until']<=time()){unset($rows[$email]);continue;}
                    $next=min($next,$r['until']);--$free;
                }
            }
            foreach($rows as $email=>$r){
                if($free<=0 || count($send)>=5)break;
                if($r['until'])continue;
                if(($r['tries']??0)>=3)break;
                $rows[$email]['until']=time()+3600*$hours;
                $rows[$email]['failed']=false;
                $send[$email]=$rows[$email];--$free;
            }
            if(!$this->wl_save($id,$rows)){$this->wl_schedule($id,time()+300);return;}
            if($rows)$this->wl_schedule($id,$free>0 && count($send)>=5?time()+60:$next);
        }finally{$this->foa_event_unlock($lock);}
        foreach($send as $email=>$r){
            $leave=$this->wl_link($id,$email,'leave',$hours*3600,$r['id']);
            $body='<h2>'.esc_html($e->title).'</h2><p>A place is available for '.esc_html($email).'. Complete your RSVP before '.gmdate('M j, Y H:i',$r['until']).' UTC or registration close or event end, whichever comes first. Use this email address to request a private registration link, then confirm attendance.</p><p><a href="'.esc_url($this->event_page_url($e)).'">Register for this event</a></p><p><a href="'.esc_url($leave).'">Release my place</a></p>';
            if($this->alpha_mail($email,'A place is available — '.$e->title,$body,['Content-Type: text/html; charset=UTF-8']))continue;
            $lock=$this->foa_event_lock($id);
            if(!$lock)continue;
            try{
                $this->wl_refresh($id);$rows=$this->wl_rows($id);
                if(($rows[$email]??null)===$r){
                    $rows[$email]['until']=0;$rows[$email]['failed']=true;
                    $rows[$email]['tries']=1+($r['tries']??0);
                    $this->wl_save($id,$rows);$this->wl_schedule($id,time()+900);
                }
            }finally{$this->foa_event_unlock($lock);}
        }
    }
    private function wl_clear($id,$delete){
        delete_option('foa_wait_'.(int)$id);
        if($delete)delete_option('foa_wait_cfg_'.(int)$id);
        wp_clear_scheduled_hook('foa_wait_tick',[(int)$id]);
    }
}
