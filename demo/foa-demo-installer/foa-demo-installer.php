<?php
/**
 * Plugin Name: Freedom of Assembly Demo Installer
 * Author: Freedom of Assembly
 * Author URI: https://freedom-of-assembly.com/
 * Contact: events@freedom-of-assembly.com
 * Version: 1.4.0
 * Description: Optional synthetic demonstration content for FOA 0.4.8 alpha.
 */
if(!defined('ABSPATH'))exit;
require_once __DIR__.'/venues.php';
add_action('admin_menu',function(){add_management_page('FOA Demo Installer','FOA Demo Installer','manage_options','foa-demo-installer','foa_demo_installer_page');});
function foa_demo_installer_page(){
 if(!current_user_can('manage_options'))wp_die('Access denied');
 echo '<div class="wrap"><h1>Freedom of Assembly Demo Installer</h1><p>Install each fictional event separately. All pages start as drafts. No emails are sent by this installer. Existing imports are preserved. Install Assembly Open House for six confirmed synthetic guests with tickets and manager-approved transfers. Publish the demo before testing check-in. Shared starter images may remain in Media Library.</p>';
 if(!class_exists('FreedomOfAssembly_Plugin')||!method_exists(FreedomOfAssembly_Plugin::instance(),'foa_demo_install_one')||version_compare(FreedomOfAssembly_Plugin::VERSION,'0.4.8','<')){echo '<p>Activate FOA 0.4.8 alpha first.</p></div>';return;}
 if(isset($_POST['foa_demo_update_venues'])){
  check_admin_referer('foa_demo_update_venues');
  foa_demo_location_notice(foa_demo_apply_locations());
 }
 foa_demo_location_panel();
 if(isset($_POST['foa_demo_index'])){check_admin_referer('foa_demo_install');$i=absint($_POST['foa_demo_index']);$r=FreedomOfAssembly_Plugin::instance()->foa_demo_install_one($i);echo '<p>'.esc_html(is_wp_error($r)?$r->get_error_message():'Created event ID '.$r).'</p>';if(!is_wp_error($r))foa_demo_location_notice(foa_demo_apply_locations($i));}
 foreach(array('Corporate Networking Reception','Community Festival','Annual Charity Gala','Retro Summer BBQ','Professional Leadership Conference','Private Anniversary Celebration','Monthly Community Potluck (second Monday)','Sunday Clothing Donation Drive','Annual Association Meeting (April 15)','Assembly Open House — ticket and check-in test') as $i=>$name){$state=get_option('foa_demo_v1_'.$i,array());echo '<form method="post" style="margin:12px 0">';wp_nonce_field('foa_demo_install');echo '<input type="hidden" name="foa_demo_index" value="'.$i.'"><strong>'.esc_html($name).'</strong> ';if($state){echo esc_html($state['state']??'Imported');if(!empty($state['id']))echo ' · <a href="'.esc_url(admin_url('admin.php?page=freedomofassembly-event&event_id='.(int)$state['id'])).'">Edit event</a>';if($i>=6&&$i<=8&&!empty($state['id']))echo ' · <a href="'.esc_url(admin_url('admin.php?page=foa-recurring&event_id='.(int)$state['id'])).'">Recurring schedule</a>';}else echo '<button class="button button-primary">Install event</button>';$place=foa_demo_locations()[$i];echo '<br><a target="_blank" rel="noopener noreferrer" href="'.esc_url(foa_demo_location_data($i)['maps_url']).'">'.esc_html(implode(' · ',$place)).'</a></form>';}
 echo '<p>After installation, review events in FOA, publish the desired public demos, and select them in Events Hub. Keep the private example in draft or password-protected. Deactivating this installer retains content.</p></div>';
}
