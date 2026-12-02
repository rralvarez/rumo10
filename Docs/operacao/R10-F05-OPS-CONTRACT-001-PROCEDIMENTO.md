# R10-F05-OPS-CONTRACT-001 | PROCEDIMENTO DE TRANSIÇÃO DO CONTRATO `rumo10-discipline-f05-v1`

**Versão:** G1 (Implementação isolada para auditoria independente)  
**Publisher preservado:** `9.1.0-consolidated / v9.1.0-01b39cb` (zero alterações em `publisher/lib/`)  
**Contratos envolvidos:** `rumo10-development-v3` (preservado) + `rumo10-discipline-f05-v1` (novo)

---

## 1. Inventário exato de workflow, produtor e pins

| Componente | Referência / Hash Atual (`main`) | Referência / Hash Candidato (`feat/r10-f05-ops-contract-001`) |
|---|---|---|
| **Workflow oficial** | `.github/workflows/production-consolidated.yml` | `.github/workflows/production-consolidated.yml` |
| **SHA-256 canônico (LF) do workflow** | `f810a72bba7927d21f157306b81b3f746879e19b0c1e68af1b98766dc3707a52` | `91bc81c646a850ca022607b046cd3a9120806a793f33a0de66aabdce67406a55` |
| **Referência `trusted` do produtor** | `bb654298f52df1e18cc2cef908b545981fad1e9b` | `78d953e79d9a62c4ac6db3e8a7a50fad476afe3d` (pós-merge na `main`, atualizar para o SHA do merge ou commit promovido se a política exigir ancestralidade na `main`) |
| **SHA-256 canônico do oracle F05** | *(inexistente)* | `4021fee53bd1df91a27085f8dcba2aae1e8956f7cde7661190235b4856a049f2` (`publisher/tests/f05-writer-oracle.php`) |
| **SHA-256 canônico das fixtures F05** | *(inexistente)* | `5ffa60edb82ed65fd527a9dd4d686f5a18605603fa7f8a254c0239d8849e11d7` (`publisher/tests/f05-saves.json`) |

### Pins privados do Publisher G3 (NÃO alterados nesta missão — reconciliar somente mediante autorização específica)
1. **Perfil privado `rumo10.json` (Publisher):**
   - `workflow_sha256`: atualizar de `f810a72b...` para o SHA-256 final do `.github/workflows/production-consolidated.yml` promovido na `main`.
   - `data_contracts`: **MANTER `["rumo10-development-v3"]` ANTES da primeira instalação F05** (não exigir `rumo10-discipline-f05-v1` antecipadamente!). Após a primeira instalação F05 bem-sucedida, reconciliar para `["rumo10-development-v3", "rumo10-discipline-f05-v1"]`.
   - `baseline_data_contracts`: **NÃO** incluir `rumo10-discipline-f05-v1` se a baseline de rollback for pré-F05 (`47c77158`), garantindo que o Publisher G3 bloqueie rollback incompatível (`Publisher.php:519-520` e `860-861`) após a primeira escrita F05.
2. **Perfil privado do `LegacyFence` (`approved_active`):**
   - `repositories["rralvarez/rumo10"].approved_active[".github/workflows/production-consolidated.yml"].sha256`: atualizar para o SHA-256 final do workflow promovido na `main` (e `commit`, se `track_head` for `false`).

---

## 2. Mecanismo de vinculação e integridade de bytes

