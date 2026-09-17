# Task T11 — Backup na nuvem (2/3): backup por projeto (gerados + manifesto)

> **Depende de:** T10 (conta Google + `CloudStorageProvider`) · **Item do
> pedido:** "cada projeto terá seu próprio [backup]... poderia ser o Google
> Drive" · **Tamanho:** G

## Objetivo

Backup **por projeto** no Drive da conta conectada, na pasta
`fishDub/projetos/<projeto>/`:

- **O que sobe** (decisão do dono, cota 15 GB): artefatos **gerados** — MP3
  dos clips, legendas/transcrições (srt/json), exports (mixdown/trilha/
  vídeo), capas — + **`manifest.json`** com o estado do projeto
  (projeto/capítulos/trilhas/clips serializados).
- **O que NÃO sobe** por padrão: vídeo original (GB), FLAC extraído e stems
  (WAV integral). Opção **por projeto**: incluir o vídeo original.
- **Incremental**: só sobe o que mudou (checksum md5 + mtime); tombstones
  para arquivos apagados localmente (remove do Drive).
- **Restauração de projeto**: baixar o backup de um projeto de volta para
  as pastas locais (mesma máquina ou máquina nova com a base restaurada na
  T12).

## Decisões

| Questão | Decisão |
|---|---|
| Gatilho | Botão **"Fazer backup agora"** no projeto + flag opcional `auto_backup` por projeto: ao concluir qualquer job de geração/export do projeto, enfileira backup incremental. |
| Estado do backup | Nova tabela `project_backups` (1:1 com projeto): `status` (idle|running|failed|ready), `last_backup_at`, `error`, `include_original_video` (bool, default false), `auto_backup` (bool, default false). |
| Controle de arquivos | Nova tabela `project_backup_files`: `project_backup_id`, `local_path` (relativo ao disk `public`), `cloud_file_id`, `checksum` (md5), `size_bytes`, `uploaded_at`, `deleted_at` (tombstone). Fonte de verdade do "o que já está na nuvem" — evita re-upload e permite apagar lixo. |
| Manifesto | `manifest.json` na raiz da pasta do projeto no Drive: `{version, generated_at, project{id,name,description}, chapters[{...tracks[{...clips[...]}]}], files[{local_path, checksum, size}]}`. Gerado por serializador dedicado (`App\Services\Cloud\ProjectManifest`), **com ids locais preservados** (restaura na mesma máquina/bases T12). |
| Vídeo original | Sobem `original_video_path` (+ FLAC extraído) quando `include_original_video = true`; senão o manifesto marca os campos como `null` com nota `not_backed_up`. Stems/FLAC de sessão ficam de fora nesta versão. |
| Conflito de cota | Erro de quota (403 `storageQuotaExceeded`) vira `status=failed` com `error` amigável na UI (linha "cota do Drive cheia") — não tenta apagar nada por conta própria. |
| Concilição | Arquivos locais ausentes mas presentes no `project_backup_files` (sem tombstone) são **apagados do Drive** no próximo backup (tombstone aplicado); nada é apagado fora do que o próprio app subiu (lista vem da tabela, não de listagem do Drive). |

## Contexto do projeto (verificado 15/09/2026)

- **Artefatos e paths** (disk `public` = `storage/app/public`; no desktop a
  rota `storage.public` serve sem symlink):
  clips `projects/{p}/chapters/{c}/audio/*.mp3`
  (`app/Jobs/GenerateClipAudio.php:108-111`); exports
  `projects/{p}/chapters/{c}/exports/*` (`MixdownChapterAudio.php:91-93`,
  `ExportTrackAudio.php:85-88`, `ExportChapterVideo.php:144-146`);
  legendas/transcrições `projects/{p}/chapters/{c}/{subtitles|
  transcriptions}` (`TrackController.php:329`,
  `TranscribeChapterAudio.php:97-99`); capas `covers`
  (`ProjectController.php:83`); vídeo original `video/{p}-{slug}/*`
  (`ChapterController.php:319-323`).
- **Models/relações**: `Project hasMany chapters` → `Chapter hasMany tracks`
  → `Track hasMany clips` (colunas em
  `database/migrations/2026_08_18_2300{03,06,07,08}*`).
- **Exceção fora do disk**: TTS ad-hoc grava em `storage/app/tmp/*` via
  `storage_path('app/'.$path)` (`GenerateTtsAudio.php:114-118`) — arquivos
  temporários, **não entram** no backup.
- **Job padrão a copiar**: `app/Jobs/MixdownChapterAudio.php` (model de
  status, workdir tmp, `timeout`, try/catch/finally, `failed()`).
