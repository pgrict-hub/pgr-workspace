<?php
declare(strict_types=1);
require __DIR__.'/../assistance/domain.php';
function eq($a,$b):void {if($a!==$b)throw new RuntimeException('Expected '.json_encode($b).' got '.json_encode($a));}
function fails(callable $f):void {try{$f();}catch(OgarError $e){return;}throw new RuntimeException('Expected rejection.');}
eq(ogar_money('10000.01'),1000001);eq(ogar_money('0.1'),10);eq(ogar_money('0'),0);
foreach(['-1','1e3','1.234','NaN','', '10000000000'] as $v)fails(fn()=>ogar_money($v));
eq(ogar_can(['admin'],['governor']),false);eq(ogar_can(['governor'],['governor']),true);
fails(fn()=>ogar_require(['processor'],['finance']));fails(fn()=>ogar_stage('cancelled',['approved']));
eq(ogar_date('2026-09-22T09:30',true),'2026-09-22 01:30:00');
fails(fn()=>ogar_date('2026-02-30'));
$authority=10000000;$state=[0,0,0];
foreach(['reserve','obligate','pay'] as $event){$delta=ogar_ledger_change($event,1000000);foreach($delta as $i=>$v)$state[$i]+=$v;eq($authority-array_sum($state),9000000);}
eq($state,[0,0,1000000]);
$reserve=ogar_ledger_change('reserve',1000000);$undo=ogar_ledger_change('unreserve',1000000);eq(array_sum($reserve)+array_sum($undo),0);
echo "PASS: money precision, invalid amounts, role separation, state gates, dates, and ledger transfer invariants.\n";
