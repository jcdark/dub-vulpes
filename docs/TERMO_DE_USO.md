# TERMO DE USO E LICENÇA — fishDub

> **Documento-modelo (v2.0 — 12/09/2026).** Elaborado com base nos conceitos dos
> Termos de Uso e da Política de Privacidade do Fish Audio (Hanabi AI Inc.),
> adaptados à realidade do fishDub: **software livre (GPL), gratuito e sem
> cobranças, projeto comunitário sem empresa/CNPJ, em fase BETA, com
> armazenamento e processamento 100% locais** e chave própria do usuário para
> motores de nuvem.
> **Antes de publicar/distribuir:** preencher os campos `[ENTRE COLCHETES]`,
> validar as decisões marcadas como ⚠️ **DECISÃO** e submeter a revisão de
> advogado(a) — este texto não substitui aconselhamento jurídico formal.

---

## 1. Identificação e natureza do projeto

Bem-vindo(a) ao **fishDub**.

O fishDub é um **projeto pessoal e comunitário de software livre**, mantido por
**[NOME COMPLETO DO MANTENEDOR]**, pessoa física ("**mantenedor**", "nós"),
**sem vínculo societário — não há CNPJ, razão social ou empresa** por trás do
projeto. Este Termo ("**Termo**") é celebrado entre você ("**usuário**",
"**você**") e o mantenedor e rege a **distribuição e o uso** do aplicativo
fishDub ("**Aplicativo**"), incluindo os executáveis distribuídos nas páginas
oficiais do projeto e o código-fonte disponível no repositório
**[URL DO REPOSITÓRIO]**.

Por ser um projeto aberto, o mantenedor conta com a **comunidade** — usuários
e colaboradores voluntários — para relatar problemas, sugerir e desenvolver
melhorias (Seção 13).

## 2. O que é o fishDub

O fishDub é um software desktop de dublagem assistida por inteligência
artificial que permite, entre outras funcionalidades: (i) importar vídeos e
áudios; (ii) gerar transcrições automáticas; (iii) sintetizar fala
(**text-to-speech**) com vozes de nuvem, vozes clonadas ou modelos locais;
(iv) converter timbres (**speech-to-speech**); (v) montar uma timeline de
dublagem e exportar áudio e vídeo.

- **Finalidade declarada:** é um projeto **de estudo e exploração de
  ferramentas de modelos de IA** (transcrição, síntese de fala, clonagem de
  voz, conversão de timbre e separação de vozes), distribuído em **fase
  BETA** — não há promessa de adequação a uso profissional ou de produção
  (Seção 5).
- **Arquitetura — tudo na sua máquina:** o fishDub **não hospeda nenhum
  conteúdo em nuvem**. Nenhum arquivo de áudio, vídeo, voz clonada, legenda ou
  projeto seu sai do seu computador. **O projeto não opera servidores**: todo
  o processamento e armazenamento acontece localmente. A única exceção,
  opcional e a seu critério, é o uso de motores de nuvem com a **sua própria
  chave de API** (Seção 11).

## 3. Licença de software livre (GPL) e gratuidade

- O fishDub é distribuído sob a **GNU General Public License (GPL)**
  **[indicar versão — ex.: "versão 3 ou posterior (GPL-3.0-or-later)"]**.
  O texto da licença acompanha o código-fonte e as distribuições.
  ⚠️ **DECISÃO:** confirmar a versão efetivamente adotada no arquivo
  `LICENSE` do repositório e reproduzi-la aqui.
- A GPL garante a você as liberdades do software livre: **usar para qualquer
  finalidade**, **estudar o código-fonte**, **modificá-lo** e **redistribuir**
  cópias originais ou modificadas, nos termos da licença — inclusive
  redistribuir **cobrando** pela cópia, se assim desejar o redistribuidor
  (faculdade da GPL; o mantenedor, por escolha própria, não cobra).
- **Prevalência da licença:** **nada neste Termo restringe direitos que a GPL
  confere**. Em caso de conflito entre este Termo e a GPL quanto ao software,
  **prevalece a GPL**. Este Termo disciplina conduta, conteúdo gerado, apoios
  financeiros e a comunidade — não as liberdades da licença.
- **Marca:** o nome "fishDub" e o logotipo **não** são licenciados pela GPL.
  Redistribuições modificadas não devem usar a marca de modo a sugerir serem
  a versão oficial ou endossadas pelo mantenedor. ⚠️ **DECISÃO:** definir
  política de marca (permissiva com atribuição é o usual em projetos GPL).