- **Provider de nuvem**: `App\Services\Cloud\CloudStorageManager` (T10) —
  `provider()` null quando desconectado; as ações de backup devem falhar
  amigável (`message_key`) nesse caso.
- **Ganchos de auto-backup**: todos os jobs de artefatos terminam
  atualizando a linha de status (`ClipGeneration`/`ChapterExport`/
  `TrackExport`) — o `finally`/fim de cada job é o ponto de dispatch do
  backup (quando `auto_backup` e projeto com backup configurado).
- **UI de projeto**: `resources/js/Pages/Projects/Index.tsx` e `Show.tsx`
  (cards do projeto — local do indicador e do botão).

## Escopo

### 1. Migrações

- `create_project_backups_table` (campos acima; `unique(project_id)`).
- `create_project_backup_files_table` (índice
  `['project_backup_id','local_path']`).

### 2. PHP

- `App\Services\Cloud\ProjectManifest` — serializa projeto→manifest (array)
  e restaura (aplicar manifest + arquivos nos paths locais).
- `App\Jobs\BackupProjectToCloud` — job (padrão do
  `MixdownChapterAudio`): monta lista de arquivos elegíveis (clips,
  legendas, exports, capa[, vídeo original]), calcula checksum, sobe
  novos/alterados via `CloudStorageProvider::uploadStream`, escreve
  `manifest.json` por cima, aplica tombstones, atualiza
  `project_backups`. Erro de quota → failed com `error` dedicado.
- `App\Jobs\RestoreProjectFromCloud` — baixa manifest + arquivos para o
  disk local (recria pastas), recria/atualiza as linhas do banco a partir
  do manifesto (só quando o projeto não existir localmente, ou com
  confirmação para sobrescrever).
- `App\Http\Controllers\ProjectBackupController` — `store` (backup agora),
  `update` (flags auto_backup/include_original_video), `restore` (lista
  backups disponíveis e restaura), `status` (para polling). Rotas sob o
  grupo auth + ownership do projeto (padrão `abort_unless($project->
  user_id === auth()->id(), 403)` de `ProjectController.php:65`).
- Ganchos de auto-backup nos jobs de artefato (1 dispatch no fim de
  `GenerateClipAudio`, `ConvertClipVoiceSts`, `MixdownChapterAudio`,
  `ExportTrackAudio`, `ExportChapterVideo`) — helper
  `ProjectBackup::dispatchIfEnabled(projectId)`.

### 3. Frontend

- `Projects/Index.tsx` + `Show.tsx`: badge/linha de status do backup
  (última hora / pendências / falha) + menu: "Fazer backup agora",
  toggles (auto, vídeo original), "Restaurar do Drive" (se o projeto não
  estiver local → tela de seleção do backup).
- Polling do status durante o backup (padrão `useJobPolling.ts`).
- i18n nos 5 locales (`projects.backup.*`).

## Fora de escopo

Backup automático agendado (cron) · backup de vozes/referências de voz
(para restauração completa de vozes, ver T12-base + decisão futura) ·
compressão/arquivo único .zip do projeto (arquivos soltos facilitam
incremental) · criptografia no Drive · backup de usuários/senhas ·
qualquer sincronização bidirecional/colaboração (T13).

## Critérios de aceite

- [ ] Projeto com backup concluído tem a pasta
      `fishDub/projetos/<projeto>/` no Drive com `manifest.json` + os MP3/
      srt/exports/capa (sem vídeo original por padrão).
- [ ] Segundo backup sem mudanças sobe 0 bytes (só reescreve manifest se
      o estado mudou).
- [ ] Apagar um export localmente e rodar backup remove o arquivo do Drive
      (tombstone) e atualiza o manifest.
- [ ] `include_original_video = true` sobe o vídeo; `auto_backup = true`
      dispara backup ao concluir uma geração.
- [ ] Restaurar numa base vazia (T12 aplicada) recria o projeto com
      capítulos/trilhas/clips e arquivos tocáveis no editor.
- [ ] Cota cheia → status failed com mensagem clara; app continua
      funcionando localmente.
- [ ] `php artisan test` (novos testes: manifest, incremental com fake
      provider, tombstone, ownership) + `vendor/bin/pint` verdes.

## Verificação

```bash
php artisan test --filter="ProjectBackup|Cloud"
# navegador: Projetos → Fazer backup agora → conferir pasta no Drive
# apagar um export local → backup de novo → conferir remoção no Drive
vendor/bin/pint && npm run build
```
