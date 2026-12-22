# Especificação do Win.Calend — para implementação por IA (Claude Code)

> **Nome do aplicativo:** **Win.Calend**. É o nome exibido ao usuário (título da página, tela de login, ícone na tela de início do iPhone, README). Nos identificadores técnicos usa-se `win-calend`.

> **Instrução ao implementador:** implemente este documento integralmente, na ordem das seções. Não adicione banco de dados, não adicione integração com WhatsApp e não mude as regras de negócio. Onde houver um valor marcado como **default**, use esse valor e deixe-o configurável; não pare a implementação para perguntar. Ao final, entregue o código, um `README.md` de instalação/operação e os testes da seção 13 passando.

> **Nota de implementação (dez/2026):** a pedido do dono, o Win.Calend foi implementado em **PHP 8.2** (sem Composer e sem etapa de build) para rodar em servidor Linux comum, no lugar do Node.js/Express previsto na seção 3. Regras de negócio, fluxo do chatbot, API, arquivos de dados e interface seguem esta especificação. A sessão usa a sessão nativa do PHP (ID aleatório em cookie `httpOnly`, `SameSite=Lax`, `Secure` sob HTTPS), e os testes rodam com `php tests/run.php`.

> **Ajustes pedidos pelo dono (dez/2026):** (1) toda pergunta de data aceita digitar ou escolher num calendário que abre na tela; (2) a observação é de cada pessoa/time e fica na mesma linha dela (bloco `[ESCALA_DATA]` ganhou `notes: [{assignee, text}]`; `observations` fica só para dados antigos), e a consulta lista, por dia, o evento e uma linha por pessoa com sua observação; (3) novo item de menu **Escala da semana (WhatsApp)**, que gera, para a semana de segunda a domingo, um texto com título em negrito (`*ESCALA SEMANAL*`), dia, dia da semana e cada pessoa com sua observação, identado, com botões Copiar e WhatsApp.

> **Funções (dez/2026):** antes de cada pessoa/time o chatbot pergunta a função, listando as já cadastradas em `data/funcoes.json` e cadastrando a que não existir (mesma lógica dos eventos, com auditoria `CREATE_ROLE`). O bloco `[ESCALA_DATA]` ganhou `roles: [{assignee, role}]`, e as linhas passam a ser `Função: Pessoa — observação`.

## 1. Objetivo

Construir o **Win.Calend**, um sistema web simples ("sisteminha direto"), **mobile first e com aparência e experiência de aplicativo Apple para iPhone** (seção 3.3), em formato de **chatbot de perguntas fechadas**, para que líderes consultem e modifiquem escalas de trabalho/ministério. O chatbot pergunta uma coisa de cada vez, o usuário responde (botões ou texto curto) e, ao final, a escala é gravada em **uma única agenda do Google Calendar**.

Requisitos centrais:

1. **Sem banco de dados.** Login e cadastros auxiliares ficam em arquivos JSON no servidor.
2. **Uma única agenda do Google** é a fonte da verdade das escalas.
3. **Eventos pré-cadastrados ou novos:** todo evento novo entra automaticamente na lista, com um tipo: `Regular`, `Anual` ou `Novidades`.
4. **Conflito tratado no fluxo:** se já houver escala naquela data para aquele evento, o chatbot diz quem está escalado e pergunta se é para **adicionar** (inserir mais uma pessoa/time) ou **trocar** (substituir). Na troca, pergunta o **motivo** e grava o motivo.
5. **Histórico completo:** cada troca grava nas observações do evento a data da mudança, quem era, quem passou a ser e o motivo. Se mudar 30 vezes, ficam as 30 mudanças — nada é apagado do histórico.
6. **Observação opcional** em cada lançamento.
7. **Consulta do calendário** por período (data inicial e final) ou por mês, retornando **data, dia da semana, evento e pessoa/time**. Pode haver eventos diferentes na mesma data.
8. **Auditoria:** guardar qual usuário inseriu, alterou ou excluiu cada dado.

