# Task T13 — Workspaces colaborativos (esboço da fase futura)

> **Depende de:** T10–T12 (conta Google, backup de projeto com manifesto,
> backup/restauração da base) · **Status:** ESCOBO — não executar sem o dono
> reativar o pedido original (réplica colaborativa foi reposcopada para
> backup em 15/09/2026).

## Ideia aprovada pelo dono (modelo de colaboração)

**Um editor por vez + espelhamento ao vivo**: quem abre o editor primeiro
ganha a "vez" (lease de edição, com banner "X está editando"); os demais
veem a timeline atualizar em quase tempo real com o trabalho do outro, mas
não digitam ao mesmo tempo. Elimina perda silenciosa de edição (autosave
atual é last-write-wins por campo) com complexidade muito menor que CRDT/OT.

## Arquitetura prevista (resumo das análises de 15/09/2026)

| Bloco | Decisão proposta |
|---|---|
| Storage | A mesma pasta de backup do projeto no Drive (T11) vira a "fonte compartilhada": manifest + arquivos gerados. Réplica = pull periódico dessa pasta. |
| Identidade de membro | **E-mail da conta Google** (não o id local do usuário — cada instalação tem seu próprio banco `users`). O dono do workspace compartilha a pasta do Drive por ACL (`permissions.create`) com o e-mail do convidado; o app do convidado acessa com a própria conta conectada (T10). |
| Convite | Dono informa o e-mail Google → app cria a permissão na pasta + grava na lista de membros do workspace (tabela local + manifest compartilhado). Convidado vê o workspace ao sincronizar (pasta compartilhada aparece via API). |
| Pull | `changes.list` na pasta do workspace com `pageToken` persistido; polling a cada 15–30 s enquanto o projeto está aberto (desktop não recebe webhook sem servidor público — polling é o caminho). Mudanças → download → aplicar no local → `router.reload()`/atualização incremental da timeline. |
| Escrita | **Lease de edição** registrado no manifest compartilhado (`locked_by_email`, `lease_expires_at` + heartbeat 30 s); editor só escreve (autosave/uploads) com lease válido; force-take após expirar; banner para quem não tem a vez. |
| Vozes | Manifest precisa carregar **identidade de voz** (engine + nome/external id), pois ids de voz são locais por máquina. Voz ausente no colaborador → clipe aparece como "voz não vinculada" (degrada, não quebra). |
| Endpoints de status | Hoje filtram por `user_id` do gerador (`TrackController.php:818-834`, `abort_unless($generation->user_id === ...)`) — precisam aceitar membros do workspace. |
| Ownership | `ProjectController`/`TrackController` abortam 403 para quem não é dono (`ProjectController.php:16,65,93,134`) — nova camada de autorização por membership. |

## Armadilhas mapeadas (levantamento 15/09/2026)

- Banco é **local por instalação** (SQLite empacotado): "usuários cadastrados
  no sistema" de um usuário não existem no app do outro — daí a identidade
  Google.
- Autosave é last-write-wins (`TrackController.php:169-215`) — sem lease,
  dois editores se sobrescrevem sem aviso.
- Cota 15 GB: réplica só dos gerados + manifest (decisão do dono); vídeo
  original continua opcional/local.
- Rate limits do Drive (quota por usuário): agrupar polling, usar
  `changes.list` em vez de listar pastas.
- Offline: aplicar backlog do `changes.list` ao reconectar; lease expira
  sozinho se o editor cair.
- Remoção de membro = deletar a permissão no Drive + tirar da lista;
  exclusão do workspace = dono apaga a pasta (tombstone no manifest).

## Próximo passo (quando o dono reativar)

Transformar este esboço em 2–3 tasks completas (modelo T11): W1 memberships +
ACL + UI de workspace; W2 pull/polling + lease de edição + integração no
Editor; W3 remoção/offline/quota. NÃO implementar nada daqui sem o dono
pedir.
