<?php
define('ABSPATH',1);
require 'main/freedomofassembly/includes/navigation.php';
function add_filter($k,$v,...$args){$GLOBALS['hooks'][$k]=$v;}
function remove_filter($k,$v,...$args){unset($GLOBALS['hooks'][$k]);}
function doing_action($k){return true;}
function _wp_auto_add_pages_to_menu($a,$b,$p){return $GLOBALS['hooks']['option_nav_menu_options'](['auto_add'=>[3]]);}
class Nav {use FOA_Navigation; public $events_table='foa';function __construct(){$this->foa_navigation_hooks();}function get_event_by_page_id($id){return $id==2;}}
$wpdb=new class{public $ids=['2','4'];function prepare($sql,$table){return str_replace('%i',$table,$sql);}function get_col($s){return $this->ids;}};
$n=new Nav();
function ok($v){if(!$v)throw new Exception('FAIL');echo "PASS\n";}
$cb=static function(){global $hooks;$pages=array_map(fn($id)=>(object)['ID'=>$id],[1,2,3,4,5]);return array_column(isset($hooks['get_pages'])?$hooks['get_pages']($pages):$pages,'ID');};
$args=['render_callback'=>$cb];
$render=$hooks['register_block_type_args']($args,'core/page-list')['render_callback'];
ok($render()===[1,3,5]);
ok($cb()===[1,2,3,4,5]);
ok($hooks['register_block_type_args']($args,'core/navigation-link')===$args);
$wpdb->ids[]='5';ok($render()===[1,3]);
ok($hooks['wp_list_pages_excludes'](['1','2'])==[1,2,4,5]);
ok(_wp_auto_add_pages_to_menu('publish','draft',(object)['ID'=>2])['auto_add']===[]);
ok(_wp_auto_add_pages_to_menu('publish','draft',(object)['ID'=>3])['auto_add']===[3]);
$boom=$n->foa_page_list_block(['render_callback'=>fn()=>throw new Exception()],'core/page-list');
try{$boom['render_callback']();}catch(Exception $e){}
ok(!isset($hooks['get_pages']));