## 2. Fora de escopo

- Leitura de grupos de WhatsApp ou qualquer mensageria externa.
- Banco de dados relacional ou NoSQL.
- Múltiplas agendas, recorrência automática de eventos, notificações/push.
- Aplicativo nativo de loja (App Store/Google Play). O Win.Calend é um **aplicativo web** mobile first que pode ser adicionado à tela de início do iPhone e abre em tela cheia, como um app (seção 3.3).
- Cadastro público de usuários (usuários são criados pelo administrador, seção 5.1).

## 3. Stack e arquitetura (decisão fechada)

- **Runtime:** Node.js 20 ou superior.
- **Backend:** Express, em um único processo.
- **Frontend:** HTML/CSS/JavaScript puro (sem framework, sem etapa de build), servido pelo próprio Express. Interface de chat: área de mensagens, botões de opção e campo de texto, **mobile first com visual de app iOS** (seção 3.3).
- **Google Calendar:** biblioteca oficial `googleapis`, Calendar API v3.
- **Senhas:** hash com `bcryptjs`. **Sessões:** cookie `httpOnly` assinado, validade de 8 horas (**default** configurável).
- **Persistência local:** arquivos em `data/` (seção 4). Escrita atômica: gravar em arquivo temporário e renomear.
- **Instância única:** o sistema roda em um só servidor/processo (sem balanceamento), porque o estado fica em arquivos locais. Documentar isso no README.

A máquina de estados do chatbot roda **no servidor**, vinculada à sessão do usuário. O frontend apenas exibe mensagens/opções e envia respostas. Isso garante que auditoria e validações não dependam do navegador.

### 3.1 Estrutura de pastas esperada

```text
win-calend/
  package.json
  README.md
  .env.example
  src/
    server.js          # Express, rotas e arquivos estáticos
    auth.js            # login, sessão, hash de senha
    store.js           # leitura/escrita atômica dos JSON e do JSONL
    googleCalendar.js  # cliente da Calendar API (isolado e substituível em testes)
    escala.js          # regras: conflito, título/descrição, histórico
    chatbot.js         # máquina de estados das perguntas
    audit.js           # registro de auditoria
  public/
    index.html
    app.js
    style.css          # mobile first, visual iOS (seção 3.3)
    manifest.webmanifest
    icons/
      apple-touch-icon.png  # 180x180
      icon-192.png
      icon-512.png
  scripts/
    create-user.js     # cria usuário no users.json (uso do administrador)
  data/
    users.json         # NÃO versionar
    eventos.json       # catálogo de eventos
    auditoria.jsonl    # NÃO versionar; somente acréscimo (append-only)
  test/
    chatbot.test.js
    escala.test.js
```

### 3.2 Configuração (`.env`)

```text
PORT=3000
SESSION_SECRET=<segredo longo e aleatório>
GOOGLE_CALENDAR_ID=<id da agenda única>
GOOGLE_SERVICE_ACCOUNT_KEY_FILE=./credentials/service-account.json
TIMEZONE=America/Sao_Paulo
```

Nenhum segredo vai para o repositório. O `.env.example` contém apenas os nomes das variáveis.

### 3.3 Interface mobile first com aparência de app iOS

O Win.Calend é desenhado **primeiro para o iPhone** (telas de 320 a 430 px de largura) e depois ampliado para telas maiores. A aparência e a experiência seguem as diretrizes de interface da Apple (Human Interface Guidelines) para iOS. Esta seção muda **só a apresentação**: o fluxo do chatbot, a API e as regras de negócio continuam exatamente como nas demais seções.

**App na tela de início (sem loja):**