- **Gratuidade:** o mantenedor **não cobra** pelo Aplicativo e **nunca
  cobrará**: não há licenças pagas, planos, assinaturas ou funcionalidades
  bloqueadas por pagamento. O custo de motores de nuvem (Seção 11) é do
  próprio usuário junto ao provedor, não do projeto.

## 4. Distribuição e plataformas

- O fishDub é distribuído **apenas como arquivo executável** pré-compilado,
  acompanhado do código-fonte correspondente no repositório, conforme exige a
  GPL.
- Plataformas: builds para **Windows, Linux e/ou macOS**, conforme a
  disponibilidade de cada lançamento. **Não há garantia de que as três
  plataformas sejam atendidas em todas as versões**, nem de suporte
  continuado a qualquer plataforma específica.
- **Binários sem assinatura de código:** por não haver empresa por trás do
  projeto, os executáveis podem **não possuir certificado de assinatura** e
  disparar avisos de segurança do sistema operacional (ex.: SmartScreen no
  Windows, Gatekeeper no macOS). Baixe **somente das páginas oficiais** do
  projeto e, se preferir, compile você mesmo a partir do código-fonte.
- **Requisitos técnicos** (GPU, memória, espaço em disco, download de modelos
  de IA a partir de repositórios públicos) são de responsabilidade do usuário.

## 5. Fase BETA — uso por sua conta e risco

- O fishDub é **software em fase BETA**: pode conter erros, falhas,
  comportamentos inesperados, travamentos e **perda de dados**.
- Você declara compreender que utiliza o Aplicativo **por sua conta e risco
  exclusivo**. Recomenda-se fortemente: manter **cópias de segurança** dos seus
  projetos e mídias e **não depender** do fishDub para prazos críticos,
  entregas profissionais ou uso produtivo.
- Por ser projeto de estudo mantido voluntariamente, **não há promessa de
  correção, atualização ou continuidade** (Seções 13 e 19).

## 6. Sem cadastro, sem contas, sem servidores

- O fishDub **não possui cadastro, contas de usuário ou servidores**. Ao
  instalar e executar o Aplicativo você já está usando a versão completa e
  integral.
- **Aceitação:** ao instalar ou usar o Aplicativo, você declara ter lido e
  aceito este Termo naquilo que a licença GPL não regula (conduta, conteúdo,
  apoios, comunidade). Se não concordar, não utilize o Aplicativo.
- **São de sua exclusiva responsabilidade:** a segurança do seu computador,
  dos seus arquivos locais e das **chaves de API** dos provedores de nuvem
  configuradas no Aplicativo (Seção 11). Não compartilhe suas chaves com
  ninguém.

## 7. Quem pode usar

- **Idade mínima:** 18 anos completos. Pessoas entre **16 e 18 anos** somente
  com **consentimento prévio, livre e expresso de pais ou responsável legal**,
  que respondem pelos atos do menor e pelos dados por ele processados.
  ⚠️ **DECISÃO**
- **Capacidade legal** para praticar os atos decorrentes do uso, e
  conformidade com todas as leis aplicáveis.
- **Empresas, estúdios e produtoras** podem utilizar o Aplicativo (a GPL não
  restringe o campo de uso), porém **por sua conta e risco**: devem obter dos
  clientes e titulares todas as autorizações para os conteúdos processados e
  respondem pelos atos de seus membros. O projeto **não oferece suporte
  empresarial** (Seção 13).

## 8. Uso aceitável — regras de conduta

As regras abaixo tratam da **sua conduta** e do **conteúdo que você processa
ou gera** com o fishDub. Elas não restringem as liberdades da GPL quanto ao
software em si — restringem usos ilegais ou abusivos do que o Aplicativo
produz. Você **não** pode usar o fishDub para:

**(a)** processar ou gerar conteúdo **ilegal, nocivo, ofensivo, difamatório,
obsceno**, que incite violência ou discriminação, ou que viole direitos de
terceiros;

**(b)** explorar juridicamente ou causar dano a menores, incluindo conteúdo
de abuso sexual infantil (**Lei 11.829/2008** — zero tolerância, com denúncia
às autoridades quando cabível);

**(c)** gerar ou distribuir **conteúdo enganoso** com intuito de fraude,
extorsão, assédio, difamação, phishing ou malware;

**(d)** **se passar por outra pessoa** — personificar pessoa real ou marca sem
consentimento (ver Seção 9);

**(e)** obter, tratar ou inferir **dados pessoais de qualquer pessoa sem
permissão** — incluindo biometria de voz (Seção 9);

**(f)** violar direitos autorais, marcas, segredos comerciais, privacidade,
imagem ou **direitos de voz** de terceiros;

