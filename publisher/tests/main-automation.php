<?php
declare(strict_types=1);
use Rumo\Publisher\{GitHub,MainAutomation,Publisher,RequestDrain,UpdatePolicy};
use function Rumo\Publisher\{record,need};
require_once dirname(__DIR__).'/lib/Publisher.php';
require_once dirname(__DIR__).'/lib/GitHub.php';

$passed=0;
function check(bool $ok,string $test):void {
    global $passed; need($ok,$test); ++$passed;
}
function rejects(callable $fn,string $message):bool {
    try{$fn();}catch(RuntimeException $e){return str_contains($e->getMessage(),$message);}return false;
}
$repo='rralvarez/rumo10';
$sha=str_repeat('a',40);$parent=str_repeat('b',40);$head=str_repeat('c',40);
$pr=['number'=>4,'state'=>'closed','merged'=>true,'merged_at'=>'2026-11-13T17:35:20Z',
     'merged_by'=>['id'=>35331184],'base'=>['repo'=>['full_name'=>$repo],'ref'=>'main'],
     'merge_commit_sha'=>$sha,'head'=>['sha'=>$head]];
$commit=['sha'=>$sha,'parents'=>[['sha'=>$parent],['sha'=>$head]]];
$cfg=['owner_id'=>35331184];
MainAutomation::merge($cfg,$repo,$sha,4,$pr,$commit);check(true,'Authorized owner merge');
check(rejects(fn()=>MainAutomation::merge($cfg,$repo,$sha,4,array_replace($pr,['merged_by'=>['id'=>3]]),$commit),'approved owner'),'Foreign merger');
check(rejects(fn()=>MainAutomation::merge($cfg,$repo,$sha,4,$pr,['sha'=>$sha,'parents'=>[['sha'=>$parent]]]),'approved owner'),'Direct push / squash');
check(rejects(fn()=>MainAutomation::merge($cfg,$repo,$sha,4,$pr,['sha'=>$sha,'parents'=>[['sha'=>$parent],['sha'=>$sha]]]),'approved owner'),'Mismatched PR parent');
$base=['files'=>['app/view.php'=>'old','app/Repository.php'=>'old','database/009.sql'=>'old']];
$policy=['schema'=>'rumo-update-policy-v1','protected_contract_paths'=>['app/Repository.php'],'approved_incremental_migrations'=>['database/009.sql'=>'new']];
$jobs=[['name'=>'compatibility','status'=>'completed','conclusion'=>'success']];
$v=['commit'=>$sha,'run'=>['id'=>12],'artifact_id'=>123,'package_sha256'=>str_repeat('e',64),
    'envelope'=>['release_channel'=>'main','functional_commit'=>$sha]];
$assess=static function(array $new,?string $from=null,?string $to=null,array $extra=[])use($base,$policy,$jobs):array{
    $a=UpdatePolicy::assess($base,['files'=>$new],$policy+$extra,$jobs,$from,$to);
    $a['requires_full_drain']=true;return $a;
};
foreach(['app/view.php','public/assets/visual.css','public/assets/audio/match_start.ogg','public/assets/audio/no_goal.mp3'] as $path){
    MainAutomation::change($cfg,$v,$assess(array_replace($base['files'],[$path=>'new'])));
    check(true,'Ordinary PHP, CSS and approved audio assets require no SHA permit');
}
// Class B with database migration is allowed without sensitive permit
MainAutomation::change($cfg,$v,$assess(array_replace($base['files'],['database/009.sql'=>'new','public/assets/audio/crowd.ogg'=>'new'])));
check(true,'Class B release with migration and audio file allowed by scoped policy');
check(rejects(fn()=>MainAutomation::change($cfg,$v,$assess(array_replace($base['files'],['public/assets/audio/untrusted.php'=>'new']))),'Path outside ordinary automatic release policy'),'Executable file in public audio directory remains blocked');

check(rejects(fn()=>MainAutomation::change($cfg,$v,$assess(array_replace($base['files'],['publisher/Core.php'=>'new']))),'Infrastructure change'),'Infrastructure blocked');
check(rejects(fn()=>MainAutomation::change($cfg,$v,$assess(array_replace($base['files'],['public/.htaccess'=>'new']))),'Infrastructure change'),'htaccess blocked');
check(rejects(fn()=>MainAutomation::change($cfg,$v,$assess(array_diff_key($base['files'],['app/view.php'=>true]))),'Class C'),'Deletion blocked');

// The F01-to-current one-time authorized transition may replace the web
// entrypoint, but a routine release or an unrelated path must never do so.
$entryOld=['files'=>['public/index.php'=>'old','app/Repository.php'=>'old','app/view.php'=>'old']];
$entryNew=['files'=>array_replace($entryOld['files'],[
    'public/index.php'=>'new','app/Repository.php'=>'new'
])];
$entryPolicy=['schema'=>'rumo-update-policy-v1',
    'protected_contract_paths'=>['app/Repository.php'],'approved_incremental_migrations'=>[],
    'authorized_transitions'=>[$parent.':'.$sha=>[
        'label'=>'F01-to-F03 exact transition','from_release'=>$parent,
        'to_release'=>$sha,'requires_full_drain'=>true,
        'allowed_protected_paths'=>['app/Repository.php','public/index.php'],
        'allowed_deletions'=>[]
    ]]];
$entryAssessment=UpdatePolicy::assess($entryOld,$entryNew,$entryPolicy,$jobs,$parent,$sha);
check($entryAssessment['class']==='B' && $entryAssessment['requires_full_drain']===true &&
    $entryAssessment['transition_to']===$sha &&
    in_array('public/index.php',$entryAssessment['authorized_protected_paths'],true),
    'Exact protected entrypoint transition classified as B');