- `index.html` com `<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">`, `<meta name="apple-mobile-web-app-capable" content="yes">`, `<meta name="mobile-web-app-capable" content="yes">`, `<meta name="apple-mobile-web-app-status-bar-style" content="default">`, `<meta name="apple-mobile-web-app-title" content="Win.Calend">`, `<meta name="theme-color">` (claro e escuro) e `<link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">`.
- `manifest.webmanifest` com `name` e `short_name` "Win.Calend", `display: "standalone"`, `start_url: "/"` e os ícones de 192 e 512 px.
- Ícone: quadrado, sem transparência, fundo na cor de destaque com um calendário simples em branco; o iOS arredonda os cantos sozinho. Não usar logotipos da Apple nem imagens de terceiros.
- Sem service worker e sem modo offline (fora de escopo); se não houver conexão, mostrar aviso amigável.
- O README explica como instalar no iPhone: abrir no Safari → Compartilhar → "Adicionar à Tela de Início".

**Visual:**

- Fonte do sistema: `font-family: -apple-system, BlinkMacSystemFont, "SF Pro Text", "Helvetica Neue", Arial, sans-serif`. Não embutir arquivos de fonte da Apple.
- Cores do iOS em variáveis CSS, com tema claro e escuro automático (`prefers-color-scheme`): destaque `#007AFF` (escuro `#0A84FF`), fundo agrupado `#F2F2F7` (escuro `#000000`), superfície `#FFFFFF` (escuro `#1C1C1E`), separadores `rgba(60,60,67,0.29)`, texto secundário `rgba(60,60,67,0.6)`, vermelho destrutivo `#FF3B30` (escuro `#FF453A`).
> **Atualização (pedido do usuário):** o visual passou a ser preto e branco, letras de 15 px, mensagens do Win.Calend sem balão e as do usuário em balão cinza à direita, opções em botões com borda, caixa de digitação arredondada com botão de enviar preto. Datas e meses são escolhidos num calendário dentro da conversa, com botão de confirmação; os itens abaixo descrevem a versão anterior.

- **Barra de navegação** fixa no topo, translúcida com desfoque (`backdrop-filter: saturate(180%) blur(20px)`), título "Win.Calend" e, durante um fluxo, o botão **"Cancelar"** à esquerda (texto azul, sem borda, como no iOS); fora de fluxo, **"Sair"** à direita. Ambos enviam os mesmos comandos já previstos (`cancelar` e logout).
- **Mensagens no estilo iMessage:** bolhas arredondadas (raio ~18 px); as do Win.Calend à esquerda em cinza claro (`#E9E9EB`, escuro `#26252A`), as do usuário à direita em azul com texto branco; agrupamento de bolhas seguidas e quebra de linha preservada (as listagens do calendário cabem sem rolagem horizontal).
- **Opções** (`options` da API) exibidas como lista agrupada inset do iOS: cartão branco com cantos de 10–12 px, uma opção por linha, altura mínima de 44 px, separadores finos, texto azul; opções de exclusão (ex.: "Confirmar exclusão") em vermelho; "Cancelar" separado, em negrito, como numa folha de ações. Opções tocadas ficam desabilitadas após o toque para evitar duplo envio.
- **Barra de digitação** fixa no rodapé, com campo em formato de cápsula, botão de enviar circular azul com seta para cima e respeito à área segura (`padding-bottom: env(safe-area-inset-bottom)`). Quando `input.type` for `none`, a barra mostra só as opções. Campos com `font-size` mínimo de 16 px para o Safari não dar zoom ao focar; teclado numérico (`inputmode="numeric"`) quando a pergunta for de data.
- **Tela de login** no estilo de formulário iOS: título grande "Win.Calend", campos "Usuário" e "Senha" num grupo inset, botão largo azul "Entrar", mensagem de erro em vermelho abaixo do grupo.
- Margens respeitando o entalhe e a Dynamic Island (`env(safe-area-inset-*)`), sem rolagem horizontal em nenhuma largura a partir de 320 px, e rolagem automática suave para a última mensagem.

**Experiência:**