**(g)** **enganar eleitores, simular vozes de candidatos/autoridades ou
influenciar artificialmente processos eleitorais**, em desacordo com a
legislação eleitoral brasileira; ou

**(h)** qualquer outra finalidade ilícita.

⚠️ **DECISÃO:** avaliar com advogado(a) a lista de crimes previstos para
denúncia direta (o Fish Audio lista CSMAM/18 U.S.C. §2258A e NITPSL; no Brasil
o equivalente é a Lei 11.829/2008 — mantida a redação acima).

**Feedback e contribuições** são tratados na Seção 13.

## 9. Clonagem e uso de vozes — consentimento do titular

O fishDub permite criar e utilizar **vozes sintéticas e clonadas**. Este é o
ponto de maior sensibilidade jurídica do projeto, e o uso indevido é
**proibido**:

**(a)** só clone ou reproduza a voz de uma pessoa **com autorização expressa
do titular da voz** (ou de quem legalmente a represente). A gravação de
referência e a voz clonada derivada são tratadas como **dado pessoal e
biométrico do titular** para fins de proteção de dados;

**(b)** **você declara e garante** possuir as autorizações necessárias para
cada voz de referência que importar, inclusive quanto a vozes de terceiros
presentes em vídeos, áudios e dublagens que processar;

**(c)** ao **distribuir** conteúdo sintético ou clonado, você se obriga a
**divulgar de forma clara que o conteúdo foi gerado por IA** quando a
circunstância exigir — por lei, pela plataforma de destino ou pelo contexto,
para segurança do público (ex.: deepfakes, imitações realistas);

**(d)** é **expressamente proibido** usar vozes geradas/clonadas para
personificação, fraude, calúnia, difamação, constrangimento, mobilização
política artificial ou qualquer finalidade ilícita; e

**(e)** **mantenha registros razoáveis das autorizações obtidas** — você
poderá precisar deles diante de questionamentos de terceiros, plataformas de
distribuição ou autoridades.

O uso em desacordo com esta Seção torna o usuário **integralmente
responsável pelas consequências civis e criminais** e configura violação
grave deste Termo (Seção 15).

## 10. Conteúdo do usuário

**"Conteúdo do Usuário"** são as mídias importadas, textos, vozes de
referência, vozes clonadas, áudios, legendas, projetos e demais materiais que
você cria ou carrega no Aplicativo.

- **Propriedade:** você **mantém toda a titularidade** do seu Conteúdo do
  Usuário. Este Termo não transfere direitos de propriedade intelectual sobre
  o seu conteúdo.
- **Exclusivamente local:** seu conteúdo é processado e armazenado **na sua
  máquina**, sob seu controle exclusivo. O projeto **não tem acesso**, não
  copia, não faz backup, **não usa seu conteúdo para treinar modelos de IA**,
  não veicula publicidade e **não modera** conteúdo processado localmente.
- **Responsabilidade pelo conteúdo:** você é o **único responsável** por ter
  os direitos e autorizações sobre o Conteúdo do Usuário (filmes, músicas,
  vozes de terceiros, marcas etc.) e por sua legalidade.
- **Eliminação:** o conteúdo é eliminado quando você o exclui no Aplicativo
  ou remove a pasta de dados do fishDub (Política de Privacidade, Seção 6).

## 11. Motores de nuvem e serviços de terceiros

O fishDub funciona com **chaves de API próprias do usuário** para serviços de
terceiros. Ao ativar um motor de nuvem:

**(a)** você **contrata diretamente** com o provedor (ex.: conta Fish Audio,
conta ElevenLabs), arcando com custos, limites e conformidade;

**(b)** os dados necessários à operação (texto a sintetizar, amostras de voz,
vozes clonadas e áudios) são **enviados diretamente do seu computador ao
provedor** e tratados segundo os **termos e a política de privacidade dele** —
o projeto **não controla** esse tratamento e nada intermedi;

**(c)** ao conectar uma chave, você declara ter lido e aceito os termos do
provedor correspondente, que incluem, no caso do Fish Audio, proibições de
uso indevido semelhantes às Seções 8 e 9 deste Termo;

**(d)** o provedor pode **retirar, alterar ou limitar** o serviço (incluindo
modelos, preços e disponibilidade) a qualquer momento, o que pode afetar
funcionalidades do fishDub sem direito a indenização; e

**(e)** **não compartilhe** chaves de API entre usuários; chave configurada no
Aplicativo é de uso pessoal do respectivo usuário.

**Motores locais e modelos de código aberto:** os motores locais empregam
modelos e bibliotecas de terceiros licenciados publicamente (ex.: Hugging
Face, licenças Apache/MIT/CC). O respeito a essas licenças é condição de uso,
e nada neste Termo restringe os direitos que elas concedem quanto aos
próprios componentes abertos.

