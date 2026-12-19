<?php
// Local smoke test only — no live WP or DB.
define('ABSPATH',__DIR__.'/');
error_reporting(E_ALL);
set_error_handler(function($severity,$message,$file,$line){throw new ErrorException($message,0,$severity,$file,$line);});
class MockDB {
 public $prefix='wp_',$last_error='';
 function prepare($query,...$args){
  if(count($args)===1&&is_array($args[0]))$args=$args[0];
  $index=0;
  return preg_replace_callback('/%%|%[idsf]/',function($m)use(&$index,$args){
   if($m[0]==='%%')return $m[0];
   $value=$args[$index++]??null;
   // The stub does not execute SQL. Resolve only table identifiers so the existing fixture routing works.
   return $m[0]==='%i'?(string)$value:$m[0];
  },$query);
 }
 function get_var($query){return str_contains($query,'SELECT COUNT(*) FROM wp_gatherflow_events WHERE slug')?0:1;}
 function get_row($query){global $published;if(str_contains($query,'COUNT(*) AS total'))return (object)['total'=>7,'sent'=>0,'queued'=>0,'unsent'=>7,'failed'=>0];return $published;}
 function get_results($query){global $published,$draft;if(str_contains($query,'SELECT * FROM wp_gatherflow_events'))return [$published,$draft];if(str_contains($query,'SELECT * FROM wp_gatherflow_invitees'))return [(object)['updated_first_name'=>'','first_name'=>'Synthetic','updated_last_name'=>'','last_name'=>'Guest','updated_organization'=>'','organization'=>'Test company','invited_by'=>'[]','data_change_flag'=>0,'multiple_host_flag'=>0,'conflict_flag'=>0,'email'=>'test@example.test','response_at'=>'','rsvp_status'=>'attending','invitation_attempts'=>0]];return [(object)['event_id'=>1,'rsvp_status'=>'attending','total'=>5],(object)['event_id'=>1,'rsvp_status'=>'no_response','total'=>2]];}
}
$wpdb=new MockDB();
function add_action(...$args){} function add_filter(...$args){} function register_activation_hook(...$args){} function register_deactivation_hook(...$args){}
function esc_html($x){return htmlspecialchars((string)$x,ENT_QUOTES);}
function esc_attr($x){return esc_html($x);} function esc_url($x){return esc_attr($x);}
function get_current_user_id(){return 1;}
function get_option($k,$default=false){global $options;if(isset($options[$k]))return $options[$k];
 if($k==='gatherflow_events_unsubscribe_page_id')return 1;
 if($k==='foa_sponsors_1')return ['thumbnail'=>42,'rows'=>['one'=>['name'=>'Alpha sponsor','tier'=>'Gold','image'=>42,'web'=>true,'new'=>true,'url'=>'https://example.test']]];
 if($k==='gatherflow_brands')return ['one'=>['name'=>'Test company','logo'=>42,'website'=>'https://example.test','colors'=>['primary'=>'#123456']]];
 if($k==='foa_hub_listed')return [1,2];
 return $default;
}
function number_format_i18n($x){return number_format($x);}
function admin_url($p=''){return 'https://example.test/wp-admin/'.$p;}
function add_query_arg($a,$u,$third=null){if(!is_array($a)){ $a=[$a=>$u];$u=$third;}return $u.(str_contains($u,'?')?'&':'?').http_build_query($a);}
function absint($x){return abs((int)$x);}
function wp_get_attachment_image_url(...$x){return "https://example.test/photo.jpg";} function wp_get_attachment_image(...$x){return '<img src="photo.jpg" alt="">';}
function get_post_status($id){return $id===1?'publish':'draft';}
function get_permalink($id){return 'https://example.test/event-'.$id;}
function wp_nonce_url($url,$action){return $url.'&nonce=stub';}
function wp_nonce_field(...$x){echo '<input type="hidden" name="nonce" value="stub">';}
function wp_date($fmt,$timestamp,$tz){return (new DateTimeImmutable('@'.$timestamp))->setTimezone($tz)->format($fmt);}
function current_time($f){return $f==='mysql'?date('Y-m-d H:i:s'):($f==='timestamp'?time():date($f));}
function current_user_can(...$args){return true;} function sanitize_key($s){return preg_replace('/[^a-z0-9_-]/','',strtolower((string)$s));}
function sanitize_hex_color($s){return preg_match('/^#[0-9a-f]{3}([0-9a-f]{3})?$/i',$s)?$s:null;}
function checked($v,$e=true,$echo=true){$str=(string)$v===(string)$e?'checked="checked"':'';if($echo)echo $str;return $str;}
function selected($v,$e=true,$echo=true){$str=(string)$v===(string)$e?'selected="selected"':'';if($echo)echo $str;return $str;}
function is_admin(){return false;} function update_option(...$a){global $options;$options[$a[0]]=$a[1];return true;} function get_user_meta(...$a){return '';}
function get_page_by_path(...$x){return null;} function get_post($id){return (object)['post_status'=>get_post_status($id),'post_password'=>''];}
function shortcode_atts($defaults,$values,$name=''){return array_merge($defaults,array_intersect_key($values,$defaults));}
function plugins_url($a,$b){return 'https://example.test/plugin/'.$a;}
function wp_timezone_string(){return 'UTC';}
function get_userdata($id){return wp_get_current_user();} function user_can(...$a){return true;} class WP_User {public $ID=1,$user_login='testadmin',$display_name='Test Admin',$user_email='test@example.test',$roles=['administrator'];} function wp_get_current_user(){return new WP_User();}
function wp_editor($content,$id,$settings=[]){echo "<textarea id=\"".esc_attr($id)."\" name=\"".esc_attr($settings["textarea_name"]??$id)."\">".esc_textarea($content)."</textarea>";} function get_users(...$x){return [];} function sanitize_title($s){return strtolower(preg_replace('/[^a-z0-9]+/i','-',trim($s)));} function get_privacy_policy_url(){return '';} function wp_json_encode($x,...$args){return json_encode($x);} function wp_create_nonce($x){return 'nonce';} function wp_generate_password(...$x){return 'test-token';} function home_url($path='/'){return 'https://example.test'.$path;} function esc_textarea($s){return esc_html($s);} function wp_parse_args($a,$b){return array_merge($b,(array)$a);} function sanitize_text_field($x){return (string)$x;} function esc_url_raw($s,...$args){return $s;} function is_email($x){return filter_var($x,FILTER_VALIDATE_EMAIL);} function sanitize_email($x){return $x;} function get_bloginfo($s){return 'Demo';} function wp_strip_all_tags($s,...$a){return strip_tags($s);} function wp_specialchars_decode($s,...$a){return html_entity_decode($s);} function wp_kses_post($s){return $s;} function wp_unslash($x){return $x;} function sanitize_textarea_field($x){return $x;} function get_the_title($id){return "Test page";} function get_edit_post_link($id){return 'https://example.test/edit';}
function wp_die(...$args){throw new Exception('wp_die: '.json_encode($args));}
define('DAY_IN_SECONDS',86400); define('OBJECT','OBJECT');
require __DIR__.'/../main/freedomofassembly/freedomofassembly.php';
$plugin=FreedomOfAssembly_Plugin::instance();
$base=['event_date'=>'2030-01-01','start_time'=>'17:00:00','end_time'=>'20:00:00','timezone'=>'UTC','venue'=>'Test','response_mode'=>'rsvp','registration_access'=>'public','capacity'=>5,'registration_open'=>'','registration_close'=>''];
$published=(object)array_merge($base,['id'=>1,'status'=>'published','title'=>'With photograph','page_id'=>1,'slug'=>'one']);
$draft=(object)array_merge($base,['id'=>2,'status'=>'draft','title'=>'Without photograph','page_id'=>2,'slug'=>'two']);
$method=new ReflectionMethod($plugin,'foa_dashboard_events');
ob_start();
$method->invoke($plugin,[$published,$draft],1);
$html=ob_get_clean();
foreach(['photo.jpg','dashicons-calendar-alt','Registration full','Without photograph','With photograph','5 / 5 confirmed','freedomofassembly-invitees'] as $s)if(!str_contains($html,$s))throw new Exception('Missing: '.$s);
ob_start();$method->invoke($plugin,[],0);$html=ob_get_clean();
if(!str_contains($html,'Create your first event'))throw new Exception('Missing empty state');
echo "PASS: Plugin loads with mocked WordPress hooks. Dashboard renders image, no-image, full registration, draft and empty states.\n";

