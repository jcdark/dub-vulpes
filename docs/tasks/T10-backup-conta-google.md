# Task T10 — Backup na nuvem (1/3): conta Google + infraestrutura de storage

> **Depende de:** — · **Item do pedido:** backup do usuário no Google Drive
> (projetos + base de dados) · **Tamanho:** G
>
> **Contexto do pedido (15/09/2026):** o pedido original era "workspaces
> colaborativos com réplica no Drive". O dono reescopou: **sem réplica
> colaborativa agora** — primeiro **backup por projeto** (T11) e **backup da
> base de dados com restauração** (T12). A colaboração fica como esboço na
> T13, construída sobre T10–T12. O storage **não pode ser servidor próprio**
> (decisão do dono): provedor escolhido = **Google Drive** (maior cota grátis,
> 15 GB, OAuth desktop documentado, API de quota/about), atrás de uma
> interface para aceitar outros provedores depois.

## Objetivo

Dar ao usuário a conexão da conta Google dele com o aplicativo e a camada de
armazenamento em nuvem que as T11/T12 vão consumir:

1. **Interface `CloudStorageProvider`** + implementação `GoogleDriveProvider`
   (operações: quota, criar pasta, upload (stream, sobrescrever por id),
   download, delete, listar).
2. **OAuth desktop**: usuário conecta a conta Google dele nas Configurações →
   aba **Nuvem**; refresh token fica **cifrado na tabela `settings`**
   (por usuário, padrão existente). Desconectar revoga e apaga.
3. **UI da aba Nuvem**: status da conexão (e-mail da conta), cota usada/livre
   do Drive, botões conectar/desconectar.

## Decisões

| Questão | Decisão |
|---|---|
| Biblioteca | `google/apiclient` (^2.15, composer). Oficial, cobre OAuth + Drive + resumable upload. |
| Escopo OAuth | `https://www.googleapis.com/auth/drive.file` — o app só vê/altera **arquivos que ele mesmo criou** (menor privilégio; não expõe o Drive inteiro do usuário). |
| Fluxo OAuth desktop | Loopback: rota local `GET /cloud/google/callback` (o app já serve `http://127.0.0.1:{porta}`; abrimos o navegador externo com `Shell::openExternal`/equivalente e o Google redireciona de volta para o app local). State anti-CSRF em sessão. |
| Credenciais OAuth do app | `client_id`/`client_secret` embutidos em `config/services.php` (modo "aplicativo instalado" do Google — segredo embutido é aceitável nesse fluxo) + override por `.env`. Enquanto o app estiver em **modo testing** do Google Cloud, até 100 contas podem conectar sem verificação; doc da task inclui o passo a passo do console. Alternativa avançada: usuário informa client_id/secret próprio na tela. |
| Tokens | Refresh token cifrado em `settings` (por usuário — `SettingsRepository`/`SettingKeys`, cast `encrypted` já existente). Access token é curto e renovado on-demand pelo apiclient; NUNCA vai ao frontend. |
| Provedor | Interface `CloudStorageProvider` resolvida por config (`config/fishdub.cloud.provider = 'google_drive'`). Dropbox/OneDrive/WebDAV entrariam como implementações novas sem tocar as tasks seguintes. |
| Quota exibida | `about.get(fields=storageQuota)` → usado/limite; aparece na aba Nuvem. |

## Contexto do projeto (verificado 15/09/2026)

- Settings por usuário: tabela `settings` (migration
  `2026_09_04_000002_create_settings_table.php`, `unique(user_id,key)`), model
  `App\Models\UserSetting` (cast `encrypted`), serviço
  `App\Services\SettingsRepository` (get/set/delete com cache por request) e
  chaves em `App\Support\SettingKeys` — **nenhuma migração nova para tokens**.
- Padrão de endpoint ajax JSON: `EngineSettingsController` (`storeCredential`,
  `testCredential` — `{ok, message}` sem redirect/flash; comentário L141-145).
- Aba de Configurações: menu interno por estado em
  `resources/js/Pages/Settings/Engines.tsx` (~L398-419; `system|models|
  multimedia|hardware`) — a aba **Nuvem** é o 5º item; componente de seção
  modelo: `resources/js/Components/Settings/HardwareSection.tsx`.
- Desktop: `App\Providers\NativeAppServiceProvider` (janela → servidor
  interno 127.0.0.1); storage remapeado para AppData — `storage_path()` em
  runtime já aponta para o lugar certo (ver `GpuPolicy` como exemplo de
  arquivo de máquina).