MainAutomation::change($cfg,$v,$entryAssessment);
check(true,'Exact approved public/index.php is accepted with full drain');
$wrongTarget=UpdatePolicy::assess($entryOld,$entryNew,$entryPolicy,$jobs,$parent,$head);
check($wrongTarget['class']==='C','Another target cannot reuse transition permit');
$withoutTransition=UpdatePolicy::assess($entryOld,$entryNew,$entryPolicy,$jobs);
check($withoutTransition['class']==='C','No automatic public entrypoint changes outside transitions');
$entryPolicyNoIndex=$entryPolicy;
$entryPolicyNoIndex['authorized_transitions'][$parent.':'.$sha]['allowed_protected_paths']=['app/Repository.php'];
$missingPermission=UpdatePolicy::assess($entryOld,$entryNew,$entryPolicyNoIndex,$jobs,$parent,$sha);
check($missingPermission['class']==='C','Transition without entrypoint permit remains blocked');
check(rejects(fn()=>MainAutomation::change($cfg,$v,array_replace($entryAssessment,[
    'transition_to'=>$head
])),'exact authorized'),'Transition assessment cannot be reused for another target');
$unexpectedFiles=['files'=>array_replace($entryNew['files'],['public/admin.php'=>'new'])];
$unexpectedAssessment=UpdatePolicy::assess($entryOld,$unexpectedFiles,$entryPolicy,$jobs,$parent,$sha);
check(rejects(fn()=>MainAutomation::change($cfg,$v,$unexpectedAssessment),'Path outside approved'),
    'Unapproved public PHP surface remains blocked');

$proof=['created_at'=>500,'artifact_id'=>123,'package_sha256'=>$v['package_sha256'],
    'consistent'=>true,'source_uuid'=>'s',
    'dump_sha256'=>str_repeat('d',64),'files'=>['dump'=>str_repeat('d',64)]];