function capture($method,$plugin,$strings){
 ob_start();$plugin->$method();$html=ob_get_clean();
 foreach($strings as $string)if(!str_contains($html,$string))throw new Exception($method.' missing '.$string);
 if(substr_count($html,'<form ')!==substr_count($html,'</form>'))throw new Exception($method.' unmatched form');
 file_put_contents(__DIR__.'/fixture-'.$method.'.html',$html);
 echo 'PASS '.$method."\n";
}
capture('foundation_page',$plugin,['Test company','foa-company-card','Apply branding to an event','foa-installation-preferences']);
capture('foa_starter_page',$plugin,['foa-starter-library','foa-library-search','foa-library-tile']);
capture('foa_hub_admin',$plugin,['Choose events for public listings','With photograph','Without photograph','Draft — not visible','foa-hub-code','foa-hub-preview']);
capture('foa_sponsor_admin',$plugin,['Alpha sponsor','Website visible','Save sponsors','foa-sponsor-email']);

$blank=(new ReflectionMethod($plugin,'blank_event_data'))->invoke($plugin,'With photograph','2030-01-01','17:00','20:00','UTC');
$published=(object)array_merge(json_decode(file_get_contents(__DIR__."/schema-defaults.json"),true),$blank,(array)$published);
$_GET['page']='freedomofassembly-event';
capture('admin_event_settings',$plugin,['Event identity &amp; public heading','Use a custom heading','foa-preview-toggle','foa-event-save']);
$_GET['page']='freedomofassembly-emails';
capture('admin_emails',$plugin,['foa-email-tabs','data-foa-email-panel="invitation"','foa-email-live-preview','Save email settings']);