- i18n: 5 locales em `resources/js/locales/<lang>/settings.json`; backend
  devolve `message_key` (não texto pronto).
- Fila: `QUEUE_CONNECTION=database`; worker sobe no desktop
  (`startQueueWorker`).

## Escopo

### 1. PHP

- `composer require google/apiclient`.
- `config/fishdub.php` += bloco `cloud` (`provider`, `google.client_id`,
  `google.client_secret` via env, `google.redirect` rota nomeada).
- `app/Support/SettingKeys.php` += `CLOUD_GOOGLE_REFRESH_TOKEN`,
  `CLOUD_GOOGLE_EMAIL`.
- `app/Services/Cloud/CloudStorageProvider.php` (interface): `connected()`,
  `accountEmail()`, `quota()`, `ensureFolder(name, parentId)`,
  `uploadStream(relativePath, $stream, $mimeType)` → id, `downloadStream(id)`,
  `deleteFile(id)`, `trashFile(id)`.
- `app/Services/Cloud/GoogleDriveProvider.php` (implementa; usa apiclient com
  token do usuário corrente) + `app/Services/Cloud/CloudStorageManager.php`
  (resolve o provider; `provider(): ?CloudStorageProvider` = null sem
  conexão).
- `app/Http/Controllers/Settings/CloudSettingsController.php`:
  `index()` (redirect para a URL de consentimento, state na sessão),
  `callback()` (troca code → token, salva refresh token + e-mail, JSON
  `{ok, message_key}`), `disconnect()` (revoga no Google + apaga settings),
  `status()` (conectado? e-mail? quota) — padrão ajax da tela Engines.
- Rotas em `routes/web.php` (grupo auth): `cloud.google.connect`,
  `cloud.google.callback`, `cloud.disconnect`, `cloud.status`.

### 2. Frontend

- `resources/js/Components/Settings/CloudSection.tsx` (modelo
  `HardwareSection.tsx`): card de conexão — desconectado (botão "Conectar
  Google", que abre a rota connect no navegador externo/janela), conectado
  (e-mail, cota com barra usada/livre, botão Desconectar com `appConfirm()`).
- `Engines.tsx`: 5º item no menu (`settings.menu.cloud`, ícone
  `lucide-react` `CloudCog` ou `CloudUpload`) + branch de render.
- i18n `settings.cloud.*` nos 5 locales.

### 3. Google Cloud (documentação na própria task doc resultante)

Passo a passo para o dono criar o projeto/console, habilitar a Drive API,
criar o credencial "Aplicativo de desktop", adicionar
`http://127.0.0.1:<porta>/cloud/google/callback` como redirect autorizado e
publicar em modo testing — vira seção do `docs/ENGINES.md` ou novo
`docs/BACKUP.md`.

## Fora de escopo

Upload de qualquer coisa (T11/T12) · escolha de provedor na UI (config fixa
`google_drive` na v1) · criptografia adicional dos arquivos no Drive ·
compartilhamento de pastas com outros usuários (T13).

## Critérios de aceite

- [ ] Configurações → Nuvem: "Conectar Google" abre o consentimento e volta
      para o app conectado (e-mail + cota visíveis).
- [ ] Refresh token persiste cifrado no banco; a UI nunca o exibe.
- [ ] Desconectar revoga o token e limpa as settings.
- [ ] Smoke: com a conta conectada, um script tinker consegue
      criar/upload/download/apagar um arquivo de teste numa pasta
      `fishDub-test/` do Drive do usuário.
- [ ] Sem conexão, `CloudStorageManager::provider()` devolve null e a UI
      mostra estado desconectado (sem erro).
- [ ] `php artisan test` + `vendor/bin/pint` + `npm run build` verdes.

## Verificação

```bash
composer require google/apiclient
php artisan test --filter="Cloud"
# navegador: Configurações → Nuvem → Conectar Google (conta de teste do console)
php artisan tinker --execute="
  \$p = app(App\Services\Cloud\CloudStorageManager::class)->provider();
  echo \$p::class::class ?? 'sem provider'; // conectado
  print_r(\$p->quota());
  \$id = \$p->uploadStream('fishDub-test/probe.txt', fopen('php://temp','r+'), 'text/plain');
  \$p->deleteFile(\$id);
"
vendor/bin/pint && npm run build
```
