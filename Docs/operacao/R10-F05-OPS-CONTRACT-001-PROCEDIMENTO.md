# R10-F05-OPS-CONTRACT-001 | PROCEDIMENTO DE TRANSIÇÃO DO CONTRATO `rumo10-discipline-f05-v1`

- **Versão:** G1-C5 (Correção residual: integridade semântica integral da telemetria F01, delimitação literal de schema no GRANT com `partial_revokes`, inventário administrativo MySQL fail-closed e procedimento Docker segregado)
- **Publisher G3 preservado:** `9.1.0-consolidated / v9.1.0-01b39cb` (`01b39cb270f965b7c4f4caa1fa0a8ed0694617ac`, zero alterações em `publisher/lib/`)
- **Runtime funcional preservado:** `7cf2dd8c447cc3dc9ddb8728a0a146d7b1ca80ed` (229 caminhos intactos)
- **Contratos envolvidos:** `rumo10-development-v3` (preservado) + `rumo10-discipline-f05-v1` (novo)

---

## 1. Inventário exato de workflow, produtor confiável e pins

| Componente | Referência / Hash Atual (`main`) | Referência / Hash Candidato (`feat/r10-f05-ops-contract-001`) |
|---|---|---|
| **Workflow oficial** | `.github/workflows/production-consolidated.yml` | `.github/workflows/production-consolidated.yml` |
| **SHA-256 canônico (LF) do workflow** | `f810a72bba7927d21f157306b81b3f746879e19b0c1e68af1b98766dc3707a52` | `50982c44662a675282646b1d6a46d02763e01ad00d92a40b70ccc448b2866168` |
| **Referência `trusted` do produtor** | `bb654298f52df1e18cc2cef908b545981fad1e9b` | `f8d94f6f35b43e378606aecde88067e6cc87ae7b` |
| **Produtor (`publisher/bin/main-release.py`)** | *(baseline main)* | `d27348d3115f116540a3181f7c1d86f1b6f41a9863418e2bb11b1a8df9c221cf` |
| **Fachada oracle (`f05-writer-oracle.php`)** | *(inexistente)* | `a2daf34153259626a26c4888d54952b50a0bb0bff026e1c8c63763712079a083` |
| **Supervisor confiável (`f05-oracle-supervisor.php`)** | *(inexistente)* | `15d095fa1d1a4fa5837974b441ef640b67aeb9d44755246f2db157bbd184cd14` |
| **Worker isolado (`f05-oracle-worker.php`)** | *(inexistente)* | `99c60b35f0e4c7f93a21f6b36602998b33a48e03a77d5e243178f334ddfb901c` |
| **Fixtures sintéticas (`f05-saves.json`)** | *(inexistente)* | `5ffa60edb82ed65fd527a9dd4d686f5a18605603fa7f8a254c0239d8849e11d7` |
| **Manifesto schema/aux (`f05-aux-manifest.json`)** | *(inexistente)* | `b68cf021911fa2e732511534c8f868fe6a93a714d2a89669c47d35f722839abd` |

### Pins privados a reconciliar futuramente (NÃO alterados nesta missão)
1. **Perfil privado do Publisher (`rumo10.json`):**
   - `workflow_sha256`: atualizar para o SHA-256 final do `.github/workflows/production-consolidated.yml` integrado na `main`.
   - `data_contracts` e `baseline_data_contracts`: **MANTER a configuração genérica `data_contracts: ["rumo10-development-v3"]` e `baseline_data_contracts: ["rumo10-development-v3"]`** durante a primeira instalação F05 e para sucessores compatíveis, priorizando o contrato persistido automaticamente em `private/installed.json`.
   - **Proibido** adicionar `rumo10-discipline-f05-v1` a `data_contracts` mantendo `baseline_data_contracts` sem `rumo10-discipline-f05-v1`, pois isso inviabiliza o fluxo de recuperação do Publisher G3 (`Publisher.php:519-520`, `860-861`).
