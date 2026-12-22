# Win.Calend

Chatbot web de escalas, **feito para o celular, com visual de conversa simples em preto e branco (claro e escuro)**. Líderes entram com usuário e senha, respondem perguntas fechadas, e a escala é gravada em **uma única agenda do Google Calendar**. Não há banco de dados: login, catálogo de eventos e auditoria ficam em arquivos na pasta `data/`.

Feito em **PHP 8.2**, sem Composer e sem etapa de build: roda em qualquer servidor Linux com Apache ou Nginx e PHP 8.2 ou superior.

A especificação completa está em [`docs/especificacao.md`](docs/especificacao.md).

## Como funciona

- **Nova escala:** data → evento (do catálogo ou novo, com tipo `Regular`, `Anual` ou `Novidades`) → **função** (da lista ou nova) → pessoa/time → observação opcional daquela pessoa → confirmação.
- **Funções:** o Win.Calend lista as funções já cadastradas (Vocal, Teclado, Som...) e cadastra na hora a que ainda não existe, em `data/funcoes.json`. Cada pessoa aparece com a função: `Vocal: Maria — chegar 30 min antes`. Na troca, quem entra pode ficar com a mesma função de quem sai.
- **Datas:** dá para digitar (`DD/MM/AAAA`, `DD/MM` ou só os números) ou escolher no calendário que aparece dentro da conversa: toque no dia e depois em "Escolher DD/MM/AAAA" (nada é enviado só de tocar no dia).
- **Observação por pessoa:** cada observação fica ligada à pessoa/time e aparece na mesma linha dela (ex.: `Time A — chegar 30 min antes`), na agenda, na consulta e no texto do WhatsApp.
- **Conflito:** se já houver escala daquele evento naquela data, o Win.Calend mostra quem está escalado e pergunta se é para **adicionar** ou **trocar**. A troca exige motivo.
- **Histórico:** cada alteração fica na descrição do evento no Google (texto legível + bloco `[ESCALA_DATA]`). Nada é apagado: 30 trocas = 30 entradas.
- **Ver calendário:** por período ou por mês, agrupado por dia: data e dia da semana, o evento e, abaixo, uma linha por pessoa/time com a observação dela.
- **Escala da semana (WhatsApp):** escolhe esta semana, a próxima ou qualquer data (semana de segunda a domingo) e o Win.Calend monta um texto pronto, com título em negrito, para **Copiar** ou abrir direto no **WhatsApp**:

  ```text
  *ESCALA SEMANAL*
  21/12/2026 a 27/12/2026

  *27/12/2026 — Domingo*
     Culto da manhã
        • Time A — chegar 30 min antes
        • Maria — leva o violão
  ```
- **Pesquisa:** a lupa no topo abre `pesquisa.html`. Filtros combináveis e opcionais: tipo de evento ou evento (lista), função (lista), período e descrição (contém o texto, mínimo 3 letras, sem diferenciar acento ou maiúscula). Período em branco vale de hoje até um ano.
- **Lembretes:** cada pessoa marca, na pesquisa, as escalas de que quer ser lembrada (uma a uma ou "Lembrar de todas"). O balão de mensagem no topo mostra bolinha vermelha quando há escala marcada na semana atual (segunda a domingo) e abre os lembretes da semana; bolinha verde quando só há lembretes em outras semanas e abre todos. Guardado em `data/lembretes.json` (fora do Git). Escalas canceladas somem sozinhas.
- **Descrição:** o que antes era "pessoa ou time" agora é **Descrição** (pessoa, grupo, música ou outra). Para mais de uma, separe por vírgula; " e " não separa mais, para não quebrar nomes de músicas.
- **Editar escala:** toque numa das próximas escalas e corrija a descrição, a função, o evento ou a data, com motivo. Pessoas, funções, observações e histórico continuam no mesmo evento do Google. Se o destino já tiver escala do mesmo evento, nada é alterado.
- **Cancelar escala:** mostra a lista das próximas escalas (60 dias), agrupadas por dia; toque na que quer cancelar (ou em "Outra data"). Dá para cancelar a escala inteira ou só uma pessoa/time, com motivo obrigatório.
- **Pessoas (só administradores):** cadastrar pessoa (nome, usuário, perfil, telefone e senha inicial) e alterar o perfil de quem já existe. A mudança de perfil vale na hora, sem novo login.
- **Perfis:** todos podem ver a escala. Além disso, cada pessoa pode ter qualquer combinação de: **cadastrar** (criar escala ou adicionar alguém nela), **alterar** (trocar uma pessoa por outra e editar a escala) e **excluir** (cancelar a escala ou tirar alguém dela). Atalhos: *Administrador* (tudo, inclusive cadastrar pessoas), *Líder* (as três) e *Só ver a escala*. Quem foi criado antes dos perfis, ou pelo script `create-user.php`, continua com as três permissões.
- **Minha conta:** cada pessoa troca a própria senha (pede a atual e a nova duas vezes) e cadastra, altera ou remove o próprio telefone. Senhas nunca aparecem na conversa e só o hash é gravado.
- **Treinamento:** o ícone de livro no canto do topo abre `treinamento.html`, com o passo a passo e os prints de cada tela. O operador (quem não é administrador nem líder completo) vê só o treinamento de operador. Líder e administrador escolhem entre Operador, Líder e Administrador. Os prints ficam em `public/treinamento/`.
- **Auditoria:** cada login, inclusão, alteração e exclusão vira uma linha em `data/auditoria.jsonl`, com o usuário que fez.
- Em qualquer etapa, **Cancelar** (ou digitar `cancelar` / `menu`) volta ao menu sem gravar nada.