- Toques com resposta imediata: realce ao pressionar (`:active`), sem atraso de 300 ms (`touch-action: manipulation`), sem destaque azul padrão do navegador (`-webkit-tap-highlight-color: transparent`).
- Animações curtas (200–300 ms) de entrada das bolhas e das opções; com `prefers-reduced-motion`, sem animação.
- Indicador de digitação (três pontos) enquanto aguarda a resposta do servidor.
- Acessibilidade: área de mensagens com `aria-live="polite"`, botões com rótulos legíveis pelo VoiceOver, tamanhos em `rem` para acompanhar o tamanho de texto do sistema, contraste AA.
- Telas maiores (tablet e computador, a partir de 768 px): o mesmo layout centralizado em uma coluna de no máximo 600 px, com o fundo agrupado ao redor.

## 4. Arquivos de dados

### 4.1 `data/users.json` — login

```json
{
  "users": [
    {
      "id": "usr_01",
      "username": "gabriel",
      "displayName": "Gabriel",
      "passwordHash": "$2a$10$...",
      "role": "admin",
      "active": true,
      "createdAt": "2026-12-21T17:00:00-03:00"
    }
  ]
}
```

- `role`: `admin` ou `lider`. **Default:** ambos podem consultar, inserir, trocar e excluir escalas; somente `admin` cria usuários (via script). Se o dono quiser restringir exclusão ao admin, é uma única flag de configuração.
- Senha nunca em texto puro, nunca retornada pela API, nunca registrada em log.
- Usuário com `active: false` não consegue entrar.

### 4.2 `data/eventos.json` — catálogo de eventos

```json
{
  "events": [
    {
      "id": "evt_culto-manha",
      "name": "Culto da manhã",
      "type": "Regular",
      "createdBy": "gabriel",
      "createdAt": "2026-12-21T17:00:00-03:00"
    }
  ]
}
```

- `type` aceita somente `Regular`, `Anual` ou `Novidades` (exatamente com essa grafia).
- O sistema começa com a lista vazia; os eventos nascem pelo fluxo de "evento novo" (seção 7.2, passo 3). Não inventar eventos do usuário; no máximo, deixar exemplos fictícios comentados no README.
- Duplicidade: comparar nome normalizado (sem acentos, minúsculas, espaços aparados). Se já existir evento com o mesmo nome, reutilizar o existente e avisar o usuário, em vez de criar outro.

### 4.3 `data/auditoria.jsonl` — auditoria

Uma linha JSON por ação, somente acréscimo: linhas nunca são editadas nem removidas pelo sistema. Formato na seção 10.

## 5. Autenticação

1. Tela de login com usuário e senha. Erro genérico ("Usuário ou senha inválidos") sem revelar qual campo falhou.
2. Limite de tentativas: após 5 falhas em 15 minutos para o mesmo usuário/IP, bloquear novas tentativas por 15 minutos (**default** configurável).
3. Após o login, o chatbot cumprimenta pelo `displayName` e abre o menu principal (seção 7.1).
4. Botão "Sair" encerra a sessão. Sessão expirada volta para o login sem perder dados já gravados.
5. Todas as rotas da API, exceto login, exigem sessão válida. Cookie com `SameSite=Lax`; em produção sob HTTPS, também `Secure`.

### 5.1 Criação de usuários

Script de linha de comando, executado pelo administrador no servidor:

```bash
npm run create-user -- --username maria --name "Maria Silva" --role lider
```

O script pede a senha no terminal (sem eco), grava apenas o hash em `users.json` e recusa `username` duplicado.

## 6. Integração com o Google Calendar

### 6.1 Acesso

Usar uma **conta de serviço** do Google Cloud com a Calendar API ativada. O dono compartilha a agenda única com o e-mail da conta de serviço, com permissão **"Fazer alterações em eventos"**. O arquivo de chave fica fora do repositório, apontado por `GOOGLE_SERVICE_ACCOUNT_KEY_FILE`. Documentar esse passo a passo no README, porque é a única etapa manual do dono.

### 6.2 Formato do evento na agenda

Cada escala é **um evento de dia inteiro** (**default**, pois horários não foram definidos; deixar o horário como evolução futura configurável):