MainAutomation::proof([],$v,2299,'A');
check(true,'Class A never requests database backup or a manual backup receipt at deploy');
MainAutomation::proof([],$v,2299,'B');
check(true,'Class B relies on owner pre-merge DB backup without automatic deploy-time dump');
$honestFilesReceipt=['mode'=>'local-files-only','policy'=>'operator-managed-before-merge','database_exported'=>false,'files'=>['/backup/release.json'=>str_repeat('1',64)]];
MainAutomation::proof($honestFilesReceipt,$v,2299,'A');
MainAutomation::proof($honestFilesReceipt,$v,2299,'B');
check(true,'Honest local-files-only receipt accepted for Class A and Class B');
check(rejects(fn()=>MainAutomation::proof(array_replace($honestFilesReceipt,['database_exported'=>true]),$v,2299,'B'),'must not declare a database export'),'Refuses false declaration of database export');
check(rejects(fn()=>MainAutomation::proof(array_replace($honestFilesReceipt,['dump_sha256'=>str_repeat('d',64)]),$v,2299,'B'),'Simulated database dump fields refused'),'Refuses simulated dump fields in local-files receipt');
check(rejects(fn()=>MainAutomation::proof([],$v,2299,'C'),'Unknown database backup policy'),'Class C rejected by backup policy');
MainAutomation::proof($proof,$v,2299);check(true,'Proof fresh on single server');
check(rejects(fn()=>MainAutomation::proof($proof,$v,2300),'Fresh consistent'),'Proof expires at 30 minutes');
check(rejects(fn()=>MainAutomation::proof(array_replace($proof,['files'=>[]]),$v,2299),'Valid backup dump'),'Missing dump file');
check(rejects(fn()=>MainAutomation::proof($proof,array_replace($v,['artifact_id'=>124]),2299),'Fresh consistent'),'Wrong backup artifact');
$root=sys_get_temp_dir().'/r10-auto-'.bin2hex(random_bytes(8));mkdir($root,0700);RequestDrain::provision($root.'/gate');
try {
    $config=['private'=>$root,'control'=>$root,'request_gate'=>['root'=>$root.'/gate']];
    $run=['id'=>12,'head_sha'=>$sha];$artifact=['id'=>123];
    record($root.'/installed.json',['commit'=>$sha,'artifact_id'=>123,'run_id'=>12,'package_sha256'=>$v['package_sha256']]);
    record($root.'/journal.json',['state'=>'blocked','stage'=>'x','candidate'=>$v]);
    record($root.'/drain-session.json',['state'=>'validated','stage'=>'x']);
    check(!MainAutomation::outcome($config,$run,$artifact),'Receipt alone not success');
    record($root.'/journal.json',['state'=>'validated','stage'=>'x','candidate'=>$v]);
    $gate=new RequestDrain($root.'/gate');$gate->close(str_repeat('a',32));
    check(!MainAutomation::outcome($config,$run,$artifact),'Closed gate not success');
    $gate->drain(1);$gate->release();
    check(MainAutomation::outcome($config,$run,$artifact),'Validated real receipt and open gate');
    check(!MainAutomation::outcome($config,$run,['id'=>124]),'Different artifact not success');
    $cfg2=$config+['token_file'=>$root.'/fake-token','repository'=>$repo,'workflow_id'=>7,'project'=>'rumo10',
        'main_automation'=>['owner_id'=>35331184]];
    file_put_contents($cfg2['token_file'],'synthetic');chmod($cfg2['token_file'],0600);
    $source=new class($cfg2,$sha) extends GitHub {
        public array $reported=[];
        private string $sha;
        public function __construct(array $cfg,string $sha){parent::__construct($cfg);$this->sha=$sha;}
        protected function request(string $url,bool $auth,int $limit,?string $out=null):array{
            $payload=str_contains($url,'/git/ref/')?['object'=>['sha'=>$this->sha]]:
                ['workflow_runs'=>[['id'=>12,'head_sha'=>$this->sha,'head_branch'=>'main','event'=>'push',
                  'repository'=>['full_name'=>'rralvarez/rumo10'],'workflow_id'=>7,'status'=>'completed','conclusion'=>'success']]];
            need($out===null && !str_contains($url,'/artifacts'),'Successful receipt must not download or run again');
            return ['status'=>200,'body'=>json_encode($payload,JSON_THROW_ON_ERROR)];
        }
        protected function report(array $run,string $state,string $reason):void{$this->reported[]=[$state,$reason];}
    };
    $unused=new class extends Publisher {
        public function __construct(){}
        public function verifyPublicAvailability(): void {}
    };
    $out=$source->automatic($unused);
    check(($out['already_installed']??false)===true && $source->reported===[['success','Recibo UOL validado; artefato 123']],
        'Rerun reports validated production receipt without apply or download');
    // Exact infrastructure-only PR #9 may follow the already deployed UI-001
    // without pretending that an application artifact was installed.
    $ui=MainAutomation::UI001;
    $infraHead=str_repeat('d',40);$infraMerge=str_repeat('e',40);$infraTree=str_repeat('f',40);
    $pr9=['number'=>9,'state'=>'closed','merged'=>true,'merged_at'=>'2026-11-16T22:00:00Z',
        'merged_by'=>['id'=>35331184],'base'=>['repo'=>['full_name'=>$repo],'ref'=>'main'],
        'merge_commit_sha'=>$infraMerge,'head'=>['sha'=>$infraHead]];
    $merge9=['sha'=>$infraMerge,'parents'=>[['sha'=>$ui['commit']],['sha'=>$infraHead]],
        'commit'=>['tree'=>['sha'=>$infraTree]]];
    $review9=['sha'=>$infraHead,'commit'=>['tree'=>['sha'=>$infraTree]]];
    $comparison9=['status'=>'ahead','merge_base_commit'=>['sha'=>$ui['commit']],
        'files'=>[['filename'=>'publisher/lib/GitHub.php'],
                  ['filename'=>'.github/workflows/manual-backup-approval.yml']]];
    MainAutomation::infrastructureOnlyPr9($cfg2['main_automation'],$pr9,$merge9,$review9,$comparison9);
    check(true,'Pinned infrastructure-only PR #9 identified');
    check(rejects(fn()=>MainAutomation::infrastructureOnlyPr9($cfg2['main_automation'],$pr9,
        $merge9,$review9,array_replace($comparison9,['files'=>[['filename'=>'app/view.php']]])),
        'changes application'),'Infrastructure PR cannot silently change application');
    check(rejects(fn()=>MainAutomation::infrastructureOnlyPr9($cfg2['main_automation'],$pr9,
        $merge9,array_replace($review9,['commit'=>['tree'=>['sha'=>str_repeat('0',40)]]]),
        $comparison9),'identity not proven'),'Infrastructure tree must match reviewed PR head');
    check(rejects(fn()=>MainAutomation::infrastructureOnlyPr9($cfg2['main_automation'],
        array_replace($pr9,['merged_by'=>['id'=>123]]),
        $merge9,$review9,$comparison9),'identity not proven'),'Foreign infrastructure merger denied');
    $uiV=['commit'=>$ui['commit'],'artifact_id'=>$ui['artifact_id'],
        'run'=>['id'=>$ui['run_id']],'package_sha256'=>str_repeat('1',64)];
    record($root.'/installed.json',['commit'=>$ui['commit'],'artifact_id'=>$ui['artifact_id'],
        'run_id'=>$ui['run_id'],'package_sha256'=>$uiV['package_sha256']]);
    record($root.'/journal.json',['state'=>'validated','stage'=>'ui-stage','candidate'=>$uiV]);
    record($root.'/drain-session.json',['state'=>'validated','stage'=>'ui-stage']);
    $infraSource=new class($cfg2,$infraMerge,$pr9,$merge9,$review9,$comparison9) extends GitHub {
        public array $reported=[];
        public function __construct(array $cfg,private string $head,
            private array $pr,private array $merge,private array $review,private array $compare){
            parent::__construct($cfg);
        }
        protected function request(string $url,bool $auth,int $limit,?string $out=null):array{
            $path=parse_url($url,PHP_URL_PATH);
            need($out===null,'Infrastructure-only merge cannot download a release');
            $payload=match(true){
                str_ends_with($path,'/git/ref/heads/main')=>['object'=>['sha'=>$this->head]],
                str_ends_with($path,'/workflows/7/runs')=>['workflow_runs'=>[
                    ['id'=>789,'head_sha'=>$this->head,'head_branch'=>'main','event'=>'push',
                     'repository'=>['full_name'=>'rralvarez/rumo10'],'workflow_id'=>7,
                     'status'=>'completed','conclusion'=>'success']]],
                str_ends_with($path,'/commits/'.$this->head)=>$this->merge,
                str_ends_with($path,'/pulls/9')=>$this->pr,
                str_ends_with($path,'/commits/'.$this->review['sha'])=>$this->review,
                str_contains($path,'/compare/')=>$this->compare,
                default=>throw new RuntimeException('Unexpected infrastructure request: '.$path)
            };
            return ['status'=>200,'body'=>json_encode($payload,JSON_THROW_ON_ERROR)];
        }
        protected function report(array $run,string $state,string $reason):void{$this->reported[]=[$state,$reason];}
    };
    $held=$infraSource->automatic($unused);
    check(($held['state']??null)==='infrastructure-held' &&
        ($held['application_deployed']??null)===false &&
        $infraSource->reported===[['pending','Infrastructure PR #9 retained without application deployment']],
        'Infrastructure-only merge held without apply and without false success receipt');
    unlink($cfg2['token_file']);
}finally{
    foreach(['installed.json','journal.json','drain-session.json','gate/writers.lock','gate/identity.json'] as $f)unlink($root.'/'.$f);
    rmdir($root.'/gate');rmdir($root);
}

// G1-P07: Controlled narrative catalog policy & security matrix
require_once dirname(__DIR__).'/lib/NarrativePackageValidator.php';
use Rumo\Publisher\NarrativePackageValidator;

