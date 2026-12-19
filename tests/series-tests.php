<?php
define('ABSPATH',__DIR__);require __DIR__.'/../main/freedomofassembly/includes/v045-recurring.php';
error_reporting(E_ALL);
set_error_handler(function($n,$m,$f,$l){throw new ErrorException($m,0,$n,$f,$l);});
$options=[];function get_option($k,$d=false){global $options;return $options[$k]??$d;}
function add_option($k,$v,$a='',$b=false){global $options;if(isset($options[$k]))return false;$options[$k]=$v;return true;}
function update_option($k,$v,$a=false){global $options;if(isset($options[$k])&&$options[$k]===$v)return false;$options[$k]=$v;return true;}
function delete_option($k){global $options;unset($options[$k]);}
function current_time($f){return date('Y-m-d H:i:s');}
function sanitize_title($s){return strtolower(str_replace(' ','-',$s));}
function wp_json_encode($v){return json_encode($v);}
class FakeDB {public $insert_id=1,$rows=[];function insert($table,$data){if($table!=='events')throw new RuntimeException('Unexpected table write');$data['id']=++$this->insert_id;$this->rows[$data['id']]=$data;return 1;}}
$wpdb=new FakeDB();
class Harness {use FOA_Recurring;private $events_table='events';public $pages=[];
 function unique_event_slug($s){return $s;}function create_or_update_event_page($id,$create){$this->pages[]=$id;return $id+100;}
 function generate($s,$r,$limit=52,$token=null){return $this->foa_series_generate($s,$r,$limit,$token);}
 function token($s,$r){return $this->foa_series_preview_token($s,$r,get_option($this->foa_series_key($s->id),[]));}}
function ok($label,$value){if(!$value)throw new RuntimeException($label);echo "PASS $label\n";}
$h=new Harness();$anchor=(new DateTimeImmutable('tomorrow',new DateTimeZone('UTC')))->format('Y-m-d');
$source=(object)['id'=>1,'title'=>'Recurring Test','slug'=>'test','page_id'=>40,'event_date'=>$anchor,'start_time'=>'17:00:00','end_time'=>'20:00:00','timezone'=>'UTC','status'=>'published','capacity'=>12,'created_at'=>'previous','updated_at'=>'previous','registration_open'=>$anchor.' 12:00:00','registration_close'=>$anchor.' 16:00:00','invitation_queue_status'=>'running','invitation_queue_started_at'=>'previous'];
update_option('foa_sponsors_1',['rows'=>['a'=>['name'=>'A']]]);update_option('gatherflow_brand_snapshot_1',['brand'=>['name'=>'Brand']]);update_option('foa_capacity_notice_v2_1',['sent'=>true]);
$rule=FOA_Recurrence_Dates::rule(['frequency'=>'daily','end'=>'count','count'=>4],$anchor);
$token=$h->token($source,$rule);$ids=$h->generate($source,$rule,2,$token);ok('2 drafts created',count($ids)===2);
foreach($ids as $id){$d=$wpdb->rows[$id];ok('draft independent state '.$id,$d['status']==='draft'&&$d['page_id']===0&&$d['invitation_queue_status']==='idle'&&$d['capacity']===12&&$d['duplicated_from']===1);ok('inherit branding and sponsor '.$id,get_option('foa_sponsors_'.$id)===get_option('foa_sponsors_1')&&get_option('gatherflow_brand_snapshot_'.$id)===get_option('gatherflow_brand_snapshot_1')&&!get_option('foa_capacity_notice_v2_'.$id));ok('date shifted registration '.$id,$d['registration_close']===$d['event_date'].' 16:00:00');}
try{$h->generate($source,$rule,52,$token);throw new RuntimeException('Stale preview accepted');}catch(InvalidArgumentException $e){ok('stale preview rejected',true);}
ok('remaining date created',count($h->generate($source,$rule))===1);
ok('repeat generation no duplicate',count($h->generate($source,$rule))===0&&count($wpdb->rows)===3&&count($h->pages)===3);
ok('source unchanged',$source->status==='published'&&$source->page_id===40);
unset($wpdb->rows[$ids[0]]);ok('deleted occurrence not regenerated',count($h->generate($source,$rule))===0);
