<?php
if (!defined('ABSPATH')) exit;
trait FreedomOfAssembly_Workspace {
 private function foa_social_links($event,$email=false){
  $snapshot=get_option('gatherflow_brand_snapshot_'.(int)$event->id,array()); $brand=$snapshot['brand']??array();
  if(array_key_exists($email?'social_email':'social_web',$brand) && empty($brand[$email?'social_email':'social_web'])) return '';
  $bg=sanitize_hex_color($email?($event->email_footer_background_color??''):($event->footer_background_color??''))?:'#ffffff';
  $reverse=$this->foa_contrast($bg)==='#ffffff'; $fg=$reverse?'#ffffff':'#222222'; $out='';
  foreach(array('website'=>'Website','linkedin'=>'LinkedIn','facebook'=>'Facebook','instagram'=>'Instagram','x'=>'X','youtube'=>'YouTube') as $key=>$label){
   $url=esc_url($brand[$key]??'',array('http','https')); if(!$url)continue;
   $icon=plugins_url('assets/social/'.$key.'-'.($reverse?'reverse':'standard').'.png',dirname(__DIR__).'/freedomofassembly.php');
   $out.='<a href="'.$url.'" target="_blank" rel="noopener noreferrer" aria-label="'.esc_attr($label).'" style="color:'.esc_attr($fg).';padding:6px;display:inline-block;text-decoration:none"><img src="'.esc_url($icon).'" width="20" height="20" alt="" role="presentation" style="display:inline-block;width:20px;height:20px;vertical-align:middle;border:0"> <span style="vertical-align:middle">' . esc_html($label) . '</span></a>';
  }
  if(!$out)return '';
  return $email?'<p style="text-align:center;margin:12px 0">'.$out.'</p>':'<nav aria-label="Organizer links" style="text-align:center;padding:16px;background:'.esc_attr($bg).'">'.$out.'</nav>';
 }
 private function foa_starter_catalog(){
  static $catalog=null;
  if($catalog===null){$catalog=json_decode((string)file_get_contents(__DIR__.'/../assets/starter-catalog.json'),true);if(!is_array($catalog))$catalog=array();}
  return $catalog;
 }
 private function foa_asset_info($name){
  $catalog=$this->foa_starter_catalog();$entry=$catalog[$name]??array();
  return array('name'=>$name,'title'=>$entry['title']??ucwords(str_replace('-',' ',pathinfo($name,PATHINFO_FILENAME))),'category'=>$entry['category']??'other','url'=>plugins_url('assets/starter/'.$name,dirname(__DIR__).'/freedomofassembly.php'));
 }
 private function foa_visual_designs(){
  // Three coordinated slideshow images, email header. All files are shipped locally.
  return array(
   'corporate'=>array('corporate-networking-1.jpg','corporate-networking-2.jpg','corporate-networking-4.jpg','corporate-flow.jpg'),
   'reception'=>array('reception-evening-reception.jpg','reception-champagne-service.jpg','reception-cocktail-selection.jpg','reception-champagne-ribbons.jpg'),
   'celebration'=>array('celebration-balloons.jpg','celebration-anniversary.jpg','celebration-festive-ribbons.jpg','celebration-festive-ribbons.jpg'),
   'social'=>array('social-garden-party.jpg','social-friends.jpg','social-refreshments.jpg','social-botanical.jpg'),
   'minimal'=>array('minimal-neutral-ribbons.jpg','minimal-prism-glass.jpg','minimal-color-flow.jpg','minimal-ivory-ribbon.jpg'),
   'gala'=>array('gala-ballroom.jpg','gala-candlelit-banquet.jpg','gala-gala-reception.jpg','gala-emerald-ribbons.jpg')
  );
 }
 private function foa_continue_destination($event_id,$default,$args=array()){
  // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Selects an authorized destination after the nonce-protected save; no mutation.
  $next=sanitize_key(wp_unslash($_POST['foa_continue_page']??''));
  // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Selects an authorized destination after the nonce-protected save; no mutation.
  $next_event=absint($_POST['foa_continue_event']??$event_id)?:$event_id;
  // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Selects an authorized destination after the nonce-protected save; no mutation.
  $tab=sanitize_key(wp_unslash($_POST['foa_settings_tab']??'details'));
  foreach($this->foa_nav_groups() as $links){
   // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Selects an authorized destination after the nonce-protected save; no mutation.
   if(isset($links[$next]) && current_user_can($links[$next][1]) && $this->get_event($next_event) && $this->user_can_access_event(wp_get_current_user(),$next_event)) { $step=(isset($_POST['foa_continue_step']) && is_string($_POST['foa_continue_step']) ? sanitize_key(wp_unslash($_POST['foa_continue_step'])) : ''); $steps=$this->foa_workflow_steps(); if(isset($steps[$step])&&$steps[$step][1]===$next) return $this->foa_workflow_url($next_event,$step,$args); if($next==='freedomofassembly-event' && in_array($tab,array('details','design','registration'),true)) $args['foa_tab']=$tab; return $this->admin_url_for($next,array_merge($args,array('event_id'=>$next_event))); }
  }
  $guided=$this->foa_next_after_save($event_id,$args); if($guided) return $guided;
  // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Selects an authorized destination after the nonce-protected save; no mutation.
  if($default==='freedomofassembly-event'){ $tab=sanitize_key(wp_unslash($_POST['foa_settings_tab']??'details')); if(in_array($tab,array('details','design','registration'),true)) $args['foa_tab']=$tab; }
  return $this->admin_url_for($default,array_merge($args,array('event_id'=>$event_id)));
 }
 private function foa_nav_groups() {
  return array(
   'Dashboard'=>array('freedomofassembly'=>array('Overview',self::VIEW_CAPABILITY)),
   'Events'=>array('freedomofassembly-event'=>array('Event settings',self::CAPABILITY),'freedomofassembly-invitees'=>array('Guests & invitations',self::VIEW_CAPABILITY),'foa-sponsors'=>array('Sponsors','manage_options'),'foa-recurring'=>array('Recurring schedule','manage_options'),'foa-hub'=>array('Events Hub','manage_options'),'foa-review'=>array('Review event',self::CAPABILITY)),
   'Design & Branding'=>array('freedomofassembly-foundation'=>array('Company branding','manage_options'),'freedomofassembly-presets'=>array('Event presets',self::CAPABILITY),'foa-starter'=>array('Starter media','manage_options')),
   'Communications'=>array('freedomofassembly-emails'=>array('Emails',self::ATTENDEE_CAPABILITY),'freedomofassembly-reminders'=>array('Reminders',self::REMINDER_CAPABILITY),'freedomofassembly-suppressions'=>array('Suppression list',self::CAPABILITY)),
   'Reports & Analytics'=>array('freedomofassembly-reports'=>array('Reports',self::EXPORT_CAPABILITY)),
   'Settings & Help'=>array('foa-safety'=>array('Privacy & health','manage_options'),'freedomofassembly-help'=>array('User guides',self::VIEW_CAPABILITY),'foa-onboarding'=>array('Site & company setup','manage_options'),'freedomofassembly-mail-safety'=>array('Mail safety','manage_options'),'freedomofassembly-legal'=>array('Legal & disclaimer',self::CAPABILITY),'freedomofassembly-diagnostics'=>array('Diagnostics',self::CAPABILITY),'freedomofassembly-users'=>array('User access',self::USER_ACCESS_CAPABILITY)));
 }
 public function foa_group_menu(){
  add_submenu_page('freedomofassembly','Recurring schedule','Recurring schedule','manage_options','foa-recurring',array($this,'foa_recurring_page'));
  add_submenu_page('freedomofassembly','Initial setup','Initial setup','manage_options','foa-onboarding',array($this,'foa_onboarding_page'));
  add_submenu_page('freedomofassembly','Review event','Review event',self::CAPABILITY,'foa-review',array($this,'foa_review_page'));
  add_submenu_page('freedomofassembly','Starter media','Starter media','manage_options','foa-starter',array($this,'foa_starter_page'));
  global $submenu; if(empty($submenu['freedomofassembly'])) return;
  $original=$submenu['freedomofassembly']; $new=array();
  foreach($this->foa_nav_groups() as $label=>$links){foreach($links as $slug=>$info){foreach($original as $item){if($item[2]===$slug && current_user_can($info[1])){$item[0]=$label;$new[]=$item;break 2;}}}}
  // Keep all registered routes discoverable by WordPress; hide non-primary links visually only.
  foreach($original as $item){if(!in_array($item[2],array_column($new,2),true))$new[]=$item;}
  $submenu['freedomofassembly']=$new;
  $primary=array(); foreach($this->foa_nav_groups() as $links){foreach($links as $slug=>$info){if(in_array($slug,array_column($original,2),true)&&current_user_can($info[1])){$primary[]=$slug;break;}}}
  add_action('admin_head',static function() use($primary,$original){echo '<style>';foreach($original as $item){if(!in_array($item[2],$primary,true))echo '#toplevel_page_freedomofassembly .wp-submenu a[href="admin.php?page='.esc_attr($item[2]).'"]{display:none!important}';}echo '</style>';});
 }
 private function foa_workspace_url($slug,$event,$registration=false){
  $step=$this->foa_current_step();
  $map=array('freedomofassembly-event'=>'details','foa-sponsors'=>'sponsors','freedomofassembly-emails'=>'emails','foa-review'=>'review');
  if($registration){if($event && isset($this->foa_workflow_steps()[$step])) return $this->foa_workflow_url($event,'registration'); return $this->admin_url_for('freedomofassembly-event',array('event_id'=>$event,'foa_tab'=>'registration'));}
  if($event && isset($this->foa_workflow_steps()[$step],$map[$slug]) && isset($this->foa_workflow_steps()[$map[$slug]])) return $this->foa_workflow_url($event,$slug==='freedomofassembly-event' && in_array($step,array('details','template','design','registration'),true)?$step:$map[$slug]);
  return add_query_arg($slug==='foa-starter'?array('page'=>$slug):array('page'=>$slug,'event_id'=>$event),admin_url('admin.php'));
 }
 private function foa_event_context_page($page){
  return in_array($page,array('freedomofassembly-event','freedomofassembly-invitees','foa-sponsors','freedomofassembly-emails','freedomofassembly-reminders','freedomofassembly-reports','foa-review'),true);
 }
 public function foa_workspace_nav(){
  // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation selection.
  $page=(isset($_GET['page']) && is_string($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : ''); $groups=$this->foa_nav_groups(); $active=''; foreach($groups as $label=>$links) if(isset($links[$page]))$active=$label; if(!$active||!current_user_can(self::VIEW_CAPABILITY))return;
  $event=$this->active_event_id(); $context=$this->foa_event_context_page($page); $e=$context&&$event?$this->get_event($event):null;
  if($e && !$this->user_can_access_event(wp_get_current_user(),$event)) $e=null;
  echo '<div class="foa-workspace foa-workspace-compact"><nav class="foa-primary-nav" aria-label="Plugin sections">';
  foreach($groups as $label=>$links){foreach($links as $slug=>$info){if(!current_user_can($info[1]))continue; echo '<a class="foa-primary-link'.($label===$active?' is-active':'').'" '.($label===$active?'aria-current="true"':'').' href="'.esc_url($this->foa_workspace_url($slug,$event)).'">'.esc_html($label).'</a>';break;}}
  echo '</nav>';
  if($context && $e){
    echo '<div class="foa-context-strip"><div class="foa-context-title"><strong>'.esc_html($e->title.' — '.$e->event_date).'</strong><span class="foa-status foa-status-'.esc_attr($e->status).'">'.esc_html(ucfirst($e->status)).'</span></div><div class="foa-context-actions">';
    echo '<details class="foa-switch-menu"><summary>Switch event</summary><div class="foa-switch-panel">';
    foreach($this->events_for_user() as $other){
      $args=array('event_id'=>(int)$other->id);
      if($page==='freedomofassembly-event') {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selection.
        $tab=isset($_GET['foa_tab']) && is_string($_GET['foa_tab']) ? sanitize_key(wp_unslash($_GET['foa_tab'])) : '';
        $args['foa_tab']=in_array($tab,array('details','design','registration'),true)?$tab:'details';
      }
      echo '<a '.((int)$other->id===(int)$event?'aria-current="true"':'').' href="'.esc_url($this->admin_url_for($page,$args)).'">'.esc_html($other->title).' <small>'.esc_html($other->event_date.' · '.ucfirst($other->status)).'</small></a>';
    }
    echo '</div></details>';
    if(current_user_can(self::CAPABILITY)||($e->status==='published' && $e->page_id && get_post_status((int)$e->page_id)==='publish')) echo '<a class="foa-context-preview" href="'.esc_url($this->foa_saved_preview_url($e)).'" target="_blank" rel="noopener noreferrer">Preview saved event ↗</a>';
    echo '</div></div><nav class="foa-context-nav" aria-label="Event workspace">';
    $steps=array('details'=>'Details','design'=>'Design','registration'=>'Registration');
    if(current_user_can(self::CAPABILITY)) foreach($steps as $step=>$name){
      $guided=$this->foa_current_step();
      $url=isset($this->foa_workflow_steps()[$guided])?$this->foa_workflow_url($event,$step):$this->admin_url_for('freedomofassembly-event',array('event_id'=>$event,'foa_tab'=>$step));
      // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation selection.
      $selected=$page==='freedomofassembly-event' && (($guided==='template'?'design':(isset($_GET['foa_tab']) && is_string($_GET['foa_tab']) ? sanitize_key(wp_unslash($_GET['foa_tab'])) : 'details'))===$step);
      echo '<a data-foa-context-tab="'.esc_attr($step).'" '.($selected?'aria-current="page"':'').' href="'.esc_url($url).'">'.esc_html($name).'</a>';
    }
    foreach(array('freedomofassembly-invitees'=>'Guests','foa-sponsors'=>'Sponsors','freedomofassembly-emails'=>'Emails','freedomofassembly-reminders'=>'Reminders','freedomofassembly-reports'=>'Reports','foa-review'=>'Review') as $slug=>$label){
      foreach($groups as $links) if(isset($links[$slug]) && current_user_can($links[$slug][1])) echo '<a '.($page===$slug?'aria-current="page"':'').' href="'.esc_url($this->foa_workspace_url($slug,$event)).'">'.esc_html($label).'</a>';
    }
    if(current_user_can(self::CAPABILITY)) echo '<a href="'.esc_url($this->door_url($event)).'">Attendance</a>';
    if(current_user_can('manage_options')) echo '<a href="'.esc_url($this->admin_url_for('foa-hub')).'">Events Hub</a>';
    if(current_user_can(self::CAPABILITY) && $active==='Communications') echo '<a href="'.esc_url($this->admin_url_for('freedomofassembly-suppressions')).'">Suppression list</a>';
    echo '</nav>';
  } elseif($page!=='freedomofassembly' || !current_user_can(self::CAPABILITY)){
    echo '<nav class="foa-context-nav" aria-label="Section pages">';
    foreach($groups[$active] as $slug=>$info){if(!current_user_can($info[1]))continue;echo '<a '.($slug===$page?'aria-current="page"':'').' href="'.esc_url($this->foa_workspace_url($slug,$event)).'">'.esc_html($info[0]).'</a>';}
    echo '</nav>';
  }
  echo '</div>';
 }
 private function foa_visual_categories(){return array('corporate'=>'Corporate','reception'=>'Cocktail reception','celebration'=>'Holiday & celebration','social'=>'Casual & social','minimal'=>'Abstract, modern & retro','gala'=>'Gala & formal dining');}
 public function foa_pick_starter(){
  check_ajax_referer('foa_pick_starter','nonce');
  if(!current_user_can(self::CAPABILITY)||!current_user_can('upload_files'))wp_send_json_error('Access denied',403);
  $id=$this->foa_asset_id(sanitize_file_name(wp_unslash($_POST['asset']??'')));
  if(!$id)wp_send_json_error('Unable to import image',400);
  wp_send_json_success(array('id'=>$id,'url'=>wp_get_attachment_url($id)));
 }
 private function foa_asset_id($name){
  if(!current_user_can('upload_files'))return 0;
  $files=array();foreach($this->foa_starter_files() as $file)$files[basename($file)]=$file;
  if(!isset($files[$name]))return 0;
  $ids=get_posts(array('post_type'=>'attachment','post_status'=>'inherit','meta_key'=>'_foa_starter_asset','meta_value'=>$name,'fields'=>'ids','numberposts'=>1));
  if($ids && wp_attachment_is_image($ids[0]) && is_file(get_attached_file($ids[0])))return (int)$ids[0];
  require_once ABSPATH.'wp-admin/includes/file.php';require_once ABSPATH.'wp-admin/includes/media.php';require_once ABSPATH.'wp-admin/includes/image.php';
  $tmp=wp_tempnam($name);if(!$tmp||!copy($files[$name],$tmp)){if($tmp)wp_delete_file($tmp);return 0;}
  $id=media_handle_sideload(array('name'=>$name,'tmp_name'=>$tmp),0);if(is_wp_error($id)){wp_delete_file($tmp);return 0;}
  update_post_meta($id,'_foa_starter_asset',$name);update_post_meta($id,'_wp_attachment_image_alt',$this->foa_asset_info($name)['title']);return (int)$id;
 }
 private function foa_set_visual($event,$category,$mode){
  if(!isset($this->foa_visual_categories()[$category])||!in_array($mode,array('complete','images','style'),true))return false;
  global $wpdb;$data=array();$cfg=get_option('foa_sponsors_'.(int)$event,array());
  if($mode!=='style'){
   $ids=array();foreach($this->foa_visual_designs()[$category] as $filename){$id=$this->foa_asset_id($filename);if(!$id)return false;$ids[]=$id;}
   $data=array('hero_image_ids'=>wp_json_encode(array_slice($ids,0,3)),'hero_background_mode'=>'slideshow','hero_static_image_id'=>$ids[0],'email_banner_id'=>$ids[3],'invitation_banner_id'=>$ids[3],'confirmation_banner_id'=>$ids[3],'reminder_banner_id'=>$ids[3]);$cfg['thumbnail']=$ids[0];$cfg['header']=$ids[3];
  }
  if($mode!=='images'){$colors=array('corporate'=>'#193b60','reception'=>'#29231d','celebration'=>'#234638','social'=>'#49634b','minimal'=>'#444444','gala'=>'#30233c');$data['hero_solid_color']=$colors[$category];$data['overlay_color']=$colors[$category];$data['overlay_opacity']=0.55;$data['hero_text_color']=$data['hero_title_color']=$data['hero_eyebrow_color']='#ffffff';}
  // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
  if(false===$wpdb->update($this->events_table,$data,array('id'=>(int)$event)))return false;
  if($mode!=='style')update_option('foa_sponsors_'.(int)$event,$cfg,false);update_option('foa_visual_category_'.(int)$event,$category,false);return true;
 }
 public function foa_apply_visual(){
  $this->require_admin();check_admin_referer('foa_apply_visual');$id=absint($_POST['event_id']??0);if(!$this->get_event($id)||!$this->user_can_access_event(wp_get_current_user(),$id)||!current_user_can('upload_files'))wp_die('Access denied');
  $ok=$this->foa_set_visual($id,(isset($_POST['category']) && is_string($_POST['category']) ? sanitize_key(wp_unslash($_POST['category'])) : ''),(isset($_POST['mode']) && is_string($_POST['mode']) ? sanitize_key(wp_unslash($_POST['mode'])) : ''));
  $args=array('freedomofassembly_message'=>$ok?'Visual template applied.':'Template could not be applied.','freedomofassembly_error'=>$ok?0:1); wp_safe_redirect($this->foa_next_after_save($id,$args)?:$this->admin_url_for('freedomofassembly-event',array_merge($args,array('event_id'=>$id,'foa_tab'=>'design'))));exit;
 }
 private function foa_visual_form($event){if(!current_user_can(self::CAPABILITY)||!current_user_can('upload_files'))return;
 $e=$this->get_event($event); $category=get_option('foa_visual_category_'.(int)$event,''); $has_images=$e && (!empty(json_decode($e->hero_image_ids??'[]',true))||!empty($e->hero_static_image_id)); $open=$this->foa_current_step()==='template'||(!$category&&!$has_images);
 echo '<details class="foa-visual"'.($open?' open':'').'><summary>'.($category?'Visual template: '.esc_html($this->foa_visual_categories()[$category]??$category):($has_images?'Visual template (current imagery retained)':'Apply a visual template')).'</summary><p>Images are automatically imported when needed. Applying a template replaces the selected event imagery and/or overlay colors. Guest and registration settings are not changed.</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="foa_apply_visual"><input type="hidden" name="event_id" value="'.absint($event).'">';wp_nonce_field('foa_apply_visual');$this->foa_workflow_input();
 foreach($this->foa_visual_categories() as $key=>$label){$design=$this->foa_visual_designs()[$key];echo '<label class="foa-template-card"><input type="radio" name="category" value="'.esc_attr($key).'" '.checked($category,$key,false).' required><img loading="lazy" alt="" src="'.esc_url($this->foa_asset_info($design[0])['url']).'">'.esc_html($label).'</label>';}
 echo '<p><label>Apply <select name="mode"><option value="complete">Apply images and overlay styling</option><option value="images">Apply images only</option><option value="style">Apply overlay styling only</option></select></label> <button class="button button-primary">Apply template</button></p></form></details>';
 }
 private function foa_starter_files(){
  $files=glob(__DIR__.'/../assets/starter/*.{jpg,png}',GLOB_BRACE)?:array();
  $catalog=$this->foa_starter_catalog();
  usort($files,static function($a,$b)use($catalog){$aa=$catalog[basename($a)]??array();$bb=$catalog[basename($b)]??array();return (($aa['source']??'')==='Previous alpha')<=>(($bb['source']??'')==='Previous alpha') ?: strcmp(basename($a),basename($b));});
  return $files;
 }
 public function foa_starter_page(){
  if(!current_user_can('manage_options')||!current_user_can('upload_files'))wp_die('Access denied');
  echo '<div class="wrap"><h1>Starter Media Library</h1><p>Choose starter images directly from event, email, brand, and sponsor image controls. Selecting an image automatically imports or reuses its WordPress attachment. This catalog is for browsing only. Placeholder logos are for demonstration only.</p><div class="foa-library-tools" id="foa-library-tools" hidden><label>Search starter images <input type="search" id="foa-library-search" placeholder="Search images"></label><span id="foa-library-result" aria-live="polite"></span></div><div id="foa-starter-library">';
  $groups=$this->foa_visual_categories()+array('logos'=>'Placeholder logos');
  foreach($groups as $key=>$label){
   echo '<details class="foa-media-group"'.($key==='corporate'?' open':'').'><summary>'.esc_html($label).'</summary><div class="foa-library-grid">';
   foreach($this->foa_starter_files() as $file){
    $name=basename($file);$asset=$this->foa_asset_info($name); if($asset['category']!==$key)continue;
    echo '<div class="foa-library-tile" data-search="'.esc_attr($label.' '.$asset['title']).'"><img loading="lazy" style="background:'.(strpos($name,'reverse')!==false?'#193b60':'#eee').'" src="'.esc_url($asset['url']).'" alt="'.esc_attr($asset['title']).'"><p>'.esc_html($asset['title']).'</p></div>';
   }
   echo '</div></details>';
  }
  echo '</div></div>';
 }
}