$_GET['page']='freedomofassembly-reports';
capture('admin_reports',$plugin,['Matching records','Positive responses','Synthetic Guest','Download filtered CSV']);
$_GET['page']='freedomofassembly-presets';
capture('admin_presets',$plugin,['Available templates','foa-preset-table','foa-preset-search']);

function wp_generate_uuid4(){static $n=0;return 'place-'.++$n;}
function update_user_meta(...$args){}
function wp_timezone(){return new DateTimeZone('UTC');}
function check47($pass,$label){if(!$pass)throw new Exception($label);echo "PASS $label\n";}
function invoke47($name,...$args){global $plugin;return (new ReflectionMethod($plugin,$name))->invoke($plugin,...$args);}
$_POST=['place'=>['venue'=>'Hall & Gardens','address'=>'12 Main Street','maps_url'=>'','maps_embed_url'=>''],'make_default'=>1];
invoke47('store_place','place');
$copy=invoke47('place_copy',get_option('foa_default_place'));
check47(str_contains($copy['maps_url'],'Hall%20%26%20Gardens'),'map encoded');
$_POST=['place_id'=>'place-1','default_place'=>'place-1','place'=>['venue'=>'New Hall','address'=>'New Address']];
invoke47('store_place','save');check47($copy['venue']==='Hall & Gardens'&&invoke47('place_copy','place-1')['venue']==='New Hall','venue snapshot');
$_POST=['foa_mode'=>'ticket','foa_transfer'=>'approval','foa_auto'=>1,'foa_note'=>'Show ID'];
update_option('foa_new_policy',invoke47('read_policy'));$_POST=[];
check47(invoke47('new_policy','rsvp')['mode']==='ticket'&&invoke47('new_policy','interest')['mode']==='rsvp','ticket default and interest fallback');
$_POST=['foa_mode'=>'none'];check47(invoke47('new_policy','rsvp')['mode']==='none','event override');
$_POST=['foa_mode'=>['ticket'],'foa_transfer'=>['yes']];
$malformed_policy=invoke47('read_policy');
check47($malformed_policy['mode']==='rsvp' && $malformed_policy['transfer']==='no','malformed admission input rejected');
check47(invoke47('new_policy','rsvp')['mode']==='ticket','malformed override preserves saved default');
check47(invoke47('normalize_email','name @example.test')==='' && invoke47('normalize_email', ['bad'])==='','malformed email rejected without rewriting');
$previous_db=$wpdb;
$wpdb=new class {
    public $args=[],$sql='';
    function esc_like($s){return addcslashes($s,'_%\\');}
    function prepare($sql,$args){
        $this->sql=$sql;$this->args=$args;
        preg_match_all('/%[idsf]/',$sql,$m);
        if(count($m[0])!==count($args)) throw new Exception('Report SQL parameter mismatch');
        return $sql;
    }
    function get_results($query){return [];}
};
invoke47('report_rows',1,'attending','A_100%','guest%','failed');
check47(count($wpdb->args)===11 && $wpdb->args[0]==='wp_gatherflow_invitees' && $wpdb->args[1]===1 && $wpdb->args[2]==='attending','report search parameter count');
check47($wpdb->args[3]==='%A\\_100\\%%' && $wpdb->args[4]==='%guest\\%%' && !str_contains($wpdb->sql,'guest%'),'report LIKE values separately bound');
$wpdb=$previous_db;