## Requisitos do servidor

- Linux com **PHP 8.2+** e as extensões `curl`, `openssl` e `json` (vêm ativas na maioria das hospedagens). `mbstring` e `intl` não são necessárias.
- Apache (com `.htaccess`) ou Nginx com PHP-FPM.
- **HTTPS** (Let's Encrypt, por exemplo). Sem HTTPS o iPhone não trata o site como app e o cookie de sessão não sai com `Secure`.
- Acesso ao Google Cloud Console e à agenda que será usada.

## Instalação

1. Envie a pasta do projeto para o servidor (por `git clone` ou FTP), por exemplo em `/var/www/win-calend`.
2. **Aponte o domínio (raiz do site) para a pasta `public/`.** Assim `src/`, `data/`, `.env` e as credenciais ficam fora do alcance do navegador.
   - Se a hospedagem não deixa escolher a pasta raiz, aponte para a pasta do projeto: o `.htaccess` da raiz redireciona tudo para `public/` e bloqueia as outras pastas (precisa de `mod_rewrite`).
3. Copie a configuração: `cp .env.example .env` e preencha:

   | Variável | O que é |
   |---|---|
   | `GOOGLE_CALENDAR_ID` | ID da agenda única (passo 5 de "Conectar a agenda") |
   | `GOOGLE_SERVICE_ACCOUNT_KEY_FILE` | Caminho da chave da conta de serviço, por padrão `./credentials/service-account.json` |
   | `TIMEZONE` | Fuso, padrão `America/Sao_Paulo` |

   Opcionais: `SESSION_HOURS` (8), `LOGIN_MAX_FAILURES` (5), `LOGIN_WINDOW_MINUTES` (15), `LOGIN_BLOCK_MINUTES` (15), `MAX_QUERY_DAYS` (366), `DELETE_ADMIN_ONLY` (`false`; com `true`, só administradores veem "Cancelar escala"), `COOKIE_SECURE` (automático sob HTTPS), `DATA_DIR` (`./data`).
4. Permissões: a pasta `data/` precisa ser gravável pelo usuário do PHP (ex.: `www-data`):

   ```bash
   chown -R www-data:www-data data
   chmod 700 data credentials
   chmod 600 .env credentials/*.json
   ```

### Conectar a agenda do Google (única etapa manual)

1. Entre em <https://console.cloud.google.com/> e crie um projeto (ex.: "Win.Calend").
2. Em **APIs e serviços → Biblioteca**, ative a **Google Calendar API**.
3. Em **APIs e serviços → Credenciais → Criar credenciais → Conta de serviço**, crie a conta (nenhum papel é necessário).
4. Abra a conta de serviço → **Chaves → Adicionar chave → JSON**. Salve o arquivo como `credentials/service-account.json` dentro do projeto. **Nunca** versione nem deixe esse arquivo dentro de `public/`.
5. No Google Agenda (navegador), abra **Configurações** da agenda que será usada:
   - em **Compartilhar com pessoas específicas**, adicione o e-mail da conta de serviço (termina em `iam.gserviceaccount.com`) com a permissão **"Fazer alterações em eventos"**;
   - em **Integrar agenda**, copie o **ID da agenda** para `GOOGLE_CALENDAR_ID`.

### Criar usuários

Só o administrador, pelo terminal (SSH) do servidor:

```bash
php scripts/create-user.php --username gabriel --name "Gabriel" --role admin
php scripts/create-user.php --username maria --name "Maria Silva" --role lider
```

A senha é pedida no terminal, sem aparecer na tela, e só o hash bcrypt é gravado em `data/users.json`. Para desativar alguém, mude `"active": true` para `false` nesse arquivo. Depois de criar, confira o dono do arquivo: `chown www-data:www-data data/users.json`.

### Exemplo de Nginx

```nginx
server {
    listen 443 ssl;
    server_name escala.seudominio.com.br;
    root /var/www/win-calend/public;
    index index.html;

    location / {
        try_files $uri $uri/ =404;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
    }

    location ~ /\. { deny all; }
    types { application/manifest+json webmanifest; }
}
```

No Apache, com o `DocumentRoot` em `public/`, não é preciso configurar mais nada.

## Testar sem o Google (demonstração)

```bash
php scripts/demo.php        # http://localhost:8000
```

Sobe o servidor embutido do PHP com uma agenda falsa e o usuário `demo` / senha `demo1234`. Nada vai para o Google nem para `data/`.

Para testar com os **seus** usuários antes de ligar o Google, coloque `AGENDA_DEMO=1` no `.env`. As escalas vão para uma agenda de teste em `data/demo-agenda.json`. Quando o Google estiver configurado, apague essa linha.

## Usar no iPhone como app

1. Abra o endereço do Win.Calend no **Safari**.
2. Toque em **Compartilhar** → **Adicionar à Tela de Início** → **Adicionar**.
3. O ícone do Win.Calend aparece na tela de início e abre em tela cheia, como um app, seguindo o tema claro ou escuro do iPhone.

Funciona também em Android, tablet e computador (no computador o app fica numa coluna centralizada).

## Operação

- **Um único servidor.** O estado local (usuários, catálogo, auditoria, sessões e conversas em andamento) fica em `data/`, então não use várias máquinas com balanceamento. Várias requisições ao mesmo tempo no mesmo servidor são seguras (travas de arquivo).
- As sessões ficam em `data/sessions/` e expiram em 8 horas. Sessão expirada volta para o login sem perder nada gravado.
- Erros técnicos vão para o log de erros do PHP (sem senha, chave ou sessão); o usuário só vê mensagens amigáveis.

### Backup e restauração

As escalas vivem no Google Calendar. O estado local é `data/`; o que importa são `users.json`, `eventos.json` e `auditoria.jsonl`. Faça backup diário, por exemplo com cron:

```cron
0 3 * * * tar czf /backup/win-calend-$(date +\%F).tgz -C /var/www/win-calend data/users.json data/eventos.json data/auditoria.jsonl
```

Para restaurar: extraia o arquivo por cima do projeto (`tar xzf /backup/win-calend-AAAA-MM-DD.tgz -C /var/www/win-calend`) e confira o dono dos arquivos (`chown -R www-data:www-data data`).

## Cuidados

- **Não edite à mão a descrição dos eventos criados pelo Win.Calend** no Google Agenda. Ela guarda o histórico e o bloco `[ESCALA_DATA]`. Se o bloco ficar ilegível, a escala continua aparecendo na consulta, mas fica somente leitura no Win.Calend.
- Eventos criados direto no Google (sem o Win.Calend) são ignorados.
- O catálogo de eventos começa vazio e cresce pelo uso. Exemplo fictício de como ele fica:

  ```json
  { "events": [
    { "id": "evt_culto-da-manha", "name": "Culto da manhã", "type": "Regular", "createdBy": "gabriel", "createdAt": "2026-12-21T17:00:00-03:00" }
  ] }
  ```

## Testes

```bash
php tests/run.php
```

Usam uma agenda falsa (sem chamar a API real) e cobrem os 13 critérios da seção 13 da especificação.

## Estrutura

```text
public/              raiz do site: interface (HTML/CSS/JS, visual iOS) e api/index.php
src/                 código PHP
  Api.php            rotas da API (login, logout, me, chat)
  Auth.php           login, bcrypt, limite de tentativas
  Chatbot.php        máquina de estados das perguntas
  Escala.php         conflito, título/descrição, histórico, trava
  GoogleCalendar.php cliente da Calendar API (cURL + OpenSSL, sem Composer)
  FakeCalendar.php   agenda falsa (testes e demonstração)
  Catalog.php, Audit.php, Store.php, Config.php, Dates.php, Text.php
scripts/             create-user.php e demo.php
data/                eventos.json (o resto é gerado e não é versionado)
tests/               testes (php tests/run.php)
```
