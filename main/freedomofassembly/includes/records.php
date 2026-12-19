<?php
defined('ABSPATH') || exit;
trait FOA_Records {
    private function safety_tables(){
        return ['guests'=>$this->invitees_table,'responses'=>$this->responses_table,'reminders'=>$this->reminders_table,'referrals'=>$this->referrals_table,'suppressions'=>$this->suppressions_table];
    }
    public function retention_daily(){
        foreach($this->get_events() as $e){
            if($e->status==='archived' && $this->safety_policy($e->id)['days'])$this->clean48($e->id,false);
        }
        update_option('foa_retention_run',gmdate('Y-m-d H:i').' UTC',false);
    }
    private function due48($e,$days,$manual){
        if(!$e || $e->status!=='archived'||(!$manual&&!$days))return false;
        try{
            $end=new DateTimeImmutable($e->event_date.' '.$e->end_time,new DateTimeZone($e->timezone?:'UTC'));
            if($e->end_time<$e->start_time)$end=$end->modify('+1 day');
            return $end->getTimestamp()+($manual?0:$days*86400)<time();
        }catch(Throwable $x){return false;}
    }
    private function clean48($id,$manual){
        global $wpdb;
        $lock=$this->foa_event_lock($id);if(!$lock)return false;
        try{
            $e=$this->get_event($id);
            if(!$this->due48($e,$this->safety_policy($id)['days'],$manual))return false;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Privacy export and erasure access current personal records and cannot rely on cached copies of deleted records.
            $rows=$wpdb->get_results($wpdb->prepare("SELECT id,rsvp_status FROM %i WHERE event_id=%d",$this->invitees_table, $id));
            if($wpdb->last_error)return false;
            $summary=['total'=>count($rows),'confirmed'=>0,'present'=>0,'date'=>gmdate('Y-m-d H:i')];
            foreach($rows as $g){
                if($g->rsvp_status==='attending')$summary['confirmed']++;
                if(get_option('foa_in_'.$id.'_'.$g->id))$summary['present']++;
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Privacy export and erasure access current personal records and cannot rely on cached copies of deleted records.
            if(false===$wpdb->query('START TRANSACTION'))return false;
            foreach($this->safety_tables() as $type=>$table){
                if($type==='suppressions')continue;
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Privacy export and erasure access current personal records and cannot rely on cached copies of deleted records.
                if(false===$wpdb->delete($table,['event_id'=>$id])){$wpdb->query('ROLLBACK');return false;}
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Privacy export and erasure access current personal records and cannot rely on cached copies of deleted records.
            if(false===$wpdb->query('COMMIT'))return false;
            $this->clear_door_data($id,false);
            $this->wl_clear($id,false);
            delete_option('foa_ack_'.$id);
            if($rows || !get_option('foa_aggregate_'.$id))update_option('foa_aggregate_'.$id,$summary,false);
            $p=$this->safety_policy($id);$p['days']=0;update_option('foa_protect_'.$id,$p,false);
            $this->audit48('Anonymized archived roster',$id);
            return true;
        }finally{$this->foa_event_unlock($lock);}
    }
    public function privacy_exporters($list){
        $list['foa-events']=['exporter_friendly_name'=>'Freedom of Assembly','callback'=>[$this,'privacy_export48']];return $list;
    }
    public function privacy_erasers($list){
        $list['foa-events']=['eraser_friendly_name'=>'Freedom of Assembly','callback'=>[$this,'privacy_erase48']];return $list;
    }
    private function subject48($email,$page,$erase){
        global $wpdb;
        $events=$this->get_events();
        $event=$events[max(0,$page-1)]??null;
        $done=$page>=count($events);
        $data=[];$removed=false;$messages=[];
        $email=$this->normalize_email($email);
        $emit=static function($key,$label,$values)use(&$data){
            $fields=[];
            foreach($values as $name=>$value)if(is_scalar($value)&&$value!=='')$fields[]=['name'=>ucfirst(str_replace('_',' ',$name)),'value'=>esc_html((string)$value)];
            if($fields)$data[]=['group_id'=>'foa-records','group_label'=>'Freedom of Assembly','item_id'=>'foa-'.$key,'data'=>array_merge([['name'=>'Record','value'=>esc_html($label)]],$fields)];
        };
        if($page===1 && is_email($email)){
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Privacy export and erasure access current personal records and cannot rely on cached copies of deleted records.
            $opt=$wpdb->get_row($wpdb->prepare("SELECT email, active, unsubscribed_at FROM %i WHERE email_normalized=%s",$this->suppressions_table, $email));
            if($opt){
                if($erase)$messages[]='An opt-out record was retained to preserve communication preferences.';
                else $emit('opt','Communication preference',(array)$opt);
            }
        }
        if($event && is_email($email)){
            $id=(int)$event->id;
            $lock=$this->foa_event_lock($id);
            if(!$lock)$messages[]='Event busy. Retry this request.';
            else try{
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Privacy export and erasure access current personal records and cannot rely on cached copies of deleted records.
                $guests=$wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE event_id=%d AND email_normalized=%s",$this->invitees_table, $id,$email));
                if($wpdb->last_error)throw new RuntimeException();
                $rows=$this->wl_rows($id);
                if(isset($rows[$email])){
                    if($erase){unset($rows[$email]);if(!$this->wl_save($id,$rows))throw new RuntimeException();$removed=true;}
                    else $emit("wait-$id",$event->title,['email'=>$email,'joined_utc'=>gmdate('c',$rows[$email]['joined'])]);
                }
                foreach($guests as $g){
                    $gid=(int)$g->id;
                    $key=$id.'_'.$gid;
                    $ack=get_option('foa_ack_'.$id,[]);
                    if(!$erase){
                        $fields=array_intersect_key((array)$g,array_flip(['first_name','last_name','organization','updated_first_name','updated_last_name','updated_organization','email','rsvp_status','response_at','additional_answers','created_at']));
                        $fields['check_in']=get_option('foa_in_'.$key,[])['time']??'';
                        $fields['acknowledged_utc']=$ack[$gid]??'';
                        $emit("guest-$key",$event->title,$fields);
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Privacy export and erasure access current personal records and cannot rely on cached copies of deleted records.
                        foreach($wpdb->get_results($wpdb->prepare("SELECT id,rsvp_status,submitted_first_name,submitted_last_name,submitted_organization,additional_answers,created_at FROM %i WHERE event_id=%d AND invitee_id=%d",$this->responses_table, $id,$gid)) as $reply)$emit('reply-'.$reply->id,$event->title,(array)$reply);
                        continue;
                    }
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Privacy export and erasure access current personal records and cannot rely on cached copies of deleted records.
                    if(false===$wpdb->query('START TRANSACTION'))throw new RuntimeException();
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Privacy export and erasure access current personal records and cannot rely on cached copies of deleted records.
                    foreach([$this->responses_table,$this->reminders_table] as $t)if(false===$wpdb->delete($t,['event_id'=>$id,'invitee_id'=>$gid]))throw new RuntimeException();
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Privacy export and erasure access current personal records and cannot rely on cached copies of deleted records.
                    if(false===$wpdb->delete($this->invitees_table,['event_id'=>$id,'id'=>$gid]))throw new RuntimeException();
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Privacy export and erasure access current personal records and cannot rely on cached copies of deleted records.
                    if(false===$wpdb->query('COMMIT'))throw new RuntimeException();
                    foreach(['foa_in_','foa_transfer_','foa_transferred_'] as $prefix)delete_option($prefix.$key);
                    unset($ack[$gid]);update_option('foa_ack_'.$id,$ack,false);$removed=true;
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Privacy export and erasure access current personal records and cannot rely on cached copies of deleted records.
                $refs=$wpdb->get_results($wpdb->prepare("SELECT id,first_name,last_name,organization,email FROM %i WHERE event_id=%d AND email_normalized=%s",$this->referrals_table, $id,$email));
                foreach($refs as $r){
                    if(!$erase)$emit('ref-'.$r->id,$event->title,(array)$r);
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Privacy export and erasure access current personal records and cannot rely on cached copies of deleted records.
                    else{if(false===$wpdb->delete($this->referrals_table,['id'=>$r->id]))throw new RuntimeException();$removed=true;}
                }
                if($erase){
                    foreach([$this->referrals_table,$this->invitees_table] as $table){
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Privacy export and erasure access current personal records and cannot rely on cached copies of deleted records.
                        $changed=$wpdb->update($table,['referred_by_name'=>'','referred_by_email'=>''],['event_id'=>$id,'referred_by_email'=>$email]);
                        if(false===$changed)throw new RuntimeException();
                        if($changed)$removed=true;
                    }
                }
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Privacy export and erasure access current personal records and cannot rely on cached copies of deleted records.
                foreach($wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",$wpdb->esc_like('foa_transfer_'.$id.'_').'%')) as $key){
                    $to=get_option($key);
                    if(strtolower($to['email']??'')!==$email)continue;
                    if($erase){delete_option($key);$removed=true;}
                    else $emit($key,$event->title,array_intersect_key($to,array_flip(['first_name','last_name','email'])));
                }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Privacy export and erasure access current personal records and cannot rely on cached copies of deleted records.
            }catch(Throwable $x){$wpdb->query('ROLLBACK');$messages[]='Review event #'.$id.' and retry the request.';}
            finally{$this->foa_event_unlock($lock);}
            if($removed){$this->audit48('Personal records erased',$id);$this->wl_tick($id);}
        }
        return $erase?['items_removed'=>$removed,'items_retained'=>!!$messages,'messages'=>$messages,'done'=>$done]:['data'=>$data,'done'=>$done];
    }
    public function privacy_export48($email,$page=1){return $this->subject48($email,$page,false);}
    public function privacy_erase48($email,$page=1){return $this->subject48($email,$page,true);}
}
