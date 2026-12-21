# Win.Calend

Chatbot web de escalas, **mobile first e com cara de app de iPhone**. Líderes entram com usuário e senha, respondem perguntas fechadas, e a escala é gravada em **uma única agenda do Google Calendar**. Não há banco de dados: login, catálogo de eventos e auditoria ficam em arquivos na pasta `data/`.

A especificação completa está em [`docs/especificacao.md`](docs/especificacao.md).

## Como funciona

- **Nova escala:** data → evento (do catálogo ou novo, com tipo `Regular`, `Anual` ou `Novidades`) → pessoa/time → observação opcional → confirmação.
- **Conflito:** se já houver escala daquele evento naquela data, o Win.Calend mostra quem está escalado e pergunta se é para **adicionar** ou **trocar**. A troca exige motivo.
- **Histórico:** cada alteração fica na descrição do evento no Google (texto legível + bloco `[ESCALA_DATA]`). Nada é apagado: 30 trocas = 30 entradas.
- **Ver calendário:** por período ou por mês, com data, dia da semana, evento e pessoa/time.
- **Excluir:** a escala inteira ou só uma pessoa/time, com motivo obrigatório.
- **Auditoria:** cada login, inclusão, alteração e exclusão vira uma linha em `data/auditoria.jsonl`, com o usuário que fez.
- Em qualquer etapa, **Cancelar** (ou digitar `cancelar` / `menu`) volta ao menu sem gravar nada.

## Requisitos

- Node.js 20 ou superior.
- Uma conta Google com a agenda que será usada, e acesso ao Google Cloud Console.

## Instalação

```bash
git clone https://github.com/gcnunes7/escala.git win-calend
cd win-calend
npm install
cp .env.example .env
```

Edite o `.env`:

| Variável | O que é |
|---|---|
| `PORT` | Porta do servidor (padrão 3000) |
| `SESSION_SECRET` | Segredo longo e aleatório. Gere com `node -e "console.log(require('crypto').randomBytes(48).toString('hex'))"` |
| `GOOGLE_CALENDAR_ID` | ID da agenda única (passo 5 abaixo) |
| `GOOGLE_SERVICE_ACCOUNT_KEY_FILE` | Caminho da chave da conta de serviço, por padrão `./credentials/service-account.json` |
| `TIMEZONE` | Fuso, padrão `America/Sao_Paulo` |

Opcionais: `SESSION_HOURS` (8), `LOGIN_MAX_FAILURES` (5), `LOGIN_WINDOW_MINUTES` (15), `LOGIN_BLOCK_MINUTES` (15), `MAX_QUERY_DAYS` (366), `DELETE_ADMIN_ONLY` (`false`; com `true`, só administradores veem "Excluir escala"), `COOKIE_SECURE` (ligado automaticamente com `NODE_ENV=production`), `DATA_DIR` (`./data`).

### Conectar a agenda do Google (única etapa manual)

1. Entre em <https://console.cloud.google.com/>, crie um projeto (ex.: "Win.Calend").
2. Em **APIs e serviços → Biblioteca**, ative a **Google Calendar API**.
3. Em **APIs e serviços → Credenciais → Criar credenciais → Conta de serviço**, crie a conta (nenhum papel é necessário).
4. Abra a conta de serviço → **Chaves → Adicionar chave → JSON**. Salve o arquivo como `credentials/service-account.json` dentro do projeto. **Nunca** versione esse arquivo.
5. No Google Agenda (navegador), abra **Configurações** da agenda que será usada:
   - em **Compartilhar com pessoas específicas**, adicione o e-mail da conta de serviço (termina em `iam.gserviceaccount.com`) com a permissão **"Fazer alterações em eventos"**;
   - em **Integrar agenda**, copie o **ID da agenda** para `GOOGLE_CALENDAR_ID`.

### Criar usuários

Só o administrador, no servidor:

```bash
npm run create-user -- --username gabriel --name "Gabriel" --role admin
npm run create-user -- --username maria --name "Maria Silva" --role lider
```

