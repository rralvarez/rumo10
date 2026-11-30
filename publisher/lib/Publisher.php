<?php
declare(strict_types=1);
namespace Rumo\Publisher;
require_once __DIR__.'/Core.php';
require_once __DIR__.'/PrivateBackup.php';require_once __DIR__.'/UpdatePolicy.php';
require_once __DIR__.'/MainAutomation.php';
require_once __DIR__.'/NarrativePackageValidator.php';

/**
 * Hooks are operator-owned, hash-pinned local CLI programs, NEVER package code.
 * All receipts are rechecked by this installer. No SQL import/restore exists here.
 */
class Publisher {
    private array $c;
    private string $private;
    private mixed $mutex=null;
    public function __construct(array $config) {
        $this->c=$config; $this->private=$config['private'];
        need(in_array($config['project'],['rumo10','rumohub'],true),'Unknown project');
        foreach (['private','current','public','control'] as $key) {
            need(isset($config[$key]) && !is_link($config[$key]),'Physical paths required');
        }
        privateDir($this->private);
        foreach (['current','public','control'] as $key) {
            need(is_dir($config[$key]),'Missing operational root');
            $a=str_replace(chr(92),'/',realpath($this->private)).'/';
            $b=str_replace(chr(92),'/',realpath($config[$key])).'/';
            need(!str_starts_with($a,$b) && !str_starts_with($b,$a),'Private/operational roots overlap');
        }
        need(realpath($config['current'])!==realpath($config['public']),'Separate physical public root required');
    }
    public function __destruct() { if (is_resource($this->mutex)) { flock($this->mutex,LOCK_UN); fclose($this->mutex); } }
    /** Adopts an already-locked account_mutex handle from controlled-pull.php for uninterrupted mutual exclusion. */
    public function adoptLock(mixed $handle): void {
        need(is_resource($handle), 'Valid locked account_mutex resource required');
        if ($this->mutex === null) {
            $this->mutex = $handle;
        }
    }
    public function acquire(): void { $this->lock(); }
    private function lock(): void {
        if (is_resource($this->mutex)) return;
        need(!is_link($this->c['account_mutex']),'Account mutex cannot be a symlink');
        if(is_file($this->c['account_mutex']))need(lstat($this->c['account_mutex'])['nlink']===1,'Hardlinked mutex refused');
        $this->mutex=fopen($this->c['account_mutex'],'c+b');
        need($this->mutex!==false && flock($this->mutex,LOCK_EX|LOCK_NB),'Concurrent publisher refused');
    }
    protected function promote(string $a,string $b): bool { return rename($a,$b); }
    protected function remove(string $path): bool { return unlink($path); }
    protected function transfer($input,$output): int|false { return stream_copy_to_stream($input,$output); }
    private function journal(): string { return $this->private.'/journal.json'; }
    private function marker(): string { return $this->c['control'].'/deployment.lock'; }
    protected function assertWriterDrain(): void {
        need(false,'Exclusive request drain required for this transition');
    }
    protected function assertBackupPrerequisites(bool $skipAutomaticDbBackup = false): void {
        if($skipAutomaticDbBackup)return;
        $h=$this->c['hooks']['backup']??null;
        need(is_array($h) && digest($h['script'])===$h['sha256'],'Missing/changed trusted hook: backup');

        $args=$h['args']??[];
        $profile=null;
        for($i=0;$i<count($args);$i++){
            if($args[$i]==='--profile'&&isset($args[$i+1])){
                $profile=$args[$i+1];
                break;
            }
        }
        if($profile!==null){
            need(is_file($profile)&&!is_link($profile),'Private backup provider profile required');
            if(PHP_OS_FAMILY!=='Windows')need((fileperms($profile)&0077)===0,'Backup profile must be 0600');
            $pData=json(file_get_contents($profile));
            if(isset($pData['source_password_file'])){
                need(is_file($pData['source_password_file'])&&!is_link($pData['source_password_file']),'Source password file required');
                if(PHP_OS_FAMILY!=='Windows')need((fileperms($pData['source_password_file'])&0077)===0,'Password file must be 0600');
            }
            if(isset($pData['source_mysql_defaults'])){
                need(is_file($pData['source_mysql_defaults'])&&!is_link($pData['source_mysql_defaults']),'Source mysql defaults file required');
                if(PHP_OS_FAMILY!=='Windows')need((fileperms($pData['source_mysql_defaults'])&0077)===0,'Defaults file must be 0600');
            }
            $dumpBin=$pData['dump_bin']??null;
            if($dumpBin!==null){
                need(is_file($dumpBin)&&(PHP_OS_FAMILY==='Windows'||is_executable($dumpBin)),'Configured mysqldump binary unavailable or non-executable');
            }
        }
        // True preflight proof: read-only effective execution using exact executable, credentials and options
        $preflight = $this->hook('backup', ['action' => 'preflight', 'project' => $this->c['project']]);
        need(($preflight['ok']??false)===true && ($preflight['preflight']??false)===true &&
            (!isset($this->c['main_automation']) || ($preflight['full_data_tested']??false)===true),
            'Backup preflight proof failed');
    }
    private function own(array $j): void {
        if($j['requires_full_drain']??false)$this->assertWriterDrain();
        need(is_file($this->marker()) && file_get_contents($this->marker())===$j['lock_bytes'],'Deployment lock lost/replaced');
    }
    private function save(array $j): void { record($this->journal(),$j); }
    protected function checkpoint(string $point): void { /* Overridden only in local tests. */ }
    protected function hook(string $name,array $request): array {
        $h=$this->c['hooks'][$name]??null;
        need(is_array($h) && digest($h['script'])===$h['sha256'],'Missing/changed trusted hook: '.$name);
        $cmd=array_merge([$this->c['php']],$this->c['php_args']??[],[$h['script'],$name],$h['args']??[]);
        $nonce=bin2hex(random_bytes(10));
        $input=$this->private.'/hook-'.$nonce.'.request.json'; $output=$this->private.'/hook-'.$nonce.'.receipt.json';
        record($input,$request); $outFile=fopen($output,'xb');need($outFile!==false,'Cannot create hook receipt');chmod($output,0600);fclose($outFile);
        $errPath=$this->private.'/hook-'.$nonce.'.err.log';
        // File descriptors, not pipes: Windows PHP cannot make anonymous pipes reliably nonblocking.
        $p=proc_open($cmd,[0=>['file',$input,'rb'],1=>['file',$output,'wb'],2=>['file',$errPath,'wb']],$pipes);
        need(is_resource($p),'Hook launch failed');
        $deadline=microtime(true)+($h['timeout_seconds']??120); $code=null;
        while(true) {
            clearstatcache(true,$output);
            if(filesize($output)>1024*1024) {proc_terminate($p);proc_close($p);if(is_file($errPath))@unlink($errPath);throw new \RuntimeException('Hook output bound exceeded');}
            $status=proc_get_status($p);
            if(!$status['running']) { $code=$status['exitcode']; break; }
            if(microtime(true)>$deadline) { proc_terminate($p); proc_close($p); if(is_file($errPath))@unlink($errPath); throw new \RuntimeException('Hook timeout: '.$name); }
            usleep(10000);
        }
        $closed=proc_close($p); $exit=$code>=0?$code:$closed;
        $out=file_get_contents($output);
        $errContent=is_file($errPath)?trim(file_get_contents($errPath)):'';
        if(is_file($errPath))@unlink($errPath);
        if($name==='fence' && $exit===75 &&
            preg_match('/^FENCE_DEFERRED (api_unavailable|workflow_busy|inventory_changed)\b/',$errContent,$fence)===1){
            fwrite(STDERR,$errContent.PHP_EOL);
            throw new PublicationFenceDeferred($fence[1]);
        }
        need($exit===0,'Hook failed: '.$name.($errContent!==''?' ('.$errContent.')':'')); $r=json($out);
        need(($r['ok']??false)===true,'Hook rejected: '.$name);
        return $r;
    }
    public function verify(string $package,array $run,array $artifact,array $jobs,array $envelope): array {
        Evidence::validate($this->c,$run,$artifact,$jobs,$envelope);
        need(digest($package)===$envelope['package_sha256'],'Package digest mismatch');
        $installed=is_file($this->private.'/installed.json')?json(file_get_contents($this->private.'/installed.json')):null;
        $channel=$this->c['release_channel']??null;
        $f01='907427dabc363d055ff32ad53853d322639992fb';
        $v8='f23c2c3be2fbc322daf817fa14346ab02073a97b';
        $recovery=$channel==='recovery-v8';
        if(($installed['release_channel']??null)==='recovery-v8'){
            need($channel!==null,'Legacy publication paused after V8 recovery');
        }
        if($recovery){
            need(($installed['functional_commit']??null)===$f01 ||
                (($installed['release_channel']??null)==='recovery-v8' && ($installed['artifact_id']??null)===$artifact['id'] &&
                 ($installed['package_sha256']??null)===$envelope['package_sha256']),
                'V8 recovery requires the installed homologated F01');
        }
        if($channel==='main'){
            need($installed!==null,'Main release requires a verified installation checkpoint');
            if(($installed['release_channel']??null)==='recovery-v8'){
                need(($this->c['resume_after_recovery_artifact_id']??null)===$installed['artifact_id'],
                    'Main publication paused after V8 recovery');
                need(is_int($installed['last_main_run_number']??null) &&
                    $run['run_number']>$installed['last_main_run_number'] &&
                    $run['head_sha']!==($installed['last_main_commit']??null),'Main replay refused after V8 recovery');
            }
        }
        if ($installed!==null && !$recovery && ($installed['release_channel']??null)!=='recovery-v8') {
            need($run['run_number'] >= $installed['run_number'],'Downgrade/late run refused');
            if ($run['run_number']===$installed['run_number']) need($installed['artifact_id']===$artifact['id'] &&
                $installed['package_sha256']===$envelope['package_sha256'],'Replaced same-order candidate refused');
        }
        foreach (array_unique(array_merge($this->c['data_contracts'],$installed['data_contracts']??[])) as $contract) {
            need(in_array($contract,$envelope['data_contracts']??[],true),'Missing data/writer compatibility: '.$contract);
        }
        $inventory=Package::inspect($package,$this->c['project']);
        if ($this->c['project']==='rumo10') {
            need(isset($inventory['files']['app/PlayerDevelopment.php']),'v3 writer missing');
            // PolÃ­tica de releases autorizadas: catÃ¡logo obrigatÃ³rio, vÃ¡lido e fail-closed
            $authorizedReleases = $this->c['authorized_releases']
                ?? $this->c['update_policy']['authorized_releases']
                ?? null;
            if ($channel===null && $authorizedReleases === null && is_file(dirname(__DIR__).'/config/update-policy.json')) {
                $policyFile = json(file_get_contents(dirname(__DIR__).'/config/update-policy.json'));
                $authorizedReleases = $policyFile['authorized_releases'] ?? null;
            }

            need(is_array($authorizedReleases) && !empty($authorizedReleases),
                'Authorized releases policy catalog missing, invalid or empty');

            $declaredFunctional = $envelope['functional_commit'] ?? null;
            need(is_string($declaredFunctional) && preg_match('/^[a-f0-9]{40}$/D', $declaredFunctional) === 1,
                'Functional provenance missing or malformed');
            if($channel==='main')need($declaredFunctional!==$v8,'Recovery runtime not eligible for main publication');
            $initialMain=$channel==='main' && ($installed['release_channel']??null)!=='main';
            if($initialMain){
                need($declaredFunctional===$f01 && ($installed['functional_commit']??$installed['commit'])===$v8,
                    'First main installation requires the pinned V8 to F01 transition');
                need(($this->c['bootstrap_run_id']??null)===$run['id'] &&
                    ($this->c['bootstrap_artifact_id']??null)===$artifact['id'] &&
                    ($this->c['bootstrap_package_sha256']??null)===$envelope['package_sha256'],
                    'First main artifact not explicitly authorized');
            }
            $delegated=$channel==='main' && !$initialMain && ($this->c['delegate_main']??false)===true;
            $automated=isset($this->c['main_automation']);
            if(($delegated || ($automated && !$initialMain && !isset($authorizedReleases[$declaredFunctional]))) && $declaredFunctional!==$f01){
                need($declaredFunctional===$run['head_sha'] && $declaredFunctional!==$v8,
                    'Release identity must match approved main run');
                $mandatory = [];
                if (isset($inventory['files']['database/009-f01-canonical-telemetry.sql'])) {
                    $mandatory['database/009-f01-canonical-telemetry.sql'] = $inventory['files']['database/009-f01-canonical-telemetry.sql'];
                }
                $authorizedReleases[$declaredFunctional]=[
                    'authorized_build_commits'=>[$run['head_sha']],
                    'mandatory_files'=>$mandatory,
                    'requires_migration'=>[]
                ];
            }
            need(isset($authorizedReleases[$declaredFunctional]) && is_array($authorizedReleases[$declaredFunctional]),
                'Functional commit not recognized in authorized releases policy: '.$declaredFunctional);

            $targetRelease = $authorizedReleases[$declaredFunctional];

            // Vinculação criptográfica obrigatória e fail-closed do build autorizado
            need(array_key_exists('authorized_build_commits', $targetRelease),
                "Release policy for {$declaredFunctional} missing required field `authorized_build_commits`");
            $authorizedBuildCommits = $targetRelease['authorized_build_commits'];
            need(is_array($authorizedBuildCommits) && !empty($authorizedBuildCommits),
                "Release policy for {$declaredFunctional} `authorized_build_commits` must be a non-empty array");
            foreach ($authorizedBuildCommits as $bc) {
                need(is_string($bc) && preg_match('/^[a-f0-9]{40}$/D', $bc) === 1,
                    "Invalid build commit SHA format in release policy ({$declaredFunctional}): " . var_export($bc, true));
            }
            if($delegated && $declaredFunctional===$f01)$authorizedBuildCommits[]=$run['head_sha'];
            need(in_array($run['head_sha'], $authorizedBuildCommits, true),
                "Publication build commit not authorized for release {$declaredFunctional}: {$run['head_sha']}");

            $mandatory = $targetRelease['mandatory_files'] ?? [];
            if (!$automated) {
                need(is_array($mandatory) && !empty($mandatory),
                    'Mandatory files specification missing in release policy ('.$declaredFunctional.')');
            }
            foreach ($mandatory as $path => $expectedHash) {
                need(isset($inventory['files'][$path]) && $inventory['files'][$path] === $expectedHash,
                    'Package content diverged from authorized release baseline ('.$declaredFunctional.'): '.$path);
            }
            if($channel!==null && in_array($declaredFunctional,[$f01,$v8],true)){
                $pin=$this->c['update_policy']['authorized_releases'][$declaredFunctional]['runtime_inventory_sha256']??null;
                need(is_string($pin) && hash_equals($pin,self::inventoryDigest($inventory['files'])),
                    'Channel runtime inventory does not match homologated release');
            }
            
            // Exigência fail-closed estrita de requires_migration
            need(array_key_exists('requires_migration', $targetRelease),
                "Release policy for {$declaredFunctional} missing required field `requires_migration`");
            $rawRequires = $targetRelease['requires_migration'];
            need(is_array($rawRequires), "Release {$declaredFunctional} `requires_migration` must be an array");

            $validKnownVersions = ['001','002','003','004','005','006','006-seed','007','008','009'];
            $trustedRequiredMigrations = [];
            foreach ($rawRequires as $ver) {
                need(is_string($ver) && preg_match('/^[a-zA-Z0-9_-]+$/D', $ver) === 1,
                    "Invalid migration version format in release {$declaredFunctional}");
                need(in_array($ver, $validKnownVersions, true),
                    "Unknown migration version `{$ver}` in authorized release {$declaredFunctional}");
                $trustedRequiredMigrations[] = $ver;
            }
            $trustedRequiredMigrations = array_values(array_unique($trustedRequiredMigrations));

            // Invariante de segurança mandatória da F01: migration 009 obrigatória
            if ($declaredFunctional === $f01) {
                need(in_array('009', $trustedRequiredMigrations, true),
                    "Release F01 ({$declaredFunctional}) strictly requires migration `009`");
            }

            // Se o envelope declarar required_migrations, garantir que seja array de strings e nÃ£o reduza requisitos
            if (isset($envelope['required_migrations'])) {
                need(is_array($envelope['required_migrations']), "Candidate `required_migrations` must be an array");
                foreach ($envelope['required_migrations'] as $candVer) {
                    need(is_string($candVer), "Candidate `required_migrations` contains non-string version");
                }
                foreach ($trustedRequiredMigrations as $trVer) {
                    need(in_array($trVer, $envelope['required_migrations'], true),
                        "Candidate illegally reduced mandatory migration requirement: {$trVer}");
                }
            }
            $envelope['required_migrations'] = $trustedRequiredMigrations;
        }
        // Persist only validation fields, never actor/author/commit-message or arbitrary API metadata.
        $run=array_intersect_key($run,array_flip(['id','workflow_id','head_branch','event','status','conclusion','head_sha','run_number','run_attempt','repository','merged_pr']));
        $run['repository']=['full_name'=>$run['repository']['full_name']];
        $artifact=array_intersect_key($artifact,array_flip(['id','name','expired','digest','workflow_run']));
        $artifact['workflow_run']=array_intersect_key($artifact['workflow_run'],array_flip(['id','head_sha']));
        $jobs=array_values(array_filter($jobs,fn($j)=>in_array($j['name'],$this->c['required_jobs'],true)));
        $jobs=array_map(static function($j){
            $j=array_intersect_key($j,array_flip(['name','status','conclusion','head_sha','run_id','_requested_attempt','steps']));
            $j['steps']=array_map(fn($step)=>['conclusion'=>$step['conclusion']??null],$j['steps']??[]);
            return $j;
        },$jobs);
        $envelope=array_intersect_key($envelope,array_flip(['schema','project','repository','commit','workflow_id','run_id','run_number','run_attempt','package_sha256','data_contracts','functional_commit','required_migrations','source_commit','release_channel']));
        return ['run_number'=>$run['run_number'],'commit'=>$run['head_sha'],'artifact_id'=>$artifact['id'],
            'package_sha256'=>$envelope['package_sha256'],'artifact_digest'=>$artifact['digest'],
            'data_contracts'=>$envelope['data_contracts'],'inventory'=>$inventory,
            'run'=>$run,'artifact'=>$artifact,'jobs'=>$jobs,'envelope'=>$envelope];
    }
    public function stage(string $package,array $run,array $artifact,array $jobs,array $envelope): array {
        $this->lock();
        $v=$this->verify($package,$run,$artifact,$jobs,$envelope);
        $dir=$this->private.'/stage-'.$artifact['id'].'-'.substr($v['package_sha256'],0,16);
        if (is_dir($dir)) {
            need(is_file($dir.'/ready.json'),'Incomplete stage retained; use a new artifact or reconcile privately');
            $old=json(file_get_contents($dir.'/ready.json'));
            need($old['package_sha256']===$v['package_sha256'],'Stage identity mismatch');
            if(isset($this->c['main_automation'])){
                foreach(['run','artifact','jobs','envelope'] as $key)
                    need(($old[$key]??null)===$v[$key],'Existing stage metadata differs from authenticated source');
            }
            Package::inspect($dir.'/release.tar.gz',$this->c['project']);
            $this->verifyPayload($dir,$old); return $old;
        }
        privateDir($dir); privateDir($dir.'/payload');
        need(copy($package,$dir.'/release.tar.gz'),'Stage copy failed');
        need(digest($dir.'/release.tar.gz')===$v['package_sha256'],'Stage copy corrupted');
        Package::inspect($dir.'/release.tar.gz',$this->c['project'],$dir.'/payload');
        if ($this->c['project']==='rumo10') need(str_contains(file_get_contents($dir.'/payload/app/PlayerDevelopment.php'),
            'development-v3-isolated'),'Unsupported v3 writer implementation');
        $v['stage']=$dir;
        $this->verifyPayload($dir,$v); record($dir.'/ready.json',$v); return $v;
    }
    private function verifyPayload(string $dir,array $v): void {
        foreach ($v['inventory']['files'] as $path=>$hash) if (!protectedPath($path))
            need(digest(pathAt($dir.'/payload',$path))===$hash,'Staged payload changed: '.$path);
    }
    private function controls(): array {
        $result=[];
        foreach (['index.php','.htaccess'] as $required)
            need(isset($this->c['pinned_controls'][$this->c['public'].'/'.$required]),'Missing mandatory public control pin');
        foreach ($this->c['pinned_controls'] as $path=>$expected) {
            need(digest($path)===$expected,'Public/private control drift: '.$path); $result[$path]=$expected;
        }
        return $result;
    }
    private function scanUnexpected(array $manifest): void {
        $allow=$this->c['unmanaged_allowlist']??[];
        foreach(['current','public'] as $kind) {
            $root=$this->c[$kind];
            $pins=array_fill_keys(array_map(fn($p)=>str_replace(chr(92),'/',$p),array_keys($this->c['pinned_controls'])),true);
            $filter=new \RecursiveCallbackFilterIterator(new \RecursiveDirectoryIterator($root,\FilesystemIterator::SKIP_DOTS),
                fn($entry)=>!protectedPath(str_replace(chr(92),'/',substr($entry->getPathname(),strlen($root)+1))));
            $iterator=new \RecursiveIteratorIterator($filter);
            foreach($iterator as $entry) {
                $rel=str_replace(chr(92),'/',substr($entry->getPathname(),strlen($root)+1));
                if(protectedPath($rel))continue;
                need(!$entry->isLink(),'Unapproved operational symlink');
                if($entry->isDir())continue;
                if($kind==='current' && ($rel==='release.json' || $rel==='build-manifest.json' || isset($manifest['files'][$rel])))continue;
                if($kind==='public' && isset($manifest['files']['public/'.$rel]) && !in_array($rel,['index.php','.htaccess'],true))continue;
                if(isset($pins[str_replace(chr(92),'/',$entry->getPathname())]))continue;
                $key=$kind.'/'.$rel;
                need(isset($allow[$key]) && digest($entry->getPathname())===$allow[$key],
                    'Unknown existing managed-path file preserved; reconciliation required: '.$key);
            }
        }
    }
    private function baseline(): array {
        $m=json(file_get_contents($this->c['current'].'/release.json'));
        if(is_file($this->private.'/installed.json')) {
            $installed=json(file_get_contents($this->private.'/installed.json'));
            need(digest($this->c['current'].'/release.json')===($installed['manifest_sha256']??''),'Installed checkpoint/manifest drift; manual reconciliation required');
        }
        need(($m['project']??null)===$this->c['project'] && is_array($m['files']??null),'Invalid installed manifest');
        foreach ($m['files'] as $p=>$hash) if (!protectedPath($p))
            need(digest(pathAt($this->c['current'],$p))===$hash,'Installed file drift: '.$p);
        $this->scanUnexpected($m);
        return $m;
    }
    private function operations(array $old,array $v): array {
        $ops=[]; $new=$v['inventory']['files'];
        $paths=array_unique(array_merge(array_keys($old['files']),array_keys($new))); sort($paths);
        foreach ($paths as $p) {
            if (protectedPath($p)) continue;
            $dest=pathAt($this->c['current'],$p);
            $before=sameFileState($dest); $after=$new[$p]??null;
            // A preexisting unknown file is never adopted just because its hash matches.
            need($before===null || isset($old['files'][$p]),'Unknown existing target: '.$p);
            if (($before['hash']??null)!==$after) $ops[]=['dest'=>$dest,'relative'=>$p,'before'=>$before,'after'=>$after,'state'=>'planned','public'=>false];
            if (str_starts_with($p,'public/') && !in_array($p,['public/index.php','public/.htaccess'],true)) {
                $q=substr($p,7); $pub=pathAt($this->c['public'],$q); $prior=sameFileState($pub);
                // Public mirror ownership must be explicitly inventoried and match baseline.
                $checkpoint=is_file($this->private.'/installed.json')?json(file_get_contents($this->private.'/installed.json')):null;
                $ownership=$checkpoint['public_inventory']??$this->c['public_inventory'];
                $known=$ownership[$q]??null;
                need($prior===null || ($known!==null && $known===$prior['hash']),'Unknown public mirror: '.$q);
                if (($prior['hash']??null)!==$after) $ops[]=['dest'=>$pub,'relative'=>$p,'before'=>$prior,'after'=>$after,'state'=>'planned','public'=>true];
            }
        }
        // Manifest is promoted LAST, after all content hashes and smoke.
        return $ops;
    }
    private static function inventoryDigest(array $files): string {
        $files=array_filter($files,fn($p)=>!protectedPath($p),ARRAY_FILTER_USE_KEY);
        ksort($files,SORT_STRING);
        return hash('sha256',json_encode($files,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
    }
    private function installedCommit(): ?string {
        $receiptPath=$this->private.'/installed.json';
        if(!is_file($receiptPath))return null;
        $receipt=json(file_get_contents($receiptPath));
        $from=$receipt['functional_commit']??$receipt['commit']??null;
        return (is_string($from) && preg_match('/^[a-f0-9]{40}$/D',$from)===1)?$from:null;
    }
    private function transitionPolicy(array $old,array $v,?string $from): array {
        $policy=$this->c['update_policy'];
        if(isset($this->c['main_automation']))$policy['allow_unpinned_migrations']=true;
        $to=$v['envelope']['functional_commit']??null;
        $channel=$v['envelope']['release_channel']??null;
        if($channel==='main' && $from===null){
            foreach(array_unique(array_merge(array_keys($old['files']),array_keys($v['inventory']['files']))) as $path){
                if(preg_match('#^(?:bin/|deploy/|public/index\.php$)#D',$path)===1){
                    need(($old['files'][$path]??null)===($v['inventory']['files'][$path]??null),
                        'Main release modifies a protected operational path: '.$path);
                }
            }
        }
        if($channel==='recovery-v8')need($from==='907427dabc363d055ff32ad53853d322639992fb',
            'V8 recovery lacks a verified F01 source');
        if($from!==null && $to!==null && isset($policy['authorized_transitions'][$from.':'.$to])) {
            foreach([[$from,$old['files']],[$to,$v['inventory']['files']]] as [$commit,$files]) {
                $pin=$policy['authorized_releases'][$commit]['runtime_inventory_sha256']??null;
                need(is_string($pin)&&hash_equals($pin,self::inventoryDigest($files)),'Transition runtime inventory does not match trusted release');
            }
        }
        $narrativeCatalogs=MainAutomation::authorizedNarrativeCatalogs($this->c['main_automation']??[],$this->c['project']);
        $result=UpdatePolicy::assess($old,$v['inventory'],$policy,$v['jobs'],$from,$to,[],$narrativeCatalogs);
        if($result['class']==='C' && isset($this->c['main_automation']) && $channel==='main'){
            $delegable=MainAutomation::delegableClassBPaths($this->c['main_automation']);
            if($delegable!==[]){
                $candidate=UpdatePolicy::assess($old,$v['inventory'],$policy,$v['jobs'],$from,$to,$delegable,$narrativeCatalogs);
                $ownerPaths=$candidate['owner_authorized_protected_paths']??[];
                if($candidate['class']==='B' && $ownerPaths!==[]){
                    $installedFrom=$from??$this->installedCommit();
                    need(is_string($installedFrom) && preg_match('/^[a-f0-9]{40}$/D',$installedFrom)===1,
                        'Verified installed commit required for delegated Class B transition');
                    $proofs=$this->source()->assertOwnerMergedDelegatedPaths($installedFrom,$v['commit'],$ownerPaths);
                    $candidate['owner_merge_proofs']=$proofs;
                    $result=$candidate;
                }
            }
        }
        if($channel!==null)$result['requires_full_drain']=true;
        $result['required_migrations']=$v['envelope']['required_migrations']??[];
        return $result;
    }
    private function transitionOrigin(array $old,array $v): ?string {
        $receiptPath=$this->private.'/installed.json';
        if(!is_file($receiptPath))return null;
        $receipt=json(file_get_contents($receiptPath));
        $from=$receipt['functional_commit']??$receipt['commit']??null;
        $to=$v['envelope']['functional_commit']??null;
        if($from===null || $to===null || !isset($this->c['update_policy']['authorized_transitions'][$from.':'.$to]))return null;

        $manifest=$this->c['current'].'/build-manifest.json';
        if(is_file($manifest)) {
            $m=json(file_get_contents($manifest));
            need(($m['commit']??null)===$from && is_array($m['checksums']??null) &&
                self::inventoryDigest($m['checksums'])===self::inventoryDigest($old['files']),'Installed build manifest identity or checksums mismatch');
            if(isset($receipt['build_manifest_sha256']))need(digest($manifest)===$receipt['build_manifest_sha256'],'Installed build manifest receipt drift');
        } else {
            need(!isset($receipt['functional_commit']) && $from==='f23c2c3be2fbc322daf817fa14346ab02073a97b',
                'Installed build manifest required');
        }
        return $from;
    }
    private function gate(array $v, ?array $assessment, ?string $from): array {
        $request=['project'=>$this->c['project'],'candidate'=>$v,'private'=>$this->private];
        if($assessment!==null){
            $request['source_functional_commit']=$from;
            $request['update_policy']=$assessment;
            if(($assessment['requires_full_drain']??false)===true)$this->assertWriterDrain();
        }
        $g=$this->hook('preflight',$request);
        need(($g['legacy_publishers_fenced']??false) && ($g['source_unchanged']??false),'Source/concurrency fence not confirmed');
        need(!file_exists($this->marker()),'Foreign deployment lock exists');
        need(!file_exists($this->c['control'].'/deployment-journal.json') ||
            in_array(json(file_get_contents($this->c['control'].'/deployment-journal.json'))['state']??'', ['validated','recovered'],true),
            'Unresolved legacy FTPS journal');
        return $request;
    }
    public function verifyPublicAvailability(): void {
        if(!isset($this->c['main_automation']))return;
        MainAutomation::stable($this->c);
        foreach(MainAutomation::smokeUrls($this->c['main_automation']) as $project=>$url){
            $curl=curl_init($url);
            curl_setopt_array($curl,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,
                CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_CONNECTTIMEOUT=>3,
                CURLOPT_TIMEOUT=>8,CURLOPT_WRITEFUNCTION=>static fn($ch,$bytes)=>strlen($bytes)]);
            $ok=curl_exec($curl);$status=curl_getinfo($curl,CURLINFO_RESPONSE_CODE);curl_close($curl);
            need($ok!==false && $status===200,'Public smoke failed for '.$project.' (HTTP '.$status.')');
        }
    }

    protected function source(): GitHub {
        require_once __DIR__.'/GitHub.php';
        return new GitHub($this->c);
    }

    private function backupAuthorization(array $v): BackupAuthorization {
        return $this->source()->assertApprovedMerge(
            ['commit'=>$v['commit'],'run_id'=>$v['run']['id'],'artifact_id'=>$v['artifact_id']],$v['run']['merged_pr']);
    }

    /** Assess once while holding the account mutex, before changing admission or calling the database. */
    final protected function prepareApply(string $stage): array {
        $this->lock();
        need(($this->c['apply_enabled']??false)===true,'apply disabled by default');
        need(($this->c['homologation']['maintenance']??false) &&
            ($this->c['homologation']['recovery']??false) && ($this->c['homologation']['legacy_publishers_fenced']??false),
            'Unhomologated drain / recovery / legacy-writer fencing');
        need(!is_file($this->journal()) || in_array(json(file_get_contents($this->journal()))['state'],['validated','recovered'],true),
            'Pending journal: reconcile with apply --recover, never overwrite');
        need(!file_exists($this->marker()) && !is_link($this->marker()),'Foreign deployment lock exists');
        $root=str_replace(chr(92),'/',realpath($this->private));
        need(str_starts_with(str_replace(chr(92),'/',realpath($stage)?:''),$root.'/stage-'),'Stage outside private root');
        $ready=json(file_get_contents($stage.'/ready.json'));
        $v=$this->verify($stage.'/release.tar.gz',$ready['run'],$ready['artifact'],$ready['jobs'],$ready['envelope'])+['stage'=>$stage];
        $this->verifyPayload($stage,$v);
        $old=$this->baseline();
        $controls=$this->controls();
        foreach ($this->c['data_contracts'] as $contract)
            need(in_array($contract,$this->c['baseline_data_contracts']??[],true),'Baseline writer incompatible: stage approved compatible recovery before apply');
        $installedPath=$this->private.'/installed.json';
        if(($this->c['apply_enabled']??false) && is_file($installedPath) && !file_exists($this->marker())) {
            $installed=json(file_get_contents($installedPath));
            if($installed['artifact_id']===$v['artifact_id'] && $installed['package_sha256']===$v['package_sha256']) {
                return ['v'=>$v,'replay'=>true];
            }
        }
        $ops=$this->operations($old,$v);
        need(digest($stage.'/payload/public/.htaccess')===$old['files']['public/.htaccess'],'Apache rule change needs separate approval');
        $from=null;$assessment=null;$authorization=null;
        if(isset($this->c['update_policy'])){
            $from=$this->transitionOrigin($old,$v);
            $assessment=$this->transitionPolicy($old,$v,$from);
            need($assessment['class']!=='C','Class C requires separately proven exclusive window');
        }else{
            foreach($ops as $op){
                need(!str_starts_with($op['relative'],'database/scenes/'),
                    'Narrative catalog changes require update_policy authorization and validation');
            }
        }
        if(isset($this->c['main_automation'])){
            need($assessment!==null,'Main automation requires transition policy');
            MainAutomation::change($this->c['main_automation'],$v,$assessment);
            // Official policy (24/11/2026 addenda): full MySQL database backup is
            // performed manually by the owner BEFORE authorizing the merge on main.
            // Neither Class A nor Class B executes or requests automatic DB dumps.
            if($assessment['migrations']===[])$assessment['validation_only']=true;
        }
        if(($assessment['narrative_catalogs']??[])!==[]){
            NarrativePackageValidator::validateStagedPayload(
                $stage.'/payload',
                $assessment['narrative_catalogs'],
                $v['inventory']['files']
            );
        }
        $classA=isset($this->c['main_automation']) && ($assessment['class']??null)==='A';
        $ownerManagedDbBackup=isset($this->c['main_automation']) && in_array($assessment['class']??null,['A','B'],true);
        // Non-automated flows retain explicit backup hook homologation.
        // Under main_automation, Class A and Class B rely on owner pre-merge DB backup + local file backups.
        if(!$ownerManagedDbBackup)need(($this->c['homologation']['backup']??false)===true,
            'Database transition requires separately homologated recovery safeguards');
        if(($this->c['main_automation']['ui001_bootstrap_request']??false)===true){
            need($classA && ['commit'=>$v['commit'],'run_id'=>$v['run']['id'],
                'artifact_id'=>$v['artifact_id']]===MainAutomation::UI001,
                'UI-001 exception requires the exact pinned Class A release');
        }
        if($ownerManagedDbBackup)MainAutomation::proof([],$v,time(),$assessment['class'],$authorization);
        return compact('v','old','controls','ops','from','assessment','authorization','classA','ownerManagedDbBackup');
    }

    public function apply(string $stage): array {
        $prepared=$this->prepareApply($stage);
        if(!isset($prepared['replay']))$this->assertBackupPrerequisites($prepared['ownerManagedDbBackup']??$prepared['classA']);
        return $this->applyPrepared($stage,$prepared);
    }

    final protected function applyPrepared(string $stage,array $prepared): array {
        if(isset($prepared['replay'])){
            $v=$prepared['v'];
            $this->verifyRuntime($v['inventory']['files']);
            return ['state'=>'validated','commit'=>$v['commit'],'already_installed'=>true];
        }
        ['v'=>$v,'old'=>$old,'controls'=>$controls,'ops'=>$ops,'from'=>$from,
            'assessment'=>$assessment,'authorization'=>$authorization,'classA'=>$classA]=$prepared;
        $ownerManagedDbBackup=$prepared['ownerManagedDbBackup']??$classA;
        $request=$this->gate($v,$assessment,$from);
        $id=bin2hex(random_bytes(16)); $backup=$this->private.'/backup-'.$id; privateDir($backup);
        $lockBytes=json_encode(['publisher'=>'rumo-pull-v1','project'=>$this->c['project'],'attempt'=>$id],JSON_THROW_ON_ERROR);
        $j=['state'=>'locking','attempt'=>$id,'lock_bytes'=>$lockBytes,'stage'=>$stage,'candidate'=>$v,
            'old_manifest'=>$old,'source_functional_commit'=>$request['source_functional_commit']??null,
            'requires_full_drain'=>$request['update_policy']['requires_full_drain']??false,
            'controls'=>$controls,'operations'=>$ops,'backup'=>$backup,'created_at'=>time(),'events'=>[]];
        $this->save($j);
        $handle=fopen($this->marker(),'xb'); need($handle!==false,'Cannot exclusively create deployment lock');
        need(fwrite($handle,$lockBytes)===strlen($lockBytes) && fflush($handle) && fsync($handle),'Lock write failed');
        fclose($handle); $this->own($j);
        try {
            $j['state']='maintenance'; $this->save($j);
            $m=$this->hook('maintenance', $request+['attempt'=>$id,'action'=>'verify-and-drain']);
            if(isset($request['update_policy']))UpdatePolicy::maintenance($m,$request['update_policy']);
            else need(($m['http_status']??0)===503 && ($m['writes_blocked']??false) &&
                ($m['inflight_writers']??-1)===0,'Maintenance/drain not demonstrated');
            $this->own($j);
            $j['private_backup']=PrivateBackup::capture($this->c['backup_roots']??[],$backup.'/private-files');
            $this->save($j);
            // Preserve affected operational files, managed public files and manifests for local rollback.
            foreach ($j['operations'] as $i=>$op) if ($op['before']!==null) {
                need(sameFileState($op['dest'])===$op['before'],'Target changed before backup');
                need(copy($op['dest'],$backup.'/file-'.$i),'Code backup failed');
                need(digest($backup.'/file-'.$i)===$op['before']['hash'],'Backup code hash failed');
            }
            atomic($backup.'/release.json',file_get_contents($this->c['current'].'/release.json'));
            if(is_file($this->c['current'].'/build-manifest.json'))atomic($backup.'/build-manifest.json',file_get_contents($this->c['current'].'/build-manifest.json'));
            if($ownerManagedDbBackup){
                $localFiles=[$backup.'/release.json'=>digest($backup.'/release.json')];
                if(is_file($backup.'/build-manifest.json')){
                    $localFiles[$backup.'/build-manifest.json']=digest($backup.'/build-manifest.json');
                }
                foreach($j['operations'] as $i=>$op){
                    if($op['before']!==null){
                        $savedFile=$backup.'/file-'.$i;
                        $localFiles[$savedFile]=digest($savedFile);
                    }
                }
                $j['backup_policy']='operator-managed-before-merge';
                $b=[
                    'attempt'=>$id,
                    'mode'=>'local-files-only',
                    'policy'=>'operator-managed-before-merge',
                    'database_exported'=>false,
                    'files'=>$localFiles,
                ];
                MainAutomation::proof($b,$v,time(),$assessment['class']??'A',$authorization);
            }else{
                $b=$this->hook('backup',$request+['backup'=>$backup,'attempt'=>$id]);
                $restoreRequired=!isset($this->c['main_automation']);
                need(($b['consistent']??false) && (!$restoreRequired || ($b['restore_tested']??false)) &&
                    ($b['attempt']??null)===$id && !empty($b['files']),'Consistent backup receipt missing');
                foreach($b['files'] as $p=>$h)need(str_starts_with(str_replace(chr(92),'/',$p),str_replace(chr(92),'/',$backup).'/') &&
                    digest($p)===$h,'Backup receipt digest invalid');
                if(isset($this->c['main_automation']))MainAutomation::proof($b,$v,time(),'B');
            }
            $j['validation_only']=$request['update_policy']['validation_only']??false;
            $j['backup_receipt']=$b; $j['state']='installing'; $this->save($j);
            $this->checkpoint('after-backup');
            return $this->continueInstallation($j,$request);
        } catch (\Throwable $e) {
            $j['state']=$j['state']==='validated'?'validated':'blocked'; $j['events'][]=['at'=>time(),'error'=>$e->getMessage()]; $this->save($j);
            throw $e; // Lock retained; no DB restore and no automatic old writer.
        }
    }
    private function continueInstallation(array &$j,array $request):array {
        $v=$j['candidate'];$stage=$j['stage'];$id=$j['attempt'];
        if(($j['validation_only']??false)===true)$request['update_policy']['validation_only']=true;
        $requiredMigrations = $v['envelope']['required_migrations']
            ?? $request['update_policy']['required_migrations']
            ?? ($this->c['update_policy']['authorized_releases'][$v['envelope']['functional_commit'] ?? '']['requires_migration'] ?? []);
        $hasMigrationsToRun = !empty($request['update_policy']['migrations']) || !empty($requiredMigrations);
        if(!isset($j['migration_receipt']) && $hasMigrationsToRun) {
            if(isset($this->c['main_automation']) || ($j['validation_only']??false)===true)
                MainAutomation::proof($j['backup_receipt']??[],$v,time(),$request['update_policy']['class']??'B');
            $this->own($j);$j['state']='migrating';$j['migration_started']=true;$this->save($j);
            $receipt=$this->hook('migrate',$request+['attempt'=>$id]);
            need(($receipt['compatible_expansion']??false)===true,'Incremental migration proof missing');
            if ($this->c['project']==='rumo10') {
                foreach ($requiredMigrations as $reqVer) {
                    need(in_array($reqVer, $receipt['versions']??[], true), "Release requires version {$reqVer} confirmed in migration receipt");
                }
            }
            $j['migration_receipt']=$receipt;$j['state']='installing';$this->save($j);
        }
            foreach ($j['operations'] as $i=>&$op) {
                if($op['state']==='confirmed') {
                    need(!is_link($op['dest']) && sameFileState($op['dest'])===($op['post']??null),'Confirmed destination drift');
                    continue;
                }
                if($op['state']==='intent' && ($now=sameFileState($op['dest']))!==$op['before']) {
                    if($op['after']===null) {
                        need($this->provedRemoval($op,$now),'Ambiguous removal retained for reconciliation');
                    } else {
                        $proof=$op['temp_proof']??null;
                        need($proof!==null&&($proof['ino']??0)!==0&&$now!==null&&$now['ino']===$proof['ino']&&$now['dev']===$proof['dev']&&$now['hash']===$op['after'],'Ambiguous write retained for reconciliation');
                    }
                    $op['post']=$now;$op['state']='confirmed';$this->save($j);continue;
                }
                if(isset($op['temp']) && file_exists($op['temp'])) {
                    $now=sameFileState($op['temp']);$creation=$op['temp_creation']??null;
                    need($creation!==null&&($creation['ino']??0)!==0&&$now['ino']===$creation['ino']&&$now['dev']===$creation['dev'],'Unknown temporary retained');
                    need(unlink($op['temp']),'Cannot remove proven incomplete temporary');
                }
                unset($op['temp'],$op['temp_creation'],$op['temp_proof']);
                $this->own($j); need(sameFileState($op['dest'])===$op['before'],'Target changed before operation');
                if ($op['after']!==null) {
                    $tmp=$op['dest'].'.pull-'.$id; parents($tmp,($op['public']??false)?0755:0750);
                    need(!file_exists($tmp),'Temporary destination collision');
                    $src=pathAt($stage.'/payload',$op['relative']);
                    $op['temp']=$tmp; $op['state']='temp-intent'; $this->save($j);
                    $input=fopen($src,'rb'); $output=fopen($tmp,'xb'); need($input!==false && $output!==false,'Cannot create install temporary');
                    $stat=fstat($output); $op['temp_creation']=['ino'=>$stat['ino'],'dev'=>$stat['dev']];
                    $op['state']='temp-created'; $this->save($j);
                    try { need($this->transfer($input,$output)===filesize($src) && fflush($output) && fsync($output),'Short install write'); }
                    finally { fclose($input); fclose($output); }
                    need(chmod($tmp,$op['before']['mode']??(($op['public']??false)?0644:0640)),'Cannot set target permissions'); need(digest($tmp)===$op['after'],'Install temporary corrupted');
                    $op['temp']=$tmp; $op['temp_proof']=sameFileState($tmp);
                } else {
                    // A sibling rename preserves the identity of the removed file across process failure.
                    $op['quarantine']=$op['dest'].'.pull-removed-'.$id;
                    need(!file_exists($op['quarantine'])&&!is_link($op['quarantine']),'Removal quarantine collision');
                }
                $op['state']='intent'; $this->save($j); $this->checkpoint('before-promotion-'.$i);
                $this->own($j); need(sameFileState($op['dest'])===$op['before'],'Target changed immediately before rename/delete');
                if ($op['after']===null) {
                    need(!file_exists($op['quarantine'])&&!is_link($op['quarantine']),'Removal quarantine changed before rename');
                    need($this->promote($op['dest'],$op['quarantine']),'Managed deletion failed');
                }
                else need($this->promote($op['temp'],$op['dest']),'Promotion rename failed');
                $this->checkpoint('after-promotion-'.$i);
                $op['post']=sameFileState($op['dest']);
                need(($op['post']['hash']??null)===$op['after'],'Post-promotion hash mismatch');
                if($op['after']===null)need($this->provedRemoval($op,$op['post']),'Removal quarantine proof missing');
                $op['state']='confirmed'; $this->save($j);
                if($op['after']===null)$this->checkpoint('after-removal-confirmation-'.$i);
            }
            unset($op);
            $this->cleanupTemps($j);
            $this->verifyInstalled($j);
            $this->hook('smoke',$request+['attempt'=>$id]);
            $this->own($j); $j['state']='promoting-manifest'; $this->save($j);
            $managed=array_filter($v['inventory']['files'],fn($p)=>!protectedPath($p),ARRAY_FILTER_USE_KEY);
            record($this->c['current'].'/release.json',['project'=>$this->c['project'],'files'=>$managed]);
            $functionalCommit = $v['envelope']['functional_commit'] ?? $v['commit'];
            record($this->c['current'].'/build-manifest.json',['commit'=>$functionalCommit,'checksums'=>$managed]);
            $this->checkpoint('after-manifest');
            need(json(file_get_contents($this->c['current'].'/release.json'))['files']===$managed,'Official manifest mismatch');
            need(json(file_get_contents($this->c['current'].'/build-manifest.json'))['commit']===$functionalCommit,'Official build-manifest mismatch');
            $this->verifyInstalled($j);
            $publicInventory=[];
            foreach($managed as $p=>$hash) if(str_starts_with($p,'public/') && !in_array($p,['public/index.php','public/.htaccess'],true))
                $publicInventory[substr($p,7)]=$hash;
            $previous=[];
            if(($v['envelope']['release_channel']??null)==='recovery-v8'){
                $prior=json(file_get_contents($this->private.'/installed.json'));
                $previous=['last_main_run_number'=>$prior['last_main_run_number']??$prior['run_number'],
                    'last_main_commit'=>$prior['last_main_commit']??$prior['commit']];
            }
            record($this->private.'/installed.json',array_intersect_key($v,array_flip(['commit','run_number','artifact_id','package_sha256','data_contracts']))+
                ['functional_commit'=>$functionalCommit,'manifest_sha256'=>digest($this->c['current'].'/release.json'),
                 'release_channel'=>$v['envelope']['release_channel']??null,'source_commit'=>$v['envelope']['source_commit']??$v['commit'],
                 'run_id'=>$v['run']['id'],'installed_at'=>gmdate(DATE_ATOM),
                 'build_manifest_sha256'=>digest($this->c['current'].'/build-manifest.json'),'public_inventory'=>$publicInventory]+$previous);
            $j['state']='validated'; $this->save($j); $this->checkpoint('before-unlock');
            $this->own($j); need(unlink($this->marker()),'Cannot release own maintenance lock');
            return ['state'=>'validated','commit'=>$v['commit']];
    }
    private function provedRemoval(array $op,?array $destination): bool {
        return $destination===null && !is_link($op['dest']) && $this->hasQuarantinedFile($op);
    }
    private function hasQuarantinedFile(array $op): bool {
        return isset($op['quarantine']) && !is_link($op['quarantine']) &&
            ($op['before']['ino']??0)!==0 && sameFileState($op['quarantine'])===$op['before'];
    }
    private function cleanupTemps(array $j): void {
        foreach($j['operations'] as $i=>$op) {
            if(isset($op['quarantine'])&&(file_exists($op['quarantine'])||is_link($op['quarantine']))) {
                $this->own($j);
                need(in_array($op['state'],['confirmed','recovered'],true) && $this->hasQuarantinedFile($op),
                    'Unproven removal quarantine retained for reconciliation');
                $this->checkpoint('before-removal-cleanup-'.$i);
                need($this->remove($op['quarantine']),'Managed deletion failed');
                $this->checkpoint('after-removal-cleanup-'.$i);
            }
            if(!isset($op['temp']) || !file_exists($op['temp']))continue;
            $this->own($j); $now=sameFileState($op['temp']); $creation=$op['temp_creation']??null;
            need($creation!==null && ($creation['ino']??0)!==0 &&
                $now['ino']===$creation['ino'] && $now['dev']===$creation['dev'],
                'Unproven temporary preserved; maintenance retained: '.$op['relative']);
            if(isset($op['temp_proof']))need($now===$op['temp_proof'],'Temporary content changed; retained');
            need(unlink($op['temp']),'Owned temporary cleanup failed');
        }
    }
    private function verifyRuntime(array $files): void {
        $this->scanUnexpected(['files'=>$files]);
        foreach($files as $p=>$h)if(!protectedPath($p)){
            need(digest(pathAt($this->c['current'],$p))===$h,'Runtime content divergence: '.$p);
            if(str_starts_with($p,'public/')&&!in_array($p,['public/index.php','public/.htaccess'],true))
                need(digest(pathAt($this->c['public'],substr($p,7)))===$h,'Public mirror content divergence: '.$p);
        }
    }
    protected function verifyUnstartedBaseline(): void {
        $m=$this->baseline();$this->controls();$this->verifyRuntime($m['files']);
    }
    private function verifyInstalled(array $j,bool $requireOwner=true): void {
        if($requireOwner)$this->own($j); $this->controls();
        $this->scanUnexpected(['files'=>$j['candidate']['inventory']['files']]);
        foreach ($j['operations'] as $op) need((sameFileState($op['dest'])['hash']??null)===$op['after'],'Installed content divergence');
        $this->verifyRuntime($j['candidate']['inventory']['files']);
    }
    protected function completedWithoutLock(): array {
        need(!file_exists($this->marker()),'Unexpected deployment lock during completion');
        $j=json(file_get_contents($this->journal()));need($j['state']==='validated','Completed journal required');
        $installed=json(file_get_contents($this->private.'/installed.json'));$v=$j['candidate'];
        foreach(['artifact_id','package_sha256','commit'] as $key)need($installed[$key]===$v[$key],'Installed receipt identity mismatch');
        need(digest($this->c['current'].'/release.json')===$installed['manifest_sha256'],'Completed manifest drift');
        $managed=array_filter($v['inventory']['files'],fn($p)=>!protectedPath($p),ARRAY_FILTER_USE_KEY);
        need(json(file_get_contents($this->c['current'].'/release.json'))['files']===$managed,'Completed manifest inventory drift');
        $this->verifyInstalled($j,false);$this->hook('smoke',['project'=>$this->c['project'],'action'=>'finish-drained-completion']);
        return ['state'=>'validated','finalized'=>true];
    }
    public function recover(): array {
        $this->lock(); need(($this->c['apply_enabled']??false)===true,'apply/recovery disabled');
        $j=json(file_get_contents($this->journal())); $this->own($j);
        if($j['state']==='validated') {
            $this->verifyInstalled($j);
            need(json(file_get_contents($this->c['current'].'/release.json'))['files']===
                array_filter($j['candidate']['inventory']['files'],fn($p)=>!protectedPath($p),ARRAY_FILTER_USE_KEY),
                'Validated manifest drift; lock retained');
            $this->hook('smoke',['project'=>$this->c['project'],'action'=>'finalize','attempt'=>$j['attempt']]);
            $this->own($j);need(unlink($this->marker()),'Cannot finalize own lock');
            return ['state'=>'validated','finalized'=>true];
        }
        need(in_array($j['state'],['locking','blocked','installing','maintenance','migrating','promoting-manifest'],true),'No recoverable pending attempt');
        need(!($j['migration_started']??false) || isset($j['migration_receipt']), 'Unconfirmed migration retained for reconciliation');
        if(isset($this->c['update_policy']) && isset($j['backup_receipt']) && count(array_filter($j['operations'],fn($o)=>$o['state']!=='planned'))>0) {
            $ready=$j['candidate'];
            $v=$this->verify($j['stage'].'/release.tar.gz',$ready['run'],$ready['artifact'],$ready['jobs'],$ready['envelope'])+['stage'=>$j['stage']];
            $this->verifyPayload($j['stage'],$v);
            $policy=$this->transitionPolicy($j['old_manifest'],$v,$j['source_functional_commit']??null);
            need($policy['class']!=='C','Forward recovery requires approved compatible policy');
            if(($policy['narrative_catalogs']??[])!==[]){
                NarrativePackageValidator::validateStagedPayload(
                    $j['stage'].'/payload',
                    $policy['narrative_catalogs'],
                    $v['inventory']['files']
                );
            }
            if(isset($this->c['main_automation'])){
                MainAutomation::change($this->c['main_automation'],$v,$policy);
                MainAutomation::proof($j['backup_receipt']??[],$v,time(),$policy['class']);
                need(!empty($j['backup_receipt']['files']) && is_array($j['backup_receipt']['files']),
                    'Recovery requires verified local file backup receipt');
            }
            if($policy['requires_full_drain'])$this->assertWriterDrain();
            $j['candidate']=$v;
            $request=['project'=>$this->c['project'],'candidate'=>$v,'private'=>$this->private,'update_policy'=>$policy];
            $f=$this->hook('fence',$request);need(($f['legacy_publishers_fenced']??false)===true,'Recovery fence missing');
            $m=$this->hook('maintenance',$request+['action'=>'verify-admission','attempt'=>$j['attempt']]);UpdatePolicy::maintenance($m,$policy);
            foreach($j['backup_receipt']['files'] as $path=>$hash)need(digest($path)===$hash,'Recovery backup drift');
            // New penalty states cannot be opened by the former engine. Finish the verified new release, never downgrade the writer.
            return $this->continueInstallation($j,$request);
        }
        $untouched=count(array_filter($j['operations'],fn($o)=>$o['state']!=='planned' || isset($o['temp'])))===0;
        if($untouched && in_array($j['state'],['locking','maintenance','blocked'],true)) {
            need($this->baseline()['files']===$j['old_manifest']['files'],'Pre-transfer abort baseline drift');
            $this->controls();$this->own($j);
            $this->hook('smoke',['project'=>$this->c['project'],'action'=>'abort-before-transfer','attempt'=>$j['attempt']]);
            $j['state']='recovered';$this->save($j);$this->own($j);need(unlink($this->marker()),'Cannot abort own untouched attempt');
            return ['state'=>'recovered','content_transferred'=>false,'database_restored'=>false];
        }
        // The old code must satisfy CURRENT data-writer requirements. Dump files are NEVER imported.
        foreach ($this->c['data_contracts'] as $contract)
            need(in_array($contract,$this->c['baseline_data_contracts']??[],true),'Old writer incompatible; use approved forward-compatible recovery package');
        $m=$this->hook('maintenance',['action'=>'verify-and-drain','attempt'=>$j['attempt'],'project'=>$this->c['project']]);
        if(isset($this->c['update_policy'])) {
            UpdatePolicy::maintenance($m,$this->transitionPolicy($j['old_manifest'],$j['candidate'],$j['source_functional_commit']??null));
        } else need(($m['http_status']??0)===503 && ($m['writes_blocked']??false) && ($m['inflight_writers']??-1)===0,'Recovery maintenance/drain not demonstrated');
        try {
            foreach (array_reverse(array_keys($j['operations'])) as $i) {
                $op=&$j['operations'][$i]; $this->own($j);
                $now=sameFileState($op['dest']);
                if ($op['state']==='recovered' || $now===$op['before']) continue;
                if ($op['state']==='intent') {
                    if($op['after']===null) {
                        need($this->provedRemoval($op,$now),'Ambiguous removal retained for reconciliation');
                    } else {
                        // Hash/intention alone NEVER prove creation. Inode/device proof across rename required.
                        $t=$op['temp_proof']??null;
                        need($t!==null && ($t['ino']??0)!==0 && $now!==null &&
                            $now['ino']===$t['ino'] && $now['dev']===$t['dev'] &&
                            $now['hash']===$t['hash'],'Ambiguous promotion; preserved for manual reconciliation: '.$op['relative']);
                    }
                } else need($op['state']==='confirmed' && $now===($op['post']??null),
                    'Changed/unknown residual preserved: '.$op['relative']);
                if ($op['before']===null) need(unlink($op['dest']),'Recovery deletion refused');
                elseif(isset($op['quarantine']) && (file_exists($op['quarantine'])||is_link($op['quarantine']))) {
                    need($this->provedRemoval($op,$now),'Unproven removal quarantine retained for reconciliation');
                    need($this->promote($op['quarantine'],$op['dest']),'Recovery rename failure');
                    need(sameFileState($op['dest'])===$op['before'],'Restored file identity mismatch');
                } else {
                    $saved=$j['backup'].'/file-'.$i;
                    need(digest($saved)===$op['before']['hash'],'Backup drift');
                    $tmp=$op['dest'].'.recover-'.$j['attempt']; need(!file_exists($tmp),'Recovery temp collision');
                    need(copy($saved,$tmp) && digest($tmp)===$op['before']['hash'],'Recovery copy failure');
                    need(chmod($tmp,$op['before']['mode']),'Cannot restore target permissions');
                    need(rename($tmp,$op['dest']),'Recovery rename failure');
                }
                $op['state']='recovered'; $this->save($j); unset($op);
            }
            unset($op); // End any reference retained by a skipped recovery entry.
            foreach ($j['operations'] as $op) need((sameFileState($op['dest'])['hash']??null)===($op['before']['hash']??null),'Recovery content mismatch');
            $this->cleanupTemps($j); $this->controls(); $this->own($j);
            atomic($this->c['current'].'/release.json',file_get_contents($j['backup'].'/release.json'));
            if(is_file($j['backup'].'/build-manifest.json'))atomic($this->c['current'].'/build-manifest.json',file_get_contents($j['backup'].'/build-manifest.json'));
            elseif(is_file($this->c['current'].'/build-manifest.json'))unlink($this->c['current'].'/build-manifest.json');
            need($this->baseline()['files']===$j['old_manifest']['files'],'Recovered manifest mismatch');
            $this->hook('smoke',['project'=>$this->c['project'],'action'=>'recovery','attempt'=>$j['attempt']]);
            $j['state']='recovered'; $this->save($j); $this->own($j); need(unlink($this->marker()),'Cannot release recovered lock');
            return ['state'=>'recovered','database_restored'=>false];
        } catch (\Throwable $e) {
            $j['state']=$j['state']==='validated'?'validated':'blocked'; $j['events'][]=['at'=>time(),'error'=>$e->getMessage()]; $this->save($j); throw $e;
        }
    }
}