2. **Perfil privado do `LegacyFence` (`approved_active`):**
   - `repositories["rralvarez/rumo10"].approved_active[".github/workflows/production-consolidated.yml"].sha256`: reconciliar para o SHA-256 final do workflow na `main` (e `commit`, se `track_head` for `false`).

---

## 2. Fronteira efetiva de isolamento e integridade transacional (Unidades A e B)

1. **Isolamento efetivo por usuário distinto do SO (`ubuntu-latest`):**
   - O workflow oficial executa o produtor confiável com `--require-os-isolation --worker-user nobody`.
   - O **Supervisor confiável** (`f05-oracle-supervisor.php`) roda sob o UID do runner (`runner`), nunca carrega `app/bootstrap.php` nem código do candidato, e invoca o **Worker isolado** (`f05-oracle-worker.php`) via `sudo -n -u nobody -- env -i ...`.
   - Os arquivos confiáveis (`trusted/`), o staging somente leitura (`0555`/`0444`), o TAR e a área de saída exclusiva da tentativa (`0700`) pertencem ao UID do supervisor: o worker (`UID 65534 / nobody`) recebe `EACCES`/`EPERM` ao tentar escrever ou executar `chmod()`.
   - **Falha fechada (`fail-closed`):** quando `--require-os-isolation` está ativo e o mecanismo de UID distinto não está disponível (ou retorna UID 0 ou igual ao do supervisor), o supervisor aborta imediatamente (`exit 2`) sem emitir contrato nem artefato.
