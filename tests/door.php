<?php
define('ABSPATH',__DIR__);
require 'main/freedomofassembly/includes/admission.php';
error_reporting(E_ALL);set_error_handler(function($n,$m,$f,$l){throw new ErrorException($m,0,$n,$f,$l);});
$opts=['foa_admission_1'=>['mode'=>'ticket','staff'=>[9]]];$uid=9;$manager=false;
function wp_salt($key){return 'unit-test-only';}
function is_user_logged_in(){return true;}
function current_user_can($cap){global $manager;return $manager;}
function get_current_user_id(){global $uid;return $uid;}
function wp_get_current_user(){return (object)['ID'=>get_current_user_id()];}
function absint($x){return abs((int)$x);}
function get_option($key,$fallback=false){global $opts;return $opts[$key]??$fallback;}
function add_option($key,$value,...$args){global $opts;if(isset($opts[$key]))return false;$opts[$key]=$value;return true;}
function delete_option($key){global $opts;unset($opts[$key]);}
function update_option($key,$val,...$args){global $opts;$opts[$key]=$val;}
function wp_die($msg){throw new Exception($msg);}
function wp_safe_redirect($url){throw new Exception('Redirect');}
function admin_url($url){return $url;}
function add_query_arg($args,$url){return $url.'?'.http_build_query($args);}
function sanitize_key($k){return $k;}
function wp_unslash($s){return is_string($s)?stripslashes($s):$s;}
function sanitize_text_field($k){return $k;}
function check_admin_referer($k){if($k!=='door_1')throw new Exception('Nonce');}
function current_time($fmt){return '2026-12-18 14:10:00';}
function set_transient($key,$text,$ttl){global $msg;$msg=$text;}
function is_email($s){return filter_var($s,FILTER_VALIDATE_EMAIL);}
class DB {
 public $rows=[],$insert_id=10;
 function prepare($sql,...$args){
  preg_match_all('/%%|%[idsf]/',$sql,$matches);$values=[];$index=0;
  foreach($matches[0] as $placeholder){if($placeholder==='%%')continue;$argument=$args[$index++];if($placeholder!=='%i')$values[]=$argument;}
  if($index!==count($args))throw new Exception('SQL placeholder mismatch');
  return $values;
 }
 function get_row($args){$g=$this->rows[$args[1]]??null;return $g&&$g->active&&$g->event_id==$args[0]&&$g->rsvp_status==='attending'?$g:null;}
 function get_results($args){return array_filter($this->rows,fn($g)=>$g->active&&$g->event_id==$args[0]&&$g->rsvp_status==='attending');}
 function query($q){return true;}
 function insert($tbl,$data){$id=++$this->insert_id;$this->rows[$id]=(object)($data+['id'=>$id,'active'=>1,'updated_first_name'=>null,'updated_last_name'=>null]);return true;}
 function update($tbl,$data,$where){$id=$where['id'];foreach($data as $k=>$v)$this->rows[$id]->$k=$v;return 1;}
}
class Harness{
 use FOA_Admission;
 const CAPABILITY='admin';private $invitees_table='guests';
 function get_event($id){return (object)['id'=>$id,'status'=>'published','capacity'=>3];}
 function user_can_access_event($u,$id){return true;}
 function foa_event_lock($id){return 'ok';}
 function foa_event_unlock($l){}
 function code($g){return $this->ticket_code($g);}
 function normalize_email($s){return strtolower($s);}
 function is_globally_suppressed($e){return false;}
 function foa_event_is_past($e){return false;}
 function transfer($g){return $this->transfer_seat($this->get_event(1),$g,['code'=>$this->code($g),'first_name'=>'New','last_name'=>'Guest','email'=>'new@example.invalid']);}
}
$wpdb=new DB;$h=new Harness;
$g=$wpdb->rows[5]=(object)['id'=>5,'event_id'=>1,'active'=>1,'rsvp_status'=>'attending','email_normalized'=>'test@example.invalid','response_at'=>'2026-12-17 12:00:00','first_name'=>'Alex','last_name'=>'Example','updated_first_name'=>null,'updated_last_name'=>null];
function verify($post,$expected){global $msg,$h;$_GET=['event_id'=>1];$_POST=$post;$msg='';try{$h->foa_door();}catch(Exception $ex){if($ex->getMessage()!=='Redirect')$msg=$ex->getMessage();}if(!str_contains($msg,$expected))throw new Exception($expected.' failed: '.$msg);echo "PASS $expected\n";}
$scan=['op'=>'scan','code'=>$h->code($g)];
$uid=10;verify($scan,'Access denied');$uid=9;
verify(['op'=>'csv'],'Manager permission required');
verify(['op'=>'scan','code'=>'bad'],'Invalid');
verify($scan,'Checked in');verify($scan,'Already checked in');
$manager=true;verify(['op'=>'undo','gid'=>5],'reversed');
$new=$h->transfer($g);if(!$new||$new->id===5)throw new Exception('failed transfer');
verify($scan,'Invalid');verify(['op'=>'scan','code'=>$h->code($new)],'Checked in');
