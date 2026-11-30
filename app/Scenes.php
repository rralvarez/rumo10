<?php
declare(strict_types=1);
final class Scenes {
    public static function catalog(): array {
        static $all;if($all!==null)return $all;$all=[];
        foreach(require dirname(__DIR__).'/database/situations.php' as $id=>$s)$all[$id]=['id'=>$id,'stage'=>$s[0],'text'=>$s[1],'legacy'=>$s];
        foreach(json_decode(file_get_contents(dirname(__DIR__).'/database/scenes.json'),true,512,JSON_THROW_ON_ERROR) as $s)$all[$s['id']]=$s;
        foreach([1200=>'Você começa no banco. O treinador diz que pode chamar você para mudar o ritmo do jogo.',1201=>'A comissão planeja colocar você no segundo tempo e pede que fique pronto para entrar.'] as $id=>$text)$all[$id]=['id'=>$id,'stage'=>'pre_jogo','text'=>$text,'bench'=>true,'options'=>[['code'=>'apoio','text'=>'Apoiar quem começa jogando'],['code'=>'tatico','text'=>'Observar o adversário enquanto espera'],['code'=>'disciplina','text'=>'Seguir o aquecimento combinado'],['code'=>'reclamar','text'=>'Reclamar por ter ficado no banco']]];
        $metadata=json_decode(file_get_contents(dirname(__DIR__).'/database/scenes-legacy-metadata.json'),true,512,JSON_THROW_ON_ERROR);
        foreach($all as $id=>&$s){$s['module']=$metadata[$id]['module'];$s['family']=$metadata[$id]['family'];$s['blocked_context']=$metadata[$id]['blocked_context'];}unset($s);
        foreach(NarrativeCatalog::all() as $id=>$s){if(isset($all[$id]))throw new LogicException('ID narrativo colide com legado');$all[$id]=$s;}
        return $all;
    }
    public static function key(array $g): string {
        $minute=0;if($g['stage']==='partida')$minute=$g['matches'][Game::currentIndex($g)]['minute'];
        $base=$g['season'].':'.$g['round'].':'.$g['stage'].':'.$minute;
        $cid=(string)($g['competition_id']??'');
        return ($cid!=='' && $cid!=='legacy')?$base.':'.$cid:$base;
    }
    private static function matchesActiveKey(array $g,string $activeKey): bool {
        if($activeKey==='')return false;
        if($activeKey===self::key($g))return true;
        $minute=0;if(($g['stage']??'')==='partida')$minute=$g['matches'][Game::currentIndex($g)]['minute'];
        $legacyKey=$g['season'].':'.$g['round'].':'.$g['stage'].':'.$minute;
        return $activeKey===$legacyKey;
    }
    public static function eligible(array $g): array {
        if(!in_array($g['stage'],['treino','pre_jogo','partida','fim_semana'],true))return [];
        if($g['stage']==='partida') {
            $m=$g['matches'][Game::currentIndex($g)];
            if(!MatchParticipation::canActOnField($m))return [];
        }
        $pool=[];$context=NarrativeContext::values($g);
        foreach(self::catalog() as $id=>$s) {
            if($s['stage']!==$g['stage'])continue;
            if($id>=2000){if(NarrativeContext::allows($s,$g,$context))$pool[]=$id;continue;}
            if(!empty($s['blocked_context']))continue;
            if($g['stage']==='pre_jogo' && in_array($id,[6,1200,1201],true) && empty($context['bench']))continue;
            if($id===1051 && empty($context['team_results_bad']))continue;
            if($id===1075 && empty($context['last_performance_bad']))continue;
            if($g['stage']==='pre_jogo' && empty($context['related']) && in_array($id,[4,5,1050,1057,1059,1061,1062,1063,1068,1069,1073,1079,1081,1085,1089,1095,1096,1097],true))continue;
            if($g['stage']==='pre_jogo' && (bool)($s['bench']??($id===6))!==!empty($context['bench']))continue;
            if(in_array($id,[10,11],true))continue; // Não presumir patrocinador ou rival confirmado.
            if($g['stage']==='partida') {
                if($id===7 && ($m['minute']!==80 || $m['hg']!==$m['ag']))continue;
                if($id===8 && $m['minute']!==35)continue;
                if($id===9 && !array_filter($m['log'],fn($l)=>$l['minute']===$m['minute'] && str_contains($l['text'],'Gol adversário')))continue;
                if($id>=1100 && $id<=1124 && in_array($g['position'],['zagueiro','volante'],true))continue;
                if($id>=1125 && $id<=1139 && in_array($g['position'],['meia','ponta','centroavante'],true))continue;
                if($id===1143 && $g['states']['risco_lesao']<35)continue;
                if($id===1149 && $m['minute']<60)continue;
            }
            $pool[]=$id;
        }return $pool;
    }
    public static function isActivePreMatchSceneCompatible(array $g,array $active): bool {
        if(($g['stage']??'')!=='pre_jogo')return true;
        $impediment=class_exists('SquadStatus')?SquadStatus::checkAbsoluteImpediment($g):['blocked'=>false];
        $status=class_exists('SquadStatus')?SquadStatus::read($g):null;
        $effectivelyAvailable=!$impediment['blocked'] && ($status===null || !empty($status['available']));
        $effectivelyRelated=$effectivelyAvailable && ($status===null || !empty($status['related']));
        $id=(int)($active['id']??0);
        if(!$effectivelyRelated && in_array($id,[4,5,6,1200,1201,1050,1057,1059,1061,1062,1063,1068,1069,1073,1079,1081,1085,1089,1095,1096,1097],true))return false;
        if($id>=2000){
            $catalogScene=self::catalog()[$id]??null;
            $s=$active['snapshot']??$catalogScene;
            if($s){
                // Aplica o gating vigente do catálogo mesmo quando o snapshot antigo possui gating vazio
                if($catalogScene && !empty($catalogScene['gating'])){
                    $s['gating']=array_replace($s['gating']??[],$catalogScene['gating']);
                }
                $ctx=NarrativeContext::values($g);
                $ctx['available']=$effectivelyAvailable;
                $ctx['related']=$effectivelyRelated;
                if(!$effectivelyRelated){
                    $ctx['starter']=false;
                    $ctx['bench']=false;
                    $ctx['bench_confirmed']=false;
                }
                if(!NarrativeContext::allows($s,$g,$ctx))return false;
            }
        }
        return true;
    }
    public static function prepare(array &$g): void {
        $g['story_seed']??=bin2hex(random_bytes(16));$key=self::key($g);
        if(($g['stage']??'')==='pre_jogo' && class_exists('SquadStatus') && !empty($g['matches'])){
            try{$preIdx=Game::currentIndex($g);SquadStatus::revalidateBeforeMatch($g['matches'][$preIdx],$g);}catch(LogicException){SquadStatus::materialize($g);}
        }
        if($g['stage']==='partida' && !MatchParticipation::canActOnField($g['matches'][Game::currentIndex($g)])){unset($g['active_situation']);return;}
        if(($g['active_situation']['key']??'')!=='' && self::matchesActiveKey($g,(string)$g['active_situation']['key'])){
            if(($g['stage']??'')==='pre_jogo' && !self::isActivePreMatchSceneCompatible($g,$g['active_situation'])){
                $g['invalidated_active_situation']=['id'=>$g['active_situation']['id']??0,'key'=>$g['active_situation']['key'],'reason'=>'absolute_impediment'];
                unset($g['active_situation']);
            }else{return;}
        }
        $pool=self::eligible($g);
        if(!$pool && (!in_array($g['stage'],['treino','pre_jogo','partida','fim_semana'],true) || ($g['stage']==='partida' && empty(NarrativeContext::values($g)['on_field'])))){unset($g['active_situation']);return;}
        $selected=NarrativeSelection::select($g,$pool,self::catalog());$id=$selected['id'];
        $g['active_situation']=$selected+['key'=>$key];
        if($id>=2000 && !isset($g['active_situation']['snapshot']))$g['active_situation']['snapshot']=self::catalog()[$id];
    }
    public static function remember(array &$g,?array $s): void {
        if(!$s)return;$g['seen_situations'][$g['stage']][]=$s['id'];$g['seen_situations'][$g['stage']]=array_slice($g['seen_situations'][$g['stage']],-24);
        NarrativeSelection::remember($g,$s);
    }
    public static function current(array $g): ?array {
        if(($g['stage']??'')==='partida' && !MatchParticipation::canActOnField($g['matches'][Game::currentIndex($g)]))return null;
        $active=$g['active_situation']??null;if(!$active || !self::matchesActiveKey($g,(string)($active['key']??'')))return null;
        if(($g['stage']??'')==='pre_jogo' && !self::isActivePreMatchSceneCompatible($g,$active))return null;
        if($active['id']>=2000){
            $s=$active['snapshot']??(self::catalog()[$active['id']]??null);
            if(!$s)return null;
            $opts=$s['stage']==='partida'
                ?ActionResolution::options($s['options'],$s['id'])
                :array_map(static fn(array $opt)=>SceneConsequences::reconcileCatalogOption($opt,$s['stage'],$s['id']),$s['options']);
            return ['id'=>$s['id'],'text'=>$s['text'],'options'=>$opts,'bench'=>(bool)($s['gating']['bench']??false),'module'=>$s['module'],'family'=>$s['family']];
        }
        $s=self::catalog()[$active['id']];
        static $failures;$failures??=require dirname(__DIR__).'/database/scene-failures.php';
        if(isset($s['legacy'])) {
            $legacy=$s['legacy'];$options=[];
            foreach($legacy[2] as $i=>$o)$options[]=SceneConsequences::option(['text'=>$o[0],'effects'=>$o[1],'failure_text'=>$failures[$s['id']][$i],'action'=>match($s['id']){7=>['chute','passe','drible','social'][$i],9=>['drible','social','social','desarme'][$i],1=>$i===1?'chute':'social',2=>'passe',default=>'social'}],$s['stage'],$s['id'],$i);
        } else {
            $options=[];
            foreach($s['options'] as $i=>$o){$o['failure_text']??=$failures[$s['id']][$i]??null;$options[]=self::option($o,$s['stage'],$s['id'],$i);}
        }
        return ['id'=>$s['id'],'text'=>$s['text'],'options'=>$options,'bench'=>(bool)($s['bench']??($s['id']===6))];
    }
    private static function option(array $o,string $stage,int $id,int $index): array {
        $presets=[
            'passe'=>['passe',['passe'=>3,'energia'=>-3]],'chute'=>['chute',['finalizacao'=>3,'energia'=>-5]],
            'drible'=>['drible',['drible'=>3,'energia'=>-5,'risco_lesao'=>2]],'desarme'=>['desarme',['desarme'=>3,'energia'=>-4]],
            'tecnica'=>['social',['passe'=>2,'foco'=>3,'energia'=>-3]],'tatico'=>['social',['visao_jogo'=>2,'posicionamento'=>2,'foco'=>3]],
            'posicionamento'=>['social',['posicionamento'=>3,'ritmo_jogo'=>2]],'visao'=>['social',['visao_jogo'=>3,'foco'=>3]],
            'forca'=>['social',['forca'=>3,'energia'=>-6]],'resistencia'=>['social',['resistencia'=>3,'energia'=>-6]],
            'velocidade'=>['social',['velocidade'=>3,'energia'=>-6,'risco_lesao'=>2]],
            'recuperar'=>['social',['energia'=>8,'risco_lesao'=>-4]],'apoio'=>['social',['entrosamento'=>6,'moral_pessoal'=>3]],
            'liderar'=>['social',['lideranca'=>5,'entrosamento'=>3,'energia'=>-2]],'disciplina'=>['social',['foco'=>5,'confianca_treinador'=>3]],
            'imprensa'=>['social',['confianca_imprensa'=>5,'apoio_torcida'=>3]],'lazer'=>['social',['moral_pessoal'=>5,'energia'=>5]],
            'ousar'=>['social',['confianca'=>6,'energia'=>-7,'risco_lesao'=>3]],'reclamar'=>['social',['confianca'=>3,'confianca_treinador'=>-6,'risco_polemica'=>5]],
            'social'=>['social',['foco'=>3,'entrosamento'=>3]],
        ];
        [$action,$effects]=$presets[$o['code']]??throw new LogicException('Alternativa sem mecânica.');
        $effects=$o['effects']??$effects;
        if($stage==='partida' && in_array($action,['passe','chute','drible','desarme'],true))$effects=[];
        $success=$o['success_text']??match($o['code']){
            'passe'=>$stage==='partida'?($o['text']==='Pedir a tabela'?'Você toca para o companheiro, recebe a devolução e ganha espaço à frente.':'Seu passe chega ao companheiro e mantém a jogada em movimento.'):'Você acerta a força e a direção dos passes no exercício.',
            'chute'=>$stage==='partida'?'Seu chute vence o goleiro.':'Você acerta o movimento e melhora a precisão dos chutes.',
            'drible'=>$stage==='partida'?'Você passa pelo marcador e ganha espaço para continuar a jogada.':'Você mantém o controle da bola nas mudanças de direção.',
            'desarme'=>$stage==='partida'?'Você acerta o tempo do bote e recupera a bola.':'Você chega à bola no momento certo durante o exercício.',
            'tecnica'=>'Você ajusta o toque e mantém o controle da bola durante o exercício.',
            'tatico'=>'Você identifica o ajuste tático e entende como aplicá-lo na movimentação.',
            'posicionamento'=>'Você ocupa o espaço a tempo e mantém a distância necessária.',
            'visao'=>'Você percebe o movimento e identifica a melhor opção antes de decidir.',
            'forca'=>'Você mantém a postura e completa a série de força prevista.',
            'resistencia'=>'Você mantém a intensidade até o fim da atividade.',
            'velocidade'=>'Você coordena as arrancadas e sustenta o ritmo do exercício.',
            'recuperar'=>'Você cuida da recuperação sem forçar o corpo.','apoio'=>'Sua disposição para ajudar é acolhida.','liderar'=>'Você organiza a proposta e deixa claro como pretende ajudar.','disciplina'=>'Você mantém o foco e faz o que combinou.','reclamar'=>'Você é ouvido, mas a reclamação desgasta sua relação com o treinador.','ousar'=>'Tomar a iniciativa aumenta sua confiança.','imprensa'=>'Sua mensagem esclarece sua posição sem ampliar a discussão.','lazer'=>'Você consegue relaxar durante a pausa.','social'=>'Você comunica sua decisão e evita um mal-entendido.',default=>throw new LogicException('Alternativa sem resposta de sucesso.')};
        $failure=$o['failure_text']??match($o['code']) {
            'passe'=>$stage==='partida'?'Você erra a direção do passe e a bola não chega ao companheiro.':'Você erra a força dos passes e não consegue repetir o movimento com precisão.',
            'chute'=>$stage==='partida'?'Você pega mal na bola e o chute sai sem a precisão que precisava.':'Os chutes saem imprecisos e você termina o exercício sem acertar o movimento.',
            'drible'=>$stage==='partida'?'O marcador acompanha seu movimento e fecha o caminho do drible.':'Você perde o controle da bola nas mudanças de direção e não acerta a sequência.',
            'desarme'=>$stage==='partida'?'Você chega atrasado no bote e não consegue tirar a bola do adversário.':'Você erra o tempo do bote e não consegue antecipar a bola no exercício.',
            'tecnica'=>'Você não ajusta o toque na bola e continua errando o movimento.',
            'tatico'=>'Você termina a análise sem entender como aplicar o ajuste na próxima jogada.',
            'posicionamento'=>'Você erra a distância que precisava manter e não consegue ocupar o espaço a tempo.',
            'visao'=>'Você não identifica o detalhe que precisava observar para decidir melhor.',
            'forca'=>'Você perde a postura durante o exercício e não consegue trabalhar a força como planejou.',
            'resistencia'=>'Você se cansa antes de manter a intensidade prevista para a atividade.',
            'velocidade'=>'Você perde o ritmo nas arrancadas e não consegue sustentar a velocidade.',
            'recuperar'=>'Você termina a pausa ainda cansado, sem a sensação de recuperação que buscava.',
            'apoio'=>'Sua tentativa de ajudar não esclarece o que a outra pessoa precisava, e a conversa termina sem resolver isso.',
            'liderar'=>'Você não consegue explicar sua orientação com clareza, e o grupo fica sem saber como seguir.',
            'disciplina'=>'Você se distrai e termina sem organizar o que precisava fazer. Isso abala sua confiança.',
            'imprensa'=>'Sua mensagem dá margem a outra interpretação e não esclarece o que você queria dizer.',
            'lazer'=>'Você continua pensando nos compromissos e não consegue relaxar durante a folga.',
            'ousar'=>'Você se precipita e não consegue executar o que tinha em mente. A tentativa abala sua confiança.',
            'reclamar'=>'A reclamação não muda a situação e a conversa termina mais tensa.',
            'social'=>$stage==='partida'?'Você hesita ao ajustar a movimentação e a marcação fecha o espaço que pretendia usar.':'Você não consegue explicar sua ideia com clareza, e a conversa termina sem um acordo.',
            default=>throw new LogicException('Alternativa sem resposta de falha.'),
        };
        $choice=['text'=>$o['text'],'code'=>$o['code'],'action'=>$action,'effects'=>$effects,'success_text'=>$success,'failure_text'=>$failure];
        if(isset($o['effects']))$choice['custom_effects']=true;
        return SceneConsequences::option($choice,$stage,$id,$index);
    }
}
