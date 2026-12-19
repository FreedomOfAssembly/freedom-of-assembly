<?php
defined('ABSPATH') || exit;
trait FOA_Snapshot {
    private function crypto_ready(){
        return function_exists('openssl_encrypt') && function_exists('openssl_decrypt') && in_array('aes-256-gcm',openssl_get_cipher_methods(),true);
    }
    private function seal48($payload){
        if(!$this->crypto_ready())throw new RuntimeException();
        $iv=random_bytes(12);
        $cipher=openssl_encrypt(json_encode($payload,JSON_THROW_ON_ERROR),'aes-256-gcm',hash_hmac('sha256','foa-snapshot-1:'.get_current_blog_id(),wp_salt('auth'),true),OPENSSL_RAW_DATA,$iv,$tag);
        if($cipher===false)throw new RuntimeException();
        return ['format'=>'foa-private-1','content'=>base64_encode($iv.$tag.$cipher)];
    }
    private function open48($file){
        if(!$this->crypto_ready())throw new RuntimeException();
        $bytes=base64_decode($file['content'],true);
        if(!$bytes||strlen($bytes)<29)throw new RuntimeException();
        $plain=openssl_decrypt(substr($bytes,28),'aes-256-gcm',hash_hmac('sha256','foa-snapshot-1:'.get_current_blog_id(),wp_salt('auth'),true),OPENSSL_RAW_DATA,substr($bytes,0,12),substr($bytes,12,16));
        if($plain===false)throw new RuntimeException();
        return json_decode($plain,true,64,JSON_THROW_ON_ERROR);
    }
    private function portable48($event){
        return array_intersect_key($event,array_flip(['title','venue','address','event_date','start_time','end_time','timezone','capacity','description','registration_access','response_mode','maps_url']));
    }
    private function download48($e,$task){
        global $wpdb;
        $id=(int)$e->id;
        $file=['format'=>'foa-setup-1','event'=>$this->portable48((array)$e)];
        if($task==='backup'){
            $lock=$this->foa_event_lock($id);if(!$lock)wp_die('Event busy. Please retry.');
            try{
                $data=['event'=>(array)$this->get_event($id),'policy'=>$this->admission($id),'ack'=>$this->safety_policy($id)['ack']];
                foreach(['guests'=>$this->invitees_table,'responses'=>$this->responses_table] as $key=>$table){
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Authorized export or roster selection uses current plugin-owned records; avoid persisting attendee data or stale consent in an object cache.
                    $data[$key]=$wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE event_id=%d",$table,$id),ARRAY_A);
                    if($wpdb->last_error)throw new RuntimeException();
                }
                $file=$this->seal48($data);
            }catch(Throwable $x){$file=null;}
            finally{$this->foa_event_unlock($lock);}
        }
        $json=$file?wp_json_encode($file):false;
        if(!$json||strlen($json)>8388608)wp_die('Snapshot unavailable. Check OpenSSL, database access and the 8 MiB limit.');
        $this->audit48('Download · '.$task,$id);
        nocache_headers();header('Content-Type: application/json');
        header('Content-Disposition: attachment; filename="freedomofassembly-'.$task.'-'.$id.'.json"');
        wp_send_json($file);
    }
    private function import48($raw){
        global $wpdb;
        $started=false;
        try{
            $file=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
            $private=($file['format']??'')==='foa-private-1';
            if(!$private && ($file['format']??'')!=='foa-setup-1')throw new RuntimeException();
            $data=$private?$this->open48($file):$file;
            $v=$data['event'];
            foreach(['title','event_date','start_time','end_time','timezone'] as $field)if(!is_string($v[$field]??null)||!trim($v[$field]))throw new RuntimeException();
            $date=DateTimeImmutable::createFromFormat('!Y-m-d',$v['event_date'],new DateTimeZone($v['timezone']));
            if(!$date||$date->format('Y-m-d')!==$v['event_date'])throw new RuntimeException();
            foreach(['start_time','end_time'] as $field)if(!preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/D',$v[$field]))throw new RuntimeException();
            $title='Copy of '.sanitize_text_field($v['title']);
            $new=$this->blank_event_data($title,$v['event_date'],$v['start_time'],$v['end_time'],$v['timezone']);
            if($private){
                foreach(['id','title','slug','page_id','created_at','updated_at','duplicated_from','status','invitation_queue_started_at','invitation_queue_status'] as $key)unset($v[$key]);
                $new=array_replace($new,$v);
            }else{
                foreach(['venue','address'] as $key)$new[$key]=sanitize_text_field($v[$key]??'');
                $new['description']=sanitize_textarea_field($v['description']??'');
                $new['maps_url']=esc_url_raw($v['maps_url']??'',['https']);
                $new['capacity']=max(1,min(1000000,(int)($v['capacity']??1)));
                $new['registration_access']=($v['registration_access']??'')==='public'?'public':'invitation_only';
                $new['response_mode']=in_array($v['response_mode']??'',['rsvp','interest','contact'],true)?$v['response_mode']:'rsvp';
            }
            $new['status']='draft';$new['page_id']=0;$new['invitation_queue_status']='idle';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Restoring independent draft records requires plugin-owned tables and live transactional state.
            if(false===$wpdb->query('START TRANSACTION'))throw new RuntimeException();
            $started=true;
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Restoring independent draft records requires plugin-owned tables and live transactional state.
            if(!$wpdb->insert($this->events_table,$new))throw new RuntimeException();
            $id=(int)$wpdb->insert_id;
            if($private){
                $map=[];
                foreach($data['guests'] as $guest){
                    $old=$guest['id'];unset($guest['id']);
                    $guest['event_id']=$id;$guest['manage_token']=null;$guest['unsubscribe_token']=null;
                    $guest['invitation_queued']=0;$guest['referral_id']=0;$guest['referral_source_invitee_id']=0;
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Restoring independent draft records requires plugin-owned tables and live transactional state.
                    if(!$wpdb->insert($this->invitees_table,$guest))throw new RuntimeException();
                    $map[$old]=$wpdb->insert_id;
                }
                foreach($data['responses'] as $r){
                    if(!isset($map[$r['invitee_id']]))continue;
                    unset($r['id']);$r['event_id']=$id;$r['invitee_id']=$map[$r['invitee_id']];$r['manage_token']=null;
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Restoring independent draft records requires plugin-owned tables and live transactional state.
                    if(!$wpdb->insert($this->responses_table,$r))throw new RuntimeException();
                }
            }
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Restoring independent draft records requires plugin-owned tables and live transactional state.
            if(false===$wpdb->query('COMMIT'))throw new RuntimeException();
            $started=false;
        }catch(Throwable $x){
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Restoring independent draft records requires plugin-owned tables and live transactional state.
            if($started)$wpdb->query('ROLLBACK');
            wp_die('Import failed. Check file format, source site, encryption keys and database compatibility.');
        }
        if($private){
            $data['policy']['staff']=[];update_option('foa_admission_'.$id,$data['policy'],false);
            update_option('foa_protect_'.$id,['ack'=>(int)$data['ack']],false);
        }
        return $id;
    }
}