A senha é pedida no terminal, sem aparecer na tela, e só o hash bcrypt é gravado em `data/users.json`. Para desativar alguém, mude `"active": true` para `false` nesse arquivo.

### Subir

```bash
npm start
```

Abra `http://localhost:3000`.

### Testar sem o Google (demonstração)

```bash
npm run demo
```

Sobe com uma agenda falsa em memória e o usuário `demo` / senha `demo1234`. Nada é gravado no Google nem em `data/`.

## Usar no iPhone como app

1. Abra o endereço do Win.Calend no **Safari**.
2. Toque em **Compartilhar** → **Adicionar à Tela de Início** → **Adicionar**.
3. O ícone do Win.Calend aparece na tela de início e abre em tela cheia, como um app, seguindo o tema claro ou escuro do iPhone.

Funciona também em Android, tablet e computador (no computador o app fica numa coluna centralizada).

## Produção

- **Um único processo/servidor.** O estado local (usuários, catálogo, auditoria, sessões e conversas em andamento) fica em arquivos e na memória do processo, então não use balanceamento com várias instâncias. Reiniciar o servidor só desloga os usuários; nada gravado se perde.
- **HTTPS obrigatório**, com proxy reverso. Exemplo com Caddy (`Caddyfile`):

  ```
  escala.seudominio.com.br {
      reverse_proxy localhost:3000
  }
  ```

  Rode o Node com `NODE_ENV=production` para o cookie de sessão sair com `Secure`.
- Permissões: `chmod 600 .env credentials/*.json data/*` e `chmod 700 data credentials`, com o dono sendo o usuário que roda o processo.
- Mantenha o processo vivo com `systemd` ou `pm2`.

### Backup e restauração

As escalas vivem no Google Calendar. O único estado local é `data/` (`users.json`, `eventos.json`, `auditoria.jsonl`). Faça backup diário, por exemplo com cron:

```cron
0 3 * * * tar czf /backup/win-calend-$(date +\%F).tgz -C /caminho/do/win-calend data
```

Para restaurar: pare o servidor, extraia o arquivo por cima da pasta `data/` (`tar xzf /backup/win-calend-AAAA-MM-DD.tgz -C /caminho/do/win-calend`) e suba de novo.

## Cuidados

- **Não edite à mão a descrição dos eventos criados pelo Win.Calend** no Google Agenda. Ela guarda o histórico e o bloco `[ESCALA_DATA]`. Se o bloco ficar ilegível, a escala continua aparecendo na consulta, mas fica somente leitura no Win.Calend.
- Eventos criados direto no Google (sem o Win.Calend) são ignorados.
- O catálogo de eventos começa vazio e cresce pelo uso. Exemplos fictícios de como ele fica:

  ```json
  { "events": [
    { "id": "evt_culto-da-manha", "name": "Culto da manhã", "type": "Regular", "createdBy": "gabriel", "createdAt": "2026-12-21T17:00:00-03:00" }
  ] }
  ```

## Testes

```bash
npm test
```

Usam uma agenda falsa (sem chamar a API real) e cobrem os 13 critérios da seção 13 da especificação.

## Estrutura

```text
src/
  server.js          Express, rotas e arquivos estáticos
  auth.js            login, sessão, limite de tentativas
  store.js           leitura/escrita atômica dos JSON e do JSONL
  googleCalendar.js  cliente da Calendar API
  fakeCalendar.js    agenda falsa (testes e demonstração)
  escala.js          conflito, título/descrição, histórico, trava
  chatbot.js         máquina de estados das perguntas
  catalog.js         catálogo de eventos
  audit.js           auditoria
  dates.js, text.js  utilitários de data e texto
public/              interface (HTML/CSS/JS puro, visual iOS)
scripts/             create-user.js e demo.js
data/                eventos.json (users.json e auditoria.jsonl não são versionados)
test/                testes (node --test)
```