1. **Imutabilidade Git -> Tarball (`produce.py`):** `produce()` extrai o runtime diretamente de `git archive` do commit `source`, validando cada blob contra `git ls-tree` (`require_git_bytes`) e selando `release.json` + `release.tar.gz` (`package_sha256`).
2. **Verificação de evidência `compatibility` (`main-release.py`):** exige `/tmp/jobs.json` da tentativa exata (`run_id`, `run_attempt`, `head_sha`), com exatamente 1 job `compatibility` `completed/success` e zero steps `failure/cancelled/timed_out/skipped`.
3. **Verificação comportamental sobre os mesmos bytes do payload (`verify_f05_payload`):**
   - Valida SHA-256 canônico do `f05-writer-oracle.php` e `f05-saves.json` pinados no checkout `trusted`.
   - Extrai `release.tar.gz` em diretório temporário isolado, validando todos os digests de `release.json`.
   - Executa o oracle comportamental **diretamente contra os bytes extraídos de `release.tar.gz`**.
   - Re-verifica `sha256(release.tar.gz)` após o oracle.
   - Em caso de qualquer falha, remove `release.tar.gz` e `candidate.json` (`fail-closed`), impedindo emissão de artefato elegível.
   - Em caso de aprovação, emite `data_contracts: ["rumo10-development-v3", "rumo10-discipline-f05-v1"]` e `f05_contract_proof` vinculando `commit`, `run_id`, `run_attempt`, `package_sha256`, `oracle_sha256`, `fixtures_sha256`, `runtime_file_count` e `compatibility_job`.

---

## 3. Procedimento seguro de transição (ordem obrigatória de dependências)

1. **Fase 0 — Pré-requisito de auditoria:** conclusão da REAUD-002 sobre `feat/r10-f05-u1-discipline` (`7cf2dd8c`) e auditoria independente desta entrega `R10-F05-OPS-CONTRACT-001-G1`.
2. **Fase 1 — Promoção do produtor confiável e workflow na `main` (autorização específica):**
   - Integrar os arquivos de controle (`f05-writer-oracle.php`, `f05-saves.json`, `compatible-writers.php`, `main-release.py`, `.github/workflows/production-consolidated.yml`, `workflow-static.py`) juntamente com o runtime F05 aprovado (`7cf2dd8c`) na `main` (ou em dois passos: primeiro o produtor/oracle na `main` para fixar o SHA ancestral do `trusted`, depois o workflow pinado nele junto com o runtime F05).
   - **Nota sobre dependência:** não exigir `--require-f05-contract` enquanto o runtime da `main` ainda for `47c77158` (incompatível com F05), pois `main-release.py` rejeitará `47c77158` por design.
3. **Fase 2 — Reconciliação dos pins privados do Publisher e LegacyFence (sem exigir F05 ainda):**
   - Atualizar `workflow_sha256` no perfil privado do Publisher e `approved_active['.github/workflows/production-consolidated.yml']` no perfil privado do `LegacyFence` para o SHA-256 final do workflow na `main`.
   - Manter `data_contracts: ["rumo10-development-v3"]` no perfil privado antes da primeira instalação F05.
4. **Fase 3 — Instalação do primeiro pacote F05 e persistência automática em `installed.json`:**
   - O artefato da F05 carrega `data_contracts: ["rumo10-development-v3", "rumo10-discipline-f05-v1"]`, satisfazendo o requisito `rumo10-development-v3`.
   - Ao concluir a instalação, o Publisher G3 (`Publisher.php:746`) persiste automaticamente `data_contracts: ["rumo10-development-v3", "rumo10-discipline-f05-v1"]` em `private/installed.json`.
5. **Fase 4 — Trava definitiva contra downgrade e recuperação forward-compatible:**
   - A partir da gravação de `installed.json`, o Publisher G3 (`Publisher.php:163-164`) passa a exigir `rumo10-discipline-f05-v1` de **todo** artefato subsequente no canal `main`, bloqueando automaticamente qualquer downgrade para runtimes pré-F05 (`Missing data/writer compatibility: rumo10-discipline-f05-v1`).
   - Atualizar então `data_contracts` no perfil privado para `["rumo10-development-v3", "rumo10-discipline-f05-v1"]` e manter `baseline_data_contracts` sem `rumo10-discipline-f05-v1` (ou atualizar apenas quando houver baseline F05 homologada), bloqueando rollback destrutivo e exigindo **forward-compatible recovery** após a primeira escrita F05.
   - **Atenção ao canal `recovery-v8`:** o canal manual `recovery-v8` possui política separada (`Evidence::validate` exige autorização explícita `recovery_run_id`, `recovery_artifact_id`, `recovery_package_sha256` no perfil privado); após a primeira escrita F05, a Coordenação não deve autorizar recuperação V8 sem saneamento/restauração compatível de banco.
