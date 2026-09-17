# Task T12 — Backup na nuvem (3/3): backup da base de dados + restauração

> **Depende de:** T10 (conta Google) · **Item do pedido:** "guardar um backup
> da base de dados dele, para resgatar caso ele remova o aplicativo desktop"
> · **Tamanho:** M

## Objetivo

Snapshot periódico/manual da **base local** para a pasta
`fishDub/backup-db/` no Drive, e o fluxo de **restauração** numa máquina
nova ou após reinstalar o app:

1. **Snapshot**: zip do `database.sqlite` (+ settings relevantes) para o
   Drive com **retenção dos últimos N=5** snapshots.
2. **Restauração assistida**: nas Configurações → Nuvem, "Restaurar
   backup": escolhe o snapshot → baixa → substitui a base local → app
   reinicia com projetos/trilhas/clips/vozes de volta.

## Decisões

| Questão | Decisão |
|---|---|
| Banco alvo | **Somente SQLite** (realidade do app empacotado: `%APPDATA%/fishDub/database/database.sqlite` — ver `docs/BUILD_DESKTOP.md:33-35,98-104`). Em dev com PostgreSQL (`DB_CONNECTION=pgsql`), a aba mostra aviso "backup de base disponível no app desktop" e desabilita. |
| Consistência do snapshot | Antes de copiar: `PRAGMA wal_checkpoint(TRUNCATE)` (via `DB::unprepared`) para despejar o WAL no arquivo principal; copia `database.sqlite` para o workdir tmp; re-compacta com `VACUUM` **não** — cópia direta basta (zip já comprime). |
| `APP_KEY` e campos cifrados | **v1 NÃO exporta a `APP_KEY`.** Consequência documentada na UI: após restaurar numa máquina nova, valores cifrados (chaves de API ElevenLabs/Fish em `settings`) ficam ilegíveis e precisam ser recadastrados — projetos/trilhas/clips/vozes/exports voltam inteiros. Export da chave protegida por senha fica como v2 (se o dono quiser, task própria). |
| Retenção | Mantém os **5** snapshots mais recentes em `fishDub/backup-db/` (`fishDub-db-YYYYMMDD-HHMMSS.zip`); os antigos são apagados do Drive após um snapshot bem-sucedido. |
| Gatilho | Manual (botão "Fazer backup da base agora") + automático **a cada 24 h** (checado no boot do app e no fim de um backup de projeto T11; guarda `last_db_backup_at` em settings — sem cron local). |
| Restauração | Download do zip → valida (tamanho, `database.sqlite` dentro, `PRAGMA integrity_check` na cópia tmp) → grava como `database.sqlite.restore` ao lado do atual → tela pede para fechar o app → no próximo boot, se `.restore` existir e a base atual não abrir/ou flag pendente, substitui e roda as migrations (o boot já roda migrations quando `NATIVEPHP_APP_VERSION` muda; a restauração reusa esse mecanismo gravando a versão). |

## Contexto do projeto (verificado 15/09/2026)

- Empacotado: SQLite em AppData com WAL; migrations rodam na máquina do
  usuário quando a `NATIVEPHP_APP_VERSION` muda (`docs/BUILD_DESKTOP.md:56`
  e `config/nativephp.php`); `DB_CONNECTION` default `sqlite` em
  `config/database.php:22`.
- Campos cifrados dependem da `APP_KEY` local (cast `encrypted` no
  `UserSetting`) — base do aviso de restauração.
- Provider de nuvem: `App\Services\Cloud\CloudStorageManager` (T10);
  abas de Configurações: menu interno em `Engines.tsx` (~L398-419, hoje
  `system|models|multimedia|hardware|cloud` com T10).
- Job padrão: `app/Jobs/MixdownChapterAudio.php` (status/tmp/timeout/failed).
- Storage remapeado no desktop — `storage_path()` resolve AppData em
  runtime.

## Escopo

### 1. PHP

- `App\Services\Cloud\DatabaseBackup` — `snapshot(): string` (checkpoint
  WAL → cópia tmp → zip `fishDub-db-<ts>.zip` contendo `database.sqlite`),
  `upload()` (via provider, retenção 5, apaga antigos),
  `listRemote(): array` (snapshots com data/tamanho),
  `downloadToRestore(fileName)` (baixa, valida integridade, deixa
  `database.sqlite.restore` no lugar + flag em settings).
- `App\Jobs\BackupDatabaseToCloud` (job padrão; status/erro em settings —
  não precisa de tabela).
- `App\Http\Controllers\Settings\CloudDatabaseController` — `store`
  (backup agora), `index` (lista snapshots + última execução),
  `restore` (dispara download/validação e devolve instrução de reinício).
  Rotas no grupo auth/settings.
- Boot check: no `NativeAppServiceProvider` (e comando `inspire`-equivalente
  em dev) — se >24 h do último e conectado, dispatch do job.
- Substituição no boot: lógica no provider de boot que, ao encontrar o
  `.restore` + flag, faz backup de segurança do banco atual local, troca os
  arquivos e sinaliza sucesso (flash/`message_key` na primeira tela).

### 2. Frontend

- `CloudSection.tsx` (T10) ganha o bloco "Backup da base": status da última
  execução, botão "Fazer backup agora", lista dos snapshots remotos (data +
  tamanho), botão "Restaurar" com `appConfirm()` explicando: app vai
  fechar; chaves de API precisarão ser recadastradas (texto
  `settings.cloud.db_restore_warning`).
- i18n nos 5 locales.

## Fora de escopo

Export da `APP_KEY` (v2, task própria se o dono quiser) · backup do banco
PostgreSQL de dev (pg_dump) · restauração granular (escolher projetos
dentro do snapshot — usar T11 para projeto a projeto) · agendamento via
Task Scheduler do SO.

## Critérios de aceite

- [ ] "Fazer backup da base agora" sobe o zip com o sqlite válido
      (`integrity_check` ok após download) e mantém só 5 no Drive.
- [ ] Backup automático dispara após 24 h (simulável ajustando a setting).
- [ ] Restaurar num app recém-instalado (máquina nova, mesma conta Google):
      após reinício, login, projetos/trilhas/clips/exports e vozes locais
      de volta; chaves de API pedidas de novo (aviso visto antes).
- [ ] Em dev/PostgreSQL o bloco aparece desabilitado com aviso.
- [ ] `php artisan test` (snapshot/zip/validação com base sqlite de teste
      em tmp; listagem com fake provider) + `vendor/bin/pint` verdes.

## Verificação

```bash
php artisan test --filter="DatabaseBackup|Cloud"
# desktop (ou dev com sqlite forçado em phpunit): Settings → Nuvem → backup da base
# conferir fishDub/backup-db/ no Drive (zip baixa e abre com integrity_check ok)
```
