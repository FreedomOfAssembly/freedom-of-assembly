<?php
define('ABSPATH',__DIR__);
require __DIR__.'/../main/freedomofassembly/includes/v045-recurring.php';
function eq($label,$actual,$expected){if($actual!==$expected)throw new RuntimeException($label.': '.json_encode($actual).' != '.json_encode($expected));echo "PASS $label\n";}
function run($label,$start,$rule,$expected,$from='2026-01-01',$through='2028-12-31'){eq($label,FOA_Recurrence_Dates::dates($start,$rule,$from,$through),$expected);}
run('Monthly second Monday','2027-01-11',['frequency'=>'monthly','pattern'=>'ordinal','end'=>'count','count'=>4],['2027-02-08','2027-03-08','2027-04-12']);
run('Weekly Sunday','2026-12-20',['frequency'=>'weekly','days'=>[7],'end'=>'count','count'=>5],['2026-12-27','2027-01-03','2027-01-10','2027-01-17']);
run('Annual April 15','2027-04-15',['frequency'=>'yearly','end'=>'count','count'=>2],['2028-04-15']);
run('Daily interval 2','2026-12-28',['frequency'=>'daily','interval'=>2,'end'=>'count','count'=>4],['2026-12-30','2027-01-01','2027-01-03']);
run('Biweekly multi-day','2026-12-14',['frequency'=>'weekly','interval'=>2,'days'=>[1,4],'end'=>'count','count'=>5],['2026-12-17','2026-12-28','2026-12-31','2027-01-11']);
run('Day 31 skips short months','2027-01-31',['frequency'=>'monthly','end'=>'count','count'=>4],['2027-03-31','2027-05-31','2027-07-31']);
run('Last Friday','2027-01-29',['frequency'=>'monthly','pattern'=>'last','end'=>'count','count'=>4],['2027-02-26','2027-03-26','2027-04-30']);
run('End date inclusive','2027-01-11',['frequency'=>'weekly','days'=>[1],'end'=>'date','until'=>'2027-01-25'],['2027-01-18','2027-01-25']);
run('Past dates excluded but count retained','2027-01-11',['frequency'=>'weekly','days'=>[1],'end'=>'count','count'=>4],['2027-02-01'],'2027-01-26');
run('Indefinite bounded','2027-01-11',['frequency'=>'weekly','days'=>[1],'end'=>'never'],['2027-01-18','2027-01-25'],'2027-01-11','2027-01-25');
run('Annual relative date','2027-04-12',['frequency'=>'yearly','pattern'=>'ordinal','end'=>'count','count'=>2],['2028-04-10']);
run('Leap day skipped','2024-02-29',['frequency'=>'yearly','end'=>'count','count'=>2],['2028-02-29'],'2026-01-01','2028-12-31');
run('One occurrence','2027-01-11',['frequency'=>'daily','end'=>'count','count'=>1],[]);
foreach([['frequency'=>'weekly','days'=>[3]],['frequency'=>'daily','interval'=>0],['frequency'=>'monthly','pattern'=>'last'],['frequency'=>'daily','end'=>'date','until'=>'2027-02-31']] as $bad){try{FOA_Recurrence_Dates::rule($bad,'2027-01-11');throw new RuntimeException('Invalid rule accepted');}catch(InvalidArgumentException $e){echo "PASS invalid rule rejected\n";}}
