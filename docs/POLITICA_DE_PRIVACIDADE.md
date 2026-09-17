# POLÍTICA DE PRIVACIDADE — fishDub

> **Documento-modelo (v2.0 — 12/09/2026).** Estrutura inspirada na Política de
> Privacidade do Fish Audio (Hanabi AI Inc.), adaptada à realidade do fishDub:
> **software livre (GPL), projeto comunitário sem empresa/CNPJ, aplicativo
> desktop com armazenamento e processamento 100% locais** — nenhum dado pessoal
> é hospedado ou tratado por servidores do projeto. Base jurídica brasileira
> (LGPD). Integra o [Termo de Uso](TERMO_DE_USO.md) por referência.
> **Antes de publicar/distribuir:** preencher os campos `[ENTRE COLCHETES]`,
> validar as decisões ⚠️ **DECISÃO** e submeter a revisão de advogado(a) — este
> texto não substitui aconselhamento jurídico formal.

---

## 1. Sobre esta Política

No fishDub levamos a sua privacidade a sério — e a melhor forma de protegê-la
é **não coletar nada**.

Esta Política de Privacidade ("**Política**") explica como o fishDub
("**Aplicativo**") lida com dados pessoais. Ela é curta porque o projeto foi
desenhado de modo que **não exista tratamento de dados pelo projeto**.

**Resumo honesto em uma frase:** o fishDub **não coleta, não transmite e não
armazena nenhum dado pessoal em servidor algum** — não há servidores do
projeto; vídeos, áudios, vozes clonadas e projetos ficam **exclusivamente no
seu computador**.

- **Quem mantém:** [NOME COMPLETO DO MANTENEDOR], **pessoa física**, projeto
  comunitário de software livre, **sem CNPJ e sem vínculo empresarial**.
- **Sem controlador de dados:** na arquitetura atual (aplicativo local, sem
  servidores), **o projeto não realiza tratamento de dados pessoais** — não há
  "controlador" fishDub. Por isso, a figura do encarregado de dados (DPO,
  art. 41 da LGPD) **não se aplica**; dúvidas de privacidade são atendidas pelo
  e-mail da Seção 10.
- **Escopo:** esta Política cobre o Aplicativo. **Não cobre** serviços de
  terceiros que **você** optar por utilizar — motores de nuvem (Seção 4.1) e
  plataformas de apoio (Seção 4.3) —, regidos pelas próprias políticas.

## 2. O que o fishDub NÃO faz

- **Não opera servidores** nem serviço web — não existe "nuvem do fishDub";
- **Não possui cadastro, contas ou login** — nada é criado sobre você;
- **Não coleta telemetria, métricas de uso nem rastreamento** — nada é enviado
  automaticamente para o mantenedor;
- **Não mantém registros de acesso em servidores** — como não há serviço de
  rede operado pelo projeto, a obrigação de guardar logs de conexão do Marco
  Civil da Internet (arts. 13 e 15) **não incide** sobre o fishDub;
- **Não vende, aluga ou compartilha** dados pessoais, para nenhum fim;
- **Não usa o seu conteúdo para treinar modelos de IA** — nem os seus, nem de
  ninguém;
- **Não veicula publicidade** e não usa cookies/rastreadores de anúncios;
- **Não examina nem modera** o conteúdo que você processa localmente.

## 3. Dados que ficam apenas no seu computador

Tudo o que o Aplicativo produz e configura permanece **na sua máquina**, sob
seu controle exclusivo — você pode ver, copiar e apagar tudo:

| Categoria | Exemplos | Onde |
|---|---|---|
| **Projetos** | capítulos, legendas, timeline, marcações | banco de dados local do Aplicativo |
| **Mídias** | vídeos importados, áudios exportados | pasta de dados/mídia do Aplicativo |
| **Vozes** | amostras de referência, vozes clonadas | pasta de dados do Aplicativo |
| **Credenciais de nuvem** | chaves de API de motores (ex.: Fish Audio, ElevenLabs), armazenadas **criptografadas** | banco de dados local |
| **Preferências** | idioma da interface, motores padrão, configurações de multimídia | banco de dados local |
| **Registros técnicos** | logs de erro, apenas para diagnóstico local (ex.: `%APPDATA%\fishDub\storage\logs` no Windows) | sua máquina |
| **Armazenamento local do app** | sessão local e preferências funcionais (ex.: posição do playhead por capítulo) | armazenamento do navegador embutido |

Esses dados **nunca são transmitidos pelo projeto** — saem da sua máquina
somente nos fluxos opcionais da Seção 4, todos disparados por você.

## 4. Fluxos externos — apenas quando você decide

### 4.1 Motores de nuvem (chave própria do usuário)

Ao usar um motor de nuvem com a **sua chave de API**, os dados mínimos da
operação (texto a sintetizar, amostra de voz/voz clonada e/ou áudio) seguem
**diretamente do seu computador ao provedor**, que os trata como controlador
do próprio serviço:

| Provedor | Dados transmitidos | Política aplicável |
|---|---|---|
| Fish Audio (Hanabi AI Inc.) | texto, amostras de voz, vozes clonadas, áudios | fish.audio/privacy |
| ElevenLabs (ElevenLabs Inc.) | texto, amostras de voz, vozes clonadas, áudios | elevenlabs.io/privacy |