- `start.date`: data da escala (`AAAA-MM-DD`); `end.date`: dia seguinte (regra da API para dia inteiro).
- `summary`: `<Nome do evento> — <Pessoa/Time>`; com várias pessoas, separar por `, ` (ex.: `Culto da manhã — Time A, Maria`).
- `description`: texto legível + bloco estruturado (seção 6.3).
- `extendedProperties.private`: `{ "source": "win-calend", "catalogEventId": "<id>", "eventType": "<tipo>" }`, para identificar os eventos do sistema e detectar conflito sem depender do título.

### 6.3 Descrição e histórico (append-only)

```text
Escala gerenciada pelo Win.Calend.
Evento: Culto da manhã (Regular)
Responsável(is): Time A
Observações: Chegar 30 minutos antes.

Histórico de alterações:
- 2026-12-21 14:30 — inserido por Gabriel: Time A.
- 2026-12-28 09:12 — troca por Maria: de Time A para Time B. Motivo: viagem do Time A.

[ESCALA_DATA]
{"version":1,"catalogEventId":"evt_culto-manha","eventName":"Culto da manhã","eventType":"Regular","assignees":["Time B"],"observations":["Chegar 30 minutos antes."],"history":[{"at":"2026-12-21T14:30:00-03:00","action":"CREATE","by":"gabriel","after":["Time A"]},{"at":"2026-12-28T09:12:00-03:00","action":"REPLACE","by":"maria","before":["Time A"],"after":["Time B"],"reason":"viagem do Time A"}]}
[/ESCALA_DATA]
```

Regras:

- O bloco `[ESCALA_DATA]` é a fonte estruturada de responsáveis, observações e histórico. A cada alteração, o sistema relê o evento, acrescenta uma entrada ao `history`, regenera o texto legível e atualiza o evento. Entradas antigas do histórico **nunca** são removidas nem reescritas.
- Se um evento da agenda não tiver o bloco (criado manualmente no Google), ele é ignorado nas consultas e não gera conflito. Se tiver `source=win-calend` mas o bloco estiver ilegível, exibir o evento na consulta com o título e **não** permitir alteração pelo chatbot, avisando o usuário.
- Aviso no README: não editar manualmente a descrição dos eventos do sistema.

### 6.4 Conflito

Há conflito quando já existe evento do sistema (`source=win-calend`) **na mesma data** e com o **mesmo `catalogEventId`**. Eventos diferentes na mesma data não conflitam e coexistem. Antes de gravar, reler a agenda e reverificar o conflito (proteção contra dois líderes lançando ao mesmo tempo); usar também uma trava em memória por `data + catalogEventId` durante a gravação.

## 7. Fluxo do chatbot (máquina de estados)

Regras gerais da conversa:

- Uma pergunta por vez, sempre com opções fechadas quando a resposta for uma escolha; texto livre só para data, nome de pessoa/time, nome de evento novo, motivo e observação.
- Em qualquer etapa, os comandos `cancelar` e `menu` interrompem o fluxo atual sem gravar nada e voltam ao menu principal. Botão "Cancelar" visível durante os fluxos.
- Resposta inválida: explicar o formato esperado e repetir a mesma pergunta, sem perder o que já foi respondido.
- Datas aceitas: `DD/MM/AAAA` (também aceitar `DD/MM` assumindo o ano atual e confirmando na tela). Validar data real do calendário. Data no passado é permitida (**default**), mas o resumo de confirmação a destaca.
- Nomes de pessoa/time: texto livre, 1 a 80 caracteres, espaços aparados. Não há cadastro de pessoas; o nome é gravado como digitado.

### 7.1 Menu principal

> Olá, Gabriel. O que você quer fazer?
> 1. Nova escala
> 2. Ver calendário
> 3. Excluir escala
> 4. Sair

### 7.2 Nova escala — perguntas em ordem

