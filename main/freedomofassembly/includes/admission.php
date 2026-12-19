<?php
defined('ABSPATH') || exit;
trait FOA_Admission {
    private function admission($id){
        return array_replace(['mode'=>'rsvp','transfer'=>'no','staff'=>[],'walk'=>0,'auto'=>1,'note'=>''],(array)get_option('foa_admission_'.(int)$id,[]));
    }
    private function door_url($id){
        return add_query_arg(['action'=>'foa_door','event_id'=>(int)$id],admin_url('admin-post.php'));
    }
    private function door_link($e){
        if(current_user_can(self::CAPABILITY)) echo '<p data-foa-panel="details"><a class="button" href="'.esc_url($this->door_url($e->id)).'">Tickets &amp; attendance</a> &nbsp; Configure admission, assign staff or open check-in.</p>';
    }
    private function ticket_guest($id,$gid){
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Capacity and admission decisions require current guest rows; a cached count could admit too many attendees.
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE event_id=%d AND id=%d AND active=1 AND rsvp_status='attending'",$this->invitees_table, $id,$gid));
    }
    private function ticket_name($g){
        return trim(($g->updated_first_name?:$g->first_name).' '.($g->updated_last_name?:$g->last_name));
    }
    private function ticket_hash($g,$purpose){
        return hash_hmac('sha256',implode('|',[$purpose,$g->event_id,$g->id,$g->email_normalized,$g->response_at]),wp_salt('auth'));
    }
    private function ticket_code($g){return strtoupper(substr($this->ticket_hash($g,'scan'),0,20));}
    private function ticket_url($g){
        return add_query_arg(['action'=>'foa_pass','event_id'=>$g->event_id,'guest'=>$g->id,'key'=>$this->ticket_hash($g,'view')],admin_url('admin-post.php'));
    }
    private function admission_head($title){
        nocache_headers();header('Referrer-Policy: no-referrer');header('X-Robots-Tag: noindex, nofollow');header('Content-Type: text/html; charset=UTF-8');
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.esc_html($title).'</title>';
        wp_enqueue_style('foa-standalone-door',plugins_url('assets/css/door.css',dirname(__DIR__).'/freedomofassembly.php'),array(),self::VERSION);
        wp_print_styles(array('foa-standalone-door'));
        echo '</head><body>';
    }
    private function door_scripts($files){
        // These pages are served directly through admin-post, with no theme footer.
        $handles=array();
        $allowed=array('vendor/qrcode'=>'foa-door-qrcode','vendor/jspdf.umd.min'=>'foa-door-jspdf','js/pass'=>'foa-door-pass','vendor/jsQR'=>'foa-door-jsqr','js/door'=>'foa-door-checkin');
        foreach($files as $file){
            if(!isset($allowed[$file])) continue;
            $handle=$allowed[$file];
            wp_enqueue_script($handle,plugins_url('assets/'.$file.'.js',dirname(__DIR__).'/freedomofassembly.php'),$handles,self::VERSION,false);
            $handles[]=$handle;
        }
        if($handles) wp_print_scripts($handles);
        echo '</body></html>';exit;
    }
    private function ticket_send($e,$g){
        if(!$g||$this->is_globally_suppressed($g->email))return false;
        $body='<p>'.esc_html($this->ticket_name($g)).',</p><h2>'.esc_html($e->title).'</h2><p>'.esc_html($e->event_date.' · '.$this->format_event_time($e).' · '.$e->venue).'</p><p><a href="'.esc_url($this->ticket_url($g)).'">View and download admission ticket</a></p>';
        return $this->alpha_mail($g->email,'Admission ticket — '.$e->title,$body,$this->mail_headers($e));
    }
    public function foa_pass(){
        $id=absint($_GET['event_id']??0);$gid=absint($_GET['guest']??0);
        $e=$this->get_event($id);$g=$this->ticket_guest($id,$gid);$p=$this->admission($id);
        $key=sanitize_text_field(wp_unslash($_GET['key']??''));
        if(!$e||$e->status!=='published'||$this->foa_event_is_past($e)||!$g||$p['mode']!=='ticket'||!hash_equals($this->ticket_hash($g,'view'),$key))wp_die('Ticket unavailable. Contact the organizer.');
        $pending='foa_transfer_'.$id.'_'.$gid;
        if(isset($_POST['request_transfer'])){
            check_admin_referer('transfer_'.$key);
            $lock=$this->foa_event_lock($id);
            if(!$lock)wp_die('Please retry.');
            try{
                $to=['first_name'=>sanitize_text_field(wp_unslash($_POST['first_name']??'')),'last_name'=>sanitize_text_field(wp_unslash($_POST['last_name']??'')),'email'=>sanitize_email(wp_unslash($_POST['email']??'')),'code'=>$this->ticket_code($g)];
                if($p['transfer']==='no'||!$to['first_name']||!$to['last_name']||!is_email($to['email'])||get_option('foa_in_'.$id.'_'.$gid)||$this->foa_event_is_past($e)||!$this->ticket_guest($id,$gid))throw new RuntimeException('Transfer unavailable.');
                if($p['transfer']==='approval'){
                    update_option($pending,$to,false);$msg='Request submitted. Your current ticket remains valid until approval.';
                }else{
                    $new=$this->transfer_seat($e,$g,$to);
                    $msg=$this->ticket_send($e,$new)?'Transfer completed. The replacement ticket was submitted to the mailer.':'Transfer completed. Contact the organizer to resend the replacement ticket.';
                }
            }catch(Throwable $ex){$msg='Transfer unavailable. Please contact the organizer.';}
            finally{$this->foa_event_unlock($lock);}
            wp_die(esc_html($msg),'Transfer',['response'=>200]);
        }
        $this->admission_head('Admission ticket');
        $logo=wp_get_attachment_image_url($e->email_logo_id,'medium');
        echo '<main class="pass"><section id="pass" style="--brand:'.esc_attr(sanitize_hex_color($e->heading_color)?:'#163d47').'">';
        if($logo)echo '<img id="logo" alt="" src="'.esc_url($logo).'">';
        echo '<small>COMPLIMENTARY ADMISSION</small><h1>'.esc_html($e->title).'</h1>';
        foreach([$this->ticket_name($g),$g->updated_organization?:$g->organization,$e->event_date.' · '.$this->format_event_time($e).' '.$e->timezone,$e->venue,$e->address,$p['note'],['no'=>'Non-transferable','approval'=>'Transfer requires approval','yes'=>'Transferable'][$p['transfer']]] as $line)if($line)echo '<p>'.esc_html($line).'</p>';
        echo '<div id="qr"></div><strong id="code">'.esc_html($this->ticket_code($g)).'</strong></section><div class="actions"><button id="download">Download PDF</button><button onclick="window.print()">Print</button></div>';
        if($p['transfer']!=='no'&&!$this->foa_event_is_past($e)&&!get_option('foa_in_'.$id.'_'.$gid)){
            echo '<details><summary>Transfer admission</summary><form method="post">';
            wp_nonce_field('transfer_'.$key);
            echo '<p>Completing a transfer releases your seat to the new guest and voids this ticket. Check their email carefully.</p><input required placeholder="First name" name="first_name"><input required placeholder="Last name" name="last_name"><input required type="email" name="email" placeholder="New guest email"><button name="request_transfer">'.($p['transfer']==='approval'?'Request approval':'Transfer now').'</button></form></details>';
        }
        echo '</main>';$this->door_scripts(['vendor/qrcode','vendor/jspdf.umd.min','js/pass']);
    }
    private function insert_seat($id,$to,$walk=false){
        global $wpdb;
        $now=current_time('mysql');
        if(!is_email($to['email'])||!$to['first_name']||!$to['last_name']||$this->is_globally_suppressed($to['email']))throw new RuntimeException('Verify guest details.');
        $data=['event_id'=>$id,'first_name'=>$to['first_name'],'last_name'=>$to['last_name'],'email'=>$to['email'],'email_normalized'=>$this->normalize_email($to['email']),'rsvp_status'=>'attending','response_at'=>$now,'created_at'=>$now,'updated_at'=>$now,'invitation_source'=>$walk?'walk_in':'transfer'];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Seat creation or transfer changes custom guest records in the current transaction.
        if(!$wpdb->insert($this->invitees_table,$data))throw new RuntimeException('Unable to add guest. Check for a duplicate email.');
        return (int)$wpdb->insert_id;
    }
    private function transfer_seat($e,$g,$to){
        global $wpdb;
        if(!$g||!hash_equals($this->ticket_code($g),$to['code'])||get_option('foa_in_'.$e->id.'_'.$g->id)||$this->foa_event_is_past($e))throw new RuntimeException('Ticket cannot be transferred.');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Seat creation or transfer changes custom guest records in the current transaction.
        if(false===$wpdb->query('START TRANSACTION'))throw new RuntimeException('Unable to start transfer.');
        try{
            $new=$this->insert_seat($e->id,$to);
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Seat creation or transfer changes custom guest records in the current transaction.
            if(1!==$wpdb->update($this->invitees_table,['active'=>0,'rsvp_status'=>'not_attending','manage_token'=>null,'invitation_queued'=>0,'updated_at'=>current_time('mysql')],['id'=>$g->id,'event_id'=>$e->id,'active'=>1,'rsvp_status'=>'attending','response_at'=>$g->response_at]))throw new RuntimeException('Original ticket changed.');
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Seat creation or transfer changes custom guest records in the current transaction.
            if(false===$wpdb->query('COMMIT'))throw new RuntimeException('Unable to commit.');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Seat creation or transfer changes custom guest records in the current transaction.
        }catch(Throwable $err){$wpdb->query('ROLLBACK');throw $err;}
        update_option('foa_transferred_'.$e->id.'_'.$g->id,$new,false);
        delete_option('foa_transfer_'.$e->id.'_'.$g->id);
        return $this->ticket_guest($e->id,$new);
    }
    private function door_roster($id){
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Capacity and admission decisions require current guest rows; a cached count could admit too many attendees.
        return $wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE event_id=%d AND active=1 AND rsvp_status='attending' ORDER BY last_name,first_name",$this->invitees_table, $id));
    }
    public function foa_door(){
        if(!is_user_logged_in()){wp_safe_redirect(wp_login_url($this->door_url(absint($_GET['event_id']??0))));exit;}
        $id=absint($_GET['event_id']??0);$e=$this->get_event($id);$p=$this->admission($id);
        $manager=current_user_can(self::CAPABILITY)&&$this->user_can_access_event(wp_get_current_user(),$id);
        if(!$e||(!$manager&&!in_array(get_current_user_id(),$p['staff'],true)))wp_die('Access denied.');
        $action=(isset($_POST['op']) && is_string($_POST['op']) ? sanitize_key(wp_unslash($_POST['op'])) : '');$msg='';
        if($action){
            check_admin_referer('door_'.$id);
            if(!$manager&&!in_array($action,['in','scan'],true))wp_die('Manager permission required.');
            $lock=$this->foa_event_lock($id);if(!$lock)wp_die('Check-in busy. Please retry.');
            try{
                $gid=absint($_POST['gid']??0);$g=$this->ticket_guest($id,$gid);
                if($action==='save'){
                    $staff=[];
                    foreach(preg_split('/[\s,]+/',sanitize_text_field(wp_unslash($_POST['staff']??'')),-1,PREG_SPLIT_NO_EMPTY) as $login){
                        $user=get_user_by('login',$login);
                        if(!$user)throw new RuntimeException('Unknown WordPress login. Settings unchanged.');
                        $staff[]=(int)$user->ID;
                    }
                    $new_mode=isset($_POST['mode'])&&is_string($_POST['mode'])?sanitize_key(wp_unslash($_POST['mode'])):'rsvp';
                    $new_transfer=isset($_POST['transfer'])&&is_string($_POST['transfer'])?sanitize_key(wp_unslash($_POST['transfer'])):'no';
                    $p=['staff'=>$staff,'walk'=>isset($_POST['walk']),'auto'=>isset($_POST['auto']),'mode'=>in_array($new_mode,['ticket','rsvp','none'],true)?$new_mode:'rsvp','transfer'=>in_array($new_transfer,['yes','approval','no'],true)?$new_transfer:'no','note'=>sanitize_textarea_field(wp_unslash($_POST['note']??''))];
                    if($p['mode']==='ticket'&&$e->response_mode!=='rsvp')throw new RuntimeException('Select Attendance RSVP in Registration before enabling tickets.');
                    update_option('foa_admission_'.$id,$p,false);$msg='Admission settings saved.';
                }elseif($action==='csv'){
                    $this->door_csv($id);
                }else{
                    if($e->status!=='published')throw new RuntimeException('Publish the event before using live attendance tools.');
                    if($action==='scan'){
                        $g=null;$code=strtoupper(trim((isset($_POST['code'])&&is_string($_POST['code'])?sanitize_text_field(wp_unslash($_POST['code'])):'')));
                        if($p['mode']==='ticket'&&strlen($code)===20)foreach($this->door_roster($id) as $row)if(hash_equals($this->ticket_code($row),$code)){$g=$row;break;}
                        if(!$g)throw new RuntimeException('Invalid, cancelled or wrong-event ticket.');
                        $gid=$g->id;$action='in';
                    }
                    if($action==='walk'){
                        if(!$p['walk']||($e->capacity>0&&$this->wl_blocked($e)))throw new RuntimeException('Walk-ins unavailable or event full.');
                        $gid=$this->insert_seat($id,['first_name'=>(isset($_POST['first_name'])&&is_string($_POST['first_name'])?sanitize_text_field(wp_unslash($_POST['first_name'])):''),'last_name'=>(isset($_POST['last_name'])&&is_string($_POST['last_name'])?sanitize_text_field(wp_unslash($_POST['last_name'])):''),'email'=>(isset($_POST['email'])&&is_string($_POST['email'])?sanitize_email(wp_unslash($_POST['email'])):'')],true);
                        $g=$this->ticket_guest($id,$gid);$action='in';
                    }
                    if(!$g)throw new RuntimeException('Confirmed guest unavailable.');
                    $k='foa_in_'.$id.'_'.$gid;$pending='foa_transfer_'.$id.'_'.$gid;
                    if($action==='in'){
                        if(!add_option($k,['time'=>current_time('mysql'),'user'=>get_current_user_id()],'',false))throw new RuntimeException('Already checked in · '.$this->ticket_name($g));
                        $msg='Checked in · '.$this->ticket_name($g);
                    }elseif($action==='undo'){delete_option($k);$msg='Check-in reversed.';}
                    elseif($action==='reject'){delete_option($pending);$msg='Request declined.';}
                    elseif(in_array($action,['approve','send'],true)&&$p['mode']==='ticket'){
                        if($action==='approve'){
                            if($p['transfer']!=='approval'||!($to=get_option($pending)))throw new RuntimeException('No current approval request.');
                            $g=$this->transfer_seat($e,$g,$to);$msg='Transferred. ';
                        }
                        $msg.=$this->ticket_send($e,$g)?'Ticket submitted to mailer.':'Ticket not sent. Check mail safety settings.';
                    }
                }
                if(method_exists($this,'audit48'))$this->audit48('Attendance · '.sanitize_key($action),$id);
            }catch(Throwable $err){$msg=$err instanceof RuntimeException?$err->getMessage():'Unable to complete request. Review the roster.';}
            finally{$this->foa_event_unlock($lock);}
            if($action==='csv')exit;
            set_transient('foa_door_msg_'.get_current_user_id().'_'.$id,$msg,60);wp_safe_redirect($this->door_url($id));exit;
        }
        $this->door_render($e,$p,$manager);
    }
    private function door_csv($id){
        nocache_headers();header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="attendance-'.(int)$id.'.csv"');
        $fp=self::foa_open_csv_output(false);
        fputcsv($fp,['Name','Email','Source','Present','Arrival (site time)','Staff ID'],',','"','');
        foreach($this->door_roster($id) as $g){
            $in=get_option('foa_in_'.$id.'_'.$g->id);
            $row=[$this->ticket_name($g),$g->email,$g->invitation_source,$in?'Yes':'No',$in['time']??'',$in['user']??''];
            self::foa_write_row($fp,$row);
        }
        self::foa_close_csv($fp);
    }
    private function door_form_open($id){
        echo '<form method="post" action="'.esc_url($this->door_url($id)).'">';
        wp_nonce_field('door_'.$id,'_wpnonce',false);
    }
    private function door_render($e,$p,$manager){
        $id=$e->id;$rows=$this->door_roster($id);$present=0;$walk=0;$arr=[];
        foreach($rows as $g){
            $arr[$g->id]=get_option('foa_in_'.$id.'_'.$g->id);
            if($arr[$g->id])$present++;
            if($g->invitation_source==='walk_in')$walk++;
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Capacity and admission decisions require current guest rows; a cached count could admit too many attendees.
        $transfers=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE event_id=%d AND invitation_source='transfer'",$this->invitees_table, $id));
        $this->admission_head('Attendance');
        echo '<p class="door-help">Check the event date before admitting guests. Scan a QR code, type the ticket number or search by name. A second scan shows the existing check-in. Ask a manager to reverse an error.</p>';
        if($e->status!=='published')echo '<p role="status">Publish this event to activate tickets and check-in.</p>';
        echo '<main><small>FREEDOM OF ASSEMBLY</small><h1>'.esc_html($e->title).'</h1><p>'.esc_html($e->event_date.' · '.$this->format_event_time($e).' · '.$e->status).'</p>';
        $notice=get_transient('foa_door_msg_'.get_current_user_id().'_'.$id);
        if($notice){delete_transient('foa_door_msg_'.get_current_user_id().'_'.$id);echo '<p role="status">'.esc_html($notice).'</p>';}
        if($manager){
            echo '<a href="'.esc_url($this->admin_url_for('freedomofassembly-event',['event_id'=>$id])).'">← Event settings</a><details><summary>Admission settings &amp; staff access</summary>'; $this->door_form_open($id);
            foreach(['mode'=>['Admission',['rsvp'=>'Registration without tickets','ticket'=>'Complimentary tickets','none'=>'No registration']],'transfer'=>['Ticket transfers',['no'=>'Non-transferable','approval'=>'Organizer approval','yes'=>'Allow transfers']]] as $k=>[$label,$choices]){
                echo '<label>'.esc_html($label).' <select name="'.esc_attr($k).'">';
                foreach($choices as $value=>$name)echo '<option value="'.esc_attr($value).'" '.selected($p[$k],$value,false).'>'.esc_html($name).'</option>';
                echo '</select></label>';
            }
            foreach(['auto'=>'Include ticket link in RSVP confirmations','walk'=>'Allow managers to add walk-ins'] as $k=>$label)echo '<label><input name="'.esc_attr($k).'" type="checkbox" '.checked($p[$k],true,false).'> '.esc_html($label).'</label>';
            $names=[];foreach($p['staff'] as $uid){$u=get_userdata($uid);if($u)$names[]=$u->user_login;}
            echo '<label>Admission instructions<textarea maxlength="400" name="note">'.esc_textarea($p['note']).'</textarea></label><label>Check-in staff · comma-separated WordPress usernames<input name="staff" value="'.esc_attr(implode(', ',$names)).'"></label><p>Share this page with assigned staff after saving. They sign in with their own WordPress accounts.</p><input readonly aria-label="Staff link" value="'.esc_attr($this->door_url($id)).'"><button name="op" value="save">Save admission settings</button></form></details>';
        }
        $total=count($rows);
        echo '<section class="stats">';
        foreach(['Confirmed'=>$total,'Checked in'=>$present,$this->foa_event_is_past($e)?'No-shows':'Expected'=>$total-$present,'Attendance'=>($total?round(100*$present/$total):0).'%','Walk-ins'=>$walk,'Transfers'=>$transfers,'Places left'=>$e->capacity?max(0,$e->capacity-$total):'—'] as $label=>$val)echo '<div><strong>'.esc_html($val).'</strong>'.esc_html($label).'</div>';
        echo '</section><div class="actions"><a href="'.esc_url($this->door_url($id)).'">Refresh roster</a><label><input type="checkbox" id="foa-refresh"> Auto-refresh every 20 seconds</label>';
        if($manager){$this->door_form_open($id); echo '<button name="op" value="csv">Download CSV</button></form><button onclick="window.print()">Print roster</button>';}
        echo '</div>';
        if($p['mode']==='ticket'){echo '<section class="tools"><button id="camera">Scan ticket</button><video hidden playsinline muted></video><p id="feedback" role="alert"></p>'; $this->door_form_open($id); echo '<input required id="manual" name="code" placeholder="Ticket code"><input type="hidden" name="op" value="scan"><button>Check in by code</button></form></section>';}
        if($manager&&$p['walk']){echo '<details><summary>Add walk-in</summary>'; $this->door_form_open($id); echo '<input required name="first_name" placeholder="First name"><input required name="last_name" placeholder="Last name"><input required type="email" name="email" placeholder="Email"><button name="op" value="walk">Add and check in</button></form></details>';}
        echo '<input type="search" id="find" aria-label="Filter guests" placeholder="Search guests"><p>Arrival times use the WordPress site timezone.</p>';
        foreach($rows as $g){
            $in=$arr[$g->id];$request=get_option('foa_transfer_'.$id.'_'.$g->id);
            echo '<article><div><strong>'.esc_html($this->ticket_name($g)).'</strong><br>'.esc_html($manager?$g->email:$this->masked_email($g->email)).'<br>'.esc_html($in?'Checked in · '.$in['time']:'Expected').'</div>'; $this->door_form_open($id); echo '<input type="hidden" name="gid" value="'.(int)$g->id.'">';
            if(!$in)echo '<button name="op" value="in">Check in</button>';
            elseif($manager)echo '<button name="op" value="undo">Undo</button>';
            if($manager&&$p['mode']==='ticket'&&$e->status==='published'){
                echo '<a href="'.esc_url($this->ticket_url($g)).'" target="_blank" rel="noopener">View ticket</a><button name="op" value="send">Send ticket</button>';
                if($request&&!$in)echo '<p>Transfer to '.esc_html($request['first_name'].' '.$request['last_name'].' · '.$request['email']).'</p><button name="op" value="approve">Approve</button><button name="op" value="reject">Decline</button>';
            }
            echo '</form></article>';
        }
        echo '</main>';$this->door_scripts(['vendor/jsQR','js/door']);
    }
}