Recomendamos a leitura das políticas desses provedores. O projeto **não tem
acesso** às suas chaves nem ao conteúdo que transita entre o seu Aplicativo e
o provedor; **você é o cliente deles**, e seus direitos perante esses
provedores devem ser exercidos diretamente com eles (Seção 9).

### 4.2 Downloads de componentes

Modelos de IA e dependências são baixados de repositórios públicos (ex.:
Hugging Face, GitHub) quando você instala motores locais. Esses downloads
**não transmitem seus dados pessoais**; os servidores de origem podem
registrar o acesso conforme as próprias políticas.

### 4.3 Plataformas de apoio financeiro

Doações/apoios são processados **exclusivamente por plataformas externas**
(**[PLATAFORMAS DE APOIO — ex.: GitHub Sponsors, ko-fi, Apoia.se]**), que
tratam os dados da doação como controladoras, sob as próprias políticas. O
projeto **não recebe seus dados pessoais por meio da doação**; caso haja
reconhecimento público de patrocinadores, utiliza apenas o que a própria
plataforma expõe publicamente (nome/avatar). ⚠️ **DECISÃO:** exibir lista
pública de patrocinadores ou agradecer de forma anônima (Termo de Uso,
Seção 12).

### 4.4 Verificação de atualizações

Caso alguma versão do Aplicativo consulte atualizações, a consulta é feita ao
**repositório público do projeto** (ex.: GitHub), sujeita à política do
provedor de hospedagem do código. Essa consulta **não envia seus dados
pessoais** — apenas verifica a existência de versão nova.

## 5. Voz como dado pessoal sensível

Amostras de voz e vozes clonadas **identificam naturalmente uma pessoa** —
são dados pessoais, de natureza especialmente sensível (biométricos). Mesmo
sem intervenção do projeto, você deve tratá-las com o máximo cuidado:

- **Processamento local por padrão** — a voz não sai da sua máquina;
- **Envio a nuvem somente por sua escolha** (Seção 4.1) e sob os termos do
  provedor;
- **Autorização obrigatória do titular da voz** para cada amostra importada de
  terceiros (Termo de Uso, Seção 9) — essa autorização é a base legal que
  ampara o tratamento quando você processa a voz de outra pessoa, inclusive ao
  enviá-la a um motor de nuvem.

## 6. Retenção e eliminação

- **Local:** os seus dados permanecem na sua máquina **até você excluí-los** no
  Aplicativo ou remover o fishDub. **Atenção:** ao desinstalar, a pasta de
  dados (ex.: `%APPDATA%\fishDub` no Windows) **pode permanecer no disco** —
  para eliminação total, apague-a manualmente.
- **Provedores de nuvem:** a eliminação de dados que você enviou a um motor de
  nuvem segue as regras do próprio provedor — solicite diretamente a ele.
- **Pelo projeto: nada é retido — não guardamos nada seu em lugar algum.**

## 7. Segurança

- Chaves de API de motores são armazenadas **criptografadas**, localmente.
- O seu perímetro de segurança é o **seu próprio computador**: mantenha senha
  no sistema operacional, considere criptografia de disco e **não compartilhe
  suas chaves de API**.
- Como o projeto não transmite seus dados, **não há violação de dados
  notificável pelo fishDub**; incidentes envolvendo provedores de nuvem ou
  plataformas de apoio seguem as políticas e deveres legais deles.

## 8. Crianças e adolescentes

O fishDub não se destina a menores de 16 anos. Menores de 18 somente com
consentimento de pais ou responsável (Termo de Uso, Seção 7). Como **nada é
coletado**, não existem dados de crianças em poder do projeto; o processamento
local por menores ocorre sob a responsabilidade e supervisão dos pais ou
responsável legal.

## 9. Seus direitos (LGPD, art. 18)

- **Perante o projeto:** como o fishDub **não realiza tratamento de dados
  pessoais**, não existem dados seus conosco a acessar, corrigir, portar ou
  eliminar — **não temos seus dados**. É essa a resposta direta e transparente
  a qualquer pedido dos incisos do art. 18 da LGPD.
- **Perante motores de nuvem:** seus direitos (acesso, correção, eliminação,
  informação sobre compartilhamento etc.) sobre dados que você enviou a um
  provedor devem ser exercidos **diretamente com o provedor** (Seção 4.1),
  pois o tratamento lá é dele.
- **Perante plataformas de apoio:** exercer direto com a plataforma (Seção
  4.3).
- **Dúvidas de privacidade:** **[E-MAIL DE CONTATO]** — não é canal de suporte
  técnico (Termo de Uso, Seção 13).

## 10. Alterações desta Política e contato

Esta Política pode ser atualizada para refletir mudanças no projeto;
alterações materiais serão publicadas no repositório e, quando possível,
avisadas no Aplicativo. Prevalece a versão vigente publicada.

- **Mantenedor:** [NOME COMPLETO DO MANTENEDOR] — pessoa física, sem CNPJ
- **E-mail:** [E-MAIL DE CONTATO]
- **Repositório:** [URL DO REPOSITÓRIO]
- **Documento:** versão 2.0, de 12/09/2026
