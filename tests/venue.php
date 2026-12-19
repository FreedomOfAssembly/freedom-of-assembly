<?php
define('ABSPATH',__DIR__);
require 'demo/foa-demo-installer/venues.php';
function get_option($key,$default){global $opt;return $opt[$key]??$default;}
class Fake {
 public $prefix='wp_',$last_error='',$rows=[];
 function prepare($sql,$id){return $id;}
 function get_row($id){return $this->rows[$id]??null;}
 function update($table,$fields,$where,...$args){
  if(array_keys($fields)!==['venue','address','maps_url','maps_embed_url'])throw new Exception('wrong fields');
  $row=$this->rows[$where['id']];if(($row->fields??[])===$fields)return 0;$row->fields=$fields;return 1;
 }
}
$wpdb=new Fake;
foreach(foa_demo_locations() as $i=>$place){
 $id=$i+1;$opt['foa_demo_v1_'.$i]=['state'=>'complete','id'=>$id];$wpdb->rows[$id]=(object)['duplicated_from'=>0];
 foreach(['maps_url','maps_embed_url'] as $k)if(!str_contains(rawurldecode(foa_demo_location_data($i)[$k]),$place[1]))throw new Exception('address mismatch');
}
foreach([7=>3,8=>4,9=>1] as $root=>$number)for($j=0;$j<$number;$j++){
 $id=100*$root+$j;$opt['foa_series_v1_'.$root]['occurrences'][]=['id'=>$id];$opt['foa_series_parent_'.$id]=$root;$wpdb->rows[$id]=(object)['duplicated_from'=>$root];
}
$wpdb->rows[44]=(object)['duplicated_from'=>7];$opt['foa_series_v1_7']['occurrences'][]=['id'=>44];
if(foa_demo_apply_locations()['updated']!==18||isset($wpdb->rows[44]->fields)||foa_demo_apply_locations()['unchanged']!==18)throw new Exception('scope');
echo "PASS 18 demo records, protected unrelated copy, map queries and repeated update\n";