## 12. Apoio financeiro voluntário e patrocinadores

- O projeto é mantido pelo mantenedor com apoio da comunidade. Apoios
  financeiros são **voluntários** e recebidos exclusivamente por plataformas
  externas de apoio/distribuição (**[PLATAFORMAS DE APOIO — ex.: GitHub
  Sponsors, ko-fi, Apoia.se, Pix]**).
- **Apoiar não é condição para usar:** todas as funcionalidades do Aplicativo
  são gratuitas e idênticas para todos. **A não colaboração não limita em
  nada o uso.**
- **Patrocinadores:** como cortesia, apoiadores recebem **acesso antecipado a
  versões que ainda estejam em testes** (builds BETA) antes do lançamento
  geral. Essas versões também são distribuídas **sob a GPL, com código-fonte
  correspondente disponível** no repositório. O apoio não compra produto,
  serviço ou resultado: **não há prazo, SLA ou obrigação** do mantenedor
  quanto ao conteúdo, à data ou à própria existência dessas versões
  antecipadas.
- **Natureza do apoio:** apoios são **doações voluntárias, irreversíveis e
  não reembolsáveis**; não configuram compra, assinatura, preço ou relação de
  consumo com o projeto, nem geram crédito, compensação ou direito a
  reembolso.
- **Dados da doação** são tratados **pela plataforma de apoio**, sob a política
  dela; o projeto não recebe seus dados pessoais por meio da doação (salvo o
  que a própria plataforma expõe publicamente — Política de Privacidade,
  Seção 4.3). ⚠️ **DECISÃO:** exibir publicamente lista de patrocinadores
  (nome/avatar) ou agradecer de forma anônima.

## 13. Suporte, bugs e comunidade

- **Não há canal de atendimento ao cliente, chamados, canal de reclamações nem
  SLA.** O projeto é desenvolvido e mantido **pela comunidade, em esforço
  voluntário ("best effort")**, sem garantia de resposta, prazo ou correção.
- **Problemas e sugestões:** registre nas **Issues do repositório
  [URL DO REPOSITÓRIO]**, informando versão, plataforma e passos para
  reproduzir. Relatos completos aumentam a chance de ajuda da comunidade.
- **Contribuições:** pull requests são bem-vindos e, ao serem integrados,
  passam a ser licenciados **sob a mesma GPL do projeto**. Sugestões e
  feedback podem ser usados livremente para evoluir o projeto, sem
  compensação.
- **Dúvidas jurídicas** (termo, privacidade, denúncia de uso indevido):
  **[E-MAIL DE CONTATO]** — **não é canal de suporte técnico**.

## 14. Conteúdo gerado por IA — limitações

Conteúdos gerados por IA podem conter **erros, imprecisões, semelhanças não
intencionais com pessoas reais ou vieses**. Você deve **revisar** todo
áudio/vídeo gerado antes de usá-lo ou distribuí-lo e, quando exigido,
**divulgar que se trata de conteúdo sintético** (Seção 9(c)). O fishDub é
ferramenta de estudo e apoio criativo; o resultado final e seu uso são de sua
inteira responsabilidade.

## 15. Violações deste Termo

Como o projeto não opera contas nem servidores, **não há "suspensão de
conta"**. A violação deste Termo — em especial as Seções 8 e 9 — tem por
consequências:

**(a)** a **integral responsabilidade civil e criminal do usuário** perante
terceiros e autoridades;

**(b)** a **exclusão da comunidade** pelo mantenedor: recusa de suporte,
remoção de contribuições e bloqueio nos canais oficiais do projeto; e

**(c)** a **denúncia às autoridades competentes** quando a lei impuser ou o
caso exigir (ex.: CSMAM/Lei 11.829/2008).

As Seções 3, 10 (escopo), 16–18 e 21 sobrevivem ao fim do uso do Aplicativo.

## 16. Isenção de garantias (em linha com a GPL)

**O APLICATIVO É FORNECIDO "NO ESTADO EM QUE SE ENCONTRA" ("AS IS"), SEM
GARANTIA DE QUALQUER TIPO.** Na máxima extensão permitida pela lei aplicável,
o mantenedor **renuncia a todas as garantias** — expressas, implícitas ou
legais —, incluindo garantias de comercialização, adequação a propósito
específico e não violação, nos termos da própria licença GPL. Não garantimos
que o Aplicativo seja ininterrupto, livre de erros, compatível com todos os
ambientes, ou que conteúdos gerados atendam aos seus objetivos.

