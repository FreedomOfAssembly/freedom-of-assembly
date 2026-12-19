<?php
defined('ABSPATH') || exit;

// Indexes correspond to the original installer markers, independent of titles.
function foa_demo_locations(){
    return [
        ['Stephen A. Schwarzman Building, New York Public Library','476 Fifth Avenue, New York, NY 10018'],
        ['Lake Eola Park','512 East Washington Street, Orlando, FL 32801'],
        ['Chicago Cultural Center','78 East Washington Street, Chicago, IL 60602'],
        ['Bill Frederick Park at Turkey Lake','3401 South Hiawassee Road, Orlando, FL 32835'],
        ['Boston Public Library, Central Library','700 Boylston Street, Boston, MA 02116'],
        ['Harry P. Leu Gardens','1920 North Forest Avenue, Orlando, FL 32803'],
        ['Waterfront Park','150 Waterfront Park Road, Palm Coast, FL 32137'],
        ['Central Park in Town Center','975 Central Avenue, Palm Coast, FL 32164'],
        ['Orlando Public Library','101 East Central Boulevard, Orlando, FL 32801'],
        ['Palm Coast Community Center','305 Palm Coast Parkway NE, Palm Coast, FL 32137'],
    ];
}
function foa_demo_location_data($index){
    [$name,$address]=foa_demo_locations()[$index];
    $query=rawurlencode($name.', '.$address.', USA');
    return ['venue'=>$name.' (demo only)','address'=>$address,
        'maps_url'=>'https://www.google.com/maps/search/?api=1&query='.$query,
        'maps_embed_url'=>'https://www.google.com/maps?q='.$query.'&output=embed'];
}
function foa_demo_apply_locations($only=null){
    global $wpdb;
    $table=$wpdb->prefix.'gatherflow_events';
    $counts=['updated'=>0,'unchanged'=>0,'skipped'=>0,'failed'=>0];
    foreach(foa_demo_locations() as $index=>$place){
        if($only!==null && $only!==$index)continue;
        $state=get_option('foa_demo_v1_'.$index,[]);
        $root=(int)($state['id']??0);
        if(!$root||($state['state']??'')!=='complete')continue;
        $series=get_option('foa_series_v1_'.$root,[]);
        $ids=[$root];
        foreach($series['occurrences']??[] as $record){
            $child=(int)($record['id']??0);
            if($child>0 && (int)get_option('foa_series_parent_'.$child,0)===$root)$ids[]=$child;
        }
        foreach(array_unique($ids) as $id){
            $row=$wpdb->get_row($wpdb->prepare("SELECT id,duplicated_from FROM $table WHERE id=%d",$id));
            if($wpdb->last_error){$counts['failed']++;continue;}
            if(!$row||($id!==$root&&(int)$row->duplicated_from!==$root)){$counts['skipped']++;continue;}
            $result=$wpdb->update($table,foa_demo_location_data($index),['id'=>$id],['%s','%s','%s','%s'],['%d']);
            $counts[$result===false?'failed':($result?'updated':'unchanged')]++;
        }
    }
    return $counts;
}
function foa_demo_location_notice($counts){
    echo '<div class="notice '.($counts['failed']?'notice-error':'notice-success').'"><p>'.esc_html(sprintf('Demo venues • %d updated, %d unchanged, %d skipped, %d failed.',$counts['updated'],$counts['unchanged'],$counts['skipped'],$counts['failed'])).'</p></div>';
}
function foa_demo_location_panel(){
    echo '<section class="card" style="max-width:850px"><h2>Public venues and Google Maps</h2><p>Replace venue names, street addresses and both map URLs on installed demos and their linked recurring dates, including published pages. This overwrites previous venue edits. Existing time zones and times are preserved.</p><p>These are fictional events. No venue is booked or affiliated. No donations are being collected. Embedded maps load content from Google.</p><form method="post">';
    wp_nonce_field('foa_demo_update_venues');
    echo '<button class="button button-primary" name="foa_demo_update_venues" value="1">Update all demo venues and maps</button></form></section><h2>Demo events</h2>';
}
