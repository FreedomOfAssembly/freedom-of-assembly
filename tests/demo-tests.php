<?php
define('ABSPATH',__DIR__);define('DAY_IN_SECONDS',86400);
require __DIR__.'/../main/freedomofassembly/includes/v045-recurring.php';
require __DIR__.'/../main/freedomofassembly/includes/demo-api.php';
error_reporting(E_ALL);set_error_handler(function($n,$m,$f,$l){throw new ErrorException($m,0,$n,$f,$l);});
$options=['foa_demo_v1_0'=>['state'=>'complete','id'=>999]];function get_option($k,$d=false){global $options;return $options[$k]??$d;}
function add_option($k,$v,$a='',$b=false){global $options;if(isset($options[$k]))return false;$options[$k]=$v;return true;}
function update_option($k,$v,$a=false){global $options;if(isset($options[$k])&&$options[$k]===$v)return false;$options[$k]=$v;return true;}
function delete_option($k){global $options;unset($options[$k]);}
function current_time($f){return date('Y-m-d H:i:s');}
function sanitize_title($s){return strtolower(str_replace(' ','-',$s));}
function wp_json_encode($v){return json_encode($v);}
function wp_timezone(){return new DateTimeZone('UTC');}function wp_timezone_string(){return 'UTC';}function wp_date($f,$t){return gmdate($f,$t);}
class WP_Error {public function __construct(public $code,public $message){}}
class DB {public $insert_id=0,$rows=[]; function insert($t,$d){$d['id']=++$this->insert_id;$this->rows[$t][$this->insert_id]=$d;return 1;} function update($t,$d,$w){$id=$w['id'];$this->rows[$t][$id]=array_replace($this->rows[$t][$id],$d);return 1;}}
$wpdb=new DB();
class Harness {use FOA_Recurring,FOA_Demo_API;private $events_table='events',$invitees_table='guests',$responses_table='responses';
function seed($i){return $this->foa_demo_seed($i);}function alpha_mail_mode(){return 'test';}
function blank_event_data($title,$date,$start,$end,$tz){return ['title'=>$title,'event_date'=>$date,'start_time'=>$start.':00','end_time'=>$end.':00','timezone'=>$tz,'slug'=>$title,'page_id'=>0,'status'=>'draft','registration_open'=>null,'registration_close'=>null,'created_at'=>'now','updated_at'=>'now'];}
function apply_preset_to_event_data($d,$p){$d['registration_access']=$p==='invitation-only-reception'?'invitation_only':'public';$d['response_mode']=$p==='indicate-interest'?'interest':'rsvp';return $d;}
function foa_asset_id($f){return 42;}function foa_set_visual($id,$c,$m){return true;}function foa_sponsors($e){return ['rows'=>[]];}
function foundation_fields(){return ['primary','secondary','light','dark','link','button','light_text','heading'];}
function create_or_update_event_page($id,$create){global $wpdb;$wpdb->update('events',['page_id'=>$id+1000],['id'=>$id]);return $id+1000;}
function get_event($id){global $wpdb;return (object)$wpdb->rows['events'][$id];}function unique_event_slug($s){return $s;}}
function ok($label,$value){if(!$value)throw new RuntimeException($label);echo "PASS $label\n";}
$h=new Harness;
foreach([6=>3,7=>4,8=>1] as $i=>$children){$id=$h->seed($i);if($id instanceof WP_Error)throw new RuntimeException($id->message);$series=get_option('foa_series_v1_'.$id);ok('demo '.$i.' seeded with '.$children.' child draft(s)',count($series['occurrences'])===$children);$p=$wpdb->rows['events'][$id];$anchor=new DateTimeImmutable($p['event_date']);if($i===6)ok('second Monday + overflow sponsor tier',$anchor->format('N')==='1'&&intdiv((int)$anchor->format('j')-1,7)===1&&count(get_option('foa_sponsors_'.$id)['rows'])===5);if($i===7)ok('Sunday + optional interest',$anchor->format('N')==='7'&&$p['response_mode']==='interest');if($i===8)ok('Annual April 15 + invitation only',$anchor->format('m-d')==='04-15'&&$p['registration_access']==='invitation_only');foreach($series['occurrences'] as $entry){$cid=$entry['id'];ok('child is independent draft '.$cid,$wpdb->rows['events'][$cid]['status']==='draft'&&!array_filter($wpdb->rows['guests'],fn($g)=>$g['event_id']===$cid));}ok('idempotent demo import',$h->seed($i) instanceof WP_Error);}
ok('prior demo marker unchanged',get_option('foa_demo_v1_0')['id']===999);

$id=$h->seed(9);ok('ticket demo seeded',is_int($id)&&get_option('foa_admission_'.$id)['mode']==='ticket');ok('six confirmed seats',count(array_filter($wpdb->rows['guests'],fn($g)=>$g['event_id']===$id&&$g['rsvp_status']==='attending'))===6);
