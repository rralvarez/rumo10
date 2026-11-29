<?php
declare(strict_types=1);
final class OpportunityForecast {
 public static function utilization(float $technical,float $reference):array {
  $fp=class_exists('BalanceService')?BalanceService::params('market.opportunity.forecast'):[];
  $base=(float)($fp['related_base']??.65);$scale=(float)($fp['related_scale']??.33);$rDiv=(float)($fp['related_divisor']??12.0);
  $sOff=(float)($fp['starter_offset']??2.0);$sDiv=(float)($fp['starter_divisor']??9.0);$sub=(float)($fp['sub_rate']??.8);
  $delta=$technical-$reference;$related=$base+$scale/(1+exp(-$delta/$rDiv));$starter=1/(1+exp(-($delta+$sOff)/$sDiv));
  return ['related'=>$related,'starter'=>$starter,'sub'=>$sub,'share'=>$related*($starter*78+(1-$starter)*$sub*23)/90];
 }
 public static function positionalReference(array $g,string $club):array {
  $skills=is_array($g['skills']??null)?$g['skills']:[];
  $skillVals=array_filter(array_column($skills,'value'),static fn($v)=>is_numeric($v));
  $technical=$skillVals?array_sum($skillVals)/count($skillVals):50.0;
  $pos=(string)($g['position']??'');
  $opposition=[];$source='fallback_no_club';
  $topOvr=null;$topOrigin=null;
  if($club!==''){
   $players=class_exists('ClubSquad')?ClubSquad::players($club):[];
   foreach($players as $p){
    if(($p['position']??'')===$pos && is_numeric($p['overall']??null)){
     $ovr=(float)$p['overall'];
     $opposition[]=$ovr;
     if($topOvr===null || $ovr>$topOvr){
      $topOvr=$ovr;
      $topOrigin=(string)($p['origin']??'fictional');
     }
    }
   }
   if($topOvr!==null){
    $source=($topOrigin==='real')?'real_roster':'fictional_roster';
   } else {
    $source='fallback_team_strength';
   }
  }
  rsort($opposition);
  $reference=$topOvr??($club!==''&&class_exists('TeamStrength')?(float)TeamStrength::initial($club):60.0);
  return ['technical'=>(float)$technical,'reference'=>(float)$reference,'source'=>$source];
 }
 public static function estimate(array $g,string $club):array {
  $members=$g['next_memberships']??$g['memberships']??[];$games=0;$competitions=[];
  if(empty($g['official']))$games=14;
  else foreach($members as $id=>$teams){if(!in_array($club,$teams,true))continue;$t=Competition::tournament($id,$teams);$count=0;foreach($t['matches'] as $m)if(in_array($club,[$m['home'],$m['away']],true))$count++;if($id==='am-a1')$count=7;$games+=$count;$competitions[]=['id'=>$id,'scheduled_minimum'=>$count];}
  $ref=self::positionalReference($g,$club);$technical=$ref['technical'];$reference=$ref['reference'];$util=self::utilization($technical,$reference);$related=$util['related'];$starter=$util['starter'];$share=$util['share'];
  $expectedGames=(int)round($games*$related*($starter+(1-$starter)*$util['sub']));$percent=round($share*100,1);$minutes=(int)round($games*90*$percent/100);
  return ['schema'=>1,'scheduled_games'=>$games,'expected_games'=>$expectedGames,'minutes_percent'=>$percent,'expected_minutes'=>$minutes,'related_probability'=>$related,'starter_probability'=>$starter,'sub_probability'=>$util['sub'],'role'=>$share<.25?'Reserva eventual':($share<.45?'Reserva utilizado':($share<.65?'Disputa por titularidade':'Titular provável')),'short_calendar'=>$games<12,'position'=>$g['position'],'competition_reference'=>round($reference,1),'competitions'=>$competitions,'basis'=>'Calendário mínimo da próxima temporada simulada; mata-matas adicionais não garantidos. Concorrência do elenco de referência na posição (sintético quando indisponível), sem promessa de titularidade.'];
 }
 public static function render(array $f):void {echo '<p class="usage-forecast">Clube: aproximadamente <strong>'.e($f['scheduled_games']).' jogos</strong> · você: '.e($f['expected_games']).' participações · '.e($f['minutes_percent']).'% dos minutos · '.e($f['expected_minutes']).' minutos esperados</p><p>'.e($f['role']).($f['short_calendar']?' · calendário curto':'').'</p><details><summary>Como estimamos</summary><p class="subtle">'.e($f['basis']).'</p></details>';}
}