## 17. Limitação de responsabilidade

Na máxima extensão permitida pela lei:

**(a)** o mantenedor **não responde** por danos indiretos, lucros cessantes,
perda de receita, de dados ou de uso, e outros danos intangíveis decorrentes
do uso do Aplicativo;

**(b)** o mantenedor **não responde por**: conduta de provedores de nuvem;
conteúdo do usuário ou de terceiros; indisponibilidade de modelos/motores de
terceiros; falhas de hardware, energia ou internet; **perda de arquivos
locais** (use backups — Seção 5); nem danos causados por uso em desacordo com
este Termo;

**(c)** considerando que o Aplicativo é **gratuito, fornecido sem garantias e
de natureza comunitária**, a responsabilidade total do mantenedor por
qualquer reclamação fica limitada a **R$ [VALOR SIMBÓLICO — ex.: 100,00]**;
⚠️ **DECISÃO:** definir com advogado(a) o teto adequado à ausência de
cobrança; e

**(d)** nada aqui limita responsabilidade que **não possa ser excluída por
lei** — inclusive por **dolo ou culpa grave** — nem direitos irrenunciáveis
eventualmente aplicáveis (CDC, LGPD).

## 18. Indenização

Você concorda em **indenizar e manter indene** o mantenedor e os colaboradores
do projeto, na medida da lei, contra reivindicações, perdas, danos, custos e
despesas (incluindo honorários razoáveis) decorrentes de: (i) seu Conteúdo do
Usuário; (ii) uso do Aplicativo em violação a este Termo ou à lei; (iii)
violação de direitos de terceiros — sobretudo **direito de voz e imagem sem
consentimento**; e (iv) uso das chaves de API e contas junto a provedores de
nuvem.

## 19. Atualizações e continuidade

- Por ser projeto de estudo mantido voluntariamente, **não há compromisso de
  atualização, correção, novos recursos, prazos de lançamento ou
  continuidade**. O projeto pode ser pausado ou descontinuado a qualquer
  momento, sem aviso.
- Por ser software livre sob GPL, **o código já publicado permanece
  utilizável, modificável e redistribuível pela comunidade** nos termos da
  licença, independentemente da continuidade do mantenedor.
- Caso alguma versão do Aplicativo realize verificação de atualizações, a
  consulta ocorre junto ao repositório público do projeto (Política de
  Privacidade, Seção 4.4) e não transmite os seus dados.

## 20. Alterações deste Termo

O mantenedor pode alterar este Termo. Alterações materiais serão comunicadas
por **aviso no Aplicativo** e/ou **publicação no repositório**, com
antecedência mínima de **30 (trinta) dias** quando possível. O uso continuado
após a vigência implica aceitação; se você discordar, deixe de usar e remova
o Aplicativo. Alterações exigidas por lei podem valer imediatamente.

## 21. Lei aplicável e foro

Este Termo é regido pelas **leis da República Federativa do Brasil**,
incluindo a LGPD (Lei 13.709/2018), o Marco Civil da Internet (Lei
12.965/2014) e o ECA (Lei 8.069/1990), aplicando-se o CDC (Lei 8.078/1990)
nos limites em que for aplicável.

Fica eleito o foro da comarca de **[CIDADE/UF DO DOMICÍLIO DO MANTENEDOR]**
para dirimir controvérsias, **salvo competência legal diversa** (inclusive
foros imperativos). Incentivamos resolver controvérsias por diálogo prévio
pelo canal **[E-MAIL DE CONTATO]**.

## 22. Disposições gerais

- **Nenhuma renúncia tácita:** a falta de exigência de qualquer disposição
  não constitui renúncia futura.
- **Separabilidade:** cláusulas inválidas serão limitadas ao mínimo
  necessário, permanecendo válido o restante do Termo.
- **Integração e hierarquia:** este Termo, a [Política de
  Privacidade](POLITICA_DE_PRIVACIDADE.md) e a licença GPL formam o acordo
  integral sobre o uso do Aplicativo; **quanto ao software, prevalece a GPL**
  (Seção 3).
- **Interpretação:** títulos são para conveniência; "incluindo" significa
  "incluindo, sem limitação".

## 23. Contato

- **Mantenedor:** [NOME COMPLETO DO MANTENEDOR] — pessoa física, sem CNPJ
- **E-mail:** [E-MAIL DE CONTATO] (dúvidas jurídicas e denúncias; **não é
  canal de suporte técnico** — Seção 13)
- **Repositório:** [URL DO REPOSITÓRIO]
- **Documento:** versão 2.0, de 12/09/2026 (vigência imediata após
  publicação)
