<?php
if (!defined('ABSPATH')) exit;
trait FOA_Demo_API {
 private function foa_demo_seed($index) {
  global $wpdb;
  $specs=array(
   array('Corporate Networking Reception','Northstar Demo Group','corporate','invitation-only-reception',80,52,8,100,'#193b60'),
   array('Community Festival','Open Meadow Demo Association','social','public-rsvp',40,28,4,1000,'#365b40'),
   array('Annual Charity Gala','Lantern Demo Foundation','gala','invitation-only-reception',60,45,5,50,'#49334e'),
   array('Retro Summer BBQ','Sunburst Demo Social Club','social','public-rsvp',25,20,2,20,'#285d53'),
   array('Professional Leadership Conference','Horizon Demo Institute','minimal','public-rsvp',75,48,7,100,'#34465a'),
   array('Private Anniversary Celebration','Juniper Demo Events','celebration','invitation-only-reception',20,12,3,30,'#674458'),
   array('Monthly Community Potluck','Maple Grove Demo Neighbors','social','public-rsvp',12,7,2,40,'#44654c'),
   array('Sunday Clothing Donation Drive','Giving Hands Demo Collective','social','indicate-interest',6,4,0,0,'#355c78'),
   array('Annual Association Meeting','Cedar Demo Association','corporate','invitation-only-reception',16,9,2,50,'#374b68'),
   array('Assembly Open House','Beacon Demo Club','reception','public-rsvp',12,6,2,20,'#135b57')
  );
  if(!isset($specs[$index]) || $this->alpha_mail_mode()==='live') return new WP_Error('demo','Invalid selection or live mail enabled. Use disabled or test mode.');
  $key='foa_demo_v1_'.$index;
  if(get_option($key)) return new WP_Error('demo','Already installed or an earlier import needs review.');
  if(!add_option($key,array('state'=>'working'),'',false)) return new WP_Error('demo','Import already running.');
  [$title,$company,$category,$preset,$total,$yes,$no,$capacity,$color]=$specs[$index];
  $title='Demo — '.$title; $id=0; $page=0; $brandkey='foa-demo-v1-'.$index;
  try {
   $brands=get_option('gatherflow_brands',array()); if(isset($brands[$brandkey])) throw new RuntimeException('Demo brand already exists.');
   $date=wp_date('Y-m-d',time()+DAY_IN_SECONDS*(30+21*$index));
   $start='17:00';$end='20:00';$rule=null;$children=0;
   $today=new DateTimeImmutable('today',wp_timezone());
   if($index===6){$date=$today->modify('first day of next month')->modify('second monday of this month')->format('Y-m-d');$start='18:00';$rule=array('frequency'=>'monthly','pattern'=>'ordinal','interval'=>1,'end'=>'count','count'=>4);$children=3;}
   if($index===7){$date=$today->modify('next sunday')->format('Y-m-d');$start='13:00';$end='16:00';$rule=array('frequency'=>'weekly','days'=>array(7),'interval'=>1,'end'=>'count','count'=>5);$children=4;}
   if($index===8){$year=(int)$today->format('Y');$date=sprintf('%04d-04-15',$year);if($date<=$today->format('Y-m-d'))$date=sprintf('%04d-04-15',$year+1);$rule=array('frequency'=>'yearly','pattern'=>'fixed','interval'=>1,'end'=>'count','count'=>2);$children=1;}
   $data=$this->apply_preset_to_event_data($this->blank_event_data($title,$date,$start,$end,wp_timezone_string()?:'UTC'),$preset);
   $logo=$this->foa_asset_id('company-'.(1+$index%2).'-placeholder-primary.png'); $reverse=$this->foa_asset_id('company-'.(1+$index%2).'-placeholder-reverse.png');
   if(!$logo||!$reverse) throw new RuntimeException('Company media import failed.');
   $colors=array_combine($this->foundation_fields(),array($color,'#78909c','#f5f5f2','#263746',$color,$color,'#ffffff',$color)); $colors['dark']=$color;$colors['light_text']='#ffffff';
   $brand=array('name'=>$company,'reply_name'=>$company,'reply_email'=>'','logo'=>$logo,'reverse_logo'=>$reverse,'colors'=>$colors,'website'=>'','social_web'=>false,'social_email'=>false);
   $data=array_replace($data,array('description'=>'This is a fictional demonstration event, not an actual gathering. Explore the event layout and RSVP workflow using synthetic information only.','venue'=>'Fictional demonstration venue','capacity'=>$capacity,'hero_eyebrow'=>$company,'hero_heading'=>'{event_name}','gatherflow_logo_id'=>$reverse,'email_logo_id'=>$logo,'heading_color'=>$color,'accent_color'=>$color,'rsvp_background_color'=>$color,'email_header_background_color'=>$color,'email_button_background_color'=>$color,'email_heading_color'=>$color,'reply_to_name'=>$company,'reply_to_email'=>'','invitation_body'=>'This is a demonstration invitation for {event_name}. No actual event is taking place.','confirmation_body'=>'Your synthetic response for {event_name} has been recorded.','reminder_body'=>'This is a demonstration reminder for {event_name}.','status'=>'draft'));
   if($index>=6&&$index<=8){
    $data['description']=array(6=>'Fictional community potluck on the second Monday of each month, 6–8 PM. Bring a dish to share. This is a demonstration only.',7=>'Fictional clothing donation drive every Sunday, 1–4 PM. Drop-in donations welcome; the optional interest form is not required for attendance. This is a demonstration only.',8=>'Fictional association meeting on April 15 each year. Invitation-only attendance. This is a demonstration only.')[$index];
    $data['registration_close']=$date.' '.$end.':00';$data['date_display_mode']='exact';$data['time_display_mode']='exact';$data['show_calendar_links']=1;
    if($index===7){$data['hero_action_label']='Optional interest form';$data['hero_subheading']='Drop in any Sunday afternoon; no reservation required.';$data['rsvp_intro']='Use this optional form if you would like to express interest. No registration is needed to donate.';}
   }
   // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
   if(false===$wpdb->insert($this->events_table,$data)) throw new RuntimeException('Event insert failed.'); $id=(int)$wpdb->insert_id;
   update_option($key,array('state'=>'working','id'=>$id),false);
   if(!$this->foa_set_visual($id,$category,'complete')) throw new RuntimeException('Visual import failed.');
   // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
   if($index===3){$retro=$this->foa_asset_id('minimal-retro-atomic.jpg');if(!$retro)throw new RuntimeException('Retro media failed.');if(false===$wpdb->update($this->events_table,array('hero_background_mode'=>'static','hero_static_image_id'=>$retro,'invitation_banner_id'=>$retro,'confirmation_banner_id'=>$retro,'reminder_banner_id'=>$retro),array('id'=>$id)))throw new RuntimeException('Retro design failed.');}
   $cfg=$this->foa_sponsors($this->get_event($id));$cfg['rows']=array();
   for($j=0;$j<($index===6?5:2);$j++){ $n=1+($index*2+$j)%6;$a=$this->foa_asset_id('sponsor-'.$n.'-placeholder-primary.png');$b=$this->foa_asset_id('sponsor-'.$n.'-placeholder-reverse.png');if(!$a||!$b)throw new RuntimeException('Sponsor media failed.');$cfg['rows']['demo-'.$j]=array('name'=>($index===6?'Potluck Partner '.($j+1):(($j?'Silverline':'Goldleaf').' Demo Partner '.($index+1))),'tier'=>$index===6?'Gold':($j?'Silver':'Gold'),'image'=>$a,'reverse'=>$b,'url'=>'https://example.com/','new'=>true,'web'=>true); }
   $cfg=array_replace($cfg,array('heading'=>'Demonstration sponsors','layout'=>$index%2?'grid':'carousel','dark'=>$index===2,'auto'=>true,'speed'=>5,'arrows'=>true,'dots'=>true,'tier_order'=>array('Gold','Silver'),'mail'=>array('default'=>array('mode'=>'link','ids'=>array('demo-0','demo-1')),'invitation'=>array('mode'=>'logos','ids'=>array('demo-0')),'confirmation'=>array('mode'=>'text','ids'=>array('demo-0','demo-1')),'reminder'=>array('mode'=>'none','ids'=>array()))));if($index===3)$cfg['thumbnail']=$retro;
   update_option('foa_sponsors_'.$id,$cfg,false);
   $first=array('Alex','Jordan','Taylor','Morgan','Casey','Riley','Avery','Jamie','Cameron','Robin');$last=array('Sample','Example','Demo','Placeholder','Test');$now=current_time('mysql');
   for($i=0;$i<$total;$i++){ $status=$i<$yes?'attending':($i<$yes+$no?'not_attending':'no_response');$email='foa-demo-'.($index+1).'-'.($i+1).'@example.invalid';$fn=$first[$i%10];$ln=$last[(int)floor($i/10)%5].' '.($i+1);$org='Fictional Organization '.(1+$i%12);
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
    if(false===$wpdb->insert($this->invitees_table,array('event_id'=>$id,'first_name'=>$fn,'last_name'=>$ln,'organization'=>$org,'email'=>$email,'email_normalized'=>$email,'invited_by'=>wp_json_encode(array('Demo Host '.(1+$i%3))),'rsvp_status'=>$status,'response_at'=>$status==='no_response'?null:$now,'internal_note'=>'Synthetic demo record; no email sent.','created_at'=>$now,'updated_at'=>$now)))throw new RuntimeException('Guest insert failed.');$guest=(int)$wpdb->insert_id;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
    if($status!=='no_response'&&false===$wpdb->insert($this->responses_table,array('event_id'=>$id,'invitee_id'=>$guest,'rsvp_status'=>$status,'submitted_first_name'=>$fn,'submitted_last_name'=>$ln,'submitted_organization'=>$org,'source'=>'admin','created_at'=>$now)))throw new RuntimeException('Response insert failed.');
   }
   $page=$this->create_or_update_event_page($id,true);if(!$page)throw new RuntimeException('Page creation failed.');
   $brands[$brandkey]=$brand;update_option('gatherflow_brands',$brands,false);update_option('gatherflow_brand_snapshot_'.$id,array('brand_id'=>$brandkey,'brand'=>$brand,'palette'=>'brand','colors'=>$colors),false);
   update_option('foa_capacity_threshold_'.$id,80,false);
   if($index===9)update_option('foa_admission_'.$id,['mode'=>'ticket','auto'=>1,'walk'=>1,'staff'=>[],'note'=>'Fictional demonstration. Show this pass at the welcome desk.','transfer'=>'approval'],false);
   // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state. Insert or update explicit plugin demo/occurrence data, not database schema.
   if($index===7){update_option('foa_admission_'.$id,['mode'=>'none'],false);$wpdb->update($this->events_table,['description'=>'Fictional Sunday clothing drive. Drop in between 1 and 4 PM. No registration required.','hero_subheading'=>'Drop in any Sunday afternoon.'],['id'=>$id]);}
   // Keep all pages in draft until an administrator explicitly publishes them.
   update_option($key,array('state'=>'complete','id'=>$id,'page'=>$page),false);
   if($rule!==null){
    try{$created=$this->foa_series_generate($this->get_event($id),$rule,$children);update_option($key,array('state'=>'complete','id'=>$id,'page'=>$page,'occurrences'=>$created),false);}
    catch(Throwable $e){return new WP_Error('demo','Original demo installed; open its recurring schedule to review generation: '.$e->getMessage());}
   }
   return $id;
  } catch(Throwable $e) {
   // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state.
   if($id){$wpdb->delete($this->responses_table,array('event_id'=>$id));$wpdb->delete($this->invitees_table,array('event_id'=>$id));$wpdb->delete($this->events_table,array('id'=>$id));foreach(array('foa_sponsors_','foa_visual_category_','gatherflow_brand_snapshot_','foa_capacity_threshold_') as $prefix)delete_option($prefix.$id);}
   if($page)wp_delete_post($page,true);delete_option($key);return new WP_Error('demo',$e->getMessage());
  }
 }
}
