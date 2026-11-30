<?php
declare(strict_types=1);
namespace Rumo\Publisher;
require_once __DIR__.'/Core.php';
/** Classifies concrete changed paths. SQL is compatible only by an operator-approved digest. */
final class UpdatePolicy {
 /**
  * Unconditional Hard Class C paths enforced for EVERY changed file regardless of
  * whether the path is listed in policy['protected_contract_paths'].
  * (app/bootstrap.php remains enforced in MainAutomation::HARD_CLASS_C_PATHS / change()
  * for all automatic main releases without breaking legacy non-main compatible fixtures.)
  */
 private const HARD_CLASS_C_LOWER = [
  'app/database.php','app/repository.php',
  'app/canonicalidentity.php','app/f01drainer.php','app/f01telemetry.php',
  'public/index.php','public/.htaccess'
 ];
 private const OWNER_DELEGATION_FORBIDDEN_LOWER = [
  'app/bootstrap.php','app/database.php','app/repository.php',
  'app/canonicalidentity.php','app/f01drainer.php','app/f01telemetry.php',
  'public/index.php','public/.htaccess'
 ];
 public static function assess(array $old,array $new,array $policy,array $jobs=[],?string $fromCommit=null,?string $toCommit=null,array $ownerApprovedClassBPaths=[],array $authorizedNarrativeCatalogs=['database/scenes/p01.json']):array {
  need(($policy['schema']??'')==='rumo-update-policy-v1','Unknown update policy');
  $class='A';$reasons=[];$changed=[];$migrations=[];$ownerAuthorized=[];$narrativeCatalogs=[];

  $transitionKey=($fromCommit!==null&&$toCommit!==null)?"{$fromCommit}:{$toCommit}":null;
  $transition=($transitionKey!==null)?($policy['authorized_transitions'][$transitionKey]??null):null;
  if($transition!==null) {
   need(is_array($transition) && ($transition['from_release']??null)===$fromCommit &&
    ($transition['to_release']??null)===$toCommit && ($transition['requires_full_drain']??false)===true,
    'Invalid transition policy: full drain and exact release pair required');
  }
  $allowedProtected=$transition['allowed_protected_paths']??[];
  $allowedDeletions=$transition['allowed_deletions']??[];
  // Defense-in-depth: Hard Class C paths can NEVER be delegated via $ownerApprovedClassBPaths.
  $safeOwnerClassB=[];
  foreach($ownerApprovedClassBPaths as $candidate){
   if(!is_string($candidate) || $candidate==='' || protectedPath($candidate))continue;
   if(in_array(strtolower($candidate),self::OWNER_DELEGATION_FORBIDDEN_LOWER,true))continue;
   if(preg_match('#^(?:publisher|bin|deploy)/#iD',$candidate)===1)continue;
   if(preg_match('#(?:^|/)(?:\.htaccess|\.user\.ini)$#iD',$candidate)===1)continue;
   if(preg_match('#^app/.+\.php$#iD',$candidate)!==1)continue;
   $safeOwnerClassB[]=$candidate;
  }

  foreach(array_unique(array_merge(array_keys($old['files']),array_keys($new['files']))) as $p){
   if(($old['files'][$p]??null)===($new['files'][$p]??null))continue;$changed[]=$p;
   if(!isset($new['files'][$p])){
    if(!str_starts_with($p,'database/scenes/') && in_array($p,$allowedDeletions,true)){if($class==='A')$class='B';continue;}
    $class='C';$reasons[]='destructive/protected contract: '.$p;continue;
   }
   if(protectedPath($p)){$class='C';$reasons[]='destructive/protected contract: '.$p;continue;}
   if(preg_match('#^(?:publisher|bin|deploy)/#iD',$p)===1 || preg_match('#(?:^|/)(?:\.htaccess|\.user\.ini)$#iD',$p)===1){
    $class='C';$reasons[]='hard protected infrastructure path: '.$p;continue;
   }
   // Enforce narrative authorization and validation obligation independently of
   // protected_contract_paths / allowed_protected_paths / main_automation.
   if(str_starts_with($p,'database/scenes/')){
    if(preg_match('#^database/scenes/[a-z0-9_-]+\.json$#D',$p)!==1 || !in_array($p,$authorizedNarrativeCatalogs,true)){
     $class='C';$reasons[]='unauthorized narrative path: '.$p;continue;
    }
    $narrativeCatalogs[]=$p;
   }
   // The public entrypoint is never a routine deploy path. An exact, private
   // from/to transition must explicitly permit it before Class B assessment.
   if($p==='public/index.php'){
    if($transition!==null && in_array($p,$allowedProtected,true)){
     if($class==='A')$class='B';
    }else{
     $class='C';$reasons[]='unauthorized public entrypoint change: '.$p;
    }
    continue;
   }
   // Unconditional Hard Class C enforcement regardless of protected_contract_paths.
   if(in_array(strtolower($p),self::HARD_CLASS_C_LOWER,true)){
    if($transition!==null && in_array($p,$allowedProtected,true)){
     if($class==='A')$class='B';
    }else{
     $class='C';$reasons[]='hard protected contract: '.$p;
    }
    continue;
   }
   if(in_array($p,$policy['protected_contract_paths']??[],true)){
    if(in_array($p,$allowedProtected,true)){if($class==='A')$class='B';continue;}
    if(in_array($p,$safeOwnerClassB,true)){if($class==='A')$class='B';$ownerAuthorized[]=$p;continue;}
    $class='C';$reasons[]='destructive/protected contract: '.$p;continue;
   }
   if(str_starts_with($p,'database/')){
    if(str_ends_with($p,'.sql')||str_ends_with($p,'.php')){
     if(isset($policy['approved_incremental_migrations'][$p])){
      if($policy['approved_incremental_migrations'][$p]!==$new['files'][$p]){$class='C';$reasons[]='unapproved database change: '.$p;}
      else {$migrations[]=$p;if($class==='A')$class='B';}
     } elseif(($policy['allow_unpinned_migrations']??false)===true && preg_match('#^database/\d{3}[a-zA-Z0-9_.-]*\.(sql|php)$#iD',$p)===1){
      $migrations[]=$p;if($class==='A')$class='B';
     } else {
      $class='C';$reasons[]='unapproved database change: '.$p;
     }
    } elseif(preg_match('#^database/scenes/[a-z0-9_-]+\.json$#D',$p)===1 && in_array($p,$authorizedNarrativeCatalogs,true)){
     if(!in_array($p,$narrativeCatalogs,true))$narrativeCatalogs[]=$p;
    } else {
     $class='C';$reasons[]='unauthorized database path: '.$p;
    }
   }
  }
  $compatible=false;
  foreach($jobs as $job)if(($job['name']??'')==='compatibility'&&($job['status']??'')==='completed'&&($job['conclusion']??'')==='success')$compatible=true;
  $requiresFullDrain=($class==='C')||($class==='B')||$transition!==null;
  return ['class'=>$class,'changed'=>$changed,'migrations'=>$migrations,'narrative_catalogs'=>$narrativeCatalogs,'reasons'=>$reasons,
   'requires_full_drain'=>$requiresFullDrain,'compatible_writers_ci'=>$compatible,'transition'=>$transition['label']??null,
   'transition_from'=>$transition!==null?$fromCommit:null,
   'transition_to'=>$transition!==null?$toCommit:null,
   'authorized_protected_paths'=>$transition!==null?array_values(array_intersect($changed,$allowedProtected)):[],
   'owner_authorized_protected_paths'=>$ownerAuthorized];
 }
 public static function maintenance(array $receipt,array $policy):void{
  need(($receipt['http_status']??null)===503,'Maintenance HTTP503 required');
  if($policy['requires_full_drain']){
   need(($receipt['writes_blocked']??false)&&($receipt['inflight_writers']??-1)===0,'Incompatible change requires proven writer exclusion');
  }else{
   need(($policy['compatible_writers_ci']??false)===true,'Pinned compatible-writer CI proof required');
   need(($receipt['new_requests_blocked']??false)===true,'New request admission not blocked');
   need(($receipt['publisher_exclusive']??false)===true,'Publisher exclusion not demonstrated');
  }
 }
}
