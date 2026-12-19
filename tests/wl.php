<?php
ob_start();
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
$_POST=[];$_GET=['page'=>'foa-onboarding'];
foreach(invoke47('foa_onboarding_steps') as $step=>$title){
 $_GET['step']=$step;ob_start();$plugin->foa_onboarding_page();$html=ob_get_clean();
 check47(substr_count($html,'<form ')===1&&str_contains($html,'of 10'),'wizard '.$step);
 file_put_contents(__DIR__.'/setup-'.$step.'.html',$html);
}
$_GET=['page'=>'freedomofassembly-event','event_id'=>1];capture('admin_event_settings',$plugin,['Use saved venue','Registration and tickets']);
$_POST=['place_id'=>'place-1'];invoke47('store_place','remove');check47(!get_option('foa_default_place')&&!invoke47('library_places'),'removal clears default');
if(!defined('DAY_IN_SECONDS'))define('DAY_IN_SECONDS',86400);
function wp_cache_delete(...$args){}
function wp_next_scheduled(...$args){return false;}
function wp_schedule_single_event(...$args){global $scheduled;$scheduled=$args;}
function set_transient($k,$v,$ttl){global $trans;$trans[$k]=$v;return true;}
function get_transient($k){global $trans;return $trans[$k]??false;}
function delete_transient($k){global $trans;unset($trans[$k]);}
function wp_mail($to,$subject,$message,$headers){global $mail,$fail;$mail[]=$to;return !$fail;}
function nocache_headers(){}
class WaitDB extends MockDB {
 function get_var($q){global $count;return str_contains($q,'COUNT(*)')?$count:1;}
 function get_row($q){global $published,$guest;return str_contains($q,'email_normalized')?$guest:$published;}
}
$wpdb=new WaitDB;
$published=(object)['id'=>1,'status'=>'published','registration_access'=>'public','response_mode'=>'rsvp','capacity'=>1,'event_date'=>'2099-09-30','start_time'=>'10:00','end_time'=>'14:00','timezone'=>'UTC','title'=>'Sample','page_id'=>1,'slug'=>'sample'];
$e=$published;$count=1;$fail=false;$guest=null;
$a='a@example.test';$b='b@example.test';
update_option('gatherflow_alpha_mode','live');
check47(!invoke47('wl_active',$e),'off by default');
$_POST=['wl_present'=>1,'wl_enable'=>1,'wl_hours'=>2];invoke47('wl_settings',1);
foreach([$a,$b] as $email){
 $url=invoke47('wl_link',1,$email,'join',900);
 parse_str(parse_url($url,PHP_URL_QUERY),$_GET);
 $_SERVER['REQUEST_METHOD']='POST';
 try{$plugin->wl_confirm();}catch(Exception $ex){if(!str_contains($ex->getMessage(),'on the waitlist'))throw $ex;}
}
check47(array_keys(invoke47('wl_rows',1))===[$a,$b],'two verified joins at capacity');
$count=0;$plugin->wl_tick(1);
check47($mail===[$a] && $scheduled[0]>time(),'cancellation triggers first offer and timer');
check47(invoke47('wl_blocked',$e,$b)&&!invoke47('wl_blocked',$e,$a)&&invoke47('wl_blocked',$e),'held place protected');
$plugin->wl_tick(1);check47(count($mail)===1,'no duplicate offer');
$options['foa_wait_1'][$a]['until']=time()-1;
$fail=true;$plugin->wl_tick(1);
check47(!isset($options['foa_wait_1'][$a]) && $options['foa_wait_1'][$b]['failed'],'expire and flag mail failure');
$fail=false;$plugin->wl_tick(1);
check47(!invoke47('wl_blocked',$e,$b) && invoke47('wl_blocked',$e,$a),'offer retried');
$guest=(object)['active'=>1,'rsvp_status'=>'attending'];$count=1;$plugin->wl_tick(1);
check47(!invoke47('wl_rows',1),'confirmed removed');
$e->registration_access='invitation_only';check47(!invoke47('wl_active',$e),'private excluded');