1. **Data:** "Qual é a data da escala? (DD/MM/AAAA)"
2. **Evento:** listar os eventos do catálogo agrupados por tipo, numerados, mais a opção final "Novo evento":

   ```text
   Qual é o evento?
   Regular:
   1. Culto da manhã
   2. Culto da noite
   Anual:
   3. Conferência anual
   Novidades:
   4. Vigília jovem
   5. Novo evento
   ```

   Grupo sem eventos não aparece. Se o catálogo estiver vazio, ir direto para o cadastro de evento novo.
3. **Evento novo** (se escolhido): perguntar o nome; depois o tipo, com opções fechadas `1. Regular`, `2. Anual`, `3. Novidades`. Gravar no catálogo (`eventos.json`) com `createdBy` do usuário logado, registrar auditoria `CREATE_CATALOG_EVENT` e seguir o fluxo já usando esse evento. Se o nome já existir (normalizado), avisar e usar o existente.
4. **Verificação de conflito** na data + evento (seção 6.4):
   - **Sem conflito:** ir para a pergunta 5.
   - **Com conflito:** dizer quem está escalado e perguntar com opções fechadas:

     > Já existe escala de **Culto da manhã** em **12/01/2026** (segunda-feira): **Time A**.
     > O que você quer fazer?
     > 1. Adicionar pessoa/time
     > 2. Trocar pessoa/time
     > 3. Cancelar

5. **Pessoa/time**, conforme o caminho:
   - Sem conflito ou **adicionar**: "Qual é o nome da pessoa ou do time?" Na adição, o nome entra junto dos que já estão; se o nome já estiver na escala (comparação normalizada), avisar e não duplicar.
   - **Trocar**: se houver mais de uma pessoa/time, primeiro perguntar quem sai (lista numerada + "Todos"). Depois: "Qual é o nome da nova pessoa ou do novo time?" e em seguida **"Qual é o motivo da troca?"** (obrigatório, texto livre). O motivo é gravado no histórico do evento e na auditoria.
6. **Observação:** "Quer adicionar alguma observação?" Opções `1. Sim` / `2. Não`. Se sim, "Digite a observação:" e gravar junto das observações do evento.
7. **Confirmação:** mostrar o resumo completo (data com dia da semana, evento e tipo, ação — inserir/adicionar/trocar com de/para e motivo —, pessoa/time e observação) e perguntar `1. Confirmar` / `2. Cancelar`. Nada é gravado antes da confirmação. A confirmação é idempotente: clique duplo ou reenvio não cria evento duplicado (token de confirmação por fluxo).
8. **Gravação e sucesso:** criar ou atualizar o evento no Google Calendar, registrar auditoria e responder, por exemplo: "Pronto: **Culto da manhã** em **12/01/2026** (segunda-feira) — **Time B**." Em caso de falha da API do Google, **não** afirmar sucesso: informar o erro, manter os dados do fluxo e oferecer `1. Tentar novamente` / `2. Cancelar`.
9. **Ver calendário:** "Quer ver o calendário?" `1. Sim` / `2. Não`. Se sim, seguir o fluxo da seção 8; se não, voltar ao menu principal.

## 8. Ver calendário

1. Perguntar o modo: `1. Período (data inicial e final)` / `2. Mês inteiro`.
   - Período: "Qual é a data inicial?" e depois "Qual é a data final?" (mesmo formato da seção 7). Data final anterior à inicial: avisar e repetir. Limite de 366 dias por consulta (**default**).
   - Mês: "Qual mês e ano? (MM/AAAA)"; o período vai do primeiro ao último dia do mês.
2. Buscar na agenda única apenas os eventos do sistema no período e listar ordenados por data e nome do evento, uma linha por escala, sempre com **data, dia da semana por extenso em português, evento e pessoa/time**:

   ```text
   Calendário de 01/01/2026 a 31/01/2026:
   04/01/2026 — domingo — Culto da manhã — Time A
   04/01/2026 — domingo — Culto da noite — Maria e João
   11/01/2026 — domingo — Culto da manhã — Time B (obs.: chegar 30 min antes)
   ```

   Observação, quando existir, aparece entre parênteses ao final da linha. Dia da semana calculado no fuso `America/Sao_Paulo`.
