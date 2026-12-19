<?php
if (!defined('ABSPATH')) exit;

/** Date-only recurrence, independent of the WordPress database and clock. */
final class FOA_Recurrence_Dates {
    public static function date($value) {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) throw new InvalidArgumentException('Enter a valid date.');
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if (!$d || $d->format('Y-m-d') !== $value) throw new InvalidArgumentException('Enter a valid date.');
        return $d;
    }
    public static function rule(array $raw, $anchor) {
        $a = self::date($anchor);
        $frequency = $raw['frequency'] ?? 'weekly';
        $pattern = $raw['pattern'] ?? 'fixed';
        $end = $raw['end'] ?? 'count';
        if (!in_array($frequency, array('daily','weekly','monthly','yearly'), true) ||
            !in_array($pattern, array('fixed','ordinal','last'), true) ||
            !in_array($end, array('count','date','never'), true)) throw new InvalidArgumentException('Select a valid recurrence option.');
        $interval = filter_var($raw['interval'] ?? 1, FILTER_VALIDATE_INT, array('options'=>array('min_range'=>1,'max_range'=>52)));
        if ($interval===false) throw new InvalidArgumentException('Repeat interval must be between 1 and 52.');
        $days = array();
        foreach ((array)($raw['days'] ?? array($a->format('N'))) as $day) {
            $n = filter_var($day,FILTER_VALIDATE_INT,array('options'=>array('min_range'=>1,'max_range'=>7)));
            if ($n===false) throw new InvalidArgumentException('Select valid weekdays.');
            $days[]=$n;
        }
        $days=array_values(array_unique($days)); sort($days);
        if ($frequency==='weekly' && !in_array((int)$a->format('N'),$days,true)) throw new InvalidArgumentException('The original event weekday must be included in the weekly schedule.');
        if (in_array($frequency,array('monthly','yearly'),true) && $pattern==='last' && $a->modify('+7 days')->format('m')===$a->format('m')) throw new InvalidArgumentException('For a last-weekday schedule, the original date must be the last occurrence of that weekday in its month.');
        $count=0; $until='';
        if ($end==='count') {
            $count=filter_var($raw['count']??4,FILTER_VALIDATE_INT,array('options'=>array('min_range'=>1,'max_range'=>1000)));
            if ($count===false) throw new InvalidArgumentException('Occurrence count must be between 1 and 1,000, including the original event.');
        }
        if ($end==='date') {
            $until=self::date($raw['until']??'')->format('Y-m-d');
            if ($until<$anchor) throw new InvalidArgumentException('End date cannot precede the original event.');
        }
        return array('frequency'=>$frequency,'interval'=>$interval,'days'=>$days,'pattern'=>$pattern,'end'=>$end,'count'=>$count,'until'=>$until);
    }
    private static function matches(DateTimeImmutable $a, DateTimeImmutable $d, array $r) {
        $interval=$r['interval'];
        $days=(int)$a->diff($d)->days;
        if ($r['frequency']==='daily') return $days%$interval===0;
        if ($r['frequency']==='weekly') {
            $week=intdiv($days+(int)$a->format('N')-1,7);
            return $week%$interval===0 && in_array((int)$d->format('N'),$r['days'],true);
        }
        $months=((int)$d->format('Y')-(int)$a->format('Y'))*12+(int)$d->format('n')-(int)$a->format('n');
        if ($r['frequency']==='monthly' && $months%$interval!==0) return false;
        if ($r['frequency']==='yearly' && ($months%(12*$interval)!==0)) return false;
        if ($r['pattern']==='fixed') return $a->format('j')===$d->format('j');
        if ($a->format('N')!==$d->format('N')) return false;
        if ($r['pattern']==='last') return $d->modify('+7 days')->format('m')!==$d->format('m');
        return intdiv((int)$a->format('j')-1,7)===intdiv((int)$d->format('j')-1,7);
    }
    /** The anchor is occurrence one. Missing dates (e.g. February 31) are skipped. */
    public static function dates($anchor, array $raw, $from, $through) {
        $a=self::date($anchor); $start=self::date($from); $stop=self::date($through);
        $r=self::rule($raw,$anchor);
        if ($stop<$a || $stop<$start) return array();
        if ($a->diff($stop)->days>366*100) throw new InvalidArgumentException('The schedule exceeds the supported 100-year range.');
        $results=array(); $n=0;
        for ($day=$a;$day<=$stop;$day=$day->modify('+1 day')) {
            $key=$day->format('Y-m-d');
            if ($r['end']==='date' && $key>$r['until']) break;
            if (!self::matches($a,$day,$r)) continue;
            $n++;
            if ($r['end']==='count' && $n>$r['count']) break;
            if ($day>$a && $day>=$start) $results[]=$key;
        }
        return $results;
    }
}

