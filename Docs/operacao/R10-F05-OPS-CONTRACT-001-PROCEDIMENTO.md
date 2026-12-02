# R10-F05-OPS-CONTRACT-001 | PROCEDIMENTO DE TRANSIÇÃO DO CONTRATO `rumo10-discipline-f05-v1`

- **Versão:** G1-C1 (Correção focal para reauditoria independente)
- **Publisher G3 preservado:** `9.1.0-consolidated / v9.1.0-01b39cb` (`01b39cb270f965b7c4f4caa1fa0a8ed0694617ac`, zero alterações em `publisher/lib/`)
- **Runtime funcional preservado:** `7cf2dd8c447cc3dc9ddb8728a0a146d7b1ca80ed` (229 caminhos intactos)
- **Contratos envolvidos:** `rumo10-development-v3` (preservado) + `rumo10-discipline-f05-v1` (novo)

---

## 1. Inventário exato de workflow, produtor confiável e pins

| Componente | Referência / Hash Atual (`main`) | Referência / Hash Candidato (`feat/r10-f05-ops-contract-001`) |
|---|---|---|
| **Workflow oficial** | `.github/workflows/production-consolidated.yml` | `.github/workflows/production-consolidated.yml` |
| **SHA-256 canônico (LF) do workflow** | `f810a72bba7927d21f157306b81b3f746879e19b0c1e68af1b98766dc3707a52` | `0dfe68ad73b800cccbab364e9909502e59fcda82d1b3008b419bb85b708bf9cf` |
| **Referência `trusted` do produtor** | `bb654298f52df1e18cc2cef908b545981fad1e9b` | `f9d18403eddf2edecd05dd8f95c7fc3404606b01` |
| **Produtor (`publisher/bin/main-release.py`)** | *(baseline main)* | `49ef9eeca5cfa18c04dcd7d02e68ef7b66a418e0d0c7c620c0c9273254a03bf0` |
| **Fachada oracle (`f05-writer-oracle.php`)** | *(inexistente)* | `a2daf34153259626a26c4888d54952b50a0bb0bff026e1c8c63763712079a083` |
| **Supervisor confiável (`f05-oracle-supervisor.php`)** | *(inexistente)* | `99f0a594194c443fff3d6bb7deebbe1eb6e853331dd247c32049e9300274b563` |
| **Worker isolado (`f05-oracle-worker.php`)** | *(inexistente)* | `7950ce24647ca0e05b8191f7d2c33629d52f61c6efddc80ef095ea8f4ae78e40` |
| **Fixtures sintéticas (`f05-saves.json`)** | *(inexistente)* | `5ffa60edb82ed65fd527a9dd4d686f5a18605603fa7f8a254c0239d8849e11d7` |
| **Manifesto auxiliar (`f05-aux-manifest.json`)** | *(inexistente)* | `da5fb5222a73fb4854492408b0aaac20b15e6db67858fcd2cd7f6af0fc478b55` |

### Pins privados a reconciliar futuramente (NÃO alterados nesta missão)
1. **Perfil privado do Publisher (`rumo10.json`):**
   - `workflow_sha256`: atualizar para o SHA-256 final do `.github/workflows/production-consolidated.yml` integrado na `main`.
   - `data_contracts` e `baseline_data_contracts`: **MANTER a configuração genérica `data_contracts: ["rumo10-development-v3"]` e `baseline_data_contracts: ["rumo10-development-v3"]`** durante a primeira instalação F05 e para sucessores compatíveis, **priorizando o contrato persistido automaticamente em `private/installed.json`** (Seção 3).
   - **Proibido** adicionar `rumo10-discipline-f05-v1` a `data_contracts` mantendo `baseline_data_contracts` sem `rumo10-discipline-f05-v1`, pois isso inviabiliza o fluxo de recuperação do Publisher G3 (`Publisher.php:519-520`, `860-861`).
2. **Perfil privado do `LegacyFence` (`approved_active`):**
   - `repositories["rralvarez/rumo10"].approved_active[".github/workflows/production-consolidated.yml"].sha256`: reconciliar para o SHA-256 final do workflow na `main` (e `commit`, se `track_head` for `false`).

---

## 2. Modelo de confiança, fronteiras de isolamento e limitações (P1-02)

1. **Separação de processos e privilégios:**
   - O **Produtor confiável** (`trusted/publisher/bin/main-release.py`) verifica os digests canônicos (LF) do supervisor, worker, fixtures e manifesto auxiliar antes de qualquer execução, e opera em área de saída exclusiva por tentativa (`.attempt-<run_id>-<run_attempt>-<nonce>`), promovendo `release.tar.gz` e `candidate.json` somente após aprovação integral dos 12 controles.
   - O **Supervisor confiável** (`f05-oracle-supervisor.php`) **nunca carrega `app/bootstrap.php` nem qualquer arquivo do runtime candidato** no próprio processo. Monta um staging isolado e somente leitura (`0444`/`0555` em POSIX) contendo exclusivamente os bytes extraídos de `release.tar.gz` + os 2 arquivos auxiliares verificados criptograficamente (`database/player-catalog.json` e elenco de `São Caetano-SP`, nunca incluídos no tarball produtivo de 229 caminhos).
   - O **Worker isolado** (`f05-oracle-worker.php`) executa em subprocesso com **ambiente sanitizado** (sem `GH_TOKEN`, `GITHUB_TOKEN`, credenciais produtivas ou caminhos da saída do produtor), timeout rígido (`60s`) e protocolo JSON de observações brutas. O worker não realiza asserções nem certifica aprovação.
   - **Auditoria independente em MySQL descartável:** o supervisor abre sua própria conexão PDO ao banco sintético isolado (`rumo_compatible_synthetic` / `rumo10_disposable_*`) para validar o conteúdo semântico integral de `rumo10_carreiras`, `rumo10_universos`, `rumo10_decisoes`, `rumo10_f01_respostas` e `rumo10_f01_outbox` (exigindo `matches[]` não vazio, aparência `SENT_OFF`, imutabilidade pós-replay/versão obsoleta e ausência de duplicações).
