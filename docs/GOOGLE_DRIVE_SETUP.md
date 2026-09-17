# Configuração do Google Drive (vínculo por projeto)

Guia de uma única vez, feito pelo DONO do aplicativo (não por cada usuário).
Ao final, o botão **"Vincular Google Drive"** na tela do projeto pede o
consentimento ao usuário, o app recebe permissão de **ler, criar, alterar e
apagar arquivos e pastas** no Drive dele, cria a pasta `fishDub/<série>` e
guarda o token **cifrado** na base local (tabela `settings`, por usuário).

## 1. Criar as credenciais no Google Cloud Console

1. Acesse <https://console.cloud.google.com/> e crie um projeto (ex.:
   `fishdub`).
2. Menu **APIs e serviços → Biblioteca**: procure e ative a **Google Drive
   API**.
3. **APIs e serviços → Tela de permissão OAuth**:
   - User type: **Externo**;
   - Publishing status: **Testing** (funciona sem verificação do Google, com
     até **100 usuários de teste** cadastrados em "Test users" — suficiente
     enquanto o app é privado; para público geral será preciso submeter a
     verificação);
   - Scopes: adicione `https://www.googleapis.com/auth/drive` (ou
     `.../drive.file`, versão que só enxerga arquivos criados pelo app).
4. **APIs e serviços → Credenciais → Criar credencial → ID do cliente OAuth**:
   - Tipo: **Aplicativo da Web** (o desktop usa o mesmo, pois o app roda um
     servidor local);
   - **URIs de redirecionamento autorizados** (cadastre TODOS os que usa):
     - dev (WAMP): `http://fishdub.test/cloud/google/callback` (ajuste para o
       host que você usa);
     - desktop empacotado: `http://127.0.0.1:<porta>/cloud/google/callback`.
5. Copie o **Client ID** e o **Client secret**.

## 2. Configurar o app

No `.env` (e nas variáveis de build do desktop):

```
GOOGLE_CLIENT_ID=<seu client id>.apps.googleusercontent.com
GOOGLE_CLIENT_SECRET=<seu client secret>
GOOGLE_DRIVE_SCOPE=https://www.googleapis.com/auth/drive
```

Sem essas variáveis o botão da tela do projeto informa que o Drive ainda
não está configurado.

## 3. Como funciona no app

- **Botão "Vincular Google Drive"** (tela do projeto) → abre o navegador na
  tela de consentimento do Google (escopo + `access_type=offline`, para ter
  `refresh_token`);
- **`GET /cloud/google/callback`** → valida o `state` (anti-CSRF em sessão),
  troca o código pelos tokens (`POST oauth2.googleapis.com/token`), guarda
  cifrado via `SettingsRepository` (`google_drive_token`) e cria
  `fishDub/<nome da série>` no Drive (reaproveita pasta se já existir);
- O projeto fica vinculado (`projects.drive_folder_id`); o botão vira
  **"Google Drive vinculado"** (verde) e clicar desvincula (a pasta continua
  no Drive);
- **Backup dos arquivos em si = task T11** (`docs/tasks/T11-backup-projetos.md`);
  base de dados = T12; workspaces colaborativos = T13.

## 4. Detalhes técnicos (para manutenção)

- Cliente REST puro via `Http` do Laravel — `App\Services\Cloud\GoogleDriveService`
  (auth URL, troca/renovação de token, `ensureFolder` por `files.list` +
  `files.create`). Renovação automática do access token quando expira.
- Controller do fluxo: `App\Http\Controllers\ProjectDriveController`
  (`projects.drive.connect`, `cloud.google.callback`,
  `projects.drive.disconnect`).
- O refresh token é por usuário: vincular um segundo projeto não pede
  consentimento de novo (a pasta é criada direto).
- Testes: `tests/Feature/ProjectDriveTest.php` (com `Http::fake`).