3. Período sem escalas: responder "Nenhuma escala encontrada no período." e voltar ao menu.
4. Ao final da listagem, perguntar: `1. Nova escala` / `2. Ver outro período` / `3. Menu principal`.

## 9. Excluir escala

> **Implementado (pedido do usuário):** no menu o item se chama "Cancelar escala" e abre direto uma lista das próximas escalas (de hoje a 60 dias, até 30 itens), agrupadas por dia, para tocar na que quer cancelar. "Outra data" (ou digitar uma data) volta ao passo 1 abaixo.

1. Perguntar a data e listar as escalas do sistema daquele dia, numeradas (evento — pessoa/time), mais "Cancelar".
2. Se a escala tiver mais de uma pessoa/time, perguntar: `1. Excluir a escala inteira` / `2. Remover só uma pessoa/time` (e, nesse caso, listar quem sai).
3. Perguntar o **motivo da exclusão** (obrigatório) e confirmar com resumo (`1. Confirmar exclusão` / `2. Cancelar`).
4. Excluir ou atualizar o evento no Google e registrar auditoria com a foto completa do que foi removido (seção 10), já que o evento excluído não guarda mais histórico na agenda.
5. Responder confirmando e voltar ao menu principal.

## 10. Auditoria

Toda ação que cria, altera ou exclui dado gera uma linha em `data/auditoria.jsonl` **antes** de responder sucesso ao usuário. Se a auditoria falhar, a operação é considerada falha e o usuário é avisado.

```json
{"at":"2026-12-28T09:12:00-03:00","userId":"usr_02","username":"maria","action":"REPLACE_ASSIGNEE","date":"2026-01-12","catalogEventId":"evt_culto-manha","eventName":"Culto da manhã","googleEventId":"abc123","before":["Time A"],"after":["Time B"],"reason":"viagem do Time A","observation":null}
```

- `action`: `CREATE_EVENT`, `ADD_ASSIGNEE`, `REPLACE_ASSIGNEE`, `REMOVE_ASSIGNEE`, `DELETE_EVENT`, `CREATE_CATALOG_EVENT`.
- `before`/`after`: lista de responsáveis antes e depois (em exclusão, `after` é `[]` e `before` guarda quem estava escalado).
- `reason`: obrigatório em troca e exclusão; `null` nos demais casos.
- Login com sucesso e falha também são registrados (`LOGIN_OK`, `LOGIN_FAIL`), sem senha.
- O histórico dentro da descrição do evento (seção 6.3) espelha as alterações daquele evento; a auditoria é o registro geral, inclusive do que foi excluído.

## 11. API interna (frontend ↔ backend)

```text
POST /api/login    { username, password }        -> { displayName, role }
POST /api/logout                                  -> { ok: true }
GET  /api/me                                      -> { username, displayName, role }
POST /api/chat     { text } ou { optionId }       -> resposta do chatbot
```

Resposta do chatbot, sempre neste formato, para o frontend ser genérico:

```json
{
  "messages": ["Qual é o evento?"],
  "options": [{ "id": "evt_culto-manha", "label": "1. Culto da manhã" }],
  "input": { "type": "text", "placeholder": "Digite aqui" }
}
```

- `options` pode ser vazio; `input.type` é `text` ou `none` (quando só botões são aceitos, ainda assim aceitar o número da opção digitado).
- O estado da conversa (etapa atual e respostas já dadas) fica na sessão do servidor, nunca no navegador.
- Erros retornam `{ "error": "mensagem amigável" }` com código HTTP adequado; detalhes técnicos só no log do servidor.

## 12. Segurança, operação e backup

- Servir sob HTTPS em produção (proxy reverso, por exemplo Caddy ou Nginx); documentar no README.
- `data/`, `.env` e a chave da conta de serviço fora do versionamento (`.gitignore`) e com permissão de leitura só para o usuário do processo.
- Backup diário de `data/` (os três arquivos) — é o único estado local; as escalas em si vivem no Google Calendar. Documentar como restaurar.
- Logs do servidor sem senhas, sem chave e sem conteúdo de sessão.
- Validação de toda entrada no servidor (tamanhos máximos: nome 80, motivo e observação 500 caracteres), mesmo com o frontend validando.