$narrBase=['files'=>[
    'app/bootstrap.php'=>'b1','app/view.php'=>'v1','database/scenes/p01.json'=>'p1-old',
    'database/scenes/t01.json'=>'t1-old','public/index.php'=>'idx1','public/.htaccess'=>'ht1',
]];
$narrValidScene=[
    'id'=>2010,'stage'=>'pre_jogo','module'=>'P01','family'=>'P01.teste_r7','tags'=>['concentracao'],
    'gating'=>['related'=>true],'weight'=>10,'rarity'=>'common','cooldown'=>2,
    'text'=>'Antes de entrar no vestiário, o auxiliar pede confirmação da sua função tática no jogo.',
    'source_type'=>'ficcao_editorial','schema_version'=>1,'enabled'=>true,
    'options'=>[
        ['code'=>'tatico','action'=>'social','text'=>'Confirmar função tática','effects'=>['visao_jogo'=>1,'foco'=>3],'failure_effects'=>['foco'=>-2],'severe_failure_effects'=>['foco'=>-5],'success_text'=>'Você confirma com segurança.','failure_text'=>'Você hesita na resposta.','semantic_intent'=>'confirmar','match_event'=>false],
        ['code'=>'apoio','action'=>'social','text'=>'Pedir apoio ao colega','effects'=>['entrosamento'=>2],'failure_effects'=>['entrosamento'=>-1],'severe_failure_effects'=>['entrosamento'=>-3],'success_text'=>'O colega reforça o plano.','failure_text'=>'O colega não entende o sinal.','semantic_intent'=>'apoiar','match_event'=>false],
        ['code'=>'liderar','action'=>'social','text'=>'Alinhar o setor inteiro','effects'=>['lideranca'=>2],'failure_effects'=>['confianca'=>-1],'severe_failure_effects'=>['confianca'=>-4],'success_text'=>'O setor responde unido.','failure_text'=>'O grupo diverge na saída.','semantic_intent'=>'liderar','match_event'=>false],
        ['code'=>'recuperar','action'=>'social','text'=>'Manter foco silencioso','effects'=>['foco'=>2],'failure_effects'=>['foco'=>-1],'severe_failure_effects'=>['confianca'=>-2],'success_text'=>'Você mantém a calma.','failure_text'=>'Você se distrai antes do apito.','semantic_intent'=>'focar','match_event'=>false],
    ],
];
$narrValidJson=json_encode([$narrValidScene],JSON_THROW_ON_ERROR);

// Positive 1 & 2: P01 authorized + Class A functional change (including SquadStatus.php)
$narrAssess=UpdatePolicy::assess($narrBase,['files'=>array_replace($narrBase['files'],[
    'database/scenes/p01.json'=>'p1-new','app/SquadStatus.php'=>'sq1','app/view.php'=>'v2',
])],$policy,$jobs);
check($narrAssess['class']==='A' && $narrAssess['narrative_catalogs']===['database/scenes/p01.json'],'Authorized P01 + SquadStatus classified as Class A');
MainAutomation::change($cfg,$v,$narrAssess);
check(true,'Class A functional change with authorized P01 accepted by MainAutomation');

// Positive 3: Valid JSON + U1 related gating validated by NarrativePackageValidator without executing candidate PHP
$narrTmp=sys_get_temp_dir().'/r10-narr-'.bin2hex(random_bytes(8));
mkdir($narrTmp.'/database/scenes',0700,true);
try{
    file_put_contents($narrTmp.'/database/scenes/p01.json',$narrValidJson);
    $t01Scene=$narrValidScene;$t01Scene['id']=3010;$t01Scene['stage']='treino';$t01Scene['module']='T01';$t01Scene['family']='T01.treino';$t01Scene['gating']=[];
    file_put_contents($narrTmp.'/database/scenes/t01.json',json_encode([$t01Scene],JSON_THROW_ON_ERROR));
    $manifestFiles=['database/scenes/p01.json'=>'h1','database/scenes/t01.json'=>'h2'];
    NarrativePackageValidator::validateStagedPayload($narrTmp,['database/scenes/p01.json'],$manifestFiles);
    check(true,'NarrativePackageValidator accepts valid P01 with U1 related gating and distinct IDs');

    // Negative: missing from manifest
    check(rejects(fn()=>NarrativePackageValidator::validateStagedPayload($narrTmp,['database/scenes/p01.json'],['database/scenes/t01.json'=>'h2']),'missing from package manifest'),'Rejects catalog absent from manifest');
    // Negative: duplicate ID across catalogs
    $dupScene=$t01Scene;$dupScene['id']=2010;
    file_put_contents($narrTmp.'/database/scenes/t01.json',json_encode([$dupScene],JSON_THROW_ON_ERROR));
    check(rejects(fn()=>NarrativePackageValidator::validateStagedPayload($narrTmp,['database/scenes/p01.json'],$manifestFiles),'Duplicate narrative scene ID'),'Rejects duplicate ID across catalogs');
    // Negative: invalid JSON
    check(rejects(fn()=>NarrativePackageValidator::validateJsonBytes('database/scenes/p01.json','{broken'), 'Invalid narrative catalog JSON'),'Rejects malformed JSON');
    // Negative: incompatible schema_version
    $badSchema=$narrValidScene;$badSchema['schema_version']=99;
    check(rejects(fn()=>NarrativePackageValidator::validateJsonBytes('database/scenes/p01.json',json_encode([$badSchema])),'proveniência/schema'),'Rejects incompatible schema_version');
    // Negative: invalid gating
    $badGate=$narrValidScene;$badGate['gating']=['unknown_gate'=>true];
    check(rejects(fn()=>NarrativePackageValidator::validateJsonBytes('database/scenes/p01.json',json_encode([$badGate])),'gating desconhecido'),'Rejects invalid gating');
    // Negative: invalid effect
    $badEff=$narrValidScene;$badEff['options'][0]['effects']=['dinheiro'=>10];
    check(rejects(fn()=>NarrativePackageValidator::validateJsonBytes('database/scenes/p01.json',json_encode([$badEff])),'efeito inválido'),'Rejects invalid effect');
    // Negative: non-canonical path / traversal
    check(rejects(fn()=>NarrativePackageValidator::validateJsonBytes('database/scenes/../p01.json',$narrValidJson),'Non-canonical narrative catalog path'),'Rejects traversal path');
    check(rejects(fn()=>NarrativePackageValidator::validateJsonBytes('database/p01.json',$narrValidJson),'Non-canonical narrative catalog path'),'Rejects non-canonical path');
}finally{
    foreach(['database/scenes/p01.json','database/scenes/t01.json'] as $f)if(is_file($narrTmp.'/'.$f))unlink($narrTmp.'/'.$f);
    @rmdir($narrTmp.'/database/scenes');@rmdir($narrTmp.'/database');@rmdir($narrTmp);
}