2. **Limitações honestas do modelo de isolamento:**
   - Em runners padrão (sem containers aninhados ou isolamento de usuário OS distinto entre supervisor e worker), o worker compartilha o mesmo UID do runner que o supervisor; o isolamento é reforçado por separação de processo, staging somente leitura, sanitização de ambiente, verificação de digest antes/depois e auditoria independente em banco descartável, mas **não constitui contenção absoluta contra código deliberadamente hostil** (por ex., exploits de kernel ou escrita em caminhos arbitrários graváveis pelo mesmo UID fora do staging).

---

## 3. Política de contratos em `installed.json` e promoção reconciliada (P1-03)

1. **Prioridade ao contrato persistido em `private/installed.json`:**
   - Na primeira instalação F05 com configuração privada genérica (`data_contracts: ["rumo10-development-v3"]`, `baseline_data_contracts: ["rumo10-development-v3"]`), o pacote F05 declara `["rumo10-development-v3", "rumo10-discipline-f05-v1"]`.
   - Ao concluir a instalação, o Publisher G3 (`Publisher.php:746`) persiste automaticamente `data_contracts: ["rumo10-development-v3", "rumo10-discipline-f05-v1"]` em `private/installed.json`.
   - A partir desse momento, `Publisher.php:163-164` exige `rumo10-discipline-f05-v1` de **todo** artefato subsequente no canal `main`, bloqueando automaticamente qualquer omissão do contrato ou downgrade para writer pré-F05 (`Missing data/writer compatibility: rumo10-discipline-f05-v1`), **sem quebrar a recuperação** de tentativas interrompidas.
   - Sucessores efetivamente compatíveis com F05 instalam normalmente mantendo a configuração privada genérica.
2. **Eventual promoção adicional para a configuração privada (somente se decidida futuramente pela Coordenação):**
   - Pré-requisito 1: comprovar a identidade da baseline efetivamente instalada em produção (commit/digest F05 confirmado em `installed.json` e no diretório `current`).
   - Pré-requisito 2: comprovar a capacidade comportamental F05 dessa baseline (12/12 controles).
   - Pré-requisito 3: atualizar **simultaneamente e de forma reconciliada** `data_contracts` **e** `baseline_data_contracts` para `["rumo10-development-v3", "rumo10-discipline-f05-v1"]` (somente quando o snapshot de baseline/recovery for comprovadamente F05).
   - Efeito: preserva instalação de sucessores compatíveis, não autoriza retorno ao writer pré-F05 e não enfraquece nem quebra as condições de recuperação do Publisher G3.
3. **Distinção obrigatória de recuperação:**
   - **Recuperação de tentativa interrompida antes do recibo (`installed.json`):** executa `recover()` sobre o journal da tentativa interrompida, preservando a integridade do estado anterior sem gravar o contrato F05 prematuramente.
   - **Recuperação após a primeira escrita F05 (aceite consolidado):** **não** utilizar rollback para writer pré-F05; aplicar exclusivamente **forward-compatible recovery** com pacote comprovadamente compatível com `rumo10-discipline-f05-v1`, preservando saves e registros F01.

---

## 4. Sequência operacional autorizável (somente em janela futura autorizada)

Nenhuma das ações produtivas abaixo está autorizada na missão G1-C1:

1. Retenção da descoberta automática (Cron/pull) antes do merge.
2. Confirmação de ausência de publicador concorrente (`account_mutex` livre e nenhum `journal.json` em andamento).
3. Integração futuramente autorizada (PR/merge na `main` após aprovação da REAUD-002 e auditoria independente da G1-C1).
4. Reconciliação dos pins do workflow (`workflow_sha256` no perfil privado) e do `LegacyFence` (`approved_active['.github/workflows/production-consolidated.yml']`).
5. Validação da CI oficial completa (`syntax`, `regression`, `compatibility`, `publisher-safety`, `rumo10-ci-gate`, `artifact`) e do artefato exato (`candidate.json`, `release.tar.gz`, `data_contracts` contendo `rumo10-discipline-f05-v1`).
6. Retenção dos dois bridges (manutenção/drain) sem exceções.
7. Instalação pelo Publisher G3 (`9.1.0-consolidated`).
8. Confirmação do contrato `rumo10-discipline-f05-v1` persistido em `private/installed.json`.
9. Verificação da geração PHP ativa e exclusão completa dos writers antigos em execução.
10. Readmissão controlada do tráfego.
11. Reconciliação final da disponibilidade pública e reativação monitorada da descoberta automática.