trait FOA_Recurring {
    private function foa_series_key($id) { return 'foa_series_v1_'.(int)$id; }
    private function foa_series_root($id) { return (int)get_option('foa_series_parent_'.(int)$id,0) ?: (int)$id; }
    private function foa_series_url($id) { return $this->admin_url_for('foa-recurring',array('event_id'=>(int)$id)); }
    private function foa_series_link($event) {
        if (!current_user_can(self::CAPABILITY) || !current_user_can('manage_options')) return;
        $root=$this->foa_series_root($event->id);
        $series=get_option($this->foa_series_key($root),array());
        echo '<section class="freedomofassembly-admin-card" data-default-open="true" data-foa-panel="details"><h2>Recurring event</h2>';
        echo '<p>'.esc_html($root!==(int)$event->id?'This event is an independent occurrence.':'Create a repeating schedule from this event. Save date and design changes before continuing.').'</p>';
        echo '<p><a class="button" href="'.esc_url($this->foa_series_url($root)).'">'.esc_html($series?'Manage recurring schedule':'Set up recurring schedule').'</a></p></section>';
    }
    private function foa_series_dates($source,array $rule,array $series) {
        $anchor=$series['anchor']??$source->event_date;
        if ($anchor!==$source->event_date) throw new InvalidArgumentException('The original event date has changed. Restore its original date ('.esc_html($anchor).') before generating more occurrences, or create a new series.');
        $tz=new DateTimeZone($source->timezone?:'UTC');
        $today=(new DateTimeImmutable('now',$tz))->format('Y-m-d');
        $base=max($today,$anchor);
        $through=FOA_Recurrence_Dates::date($base)->modify('+1 year')->format('Y-m-d');
        return FOA_Recurrence_Dates::dates($anchor,$rule,$today,$through);
    }
    private function foa_series_copy($source,$date) {
        global $wpdb;
        $data=(array)$source;
        unset($data['id']);
        $data['slug']=$this->unique_event_slug(sanitize_title($source->title.'-'.$date));
        $data['page_id']=0; $data['event_date']=$date; $data['status']='draft';
        $data['duplicated_from']=(int)$source->id;
        $data['invitation_queue_status']='idle'; $data['invitation_queue_started_at']=null;
        $data['created_at']=$data['updated_at']=current_time('mysql');
        // Shift registration windows by calendar days, keeping the local wall-clock time.
        $offset=(int)FOA_Recurrence_Dates::date($source->event_date)->diff(FOA_Recurrence_Dates::date($date))->days;
        foreach (array('registration_open','registration_close') as $field) {
            if (!empty($source->$field) && substr($source->$field,0,10)!=='0000-00-00') {
                $value=new DateTimeImmutable($source->$field,new DateTimeZone('UTC'));
                $data[$field]=$value->modify('+'.$offset.' days')->format('Y-m-d H:i:s');
            } else $data[$field]=null;
        }
        if (!$data['registration_close']) $data['registration_close']=$date.' '.$source->end_time;
        // Explicitly dated custom text may be stale; use each occurrence's date.
        $data['date_display_mode']='exact'; $data['custom_date_text']='';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Administrative event writes and transactional cleanup use plugin-owned tables and must not use cached state. Insert or update explicit plugin demo/occurrence data, not database schema.
        if (false===$wpdb->insert($this->events_table,$data)) throw new RuntimeException('Could not create occurrence for '.esc_html($date).'.');
        return (int)$wpdb->insert_id;
    }
    private function foa_series_preview_token($source,array $rule,array $series) {
        $dates=$this->foa_series_dates($source,$rule,$series);
        return hash('sha256',wp_json_encode(array((int)$source->id,$series['anchor']??$source->event_date,$rule,$source->updated_at,$dates,$series['occurrences']??array())));
    }
    /** Only new drafts are created. The persistent date ledger is never pruned. */
    private function foa_series_generate($source,array $rule,$limit=52,$expected_token=null) {
        $id=(int)$source->id; $key=$this->foa_series_key($id); $lock=$key.'_lock';
        if (!add_option($lock,current_time('mysql'),'',false)) throw new RuntimeException('Generation is already running or an interrupted run needs administrator review.');
        $created=array();
        try {
            $series=get_option($key,array());
            $rule=FOA_Recurrence_Dates::rule($rule,$series['anchor']??$source->event_date);
            if ($expected_token!==null && !hash_equals($this->foa_series_preview_token($source,$rule,$series),$expected_token)) throw new InvalidArgumentException('The schedule changed. Preview again before generating drafts.');
            $dates=$this->foa_series_dates($source,$rule,$series);
            $series=array_replace(array('anchor'=>$source->event_date,'occurrences'=>array()),$series,array('rule'=>$rule));
            // If saving the schedule failed, do not create events.
            if (!update_option($key,$series,false) && get_option($key)!==$series) throw new RuntimeException('Could not save the schedule.');
            foreach ($dates as $date) {
                if (isset($series['occurrences'][$date])) continue;
                if (count($created)>=$limit) break;
                // Persist a reservation before inserting a row. If interrupted, never silently duplicate it.
                $series['occurrences'][$date]=array('id'=>0,'state'=>'reserved');
                if (!update_option($key,$series,false)) throw new RuntimeException('Could not reserve '.$date.'.');
                try { $child=$this->foa_series_copy($source,$date); }
                catch (Throwable $e) { unset($series['occurrences'][$date]); update_option($key,$series,false); throw $e; }
                $series['occurrences'][$date]=array('id'=>$child,'state'=>'review');
                if (!update_option($key,$series,false)) throw new RuntimeException('Occurrence created, but the ledger needs review.');
                update_option('foa_series_parent_'.$child,$id,false);
                foreach (array('foa_sponsors_','gatherflow_brand_snapshot_','foa_visual_category_','foa_capacity_threshold_','foa_capacity_preferences_') as $prefix) {
                    $value=get_option($prefix.$id,null);
                    if ($value!==null) update_option($prefix.$child,$value,false);
                }
                $policy=get_option('foa_admission_'.$id);
                if($policy){$policy['staff']=[];update_option('foa_admission_'.$child,$policy,false);}
                if (!$this->create_or_update_event_page($child,true)) throw new RuntimeException('Occurrence '.$child.' was created but its draft page needs review.');
                $series['occurrences'][$date]['state']='complete';
                if (!update_option($key,$series,false)) throw new RuntimeException('Occurrence created; ledger needs review.');
                $created[]=$child;
            }
        } finally { delete_option($lock); }
        return $created;
    }
    public function foa_recurring_page() {
        $this->require_admin();
        if (!current_user_can('manage_options')) wp_die('Access denied.');
        $id=absint($_GET['event_id']??0);
        $root=$this->foa_series_root($id);
        $source=$this->get_event($root);
        if (!$source || !$this->user_can_access_event(wp_get_current_user(),$root)) wp_die('Event not found or access denied.');
        if (!in_array($source->status,array('draft','published'),true)) wp_die('This event cannot generate recurring dates.');
        $series=get_option($this->foa_series_key($root),array());
        $anchor=$series['anchor']??$source->event_date;
        try { $a=FOA_Recurrence_Dates::date($anchor); } catch (Throwable $e) { wp_die('Save a valid original event date first.'); }
        $rule=$series['rule']??array('frequency'=>'weekly','interval'=>1,'days'=>array((int)$a->format('N')),'pattern'=>'fixed','end'=>'count','count'=>4,'until'=>'');
        $preview=null; $message=''; $error=false;
        if (isset($_POST['foa_recurrence_action'])) {
            check_admin_referer('foa_recurrence_'.$root);
            try {
                $action=sanitize_key(wp_unslash($_POST['foa_recurrence_action']));
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The recurrence rule validator checks each supported field and rejects invalid values.
                $raw=isset($_POST['rule']) && is_array($_POST['rule']) ? wp_unslash($_POST['rule']) : array();
                // Unchecked weekday checkboxes mean no weekdays, not a hidden default.
                $raw['days']=$raw['days']??array();
                $rule=FOA_Recurrence_Dates::rule($raw,$anchor);
                if ($action==='generate') {
                    $expected=$this->foa_series_preview_token($source,$rule,$series);
                    $provided=is_string($_POST['foa_preview_hash']??null)?sanitize_text_field(wp_unslash($_POST['foa_preview_hash'])):'';
                    if (!hash_equals($expected,$provided)) throw new InvalidArgumentException('Preview the current schedule before generating drafts.');
                    $created=$this->foa_series_generate($source,$rule,52,$provided);
                    $message=count($created).' new draft occurrence(s) created. No guest records or emails were copied or sent.';
                    $series=get_option($this->foa_series_key($root),array());
                } elseif ($action!=='preview') throw new InvalidArgumentException('Invalid schedule action.');
                $preview=$this->foa_series_dates($source,$rule,$series);
            } catch (Throwable $e) { $message=$e->getMessage();$error=true; $series=get_option($this->foa_series_key($root),array()); }
        }
        $back=$this->admin_url_for('freedomofassembly-event',array('event_id'=>$root,'foa_tab'=>'details'));
        echo '<div class="wrap freedomofassembly-admin-wrap"><h1>Recurring event schedule</h1><p><a href="'.esc_url($back).'">← Event settings</a></p><h2>'.esc_html($source->title).'</h2><p>First occurrence: <strong>'.esc_html($anchor.' · '.substr($source->start_time,0,5).'–'.substr($source->end_time,0,5).' · '.$source->timezone).'</strong></p>';
        if ($message) echo '<div class="notice notice-'.($error?'error':'success').'"><p>'.esc_html($message).'</p></div>';
        echo '<p>Use the saved first event as the template. Generate up to 52 independent draft events per run over the next 12 months (or 12 months from the first date if it is later). Review and publish them separately. Existing occurrences, guests, capacity counters, and past events are never overwritten.</p>';
        echo '<form method="post" class="freedomofassembly-admin-card" action="'.esc_url($this->foa_series_url($root)).'">';
        wp_nonce_field('foa_recurrence_'.$root);
        echo '<div class="freedomofassembly-admin-form-grid"><p><label>Repeat<select name="rule[frequency]">';
        foreach (array('daily'=>'Daily','weekly'=>'Weekly','monthly'=>'Monthly','yearly'=>'Annually') as $k=>$label) echo '<option value="'.esc_attr($k).'" '.selected($rule['frequency'],$k,false).'>'.esc_html($label).'</option>';
        echo '</select></label></p><p><label>Every <input type="number" name="rule[interval]" min="1" max="52" value="'.esc_attr($rule['interval']).'"></label><small>For example, 2 = every other week when Weekly is selected.</small></p>';
        echo '<fieldset><legend>Weekly: repeat on</legend>';
        foreach (array(1=>'Mon',2=>'Tue',3=>'Wed',4=>'Thu',5=>'Fri',6=>'Sat',7=>'Sun') as $n=>$label) echo '<label style="display:inline-block;margin-right:12px"><input type="checkbox" name="rule[days][]" value="'.(int)$n.'" '.checked(in_array($n,$rule['days'],true),true,false).'>'.esc_html($label).'</label>';
        echo '</fieldset><p><label>Monthly / annual date pattern<select name="rule[pattern]">';
        $ordinal=intdiv((int)$a->format('j')-1,7)+1;
        foreach (array('fixed'=>'Same calendar day ('.$a->format('j').')','ordinal'=>'Same weekday and ordinal ('.$ordinal.' · '.$a->format('l').')','last'=>'Last '.$a->format('l').' of the month') as $k=>$label) echo '<option value="'.esc_attr($k).'" '.selected($rule['pattern'],$k,false).'>'.esc_html($label).'</option>';
        echo '</select></label><small>Annual repeats use the original month. Dates that do not exist in a month are skipped.</small></p><p><label>Ends<select name="rule[end]">';
        foreach (array('count'=>'After a set number','date'=>'On a specific date','never'=>'No end (manual rolling generation)') as $k=>$label) echo '<option value="'.esc_attr($k).'" '.selected($rule['end'],$k,false).'>'.esc_html($label).'</option>';
        echo '</select></label></p><p><label>Number of occurrences (including first)<input type="number" min="1" max="1000" name="rule[count]" value="'.esc_attr($rule['count']?:4).'"></label></p><p><label>End date<input type="date" name="rule[until]" value="'.esc_attr($rule['until']).'"></label></p></div>';
        echo '<p><button type="submit" class="button button-primary" name="foa_recurrence_action" value="preview">Preview schedule</button></p>';
        if (is_array($preview)) {
            $existing=$series['occurrences']??array();$pending=array_values(array_filter($preview,static function($date)use($existing){return !isset($existing[$date]);}));
            echo '<h3>Schedule preview</h3><p>'.count($pending).' new dates in range; a maximum of 52 drafts will be created in this run.</p>';
            if ($pending) {echo '<ul style="columns:3;max-width:800px">';foreach(array_slice($pending,0,52) as $date) echo '<li>'.esc_html(FOA_Recurrence_Dates::date($date)->format('D, M j, Y')).'</li>';echo '</ul>';}
            echo '<input type="hidden" name="foa_preview_hash" value="'.esc_attr($this->foa_series_preview_token($source,$rule,$series)).'"><p><button type="submit" class="button button-primary" name="foa_recurrence_action" value="generate">Save schedule &amp; generate drafts</button></p>';
            echo '<p class="description">Changing the rule after preview requires a new preview. New rules apply only to new dates; existing events are unchanged.</p>';
        }
        echo '</form>';
        $ledger=$series['occurrences']??array();
        if ($ledger) {
            ksort($ledger);
            echo '<h2>Generated occurrences</h2><table class="widefat striped"><thead><tr><th>Scheduled date</th><th>Event</th><th>Status</th></tr></thead><tbody>';
            foreach ($ledger as $date=>$entry) {
                $child=!empty($entry['id'])?$this->get_event((int)$entry['id']):null;
                echo '<tr><td>'.esc_html($date).'</td><td>';
                if ($child) echo '<a href="'.esc_url($this->admin_url_for('freedomofassembly-event',array('event_id'=>$child->id))).'">'.esc_html($child->title.' — '.$child->event_date).'</a>';
                else echo 'Unavailable (date retained to prevent duplicates)';
                echo '</td><td>'.esc_html(($entry['state']??'review')==='complete'?($child?$child->status:'removed'):'Needs review').'</td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '</div>';
    }
}