$_POST=[];$_GET=['page'=>'foa-onboarding'];
foreach(invoke47('foa_onboarding_steps') as $step=>$title){
 $_GET['step']=$step;ob_start();$plugin->foa_onboarding_page();$html=ob_get_clean();
 check47(substr_count($html,'<form ')===1&&str_contains($html,'of 10'),'wizard '.$step);
 file_put_contents(__DIR__.'/setup-'.$step.'.html',$html);
}
$_GET=['page'=>'freedomofassembly-event','event_id'=>1];capture('admin_event_settings',$plugin,['Use saved venue','Registration and tickets']);
$_POST=['place_id'=>'place-1'];invoke47('store_place','remove');check47(!get_option('foa_default_place')&&!invoke47('library_places'),'removal clears default');
function get_current_blog_id(){return 1;}
function wp_salt($k){return 'local-test-only';}
function wp_next_scheduled(...$args){return 1;}
function is_ssl(){return true;}
function add_shortcode($s,$cb){global $codes;$codes[]=$s;}
class DB48 extends MockDB{
 public $options='wp_options',$insert_id=10,$saved=[];
 function esc_like($s){return $s;}
 function query($q){return 1;}
 function insert($k,$a){$this->saved[]=$a;return ++$this->insert_id;}
 function get_col(...$a){return [];}
 function delete(...$a){return 1;}
}
$wpdb=new DB48;
$_GET=['event_id'=>1];
ob_start();$plugin->safety_page();$html=ob_get_clean();
check47(str_contains($html,'Encrypted snapshot')&&str_contains($html,'Save event safeguards'),'privacy controls');
$plugin->register_shortcode();
check47(in_array('freedomofassembly_event',$codes)&&in_array('gather'.'flow_event',$codes),'legacy and new shortcodes');
check47(!invoke47('safety_policy',1)['days'],'retention off');
$e=clone $published;$e->event_date='2020-03-25';$e->start_time='17:00';$e->end_time='18:00';$e->timezone='UTC';
check47(!invoke47('due48',$e,30,false),'published protected');
$e->status='archived';check47(invoke47('due48',$e,30,false)&&!invoke47('due48',$e,0,false),'archived cleanup timing');
check47(!in_array('export_freedomofassembly_event_attendees',invoke47('event_access_capabilities','event_contributor')),'contributor export denied');
check47(!in_array('export_freedomofassembly_event_attendees',invoke47('event_access_capabilities','events_coordinator')),'coordinator export off');
update_option('foa_coord_export',1);
check47(in_array('export_freedomofassembly_event_attendees',invoke47('event_access_capabilities','events_coordinator')),'coordinator export opt in');
$event=invoke47('portable48',(array)$e);
check47(!isset($event['id'])&&!isset($event['notification_to']),'portable field limits');
invoke47('import48',json_encode(['format'=>'foa-setup-1','event'=>$event]));
check47($wpdb->saved[0]['status']==='draft'&&!$wpdb->saved[0]['page_id'],'portable draft import');
if(invoke47('crypto_ready')){
 $data=['event'=>(array)$e,'guests'=>[['id'=>9,'manage_token'=>'old']],'responses'=>[['id'=>8,'invitee_id'=>9]],'ack'=>0,'policy'=>['staff'=>[20]]];
 $file=invoke47('seal48',$data);check47(invoke47('open48',$file)==$data,'snapshot roundtrip');
 invoke47('import48',json_encode($file));
 check47($wpdb->saved[3]['invitee_id']===13&&$wpdb->saved[2]['manage_token']===null,'guest ID remap and token reset');
 $file['content'][25]=$file['content'][25]==='a'?'b':'a';$failed=false;
 try{invoke47('open48',$file);}catch(Throwable $x){$failed=true;}
 check47($failed,'altered snapshot rejected');
}else echo "No crypto runtime\n";
echo "DONE48\n";
function delete_option($k){global $options;unset($options[$k]);return true;}
function wp_clear_scheduled_hook(...$a){}
class PrivacyDB48 extends DB48{
 public $deletes=[];
 function get_row($q){global $e;return str_contains($q,'wp_gatherflow_events')?$e:null;}
 function get_results($q){
    global $e;
    if(str_contains($q,'wp_gatherflow_events'))return [$e];
    if(str_contains($q,'wp_gatherflow_invitees'))return [(object)['id'=>5,'email'=>'tester@example.test','rsvp_status'=>'attending','manage_token'=>'hidden']];
    return [];
 }
 function update(...$args){return 0;}
 function delete(...$args){$this->deletes[]=$args[0];return 1;}
}
$wpdb=new PrivacyDB48;
$u=new WP_User;$u->roles=['contributor'];$u->ID=44;
check47(!invoke47('user_can_access_event',$u,1),'unassigned contributor refused');
update_option('foa_protect_1',['contributors'=>[44]]);
check47(invoke47('user_can_access_event',$u,1)&&!invoke47('user_can_access_event',$u,2),'contributor limited to assigned event');
$u->roles=['freedomofassembly_checkin'];check47(invoke47('event_access_for_user',$u)==='none','door role has no admin access');
$export=$plugin->privacy_export48('tester@example.test');
check47(str_contains(json_encode($export),'tester@example.test')&&!str_contains(json_encode($export),'hidden'),'personal export excludes tokens');
$result=$plugin->privacy_erase48('tester@example.test');check47($result['items_removed']&&!$result['items_retained'],'personal erasure');
check47(invoke47('clean48',1,true)&&get_option('foa_aggregate_1')['confirmed']===1,'aggregate preserved');
check47(!in_array('wp_gatherflow_email_suppressions',$wpdb->deletes),'suppression retained');
echo "FINISHED48\n";