// Negative: unauthorized catalog (t01.json) classified as Class C and blocked by MainAutomation
$unauthAssess=UpdatePolicy::assess($narrBase,['files'=>array_replace($narrBase['files'],['database/scenes/t01.json'=>'t1-new'])],$policy,$jobs);
check($unauthAssess['class']==='C','Unauthorized narrative catalog classified as Class C');
check(rejects(fn()=>MainAutomation::change($cfg,$v,$unauthAssess),'Class C'),'MainAutomation rejects unauthorized narrative catalog');
// Negative: package attempting to expand its own authorization via publisher/config/update-policy.json is Class C / blocked
$selfExpand=UpdatePolicy::assess($narrBase,['files'=>array_replace($narrBase['files'],['publisher/config/update-policy.json'=>'evil'])],$policy,$jobs);
check($selfExpand['class']==='C','Package modifying update-policy.json classified as Class C');
check(rejects(fn()=>MainAutomation::change($cfg,$v,$selfExpand),'Infrastructure change'),'Package cannot expand its own authorization');
// Negative: missing CI compatibility proof
$noCiJobs=[['name'=>'compatibility','status'=>'completed','conclusion'=>'failure']];
$noCiAssess=UpdatePolicy::assess($narrBase,['files'=>array_replace($narrBase['files'],['database/scenes/p01.json'=>'p1-new'])],$policy,$noCiJobs);
check(rejects(fn()=>MainAutomation::change($cfg,$v,$noCiAssess),'outside the approved main contract'),'Missing CI proof rejected');
// Negative: unauthorized migration and deletion remain Class C
$badMig=UpdatePolicy::assess($narrBase,['files'=>array_replace($narrBase['files'],['database/999-evil.sql'=>'sql'])],$policy,$jobs);
check($badMig['class']==='C','Unauthorized migration remains Class C');
$badDel=UpdatePolicy::assess($narrBase,['files'=>array_diff_key($narrBase['files'],['database/scenes/p01.json'=>true])],$policy,$jobs);
check($badDel['class']==='C','Catalog deletion remains Class C');

// G2-P01: Project isolation (RumoHub never receives narrative catalog authorization)
check(MainAutomation::authorizedNarrativeCatalogs([], 'rumo10')===['database/scenes/p01.json'],'rumo10 authorizes p01.json');
check(MainAutomation::authorizedNarrativeCatalogs([], 'rumohub')===[],'rumohub receives empty narrative catalog allowlist');
check(rejects(fn()=>MainAutomation::authorizedNarrativeCatalogs(['authorized_narrative_catalogs'=>['database/scenes/p01.json']], 'rumohub'),'only authorized for rumo10'),'rumohub rejects explicit narrative catalog config');
$hubAssess=UpdatePolicy::assess($narrBase,['files'=>array_replace($narrBase['files'],['database/scenes/p01.json'=>'p1-new'])],$policy,$jobs,null,null,[],MainAutomation::authorizedNarrativeCatalogs([],'rumohub'));
check($hubAssess['class']==='C','RumoHub narrative catalog change classified as Class C');