## 13. Testes e critérios de aceite

Testes automatizados com um cliente falso do Google Calendar (sem chamar a API real), cobrindo no mínimo:

1. Login correto, login com senha errada e usuário inativo.
2. Nova escala sem conflito cria evento de dia inteiro com título, bloco `[ESCALA_DATA]` e auditoria `CREATE_EVENT` do usuário certo.
3. Evento novo entra no catálogo com o tipo escolhido e aparece na próxima listagem, agrupado pelo tipo; nome duplicado (com/sem acento) não cria segundo evento.
4. Mesmo dia com eventos diferentes não gera conflito; mesmo dia e mesmo evento gera a pergunta adicionar/trocar/cancelar, mostrando quem está escalado.
5. Adicionar mantém os responsáveis atuais e acrescenta o novo; adicionar nome já presente não duplica.
6. Trocar exige motivo, atualiza título e responsáveis, e acrescenta ao histórico data, usuário, de/para e motivo — após 3 trocas seguidas, as 3 entradas continuam no histórico (regra vale para 30).
7. Observação opcional é gravada e aparece na consulta; fluxo sem observação não grava texto vazio.
8. Consulta por período e por mês lista data, dia da semana correto em português, evento e pessoa/time, em ordem; período vazio responde a mensagem prevista.
9. Excluir escala inteira e remover uma pessoa registram auditoria com `before`, motivo e usuário; evento some da consulta.
10. `cancelar` em qualquer etapa não grava nada; confirmação enviada duas vezes não duplica evento.
11. Falha simulada da API do Google não gera mensagem de sucesso nem auditoria de sucesso, e oferece tentar novamente.
12. Data inválida (ex.: `31/02/2026`) é recusada com explicação e a pergunta se repete.
13. Interface (seção 3.3): `index.html` tem as metatags de app iOS e o link para o `manifest.webmanifest`, e o manifest tem `name` "Win.Calend" e `display` "standalone".

Critério de entrega: `npm test` verde, sistema sobe com `npm start` a partir do README em máquina limpa, e o fluxo completo (login → nova escala → conflito → troca com motivo → ver calendário → excluir) funciona contra uma agenda de teste real do Google **pelo Safari do iPhone**, com o Win.Calend adicionado à tela de início, abrindo em tela cheia, sem rolagem horizontal e com todos os toques acessíveis (mínimo 44 px), nos temas claro e escuro.

## 14. Defaults assumidos e pontos para o dono confirmar

Estes pontos não foram definidos pelo dono; o sistema nasce com o default indicado e eles podem mudar sem reescrever o sistema:

| Ponto | Default adotado |
|---|---|
| Horário dos eventos | Dia inteiro, sem hora |
| Quem pode excluir | Qualquer líder logado (flag para restringir ao admin) |
| Eventos iniciais | Catálogo vazio; nascem pelo uso |
| Conta dona da agenda | Agenda compartilhada com a conta de serviço |
| Hospedagem | Um servidor único com HTTPS; domínio a definir |
| Sessão | 8 horas |
| Consulta máxima | 366 dias |
| Tema | Segue o claro/escuro do iPhone |
| Cor de destaque | Azul do sistema iOS (`#007AFF`) |
| Ícone do app | Calendário branco sobre fundo azul; trocável por arquivo |

> **Resumo para o implementador:** **Win.Calend**, chatbot web **mobile first com aparência e experiência de app iOS** (instalável na tela de início do iPhone), de perguntas fechadas, login em JSON sem banco de dados, uma agenda única do Google como fonte da verdade, conflito com adicionar ou trocar com motivo, histórico de trocas preservado nas observações do evento, consulta por período/mês com dia da semana, e auditoria de quem inseriu, alterou ou excluiu cada dado.