2. **Separação de credenciais MySQL, delimitação literal do schema e inventário fail-closed (P1-02 / G1-C5):**
   - `bootstrap_disposable_schema_trusted()` inicializa `001.sql..009-f01-canonical-telemetry.sql` e `seed_balance.php` **exclusivamente a partir da referência confiável `trusted/database/`**, verificando todos os 10 digests em `f05-aux-manifest.json`.
   - No job `artifact` (`ubuntu-latest`) e no procedimento Docker segregado (`publisher/tests/run-f05-docker-cert.sh`), o serviço `mysql:8.0` expõe o socket administrativo `0700` em `/tmp/r10-mysql-admin/mysqld.sock` e remove dinamicamente **todas** as contas não-sistema com `Host <> 'localhost'`.
   - O produtor cria a credencial DML efêmera (`f05_w_<nonce>@%`) com **delimitação literal do schema** (escapando `\`/`_`/`%` quando `@@partial_revokes = OFF`, impedindo correspondência wildcard com schemas vizinhos) e remove-a no `finally`.
   - `auditMysqlAccountInventory()` é estritamente **fail-closed**: qualquer erro (`1142`, visibilidade insuficiente ou estrutura inesperada) em `mysql.user`, `mysql.db`, `mysql.global_grants`, `mysql.role_edges`, `mysql.tables_priv`, `mysql.columns_priv`, `mysql.procs_priv` ou `@@partial_revokes` aborta imediatamente. `F05-13` e `main-release.py` exigem `inventory_complete=true`, `worker_schema_literal_ok=true`, `worker_grants_allowlist_ok=true`, `worker_db_catalog_allowlist_ok=true` e `isolation_nonce` vinculado.
3. **Integridade transacional (53 colunas / 4 fronteiras) e integridade semântica integral da telemetria F01 (P1-01 / G1-C5):**
   - `F05-09` captura todas as 53 colunas das 5 tabelas nas 4 fronteiras.
   - `F05-10` valida integralmente o estado operacional inicial (`estado='pendente'`, `tentativas=0`, `erro=NULL`, `projected_at_utc=NULL`, timestamps UTC, vínculos com `decisoes` e `respostas`) e **todos os campos projetados do envelope F01** (`matches`: `match_uid`, `mandante`, `visitante`, `gols_mandante`, `gols_visitante`, `temporada_numero`, `competicao_codigo`, `rodada_fase`, `modo_resolucao`, `batch_uid`, `sequencia_no_batch`, `engine_commit`; `appearances`: `appearance_uid`, `carreira_id`, `condicao_escalacao`, `minuto_entrada`, `minuto_saida`, `minutos_jogados`, `estado_participacao`, `nota_atuacao`; `events`: correspondência 1:1 de `event_uid`, `tipo_evento`, `sequencia_partida`, `minuto_jogo`, `dados_evento_json` com `log` e `sound_events`, sem duplicações ou omissões).

---

## 3. Distinção exata das responsabilidades contratuais e de recuperação (Unidade C)

1. **Rejeição por ausência de contrato (responsabilidade do Publisher G3):**
   - Após a primeira instalação F05, o G3 (`Publisher.php:746`) persiste `["rumo10-development-v3", "rumo10-discipline-f05-v1"]` em `private/installed.json`. Qualquer artefato subsequente no canal `main` que omita `rumo10-discipline-f05-v1` é rejeitado automaticamente por `Publisher.php:163-164`.
   - **Limitação explícita do G3:** o Publisher G3 **não detecta autonomamente** um writer antigo que declare falsamente `rumo10-discipline-f05-v1` no envelope; essa garantia de autenticidade semântica pertence exclusivamente ao **produtor confiável + supervisor/worker isolados** (que só emitem o contrato após aprovação dos 12 controles comportamentais sobre os bytes do payload).
2. **Rejeição semântica (responsabilidade do produtor confiável):**
   - O produtor `trusted/publisher/bin/main-release.py` rejeita qualquer writer anterior, regressão de multiplicidade (`ee52bbe`), regressão de encerramento, outbox `matches=[]`, mutação silenciosa em replay/versão obsoleta ou manipulação do supervisor/worker, sem gerar artefato elegível.
3. **Recuperação de instalação interrompida vs. recuperação posterior ao aceite:**
   - **Instalação interrompida antes do recibo (`installed.json`):** `Publisher::recover()` restaura o estado anterior a partir do journal sem gravar `rumo10-discipline-f05-v1` prematuramente.
   - **Recuperação posterior ao aceite (após primeira escrita F05):** não autorizar retorno ao writer pré-F05; aplicar exclusivamente **forward-compatible recovery** com sucessor comprovadamente compatível com `rumo10-discipline-f05-v1`.
4. **Classificação das provas:**
   - `publisher/tests/test-f05-g3-sandbox.php` é uma **suíte contratual da biblioteca G3 real com hooks simulados** (o Ensaio H usa arquivo JSON sintético em `storage/saves/`, não carreira real persistida em MySQL).
   - As provas independentes de recuperação real com banco MySQL e runtime completo foram obtidas e registradas nas entregas **G2-R2**, **G2-R3** e **AUD-001**.
5. **Promoção privada opcional (somente se decidida futuramente pela Coordenação):**
   - Somente após comprovar a identidade e a capacidade F05 da baseline efetivamente instalada, atualizar **simultaneamente** `data_contracts` e `baseline_data_contracts` para `["rumo10-development-v3", "rumo10-discipline-f05-v1"]`.

---

## 4. Sequência operacional autorizável (somente em janela futura autorizada)

Nenhuma das ações produtivas abaixo está autorizada na missão G1-C5:

1. Retenção da descoberta automática antes do merge.
2. Confirmação de ausência de publicador concorrente (`account_mutex` livre e nenhum `journal.json` em andamento).
3. Integração futuramente autorizada (PR/merge na `main` após aprovação da REAUD-002 e reauditoria independente da G1-C5).
4. Reconciliação dos pins do workflow (`workflow_sha256`) e do `LegacyFence` (`approved_active['.github/workflows/production-consolidated.yml']`).
5. Validação da CI oficial completa e do artefato exato.
6. Retenção dos dois bridges sem exceções.
7. Instalação pelo Publisher G3 (`9.1.0-consolidated`).
8. Confirmação do contrato `rumo10-discipline-f05-v1` persistido em `private/installed.json`.
9. Verificação da geração PHP ativa e exclusão dos writers antigos.
10. Readmissão controlada do tráfego.
11. Reconciliação final da disponibilidade pública.