function nocache_headers(){ $GLOBALS['private_calls']++; }
$private_calls=0;
foreach(['foa_manage','freedomofassembly_verify','freedomofassembly_subscribe_verify','freedomofassembly_unsubscribe','freedomofassembly_event_preview_token','gatherflow_manage','ordinary'] as $key){
 $_GET=[$key=>'demo']; $plugin->protect_links();
}
check47($private_calls===6,'private routes bypass cache and ordinary page unaffected');
$fp=fopen('php://memory','w+');
$m=new ReflectionMethod($plugin,'foa_write_row');
$m->invoke(null,$fp,['=12',' +123','@test',"-1",'name, "test"','ñ','a\\','https://example.org']);
rewind($fp);
check47(fgetcsv($fp,0,',','"','')===["'=12","' +123","'@test","'-1",'name, "test"','ñ','a\\','https://example.org'],'CSV protection and round trip');
check47(str_contains($html,'Freedom of Assembly '.FreedomOfAssembly_Plugin::VERSION)&&str_contains($html,'Cron trigger'),'health details');

$_GET=['event_id'=>1];$_POST=['event_id'=>2];$_REQUEST=['event_id'=>1];
check47(invoke47('event_id_for_permission_from_request')===0,'conflicting event IDs denied');
$_GET=[];$_POST=['event_id'=>2];$_REQUEST=['event_id'=>99];
check47(invoke47('event_id_for_permission_from_request')===2,'POST scope independent of request/cookies');
$_GET=['event_id'=>1];$_POST=[];
check47(invoke47('event_id_for_permission_from_request')===1,'GET scope independent of request/cookies');
$_GET=['event_id'=>['1']];$_POST=[];
check47(invoke47('event_id_for_permission_from_request')===0,'array event scope denied');
$_GET=['event_id'=>'-2'];$_POST=[];
check47(invoke47('event_id_for_permission_from_request')===0,'negative event scope denied');
$_GET=['event_id'=>'2junk'];$_POST=[];
check47(invoke47('event_id_for_permission_from_request')===0,'malformed event scope denied');
$_GET=['invitee_id'=>'5'];$_POST=['invitee_id'=>'6'];
check47(invoke47('event_id_for_permission_from_request')===0,'conflicting invitee scope denied');
$_GET=[];$_POST=['invitee_id'=>['5']];
check47(invoke47('event_id_for_permission_from_request')===0,'array invitee scope denied');
class ScopeDB50 extends PrivacyDB48 {
 public $lookups=0;
 function get_var($q){$this->lookups++;return 2;}
}
$wpdb=new ScopeDB50;
$_GET=[];$_POST=['invitee_id'=>'5'];$_REQUEST=['invitee_id'=>99];
check47(invoke47('event_id_for_permission_from_request')===2&&$wpdb->lookups===1,'invitee scope from POST only');
$_POST=[];$_GET=['invitee_id'=>'5'];
check47(invoke47('event_id_for_permission_from_request')===2&&$wpdb->lookups===2,'invitee scope from GET only');
$_GET=[];$_POST=[];$_REQUEST=[];
$_GET=['token'=>'test-link'];$_POST=[];$_REQUEST=['token'=>'cookie'];
check47(invoke47('foa_unsubscribe_link_parameter','token')==='test-link','email link ignores REQUEST');
$_POST=['token'=>'conflict'];
check47(invoke47('foa_unsubscribe_link_parameter','token')===null,'conflicting email link proof denied');
$_GET=['token'=>['invalid']];$_POST=['token'=>'test-link'];
check47(invoke47('foa_unsubscribe_link_parameter','token')===null,'malformed email link proof denied');
$_GET=[];$_POST=[];$_REQUEST=[];
class SchemaDB50 extends MockDB {
 public $queries=[],$columns=[];
 function get_col($q,$index=0){return $this->columns[$q]??[];}
 function query($q){$this->queries[]=$q;return true;}
}
$wpdb=new SchemaDB50;
$wpdb->columns['SHOW COLUMNS FROM wp_gatherflow_events']=['reminder_subject'];
$wpdb->columns['SHOW COLUMNS FROM wp_gatherflow_invitees']=['reminder_count'];
invoke47('ensure_reminder_schema');
check47(count($wpdb->queries)===7,'schema upgrade adds only absent reminder columns');
check47(in_array('ALTER TABLE wp_gatherflow_events ADD COLUMN reminder_heading varchar(255) NULL',$wpdb->queries,true),'schema retains literal event column definition');
check47(in_array('ALTER TABLE wp_gatherflow_invitees ADD COLUMN reminder_last_error text NULL',$wpdb->queries,true),'schema retains literal invitee column definition');
class QueueDB50 extends MockDB{
 public $acquire=true,$released=0,$draft=true,$throw=false;
 function get_var($q){if(str_contains($q,'GET_LOCK'))return $this->acquire?'1':'0';if(str_contains($q,'RELEASE_LOCK')){$this->released++;return 1;}return 0;}
 function get_row($q){if($this->throw)throw new Exception('Simulated DB failure');return (object)['id'=>1,'status'=>$this->draft?'draft':'published','invitation_queue_status'=>'paused'];}
}
$wpdb=new QueueDB50;
update_option('gatherflow_alpha_mode','disabled');
check47(!empty($plugin->process_invitation_queue(1)['paused'])&&$wpdb->released===0,'disabled queue does not lock or mail');
update_option('gatherflow_alpha_mode','live');$wpdb->acquire=false;
check47(!empty($plugin->process_invitation_queue(1)['busy']),'overlapping batch refused');
$wpdb->acquire=true;
check47($plugin->process_invitation_queue(1)['sent']===0&&$wpdb->released===1,'draft queue not sent and lock released');
$wpdb->draft=false;
check47($plugin->process_invitation_queue(1)['sent']===0&&$wpdb->released===2,'paused queue not sent');
$wpdb->throw=true;try{$plugin->process_invitation_queue(1);}catch(Exception $e){}
check47($wpdb->released===3,'lock released after exception');
