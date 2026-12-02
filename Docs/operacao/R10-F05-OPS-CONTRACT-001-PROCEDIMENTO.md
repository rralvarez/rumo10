# R10-F05-OPS-CONTRACT-001 | PROCEDIMENTO DE TRANSIÇÃO DO CONTRATO `rumo10-discipline-f05-v1`

- **Versão:** G1-C2 (Complementação focal do isolamento efetivo, integridade transacional e precisão G3)
- **Publisher G3 preservado:** `9.1.0-consolidated / v9.1.0-01b39cb` (`01b39cb270f965b7c4f4caa1fa0a8ed0694617ac`, zero alterações em `publisher/lib/`)
- **Runtime funcional preservado:** `7cf2dd8c447cc3dc9ddb8728a0a146d7b1ca80ed` (229 caminhos intactos)
- **Contratos envolvidos:** `rumo10-development-v3` (preservado) + `rumo10-discipline-f05-v1` (novo)

---

## 1. Inventário exato de workflow, produtor confiável e pins

| Componente | Referência / Hash Atual (`main`) | Referência / Hash Candidato (`feat/r10-f05-ops-contract-001`) |
|---|---|---|
| **Workflow oficial** | `.github/workflows/production-consolidated.yml` | `.github/workflows/production-consolidated.yml` |
| **SHA-256 canônico (LF) do workflow** | `f810a72bba7927d21f157306b81b3f746879e19b0c1e68af1b98766dc3707a52` | `3e8083986efaa7f15a2444451d1a9d78ba2363d79ed3dd3f099944fe8c88d6a2` |
| **Referência `trusted` do produtor** | `bb654298f52df1e18cc2cef908b545981fad1e9b` | `d66bbc1ae910f8afd337a886677fd0bc6ee7848e` |
| **Produtor (`publisher/bin/main-release.py`)** | *(baseline main)* | `378a101b118622ecc0fa0a48a646968e9f917a2188572b302002330d46c68cd6` |
| **Fachada oracle (`f05-writer-oracle.php`)** | *(inexistente)* | `a2daf34153259626a26c4888d54952b50a0bb0bff026e1c8c63763712079a083` |
| **Supervisor confiável (`f05-oracle-supervisor.php`)** | *(inexistente)* | `d3b52558adeea8a251854b6a959b9d7abcaab78340927de98e7d77f961466b1c` |
| **Worker isolado (`f05-oracle-worker.php`)** | *(inexistente)* | `8f10e9b3bd067f9a9ae4f649c0a5456b0b563b25c99cd930e08c654bbe616cba` |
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
2. **Separação de credenciais MySQL (A2) e bootstrap confiável (A3):**
   - `bootstrap_disposable_schema_trusted()` inicializa `001.sql..009-f01-canonical-telemetry.sql` e `seed_balance.php` **exclusivamente a partir da referência confiável `trusted/database/`**, verificando todos os 10 digests em `f05-aux-manifest.json` — zero código do pacote candidato é executado no bootstrap.
   - O produtor cria um usuário MySQL efêmero de privilégio mínimo (`f05_w_<nonce>@127.0.0.1`) com **apenas** `SELECT, INSERT, UPDATE, DELETE ON <disposable_db>.*` (DDL e `mysql.*` negados com `1142 Command denied`) e remove o usuário no `finally`.
3. **Integridade transacional controlada por fases (Unidade B):**
   - O supervisor orquestra o worker em fases (`pure`, `mysql-init`, `mysql-replay`, `mysql-stale`, `mysql-reload`) e captura **diretamente via conexão PDO independente** snapshots completos de todas as 5 tabelas (`rumo10_carreiras`, `rumo10_universos`, `rumo10_decisoes`, `rumo10_f01_outbox`, `rumo10_f01_respostas`) após cada fronteira, comparando conteúdo integral e hashes canônicos (nunca confiando em hashes ou contagens informados pelo worker).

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

Nenhuma das ações produtivas abaixo está autorizada na missão G1-C2:

1. Retenção da descoberta automática antes do merge.
2. Confirmação de ausência de publicador concorrente (`account_mutex` livre e nenhum `journal.json` em andamento).
3. Integração futuramente autorizada (PR/merge na `main` após aprovação da REAUD-002 e reauditoria independente da G1-C2).
4. Reconciliação dos pins do workflow (`workflow_sha256`) e do `LegacyFence` (`approved_active['.github/workflows/production-consolidated.yml']`).
5. Validação da CI oficial completa e do artefato exato.
6. Retenção dos dois bridges sem exceções.
7. Instalação pelo Publisher G3 (`9.1.0-consolidated`).
8. Confirmação do contrato `rumo10-discipline-f05-v1` persistido em `private/installed.json`.
9. Verificação da geração PHP ativa e exclusão dos writers antigos.
10. Readmissão controlada do tráfego.
11. Reconciliação final da disponibilidade pública.