// G2-P01: Alternative route (without main_automation) MUST validate narrative catalogs and reject routes lacking update_policy
$g2Tmp=sys_get_temp_dir().'/r10-g2-'.bin2hex(random_bytes(8));
mkdir($g2Tmp.'/current/database/scenes',0700,true);
mkdir($g2Tmp.'/public',0700,true);
mkdir($g2Tmp.'/private',0700,true);
mkdir($g2Tmp.'/control',0700,true);
try{
    $baseFiles=['app/bootstrap.php'=>'<?php // b','app/PlayerDevelopment.php'=>'<?php // development-v3-isolated','public/index.php'=>'<?php echo 1;','public/.htaccess'=>"Options -Indexes\n",'database/scenes/p01.json'=>$narrValidJson];
    $oldMan=[];
    foreach($baseFiles as $rel=>$bytes){
        $dest=$g2Tmp.'/current/'.$rel;
        if(!is_dir(dirname($dest)))mkdir(dirname($dest),0700,true);
        file_put_contents($dest,$bytes);
        $oldMan[$rel]=hash('sha256',$bytes);
    }
    file_put_contents($g2Tmp.'/public/index.php',$baseFiles['public/index.php']);
    file_put_contents($g2Tmp.'/public/.htaccess',$baseFiles['public/.htaccess']);
    file_put_contents($g2Tmp.'/current/release.json',json_encode(['project'=>'rumo10','files'=>$oldMan],JSON_UNESCAPED_SLASHES));

    $mkTar=static function(string $tarPath,array $files)use($g2Tmp):string{
        $man=['project'=>'rumo10','files'=>[]];
        $stageSrc=$g2Tmp.'/src-'.bin2hex(random_bytes(4));
        mkdir($stageSrc,0700,true);
        $phar=new PharData($tarPath.'.tar');
        foreach($files as $rel=>$bytes){
            $p=$stageSrc.'/'.$rel;
            if(!is_dir(dirname($p)))mkdir(dirname($p),0700,true);
            file_put_contents($p,$bytes);
            $man['files'][$rel]=hash('sha256',$bytes);
            $phar->addFile($p,$rel);
        }
        $rj=$stageSrc.'/release.json';
        file_put_contents($rj,json_encode($man,JSON_UNESCAPED_SLASHES));
        $phar->addFile($rj,'release.json');
        $phar->compress(Phar::GZ);
        rename($tarPath.'.tar.gz',$tarPath);
        unlink($tarPath.'.tar');
        return hash_file('sha256',$tarPath);
    };

    $g2ValidScene=$narrValidScene;$g2ValidScene['text']='Antes de iniciar o aquecimento, o auxiliar confirma sua função tática.';
    $g2ValidJson=json_encode([$g2ValidScene],JSON_THROW_ON_ERROR);
    $okTar=$g2Tmp.'/ok.tar.gz';
    $okSha=$mkTar($okTar,array_replace($baseFiles,['database/scenes/p01.json'=>$g2ValidJson]));
    $badTar=$g2Tmp.'/bad.tar.gz';
    $badSha=$mkTar($badTar,array_replace($baseFiles,['database/scenes/p01.json'=>'{bad-json']));

    $g2CfgBase=[
        'project'=>'rumo10','repository'=>$repo,'branch'=>'main','workflow_id'=>7,'required_jobs'=>['compatibility'],'php'=>PHP_BINARY,'php_args'=>[],
        'private'=>$g2Tmp.'/private','control'=>$g2Tmp.'/control',
        'current'=>$g2Tmp.'/current','public'=>$g2Tmp.'/public',
        'account_mutex'=>$g2Tmp.'/mutex',
        'data_contracts'=>['rumo10-development-v3'],'baseline_data_contracts'=>['rumo10-development-v3'],
        'pinned_controls'=>[$g2Tmp.'/public/index.php'=>hash('sha256',$baseFiles['public/index.php']),$g2Tmp.'/public/.htaccess'=>hash('sha256',$baseFiles['public/.htaccess'])],
        'public_inventory'=>[],'apply_enabled'=>true,'homologation'=>['backup'=>true,'maintenance'=>true,'recovery'=>true,'legacy_publishers_fenced'=>true],
    ];
    $g2Policy=['schema'=>'rumo-update-policy-v1','protected_contract_paths'=>[],'approved_incremental_migrations'=>[],'authorized_releases'=>[$sha=>['authorized_build_commits'=>[$sha],'mandatory_files'=>['app/bootstrap.php'=>hash('sha256',$baseFiles['app/bootstrap.php'])],'requires_migration'=>[]]]];

    // Route without update_policy MUST reject (both at verify and at prepareApply)
    $noPolicyPub=new class($g2CfgBase) extends Publisher { public function inspectPrep(string $s):array{return $this->prepareApply($s);} };
    $okEnv=['schema'=>'rumo-pull-v1','project'=>'rumo10','repository'=>$repo,'commit'=>$sha,'functional_commit'=>$sha,'workflow_id'=>7,'run_id'=>201,'run_number'=>1,'run_attempt'=>1,'package_sha256'=>$okSha,'data_contracts'=>['rumo10-development-v3']];
    $okRun=['id'=>201,'head_sha'=>$sha,'head_branch'=>'main','event'=>'push','workflow_id'=>7,'run_number'=>1,'run_attempt'=>1,'repository'=>['full_name'=>$repo],'status'=>'completed','conclusion'=>'success'];
    $okArt=['id'=>301,'name'=>'release-rumo10-'.$sha,'expired'=>false,'digest'=>'sha256:'.$okSha,'workflow_run'=>['id'=>201,'head_sha'=>$sha]];
    $okJobs=[['name'=>'compatibility','status'=>'completed','conclusion'=>'success','head_sha'=>$sha,'run_id'=>201,'_requested_attempt'=>1,'steps'=>[['conclusion'=>'success']]]];
    check(rejects(fn()=>$noPolicyPub->stage($okTar,$okRun,$okArt,$okJobs,$okEnv),'Functional commit not recognized'),'Route without update_policy rejects narrative package');
    unset($noPolicyPub);

    // Route with update_policy (and WITHOUT main_automation) accepts valid P01 and rejects invalid P01
    $withPolCfg=$g2CfgBase+['update_policy'=>$g2Policy];
    $polPub=new class($withPolCfg) extends Publisher { public function inspectPrep(string $s):array{return $this->prepareApply($s);} };
    $stOk=$polPub->stage($okTar,$okRun,$okArt,$okJobs,$okEnv);
    $prepOk=$polPub->inspectPrep($stOk['stage']);
    check(($prepOk['assessment']['class']??null)==='A' && ($prepOk['assessment']['narrative_catalogs']??null)===['database/scenes/p01.json'],'Manual route with update_policy accepts valid P01 after validation');

    $badEnv=array_replace($okEnv,['package_sha256'=>$badSha]);
    $badArt=array_replace($okArt,['id'=>302,'digest'=>'sha256:'.$badSha]);
    $stBad=$polPub->stage($badTar,$okRun,$badArt,$okJobs,$badEnv);
    check(rejects(fn()=>$polPub->inspectPrep($stBad['stage']),'Invalid narrative catalog JSON'),'Manual route without main_automation rejects invalid P01');

    // G3-P01: Classification matrix (Cases 01..08) & effective semantic validation in exact protected transition
    $protPolicy=$g2Policy;
    $protPolicy['protected_contract_paths']=['database/scenes/p01.json','app/Repository.php'];
    $protPolicy['authorized_transitions']=[$parent.':'.$sha=>[
        'label'=>'Protected P01 transition','from_release'=>$parent,'to_release'=>$sha,
        'requires_full_drain'=>true,'allowed_protected_paths'=>['database/scenes/p01.json','app/Repository.php'],
        'allowed_deletions'=>['database/scenes/p01.json'],
    ]];
    // Case 02: P01 protected & authorized by exact transition -> Class B + narrative_catalogs includes P01 + full drain
    $c02=UpdatePolicy::assess($narrBase,['files'=>array_replace($narrBase['files'],['database/scenes/p01.json'=>'p1-new'])],$protPolicy,$jobs,$parent,$sha);
    check($c02['class']==='B' && $c02['narrative_catalogs']===['database/scenes/p01.json'] && $c02['requires_full_drain']===true && $c02['transition_from']===$parent && $c02['transition_to']===$sha,'G3 Case 02: protected P01 in exact transition is Class B with narrative_catalogs');
    // Case 03: P01 protected without exact transition -> Class C
    $c03=UpdatePolicy::assess($narrBase,['files'=>array_replace($narrBase['files'],['database/scenes/p01.json'=>'p1-new'])],$protPolicy,$jobs);
    check($c03['class']==='C','G3 Case 03: protected P01 without exact transition is Class C');
    // Case 04: Unauthorized catalog (t01.json) even in protected_contract_paths + allowed_protected_paths -> Class C
    $t01Prot=$protPolicy;$t01Prot['protected_contract_paths'][]='database/scenes/t01.json';
    $t01Prot['authorized_transitions'][$parent.':'.$sha]['allowed_protected_paths'][]='database/scenes/t01.json';
    $c04=UpdatePolicy::assess($narrBase,['files'=>array_replace($narrBase['files'],['database/scenes/t01.json'=>'t1-new'])],$t01Prot,$jobs,$parent,$sha);
    check($c04['class']==='C','G3 Case 04: unauthorized catalog t01.json rejected even via allowed_protected_paths');
    // Case 05: RumoHub with exact transition -> empty allowlist, Class C
    $c05=UpdatePolicy::assess($narrBase,['files'=>array_replace($narrBase['files'],['database/scenes/p01.json'=>'p1-new'])],$protPolicy,$jobs,$parent,$sha,[],MainAutomation::authorizedNarrativeCatalogs([],'rumohub'));
    check($c05['class']==='C','G3 Case 05: RumoHub inherits zero narrative authorization even in exact transition');
    // Case 06: Combined change (P01 + protected app/Repository.php) -> Class B + narrative_catalogs
    $c06=UpdatePolicy::assess(array_replace($narrBase['files'],['app/Repository.php'=>'r1'])===[]?[]:['files'=>array_replace($narrBase['files'],['app/Repository.php'=>'r1'])],['files'=>array_replace($narrBase['files'],['database/scenes/p01.json'=>'p1-new','app/Repository.php'=>'r2'])],$protPolicy,$jobs,$parent,$sha);
    check($c06['class']==='B' && $c06['narrative_catalogs']===['database/scenes/p01.json'] && $c06['requires_full_drain']===true,'G3 Case 06: combined protected change preserves Class B and narrative_catalogs');
    // Case 07: Unchanged P01 -> no artificial catalog or change
    $c07=UpdatePolicy::assess($narrBase,$narrBase,$protPolicy,$jobs,$parent,$sha);
    check($c07['changed']===[] && $c07['narrative_catalogs']===[],'G3 Case 07: unchanged catalog produces empty changed and narrative_catalogs');
    // Case 08: Deletion (even if listed in allowed_deletions) and non-canonical path -> Class C
    $c08Del=UpdatePolicy::assess($narrBase,['files'=>array_diff_key($narrBase['files'],['database/scenes/p01.json'=>true])],$protPolicy,$jobs,$parent,$sha);
    $c08NonCanon=UpdatePolicy::assess($narrBase,['files'=>array_replace($narrBase['files'],['database/scenes/P01.json'=>'p1-new'])],$protPolicy,$jobs,$parent,$sha);
    check($c08Del['class']==='C' && $c08NonCanon['class']==='C' && rejects(fn()=>UpdatePolicy::assess($narrBase,['files'=>array_replace($narrBase['files'],['database/scenes/../p01.json'=>'p1-new'])],$protPolicy,$jobs,$parent,$sha),'Unsafe archive path'),'G3 Case 08: catalog deletion, non-canonical and traversal paths rejected');

    // G3 Section 9: Effective semantic validation (valid vs semantically invalid P01 with coherent hashes) in exact protected Class B transition (prepare + recovery forward)
    unset($polPub);
    $invDigestFn=static function(array $files):string{$f=array_filter($files,fn($p)=>!Rumo\Publisher\protectedPath($p),ARRAY_FILTER_USE_KEY);ksort($f,SORT_STRING);return hash('sha256',json_encode($f,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));};
    file_put_contents($g2Tmp.'/current/build-manifest.json',json_encode(['commit'=>$parent,'checksums'=>$oldMan],JSON_UNESCAPED_SLASHES));
    file_put_contents($g2Tmp.'/private/installed.json',json_encode(['commit'=>$parent,'functional_commit'=>$parent,'run_number'=>1,'artifact_id'=>42,'package_sha256'=>str_repeat('a',64),'manifest_sha256'=>hash_file('sha256',$g2Tmp.'/current/release.json'),'build_manifest_sha256'=>hash_file('sha256',$g2Tmp.'/current/build-manifest.json'),'data_contracts'=>['rumo10-development-v3']]));
    $semBadScene=$g2ValidScene;$semBadScene['gating']=['unknown_gate'=>true];
    $semBadFiles=array_replace($baseFiles,['database/scenes/p01.json'=>json_encode([$semBadScene],JSON_THROW_ON_ERROR)]);
    $semBadTar=$g2Tmp.'/sem_bad.tar.gz';
    $semBadSha=$mkTar($semBadTar,$semBadFiles);
    $okFilesMap=array_replace($baseFiles,['database/scenes/p01.json'=>$g2ValidJson]);
    $okFilesHashes=array_map(fn($b)=>hash('sha256',$b),$okFilesMap);
    $semBadHashes=array_map(fn($b)=>hash('sha256',$b),$semBadFiles);

    $protCfg=$g2CfgBase+['backup_roots'=>['installed'=>$g2Tmp.'/private/installed.json'],'update_policy'=>[
        'schema'=>'rumo-update-policy-v1',
        'protected_contract_paths'=>['database/scenes/p01.json'],
        'approved_incremental_migrations'=>[],
        'authorized_releases'=>[
            $parent=>['authorized_build_commits'=>[$parent],'mandatory_files'=>['app/bootstrap.php'=>$oldMan['app/bootstrap.php']],'requires_migration'=>[],'runtime_inventory_sha256'=>$invDigestFn($oldMan)],
            $sha=>['authorized_build_commits'=>[$sha],'mandatory_files'=>['app/bootstrap.php'=>$okFilesHashes['app/bootstrap.php']],'requires_migration'=>[],'runtime_inventory_sha256'=>$invDigestFn($okFilesHashes)],
            $head=>['authorized_build_commits'=>[$head],'mandatory_files'=>['app/bootstrap.php'=>$semBadHashes['app/bootstrap.php']],'requires_migration'=>[],'runtime_inventory_sha256'=>$invDigestFn($semBadHashes)],
        ],
        'authorized_transitions'=>[
            $parent.':'.$sha=>['label'=>'Valid protected P01','from_release'=>$parent,'to_release'=>$sha,'requires_full_drain'=>true,'allowed_protected_paths'=>['database/scenes/p01.json'],'allowed_deletions'=>[]],
            $parent.':'.$head=>['label'=>'Semantically invalid protected P01','from_release'=>$parent,'to_release'=>$head,'requires_full_drain'=>true,'allowed_protected_paths'=>['database/scenes/p01.json'],'allowed_deletions'=>[]],
        ],
    ]];
    $protPub=new class($protCfg) extends Publisher {
        protected function assertWriterDrain():void{}
        protected function assertBackupPrerequisites(bool $skipAutomaticDbBackup=false):void{}
        protected function hook(string $name,array $request):array{
            return match($name){
                'preflight'=>['ok'=>true,'legacy_publishers_fenced'=>true,'source_unchanged'=>true],
                'fence'=>['ok'=>true,'legacy_publishers_fenced'=>true],
                'maintenance'=>['ok'=>true,'http_status'=>503,'writes_blocked'=>true,'inflight_writers'=>0,'new_requests_blocked'=>true,'publisher_exclusive'=>true],
                'backup'=>(static function()use($request):array{
                    $df=($request['backup']??sys_get_temp_dir()).'/db.sql';
                    file_put_contents($df,'-- synthetic');
                    return ['ok'=>true,'preflight'=>true,'full_data_tested'=>true,'consistent'=>true,'restore_tested'=>true,'attempt'=>$request['attempt']??'','files'=>[$df=>hash('sha256','-- synthetic')]];
                })(),
                'smoke'=>['ok'=>true],
                default=>['ok'=>true],
            };
        }
        public function inspectPrep(string $s):array{return $this->prepareApply($s);}
    };
    $stProtOk=$protPub->stage($okTar,array_replace($okRun,['run_number'=>2]),array_replace($okArt,['id'=>304]),$okJobs,array_replace($okEnv,['run_number'=>2]));
    $prepProtOk=$protPub->inspectPrep($stProtOk['stage']);
    check($prepProtOk['assessment']['class']==='B' && $prepProtOk['assessment']['narrative_catalogs']===['database/scenes/p01.json'],'G3 Semantic 1: valid P01 in protected Class B transition passes prepareApply');

    $semEnv=array_replace($okEnv,['commit'=>$head,'functional_commit'=>$head,'run_id'=>202,'run_number'=>3,'package_sha256'=>$semBadSha]);
    $semRun=array_replace($okRun,['id'=>202,'run_number'=>3,'head_sha'=>$head]);
    $semArt=array_replace($okArt,['id'=>305,'name'=>'release-rumo10-'.$head,'digest'=>'sha256:'.$semBadSha,'workflow_run'=>['id'=>202,'head_sha'=>$head]]);
    $semJobs=[['name'=>'compatibility','status'=>'completed','conclusion'=>'success','head_sha'=>$head,'run_id'=>202,'_requested_attempt'=>1,'steps'=>[['conclusion'=>'success']]]];
    $stProtBad=$protPub->stage($semBadTar,$semRun,$semArt,$semJobs,$semEnv);
    check(rejects(fn()=>$protPub->inspectPrep($stProtBad['stage']),'gating desconhecido unknown_gate'),'G3 Semantic 2: semantically invalid P01 in protected Class B transition rejected by prepareApply');

    // G3 Semantic 3 & 4: recovery forward on valid vs semantically invalid P01 in protected Class B transition
    $protApply=$protPub->apply($stProtOk['stage']);
    check($protApply['state']==='validated','G3 Semantic 3a: valid protected Class B transition applied');
    $jRec=json_decode(file_get_contents($g2Tmp.'/private/journal.json'),true);
    $jRec['state']='promoting-manifest';
    $jRec['backup_receipt']=['mode'=>'local-files-only','policy'=>'operator-managed-before-merge','database_exported'=>false,'files'=>[$g2Tmp.'/private/installed.json'=>hash_file('sha256',$g2Tmp.'/private/installed.json')]];
    file_put_contents($g2Tmp.'/private/journal.json',json_encode($jRec));
    file_put_contents($g2Tmp.'/control/deployment.lock',$jRec['lock_bytes']);
    $recOk=$protPub->recover();
    check($recOk['state']==='validated','G3 Semantic 3b: valid protected Class B transition succeeds in recovery forward');

    // Semantic invalid in recovery forward (coherent package/hashes in stage, journal & lock preserved on failure)
    $jBadRec=$jRec;
    $jBadRec['stage']=$stProtBad['stage'];
    $jBadRec['candidate']=$stProtBad;
    $jBadRec['state']='promoting-manifest';
    file_put_contents($g2Tmp.'/private/journal.json',json_encode($jBadRec));
    file_put_contents($g2Tmp.'/control/deployment.lock',$jBadRec['lock_bytes']);
    check(rejects(fn()=>$protPub->recover(),'gating desconhecido unknown_gate'),'G3 Semantic 4: semantically invalid P01 rejected in recovery forward');
    check(is_file($g2Tmp.'/control/deployment.lock') && json_decode(file_get_contents($g2Tmp.'/private/journal.json'),true)['state']==='promoting-manifest','G3 Semantic 4b: lock and journal preserved on recovery validation failure');
}finally{
    $rm=static function(string $dir)use(&$rm):void{if(!is_dir($dir))return;foreach(scandir($dir)?:[] as $e){if($e==='.'||$e==='..')continue;$p=$dir.'/'.$e;is_dir($p)?$rm($p):@unlink($p);}@rmdir($dir);};
    $rm($g2Tmp);
}

echo "$passed checks passed\n";

