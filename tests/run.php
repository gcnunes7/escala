<?php
declare(strict_types=1);

// Testes da seção 13 da especificação. Rodar: php tests/run.php

require __DIR__ . '/helpers.php';

// ---------- 1. Login ----------

test('1. login correto, senha errada e usuário inativo', function () {
    $ctx = setup([
        ['username' => 'gabriel', 'displayName' => 'Gabriel', 'role' => 'admin', 'password' => 'certa-123456'],
        ['username' => 'joao', 'displayName' => 'João', 'password' => 'certa-123456', 'active' => false],
    ]);
    $api = $ctx->api;
    $s = [];
    [$st, $body, $action] = $api->handle('POST', 'login', ['username' => 'Gabriel', 'password' => 'certa-123456'], $s, '1.1.1.1');
    eq($st, 200);
    eq($body, ['displayName' => 'Gabriel', 'role' => 'admin']);
    eq($action, 'login');

    [$st, $body] = $api->handle('POST', 'chat/start', [], $s, '1.1.1.1');
    eq($body['messages'][0], 'Olá, Gabriel. O que você quer fazer?');
    eq(labels($body), ['1. Nova escala', '2. Editar escala', '3. Ver calendário', '4. Escala da semana (WhatsApp)', '5. Cancelar escala', '6. Pessoas (cadastro e perfis)', '7. Minha conta (senha e telefone)', '8. Sair']);

    [$st, $body] = $api->handle('GET', 'me', [], $s, '1.1.1.1');
    eq($body, ['username' => 'gabriel', 'displayName' => 'Gabriel', 'role' => 'admin', 'level' => 'admin']);

    $x = [];
    [$st, $body] = $api->handle('POST', 'login', ['username' => 'gabriel', 'password' => 'errada'], $x, '1.1.1.1');
    eq($st, 401);
    eq($body['error'], 'Usuário ou senha inválidos');
    [$st, $body] = $api->handle('POST', 'login', ['username' => 'ninguem', 'password' => 'x'], $x, '1.1.1.1');
    eq($body['error'], 'Usuário ou senha inválidos');
    [$st, $body] = $api->handle('POST', 'login', ['username' => 'joao', 'password' => 'certa-123456'], $x, '1.1.1.1');
    eq($st, 401);
    eq($body['error'], 'Usuário ou senha inválidos');

    [$st] = $api->handle('POST', 'chat', ['text' => 'oi'], $x, '1.1.1.1');
    eq($st, 401, 'sem sessão não acessa o chat');

    eq(array_column($ctx->audit(), 'action'), ['LOGIN_OK', 'LOGIN_FAIL', 'LOGIN_FAIL', 'LOGIN_FAIL']);
    $raw = (string) file_get_contents($ctx->dataDir . '/auditoria.jsonl');
    ok(!str_contains($raw, 'certa-123456') && !str_contains($raw, 'errada'), 'senha nunca vai para a auditoria');

    // Sessão expira em 8 horas
    $ctx->now = $ctx->now->modify('+8 hours +1 minute');
    [$st] = $api->handle('GET', 'me', [], $s, '1.1.1.1');
    eq($st, 401, 'sessão expirada');

    // Sair
    $ctx->now = new DateTimeImmutable('2026-12-21T17:30:00Z');
    $s2 = [];
    $api->handle('POST', 'login', ['username' => 'gabriel', 'password' => 'certa-123456'], $s2, '1.1.1.1');
    [$st, $body, $action] = $api->handle('POST', 'logout', [], $s2, '1.1.1.1');
    eq($body, ['ok' => true]);
    eq($action, 'logout');
    [$st] = $api->handle('POST', 'chat', ['text' => 'menu'], $s2, '1.1.1.1');
    eq($st, 401);
});

test('1b. bloqueia após 5 falhas em 15 minutos', function () {
    $ctx = setup([['username' => 'gabriel', 'password' => 'certa-123456']]);
    $s = [];
    for ($i = 0; $i < 5; $i++) {
        $ctx->api->handle('POST', 'login', ['username' => 'gabriel', 'password' => 'errada'], $s, '2.2.2.2');
    }
    [$st] = $ctx->api->handle('POST', 'login', ['username' => 'gabriel', 'password' => 'certa-123456'], $s, '2.2.2.2');
    eq($st, 429);
    $ctx->now = $ctx->now->modify('+16 minutes');
    [$st] = $ctx->api->handle('POST', 'login', ['username' => 'gabriel', 'password' => 'certa-123456'], $s, '2.2.2.2');
    eq($st, 200);
});

// ---------- 2. Nova escala ----------

test('2. nova escala sem conflito cria evento de dia inteiro com título, bloco e auditoria', function () {
    $ctx = setup();
    $chat = new Chat($ctx, 'maria');
    [$r, $confirm] = nova_escala($chat, ['date' => '12/01/2026', 'event' => 'Culto da manhã', 'name' => 'Time A']);
    matches('#Data: 12/01/2026 \(segunda-feira\) ⚠️ data no passado#u', $confirm['messages'][0]);
    eq($r['messages'][0], 'Pronto: **Culto da manhã** em **12/01/2026** (segunda-feira) — **Time A**.');
    eq(last_msg($r), 'Quer ver o calendário?');

    $ev = only_event($ctx);
    eq($ev['start'], ['date' => '2026-01-12']);
    eq($ev['end'], ['date' => '2026-01-13']);
    eq($ev['summary'], 'Culto da manhã — Time A');
    eq($ev['extendedProperties']['private']['source'], 'win-calend');
    eq($ev['extendedProperties']['private']['eventType'], 'Regular');
    matches('#^Escala gerenciada pelo Win\.Calend\.\nEvento: Culto da manhã \(Regular\)\nDescrição:\n- Vocal: Time A\n#u', $ev['description']);
    matches('#- 2026-12-21 14:30 — inserido por Maria: Time A\.#u', $ev['description']);
    $data = block($ev);
    eq($data['version'], 1);
    eq($data['assignees'], ['Time A']);
    eq($data['observations'], []);
    eq($data['notes'], []);
    eq($data['history'][0]['action'], 'CREATE');
    eq($data['history'][0]['by'], 'maria');
    eq($data['history'][0]['at'], '2026-12-21T14:30:00-03:00');

    $a = audits($ctx, 'CREATE_EVENT')[0];
    eq($a['username'], 'maria');
    eq($a['userId'], 'usr_02');
    eq($a['date'], '2026-01-12');
    eq($a['googleEventId'], $ev['id']);
    eq($a['after'], ['Time A']);
    eq($a['reason'], null);
    eq($a['at'], '2026-12-21T14:30:00-03:00');
});

// ---------- 3. Catálogo ----------

test('3. evento novo entra no catálogo agrupado por tipo; nome duplicado (com/sem acento) não duplica', function () {
    $ctx = setup();
    $chat = new Chat($ctx);
    $r = $chat->choose($chat->first, 'Nova escala');
    $r = $chat->say('04/01/2026');
    ok(any_msg($r, 'Ainda não há eventos'), 'catálogo vazio vai direto ao cadastro');
    $r = $chat->say('Culto da manhã');
    eq(labels($r), ['1. Regular', '2. Anual', '3. Novidades']);
    $r = $chat->choose($r, 'Regular');
    $r = role($chat, $r);
    eq(last_msg($r), 'Qual é a descrição para **Vocal**? Pode ser pessoa, grupo, música ou outra descrição. Para mais de uma, separe por vírgula.');

    $cat = json_decode((string) file_get_contents($ctx->dataDir . '/eventos.json'), true);
    eq(count($cat['events']), 1);
    eq($cat['events'][0]['name'], 'Culto da manhã');
    eq($cat['events'][0]['type'], 'Regular');
    eq($cat['events'][0]['createdBy'], 'gabriel');
    $a = audits($ctx, 'CREATE_CATALOG_EVENT')[0];
    eq($a['username'], 'gabriel');
    eq($a['catalogEventId'], $cat['events'][0]['id']);

    foreach ([['Conferência anual', 'Anual'], ['Vigília jovem', 'Novidades']] as [$name, $type]) {
        $r = $chat->say('menu');
        $r = $chat->choose($r, 'Nova escala');
        $r = $chat->say('04/01/2026');
        $r = $chat->choose($r, 'Novo evento');
        $r = $chat->say($name);
        $r = $chat->choose($r, $type);
    }

    $r = $chat->say('menu');
    $r = $chat->choose($r, 'Nova escala');
    $r = $chat->say('04/01/2026');
    eq(last_msg($r), 'Qual é o evento?');
    eq(array_map(static fn ($o) => [$o['group'] ?? null, $o['label']], $r['options']), [
        ['Regular', '1. Culto da manhã'],
        ['Anual', '2. Conferência anual'],
        ['Novidades', '3. Vigília jovem'],
        [null, '4. Novo evento'],
    ]);

    $r = $chat->choose($r, 'Novo evento');
    $r = $chat->say('  CULTO DA MANHA ');
    ok(any_msg($r, 'já existe'), 'avisa que já existe');
    $cat = json_decode((string) file_get_contents($ctx->dataDir . '/eventos.json'), true);
    eq(count($cat['events']), 3);
});

// ---------- 4. Conflito ----------

test('4. eventos diferentes no mesmo dia não conflitam; mesmo evento pergunta adicionar/trocar/cancelar', function () {
    $ctx = setup();
    $chat = new Chat($ctx);
    nova_escala($chat, ['date' => '04/01/2026', 'event' => 'Culto da manhã', 'name' => 'Time A']);
    [$second] = nova_escala($chat, ['date' => '04/01/2026', 'event' => 'Culto da noite', 'name' => 'Maria']);
    ok(str_starts_with($second['messages'][0], 'Pronto:'));
    eq(count($ctx->events()), 2);

    $r = $chat->say('menu');
    $r = $chat->choose($r, 'Nova escala');
    $r = $chat->say('04/01/2026');
    $r = $chat->choose($r, 'Culto da manhã');
    eq($r['messages'][0], 'Já existe escala de **Culto da manhã** em **04/01/2026** (domingo): **Time A**.');
    eq($r['messages'][1], 'O que você quer fazer?');
    eq(labels($r), ['1. Adicionar descrição', '2. Trocar descrição', '3. Cancelar']);
    $r = $chat->say('3');
    ok(any_msg($r, 'Nada foi gravado'));
});

// ---------- 5. Adicionar ----------

test('5. adicionar mantém os atuais e acrescenta; nome já presente não duplica', function () {
    $ctx = setup();
    $chat = new Chat($ctx);
    nova_escala($chat, ['date' => '04/01/2026', 'event' => 'Culto da noite', 'name' => 'Maria']);
    [$r] = nova_escala($chat, ['date' => '04/01/2026', 'event' => 'Culto da noite', 'conflict' => 'add', 'name' => 'João']);
    eq($r['messages'][0], 'Pronto: **Culto da noite** em **04/01/2026** (domingo) — **Maria, João**.');
    $ev = only_event($ctx);
    eq($ev['summary'], 'Culto da noite — Maria, João');
    eq(block($ev)['assignees'], ['Maria', 'João']);
    $a = audits($ctx, 'ADD_ASSIGNEE')[0];
    eq($a['before'], ['Maria']);
    eq($a['after'], ['Maria', 'João']);

    $x = $chat->say('menu');
    $x = $chat->choose($x, 'Nova escala');
    $x = $chat->say('04/01/2026');
    $x = $chat->choose($x, 'Culto da noite');
    $x = $chat->choose($x, 'Adicionar descrição');
    $x = role($chat, $x);
    $x = $chat->say('joao');
    matches('/já está nesta escala/u', $x['messages'][0]);
    eq(last_msg($x), 'Qual é a descrição para **Vocal**? Pode ser pessoa, grupo, música ou outra descrição. Para mais de uma, separe por vírgula.');
    eq(block(only_event($ctx))['assignees'], ['Maria', 'João']);
});

// ---------- 6. Trocar ----------

test('6. trocar exige motivo, atualiza título e guarda todas as trocas no histórico', function () {
    $ctx = setup();
    $chat = new Chat($ctx);
    nova_escala($chat, ['date' => '12/01/2026', 'event' => 'Culto da manhã', 'name' => 'Time A']);

    $r = $chat->say('menu');
    $r = $chat->choose($r, 'Nova escala');
    $r = $chat->say('12/01/2026');
    $r = $chat->choose($r, 'Culto da manhã');
    $r = $chat->choose($r, 'Trocar descrição');
    eq(last_msg($r), 'Qual é a função de quem entra?');
    eq(labels($r)[0], '1. Mesma função (Vocal)');
    $r = $chat->choose($r, 'Mesma função (Vocal)');
    eq(last_msg($r), 'Qual descrição entra no lugar de **Time A**? (pessoa, grupo, música ou outra)');
    $r = $chat->say('Time B');
    eq(last_msg($r), 'Qual é o motivo da troca?');
    $r = $chat->say('   ');
    matches('/motivo é obrigatório/u', $r['messages'][0]);
    eq(last_msg($r), 'Qual é o motivo da troca?');
    $r = $chat->say('viagem do Time A');
    $r = $chat->choose($r, 'Não');
    matches("/Ação: trocar Time A por Time B\nMotivo: viagem do Time A/u", $r['messages'][0]);
    $r = $chat->choose($r, 'Confirmar');
    eq($r['messages'][0], 'Pronto: **Culto da manhã** em **12/01/2026** (segunda-feira) — **Time B**.');

    foreach ([['Time C', 'doença'], ['Time D', 'agenda']] as [$to, $reason]) {
        nova_escala($chat, ['date' => '12/01/2026', 'event' => 'Culto da manhã', 'conflict' => 'replace', 'name' => $to, 'reason' => $reason]);
    }

    $ev = only_event($ctx);
    eq($ev['summary'], 'Culto da manhã — Time D');
    $data = block($ev);
    eq($data['assignees'], ['Time D']);
    $replaces = array_values(array_filter($data['history'], static fn ($h) => $h['action'] === 'REPLACE'));
    eq(array_map(static fn ($h) => [$h['before'], $h['after'], $h['reason'], $h['by']], $replaces), [
        [['Time A'], ['Time B'], 'viagem do Time A', 'gabriel'],
        [['Time B'], ['Time C'], 'doença', 'gabriel'],
        [['Time C'], ['Time D'], 'agenda', 'gabriel'],
    ]);
    eq($data['history'][0]['action'], 'CREATE', 'a entrada original continua lá');
    matches('/troca por Gabriel: de Time A para Time B\. Motivo: viagem do Time A\./u', $ev['description']);
    matches('/troca por Gabriel: de Time C para Time D\. Motivo: agenda\./u', $ev['description']);
    $a = audits($ctx, 'REPLACE_ASSIGNEE');
    eq(count($a), 3);
    eq($a[0]['reason'], 'viagem do Time A');
});

test('6b. 30 trocas seguidas mantêm as 30 entradas', function () {
    $ctx = setup();
    $chat = new Chat($ctx);
    nova_escala($chat, ['date' => '12/01/2026', 'event' => 'Culto da manhã', 'name' => 'P0']);
    for ($i = 1; $i <= 30; $i++) {
        nova_escala($chat, ['date' => '12/01/2026', 'event' => 'Culto da manhã', 'conflict' => 'replace', 'name' => "P$i", 'reason' => "motivo $i"]);
    }
    $data = block(only_event($ctx));
    eq(count(array_filter($data['history'], static fn ($h) => $h['action'] === 'REPLACE')), 30);
    eq($data['assignees'], ['P30']);
});

test('6c. troca com várias pessoas pergunta quem sai', function () {
    $ctx = setup();
    $chat = new Chat($ctx);
    nova_escala($chat, ['date' => '04/01/2026', 'event' => 'Culto da noite', 'name' => 'Maria']);
    nova_escala($chat, ['date' => '04/01/2026', 'event' => 'Culto da noite', 'conflict' => 'add', 'name' => 'João']);
    $r = $chat->say('menu');
    $r = $chat->choose($r, 'Nova escala');
    $r = $chat->say('04/01/2026');
    $r = $chat->choose($r, 'Culto da noite');
    $r = $chat->choose($r, 'Trocar descrição');
    eq(last_msg($r), 'Qual descrição vai ser substituída? Escolha a que sai; as outras continuam na escala.');
    eq(labels($r), ['1. Maria (Vocal)', '2. João (Vocal)', '3. Todos']);
    $r = $chat->choose($r, 'Maria (Vocal)');
    $r = role($chat, $r);
    $r = $chat->say('Ana');
    $r = $chat->say('folga');
    $r = $chat->choose($r, 'Não');
    $chat->choose($r, 'Confirmar');
    eq(block(only_event($ctx))['assignees'], ['Ana', 'João']);
});

test('6d. várias pessoas de uma vez viram pessoas separadas; na troca só sai quem foi escolhido', function () {
    $ctx = setup();
    $chat = new Chat($ctx);
    $r = $chat->choose($chat->first, 'Nova escala');
    $r = $chat->say('04/01/2026');
    $r = $chat->say('Culto da noite');
    $r = $chat->choose($r, 'Regular');
    $r = role($chat, $r);
    $r = $chat->say('Maria, João, Ana');
    eq(last_msg($r), 'Quer adicionar alguma observação para **Maria**?');
    $r = $chat->choose($r, 'Não');
    eq(last_msg($r), 'Quer adicionar alguma observação para **João**?');
    $r = $chat->choose($r, 'Sim');
    $r = $chat->say('teclado');
    eq(last_msg($r), 'Quer adicionar alguma observação para **Ana**?');
    $r = $chat->choose($r, 'Não');
    ok(str_contains($r['messages'][0], "Descrições:\n   • Vocal: Maria\n   • Vocal: João — teclado\n   • Vocal: Ana"), $r['messages'][0]);
    $chat->choose($r, 'Confirmar');
    eq(block(only_event($ctx))['assignees'], ['Maria', 'João', 'Ana']);

    // Troca só o João; Maria e Ana continuam
    $r = $chat->say('menu');
    $r = $chat->choose($r, 'Nova escala');
    $r = $chat->say('04/01/2026');
    $r = $chat->choose($r, 'Culto da noite');
    $r = $chat->choose($r, 'Trocar descrição');
    eq(labels($r), ['1. Maria (Vocal)', '2. João (Vocal)', '3. Ana (Vocal)', '4. Todos']);
    $r = $chat->choose($r, 'João (Vocal)');
    $r = $chat->choose($r, 'Mesma função (Vocal)');
    eq(last_msg($r), 'Qual descrição entra no lugar de **João**? (pessoa, grupo, música ou outra)');
    $r = $chat->say('Pedro');
    $r = $chat->say('viagem');
    $r = $chat->choose($r, 'Não');
    ok(str_contains($r['messages'][0], "Ação: trocar João por Pedro\nMotivo: viagem\nFicará:\n   • Vocal: Maria\n   • Vocal: Pedro\n   • Vocal: Ana"), $r['messages'][0]);
    $chat->choose($r, 'Confirmar');
    $data = block(only_event($ctx));
    eq($data['assignees'], ['Maria', 'Pedro', 'Ana']);
    eq($data['notes'], [], 'a observação do João saiu junto com ele');
    $a = audits($ctx, 'REPLACE_ASSIGNEE')[0];
    eq($a['before'], ['Maria', 'João', 'Ana']);
    eq($a['after'], ['Maria', 'Pedro', 'Ana']);
});

test('6e. função: lista as cadastradas, cria a nova digitada e não duplica', function () {
    $ctx = setup();
    $chat = new Chat($ctx);
    nova_escala($chat, ['date' => '04/01/2026', 'event' => 'Culto da noite', 'name' => 'Maria', 'role' => 'Vocal']);
    eq(audits($ctx, 'CREATE_ROLE')[0]['roleName'], 'Vocal');

    $r = $chat->say('menu');
    $r = $chat->choose($r, 'Nova escala');
    $r = $chat->say('04/01/2026');
    $r = $chat->choose($r, 'Culto da noite');
    $r = $chat->choose($r, 'Adicionar descrição');
    eq(last_msg($r), 'Qual é a função?');
    eq(labels($r), ['1. Vocal', '2. Nova função']);
    eq($r['input']['type'], 'text', 'também aceita digitar a função');
    $r = $chat->say('Teclado');
    ok(any_msg($r, 'Função **Teclado** cadastrada.'));
    eq(last_msg($r), 'Qual é a descrição para **Teclado**? Pode ser pessoa, grupo, música ou outra descrição. Para mais de uma, separe por vírgula.');
    $r = $chat->say('João');
    $r = $chat->choose($r, 'Não');
    ok(str_contains($r['messages'][0], "Ficará:\n   • Vocal: Maria\n   • Teclado: João"), $r['messages'][0]);
    $chat->choose($r, 'Confirmar');

    // Digitar uma função que já existe (sem acento/maiúsculas) usa a existente
    $r = $chat->say('menu');
    $r = $chat->choose($r, 'Nova escala');
    $r = $chat->say('11/01/2026');
    $r = $chat->choose($r, 'Culto da noite');
    eq(labels($r), ['1. Teclado', '2. Vocal', '3. Nova função']);
    $r = $chat->choose($r, 'Nova função');
    $r = $chat->say('  VOCAL ');
    eq(last_msg($r), 'Qual é a descrição para **Vocal**? Pode ser pessoa, grupo, música ou outra descrição. Para mais de uma, separe por vírgula.');
    $roles = json_decode((string) file_get_contents($ctx->dataDir . '/funcoes.json'), true)['roles'];
    eq(array_column($roles, 'name'), ['Vocal', 'Teclado']);

    $ev = only_event($ctx);
    eq(block($ev)['roles'], [['assignee' => 'Maria', 'role' => 'Vocal'], ['assignee' => 'João', 'role' => 'Teclado']]);
});

// ---------- 7. Observação ----------

test('7. observação fica ligada à pessoa, na mesma linha; sem observação não grava texto vazio', function () {
    $ctx = setup();
    $chat = new Chat($ctx);
    [$r, $confirm] = nova_escala($chat, ['date' => '11/01/2026', 'event' => 'Culto da manhã', 'name' => 'Time B', 'observation' => 'chegar 30 min antes']);
    ok(str_contains($confirm['messages'][0], 'Descrição: Vocal: Time B — chegar 30 min antes'), 'pessoa e observação na mesma linha do resumo');
    [, $confirm] = nova_escala($chat, ['date' => '11/01/2026', 'event' => 'Culto da manhã', 'conflict' => 'add', 'name' => 'Ana', 'observation' => 'leva o violão']);
    ok(str_contains($confirm['messages'][0], "Ficará:\n   • Vocal: Time B — chegar 30 min antes\n   • Vocal: Ana — leva o violão"), $confirm['messages'][0]);
    nova_escala($chat, ['date' => '04/01/2026', 'event' => 'Culto da manhã', 'name' => 'Time A']);
    $by = [];
    foreach ($ctx->events() as $e) {
        $by[$e['start']['date']] = $e;
    }
    eq(block($by['2026-01-11'])['notes'], [
        ['assignee' => 'Time B', 'text' => 'chegar 30 min antes'],
        ['assignee' => 'Ana', 'text' => 'leva o violão'],
    ]);
    ok(str_contains($by['2026-01-11']['description'], "Descrição:\n- Vocal: Time B — chegar 30 min antes\n- Vocal: Ana — leva o violão\n"));
    eq(block($by['2026-01-04'])['notes'], []);
    ok(!str_contains($by['2026-01-04']['description'], 'Observações:'));
    $a = audits($ctx, 'CREATE_EVENT');
    eq($a[0]['observation'], 'chegar 30 min antes');
    eq($a[1]['observation'], null);
    eq(audits($ctx, 'ADD_ASSIGNEE')[0]['observation'], 'leva o violão');

    $r = $chat->say('menu');
    $r = $chat->choose($r, 'Ver calendário');
    $r = $chat->choose($r, 'Mês inteiro');
    $r = $chat->say('01/2026');
    ok(str_contains($r['messages'][0], "**11/01/2026 — domingo**\nCulto da manhã\n   • Vocal: Time B — chegar 30 min antes\n   • Vocal: Ana — leva o violão"), $r['messages'][0]);

    // Troca: a observação de quem sai vai embora junto; a de quem fica continua
    nova_escala($chat, ['date' => '11/01/2026', 'event' => 'Culto da manhã', 'conflict' => 'replace', 'out' => 'Time B', 'name' => 'Time C', 'reason' => 'folga']);
    $ev = array_values(array_filter($ctx->events(), static fn ($e) => $e['start']['date'] === '2026-01-11'))[0];
    eq(block($ev)['notes'], [['assignee' => 'Ana', 'text' => 'leva o violão']]);
    eq(block($ev)['assignees'], ['Time C', 'Ana']);
});

// ---------- 8. Consulta ----------

test('8. consulta por período e por mês, ordenada, com dia da semana; período vazio', function () {
    $ctx = setup();
    $chat = new Chat($ctx);
    nova_escala($chat, ['date' => '11/01/2026', 'event' => 'Culto da manhã', 'name' => 'Time B']);
    nova_escala($chat, ['date' => '04/01/2026', 'event' => 'Culto da noite', 'name' => 'Maria']);
    nova_escala($chat, ['date' => '04/01/2026', 'event' => 'Culto da noite', 'conflict' => 'add', 'name' => 'João']);
    nova_escala($chat, ['date' => '04/01/2026', 'event' => 'Culto da manhã', 'name' => 'Time A']);
    nova_escala($chat, ['date' => '01/02/2026', 'event' => 'Culto da manhã', 'name' => 'Time C']);
    $ctx->calendar->seed(['summary' => 'Reunião', 'start' => ['date' => '2026-01-05'], 'end' => ['date' => '2026-01-06']]);

    $r = $chat->say('menu');
    $r = $chat->choose($r, 'Ver calendário');
    eq(labels($r), ['1. Período (data inicial e final)', '2. Mês inteiro']);
    $r = $chat->choose($r, 'Mês inteiro');
    $r = $chat->say('01/2026');
    eq($r['messages'][0], implode("\n", [
        'Calendário de 01/01/2026 a 31/01/2026:',
        '',
        '**04/01/2026 — domingo**',
        'Culto da manhã',
        '   • Vocal: Time A',
        'Culto da noite',
        '   • Vocal: Maria',
        '   • Vocal: João',
        '',
        '**11/01/2026 — domingo**',
        'Culto da manhã',
        '   • Vocal: Time B',
    ]));
    eq(labels($r), ['1. Nova escala', '2. Ver outro período', '3. Menu principal']);

    $r = $chat->choose($r, 'Ver outro período');
    $r = $chat->choose($r, 'Período (data inicial e final)');
    $r = $chat->say('10/01/2026');
    $r = $chat->say('09/01/2026');
    matches('/não pode ser anterior/u', $r['messages'][0]);
    $r = $chat->say('01/02/2026');
    eq($r['messages'][0], implode("\n", [
        'Calendário de 10/01/2026 a 01/02/2026:',
        '',
        '**11/01/2026 — domingo**',
        'Culto da manhã',
        '   • Vocal: Time B',
        '',
        '**01/02/2026 — domingo**',
        'Culto da manhã',
        '   • Vocal: Time C',
    ]));

    $r = $chat->choose($r, 'Ver outro período');
    $r = $chat->choose($r, 'Período (data inicial e final)');
    $r = $chat->say('01/01/2026');
    $r = $chat->say('02/01/2027');
    matches('/no máximo 366 dias/u', $r['messages'][0]);

    $r = $chat->say('menu');
    $r = $chat->choose($r, 'Ver calendário');
    $r = $chat->choose($r, 'Mês inteiro');
    $r = $chat->say('03/2026');
    eq($r['messages'][0], 'Nenhuma escala encontrada no período.');
    eq($r['messages'][1], 'O que você quer fazer?');
});

test('8b. evento do sistema com bloco ilegível aparece na consulta e não pode ser alterado', function () {
    $ctx = setup();
    $chat = new Chat($ctx);
    nova_escala($chat, ['date' => '04/01/2026', 'event' => 'Culto da manhã', 'name' => 'Time A']);
    $id = only_event($ctx)['id'];
    $ctx->calendar->events[$id]['description'] = 'editado à mão';
    $r = $chat->say('menu');
    $r = $chat->choose($r, 'Ver calendário');
    $r = $chat->choose($r, 'Mês inteiro');
    $r = $chat->say('01/2026');
    matches('#\*\*04/01/2026 — domingo\*\*\nCulto da manhã — Time A \(alterada fora do Win\.Calend; somente leitura\)#u', $r['messages'][0]);
    $r = $chat->choose($r, 'Nova escala');
    $r = $chat->say('04/01/2026');
    $r = $chat->choose($r, 'Culto da manhã');
    ok(any_msg($r, 'não pode ser modificada'));
});

// ---------- 9. Excluir ----------

test('9. excluir escala inteira e remover uma pessoa registram auditoria e somem da consulta', function () {
    $ctx = setup();
    $chat = new Chat($ctx, 'maria');
    nova_escala($chat, ['date' => '04/01/2026', 'event' => 'Culto da noite', 'name' => 'Maria']);
    nova_escala($chat, ['date' => '04/01/2026', 'event' => 'Culto da noite', 'conflict' => 'add', 'name' => 'João']);
    nova_escala($chat, ['date' => '04/01/2026', 'event' => 'Culto da manhã', 'name' => 'Time A']);

    $r = $chat->say('menu');
    $r = $chat->choose($r, 'Cancelar escala');
    $r = $chat->say('04/01/2026');
    eq(labels($r), ['1. Culto da manhã — Time A', '2. Culto da noite — Maria e João', '3. Cancelar']);
    $r = $chat->choose($r, 'Culto da noite — Maria e João');
    $r = $chat->choose($r, 'Remover só uma descrição');
    $r = $chat->choose($r, 'João');
    eq(last_msg($r), 'Qual é o motivo da exclusão?');
    $r = $chat->say('');
    matches('/motivo é obrigatório/u', $r['messages'][0]);
    $r = $chat->say('viagem');
    eq(labels($r), ['1. Confirmar exclusão', '2. Cancelar']);
    $r = $chat->choose($r, 'Confirmar exclusão');
    matches('/João\*\* saiu de \*\*Culto da noite/u', $r['messages'][0]);
    $a = audits($ctx, 'REMOVE_ASSIGNEE')[0];
    eq($a['before'], ['Maria', 'João']);
    eq($a['after'], ['Maria']);
    eq($a['reason'], 'viagem');
    eq($a['username'], 'maria');

    $r = $chat->choose($r, 'Cancelar escala');
    $r = $chat->say('04/01/2026');
    $r = $chat->choose($r, 'Culto da manhã — Time A');
    $r = $chat->say('evento cancelado');
    $r = $chat->choose($r, 'Confirmar exclusão');
    ok(str_starts_with($r['messages'][0], 'Escala excluída'));
    $a = audits($ctx, 'DELETE_EVENT')[0];
    eq($a['before'], ['Time A']);
    eq($a['after'], []);
    eq($a['reason'], 'evento cancelado');
    eq($a['username'], 'maria');
    eq($a['snapshot']['data']['eventName'], 'Culto da manhã');

    $r = $chat->choose($r, 'Ver calendário');
    $r = $chat->choose($r, 'Mês inteiro');
    $r = $chat->say('01/2026');
    eq($r['messages'][0], "Calendário de 01/01/2026 a 31/01/2026:\n\n**04/01/2026 — domingo**\nCulto da noite\n   • Vocal: Maria");
});

// ---------- 10. Cancelar e idempotência ----------

test('10. cancelar em qualquer etapa não grava nada; confirmação duas vezes não duplica', function () {
    $ctx = setup();
    $chat = new Chat($ctx);
    $r = $chat->choose($chat->first, 'Nova escala');
    $r = $chat->say('04/01/2026');
    $r = $chat->say('Culto da manhã');
    $r = $chat->choose($r, 'Regular');
    $r = role($chat, $r);
    $r = $chat->say('Time A');
    $r = $chat->choose($r, 'Sim');
    $r = $chat->say('cancelar');
    ok(any_msg($r, 'Nada foi gravado'));
    eq($r['inFlow'], false);
    $r = $chat->choose($r, 'Nova escala');
    $r = $chat->say('04/01/2026');
    $r = $chat->choose($r, 'Culto da manhã');
    $r = role($chat, $r);
    $r = $chat->say('Time A');
    $r = $chat->choose($r, 'Não');
    $r = $chat->pick('cancel');
    eq(count($ctx->events()), 0);
    eq($ctx->calendar->calls['insert'], 0);

    $r = $chat->choose($r, 'Ver calendário');
    $r = $chat->say('MENU');
    eq($r['options'][0]['label'], '1. Nova escala');

    $r = $chat->choose($r, 'Nova escala');
    $r = $chat->say('04/01/2026');
    $r = $chat->choose($r, 'Culto da manhã');
    $r = role($chat, $r);
    $r = $chat->say('Time A');
    $r = $chat->choose($r, 'Não');
    $confirmId = option_id($r, 'Confirmar');
    $a = $chat->pick($confirmId);
    $b = $chat->pick($confirmId);
    ok(str_starts_with($a['messages'][0], 'Pronto:'));
    ok(str_contains($b['messages'][0], 'já foi gravado'));
    eq(count($ctx->events()), 1);
    eq($ctx->calendar->calls['insert'], 1);
    eq(count(audits($ctx, 'CREATE_EVENT')), 1);
});

// ---------- 11. Falha do Google ----------

test('11. falha da API do Google não dá sucesso nem auditoria e oferece tentar novamente', function () {
    $ctx = setup();
    $chat = new Chat($ctx);
    $r = $chat->choose($chat->first, 'Nova escala');
    $r = $chat->say('04/01/2026');
    $r = $chat->say('Culto da manhã');
    $r = $chat->choose($r, 'Regular');
    $r = role($chat, $r);
    $r = $chat->say('Time A');
    $r = $chat->choose($r, 'Não');
    $ctx->calendar->failNext(1);
    $r = $chat->choose($r, 'Confirmar');
    ok(!any_msg($r, 'Pronto'), 'não afirma sucesso');
    ok(any_msg($r, 'Nada foi gravado'));
    eq(labels($r), ['1. Tentar novamente', '2. Cancelar']);
    eq(count(audits($ctx, 'CREATE_EVENT')), 0);
    eq(count($ctx->events()), 0);

    $r = $chat->choose($r, 'Tentar novamente');
    ok(str_starts_with($r['messages'][0], 'Pronto: **Culto da manhã** em **04/01/2026** (domingo) — **Time A**.'));
    eq(count(audits($ctx, 'CREATE_EVENT')), 1);
});

// ---------- 12. Data inválida ----------

test('12. data inválida é recusada e a pergunta se repete', function () {
    $ctx = setup();
    $chat = new Chat($ctx);
    $r = $chat->choose($chat->first, 'Nova escala');
    foreach (['31/02/2026', '2026-01-04', 'amanhã', '00/01/2026'] as $bad) {
        $r = $chat->say($bad);
        matches('#DD/MM/AAAA#', $r['messages'][0]);
        eq(last_msg($r), 'Qual é a data da escala? (DD/MM/AAAA)');
    }
    $r = $chat->say('04/01');
    ok(str_contains($r['messages'][0], 'Considerei o ano atual: 04/01/2026 (domingo)'));
});

test('respostas inválidas repetem a pergunta sem perder o que já foi respondido', function () {
    $ctx = setup();
    $chat = new Chat($ctx);
    $r = $chat->choose($chat->first, 'Nova escala');
    $r = $chat->say('04/01/2026');
    $r = $chat->say(str_repeat('x', 81));
    matches('/1 a 80/', $r['messages'][0]);
    $r = $chat->say('Culto da manhã');
    $r = $chat->say('9');
    matches('/Regular, Anual ou Novidades/', $r['messages'][0]);
    $r = $chat->say('anual');
    ok(any_msg($r, 'Ainda não há funções cadastradas'));
    eq(last_msg($r), 'Qual é o nome da nova função? (ex.: Vocal, Teclado, Som)');
    $r = $chat->say(str_repeat('y', 81));
    matches('/1 a 80/', $r['messages'][0]);
    $r = $chat->say('Vocal');
    eq(last_msg($r), 'Qual é a descrição para **Vocal**? Pode ser pessoa, grupo, música ou outra descrição. Para mais de uma, separe por vírgula.');
});

test('escala alterada por outro líder entre a pergunta e a confirmação não é sobrescrita', function () {
    $ctx = setup();
    $a = new Chat($ctx, 'gabriel');
    $b = new Chat($ctx, 'maria');
    nova_escala($a, ['date' => '04/01/2026', 'event' => 'Culto da manhã', 'name' => 'Time A']);
    $r = $a->say('menu');
    $r = $a->choose($r, 'Nova escala');
    $r = $a->say('18/01/2026');
    $r = $a->choose($r, 'Culto da manhã');
    $r = role($a, $r);
    $r = $a->say('Time A');
    $r = $a->choose($r, 'Não');
    nova_escala($b, ['date' => '18/01/2026', 'event' => 'Culto da manhã', 'name' => 'Time B']);
    $r = $a->choose($r, 'Confirmar');
    ok(any_msg($r, 'mudou'), 'avisa que a escala mudou');
    eq(last_msg($r), 'O que você quer fazer?');
    eq(count($ctx->events()), 2);
});

// ---------- Escala da semana ----------

test('escala da semana gera texto para o WhatsApp com título em negrito, dia, dia da semana, pessoa e observação', function () {
    $ctx = setup();
    $chat = new Chat($ctx);
    // Hoje é segunda, 21/12/2026: "esta semana" vai de 21/12 a 27/12.
    nova_escala($chat, ['date' => '27/12/2026', 'event' => 'Culto da manhã', 'name' => 'Time A', 'observation' => 'chegar 30 min antes']);
    nova_escala($chat, ['date' => '27/12/2026', 'event' => 'Culto da manhã', 'conflict' => 'add', 'name' => 'Maria']);
    nova_escala($chat, ['date' => '27/12/2026', 'event' => 'Culto da noite', 'name' => 'João', 'observation' => 'ministra a palavra']);
    nova_escala($chat, ['date' => '23/12/2026', 'event' => 'Culto da noite', 'name' => 'Ana']);
    nova_escala($chat, ['date' => '28/12/2026', 'event' => 'Culto da noite', 'name' => 'Fora da semana']);

    $r = $chat->say('menu');
    $r = $chat->choose($r, 'Escala da semana (WhatsApp)');
    eq(labels($r), ['1. Esta semana (21/12 a 27/12)', '2. Próxima semana (28/12 a 03/01)']);
    eq($r['input']['type'], 'text', 'também aceita digitar ou escolher uma data');
    $r = $chat->choose($r, 'Esta semana (21/12 a 27/12)');
    eq($r['share']['text'], implode("\n", [
        '*ESCALA SEMANAL*',
        '21/12/2026 a 27/12/2026',
        '',
        '*23/12/2026 — Quarta-feira*',
        '   Culto da noite',
        '      • Vocal: Ana',
        '',
        '*27/12/2026 — Domingo*',
        '   Culto da manhã',
        '      • Vocal: Time A — chegar 30 min antes',
        '      • Vocal: Maria',
        '   Culto da noite',
        '      • Vocal: João — ministra a palavra',
    ]));
    eq(labels($r), ['1. Outra semana', '2. Menu principal']);

    // Qualquer data da semana serve
    $r = $chat->choose($r, 'Outra semana');
    $r = $chat->say('30/12/2026');
    ok(str_starts_with($r['share']['text'], "*ESCALA SEMANAL*\n28/12/2026 a 03/01/2027"));

    $r = $chat->choose($r, 'Outra semana');
    $r = $chat->say('15/03/2027');
    ok(any_msg($r, 'Nenhuma escala encontrada na semana'));
    ok(!isset($r['share']));
});

// ---------- 13. Interface ----------

test('13. index.html tem as metatags de app iOS e o manifest; manifest é standalone e se chama Win.Calend', function () {
    $pub = dirname(__DIR__) . '/public';
    $html = (string) file_get_contents("$pub/index.html");
    matches('/<meta name="viewport" content="[^"]*viewport-fit=cover/', $html);
    matches('/<meta name="apple-mobile-web-app-capable" content="yes">/', $html);
    matches('/<meta name="apple-mobile-web-app-title" content="Win.Calend">/', $html);
    matches('/<meta name="apple-mobile-web-app-status-bar-style"/', $html);
    matches('#<link rel="apple-touch-icon" href="icons/apple-touch-icon.png">#', $html);
    matches('#<link rel="manifest" href="manifest.webmanifest">#', $html);
    matches('#<title>Win.Calend</title>#', $html);
    $m = json_decode((string) file_get_contents("$pub/manifest.webmanifest"), true);
    eq($m['name'], 'Win.Calend');
    eq($m['short_name'], 'Win.Calend');
    eq($m['display'], 'standalone');
    foreach ($m['icons'] as $icon) {
        ok(is_file("$pub/{$icon['src']}"), $icon['src']);
    }
    $css = (string) file_get_contents("$pub/style.css");
    matches('/safe-area-inset-bottom/', $css);
    matches('/prefers-color-scheme: dark/', $css);
    matches('/-apple-system/', $css);
});

test('9c. lista das próximas escalas: tocar em uma para cancelar', function () {
    $ctx = setup();
    $chat = new Chat($ctx, 'maria');
    nova_escala($chat, ['date' => '27/12/2026', 'event' => 'Culto da noite', 'name' => 'Maria']);
    nova_escala($chat, ['date' => '27/12/2026', 'event' => 'Culto da noite', 'conflict' => 'add', 'name' => 'João']);
    nova_escala($chat, ['date' => '03/01/2027', 'event' => 'Culto da manhã', 'name' => 'Time A']);

    $r = $chat->say('menu');
    $r = $chat->choose($r, 'Cancelar escala');
    eq(last_msg($r), 'Toque na escala que você quer cancelar:');
    eq(labels($r), ['1. Culto da noite — Maria e João', '2. Culto da manhã — Time A', '3. Outra data', '4. Voltar']);
    eq($r['options'][0]['group'], 'Domingo, 27/12/2026');
    eq($r['options'][1]['group'], 'Domingo, 03/01/2027');

    $r = $chat->choose($r, 'Culto da manhã — Time A');
    $r = $chat->say('evento cancelado');
    $r = $chat->choose($r, 'Confirmar exclusão');
    ok(str_starts_with($r['messages'][0], 'Escala excluída'));
    $a = audits($ctx, 'DELETE_EVENT')[0];
    eq($a['date'], '2027-01-03');
    eq($a['before'], ['Time A']);

    $r = $chat->choose($r, 'Cancelar escala');
    eq(labels($r), ['1. Culto da noite — Maria e João', '2. Outra data', '3. Voltar']);
    $r = $chat->choose($r, 'Culto da noite — Maria e João');
    $r = $chat->choose($r, 'Remover só uma descrição');
    $r = $chat->choose($r, 'João');
    $r = $chat->say('viagem');
    $r = $chat->choose($r, 'Confirmar exclusão');
    eq(audits($ctx, 'REMOVE_ASSIGNEE')[0]['after'], ['Maria']);

    $r = $chat->choose($r, 'Cancelar escala');
    $r = $chat->choose($r, 'Outra data');
    $r = $chat->say('27/12/2026');
    eq(labels($r), ['1. Culto da noite — Maria', '2. Cancelar']);
});


// ---------- 14. Pessoas, perfis, senha e telefone ----------

function login_ok(Ctx $ctx, string $username, string $password): bool
{
    $s = [];
    [$st] = $ctx->api->handle('POST', 'login', ['username' => $username, 'password' => $password], $s, '9.9.9.' . random_int(1, 200));
    return $st === 200;
}

test('14a. só administrador cadastra pessoas; a senha fica só como hash', function () {
    $ctx = setup();
    $lider = new Chat($ctx, 'maria');
    ok(!in_array('5. Pessoas (cadastro e perfis)', labels($lider->first), true));
    ok(!has_option_prefix($lider->first, 'Pessoas'));
    $r = $lider->pick('menu:usuario');
    ok(!any_msg($r, 'Qual é o nome da pessoa'));

    $chat = new Chat($ctx, 'gabriel');
    $r = $chat->choose($chat->first, 'Pessoas (cadastro e perfis)');
    $r = $chat->choose($r, 'Cadastrar pessoa');
    eq(last_msg($r), 'Qual é o nome da pessoa?');
    $r = $chat->say('Ana Paula de Souza');
    ok(has_option($r, 'Usar "ana.souza"'));
    $r = $chat->say('gabriel');
    ok(any_msg($r, 'Já existe o usuário "gabriel"'));
    $r = $chat->say('Ana Souza');
    ok(any_msg($r, 'sem espaços'));
    $r = $chat->choose($r, 'Usar "ana.souza"');
    $r = $chat->choose($r, 'Escolher as permissões');
    matches('/cadastrar escalas/u', last_msg($r));
    $r = $chat->choose($r, 'Sim');
    matches('/alterar escalas/u', last_msg($r));
    $r = $chat->choose($r, 'Não');
    matches('/excluir escalas/u', last_msg($r));
    $r = $chat->choose($r, 'Não');
    $r = $chat->say('12 3');
    ok(any_msg($r, 'Não entendi esse telefone'));
    $r = $chat->say('+55 (11) 98765-4321');
    eq($r['input']['mode'], 'password');
    $r = $chat->say('curta');
    ok(any_msg($r, 'pelo menos 8'));
    $r = $chat->say('senha-da-ana-1');
    matches('/Perfil: Ver, cadastrar/u', $r['messages'][0]);
    matches('/Telefone: \(11\) 98765-4321/u', $r['messages'][0]);
    $r = $chat->choose($r, 'Cadastrar');
    matches('/Ana Paula de Souza\*\* cadastrado/u', $r['messages'][0]);

    $raw = (string) file_get_contents($ctx->dataDir . '/users.json');
    ok(!str_contains($raw, 'senha-da-ana-1'), 'senha em texto puro no arquivo');
    ok(!str_contains(json_encode($chat->session), 'senha-da-ana-1'), 'senha em texto puro na sessão');
    $ana = $ctx->api->users->findByUsername('ana.souza');
    eq($ana['permissions'], ['criar']);
    eq($ana['phone'], '11987654321');
    eq($ana['role'], 'lider');
    ok(login_ok($ctx, 'ana.souza', 'senha-da-ana-1'));
    $a = audits($ctx, 'CREATE_USER')[0];
    eq($a['username'], 'gabriel');
    eq($a['after']['username'], 'ana.souza');
    ok(!isset($a['after']['passwordHash']));
});

test('14b. cada pessoa troca a própria senha e cadastra o telefone', function () {
    $ctx = setup([['username' => 'maria', 'displayName' => 'Maria', 'password' => 'senha-antiga-1']]);
    $chat = new Chat($ctx, 'maria');
    $r = $chat->choose($chat->first, 'Minha conta (senha e telefone)');
    matches('/Telefone: não cadastrado/u', $r['messages'][0]);
    $r = $chat->choose($r, 'Trocar minha senha');
    eq($r['input']['mode'], 'password');
    $r = $chat->say('1');                       // "1" é senha, não número de opção
    ok(any_msg($r, 'Senha atual incorreta'));
    $r = $chat->say('senha-antiga-1');
    $r = $chat->say('senha-nova-22');
    $r = $chat->say('outra-coisa-33');
    ok(any_msg($r, 'não conferem'));
    $r = $chat->say('senha-nova-22');
    $r = $chat->say('senha-nova-22');
    ok(any_msg($r, 'Senha alterada'));
    ok(!str_contains(json_encode($chat->session), 'senha-nova-22'));
    // Botão Cancelar (optionId) no meio da troca de senha cancela; não vira senha.
    $r = $chat->choose($r, 'Minha conta (senha e telefone)');
    $r = $chat->choose($r, 'Trocar minha senha');
    $r = $chat->say('senha-nova-22');
    $r = $chat->pick('cancel');
    ok(any_msg($r, 'cancelei'));
    eq($chat->session['chat']['step'], 'MENU');
    ok(login_ok($ctx, 'maria', 'senha-nova-22'));
    ok(!login_ok($ctx, 'maria', 'senha-antiga-1'));
    eq(count(audits($ctx, 'CHANGE_PASSWORD')), 1);

    $r = $chat->choose($r, 'Minha conta (senha e telefone)');
    $r = $chat->choose($r, 'Cadastrar meu telefone');
    eq($r['input']['mode'], 'phone');
    $r = $chat->say('abc');
    ok(any_msg($r, 'Não entendi esse telefone'));
    $r = $chat->say('21 3333-4444');
    ok(any_msg($r, 'Telefone salvo: **(21) 3333-4444**'));
    matches('/Telefone: \(21\) 3333-4444/u', implode("\n", $r['messages']));
    $r = $chat->choose($r, 'Alterar meu telefone');
    $r = $chat->choose($r, 'Remover telefone');
    ok(any_msg($r, 'Telefone removido'));
    eq($ctx->api->users->findByUsername('maria')['phone'], null);
});

test('14c. perfis: só ver, cadastrar, alterar e excluir valem no menu e nas ações', function () {
    $ctx = setup([
        ['username' => 'gabriel', 'displayName' => 'Gabriel', 'role' => 'admin'],
        ['username' => 'leitor', 'displayName' => 'Léo', 'permissions' => []],
        ['username' => 'cria', 'displayName' => 'Cris', 'permissions' => ['criar']],
        ['username' => 'troca', 'displayName' => 'Tati', 'permissions' => ['alterar']],
        ['username' => 'antigo', 'displayName' => 'Antônio'],   // sem lista: tudo, como antes
    ]);
    $leitor = new Chat($ctx, 'leitor');
    eq(labels($leitor->first), ['1. Ver calendário', '2. Escala da semana (WhatsApp)', '3. Minha conta (senha e telefone)', '4. Sair']);
    $r = $leitor->pick('menu:nova');
    ok(!any_msg($r, 'Qual é a data'));
    $r = $leitor->pick('menu:excluir');
    ok(!any_msg($r, 'Qual é a data'));

    $antigo = new Chat($ctx, 'antigo');
    ok(has_option($antigo->first, 'Cancelar escala'));

    $cria = new Chat($ctx, 'cria');
    ok(!has_option($cria->first, 'Cancelar escala'));
    nova_escala($cria, ['date' => '27/12/2026', 'event' => 'Culto da noite', 'name' => 'Maria']);
    $r = $cria->say('cancelar');
    $r = $cria->choose($r, 'Nova escala');
    $r = $cria->say('27/12/2026');
    $r = $cria->choose($r, 'Culto da noite');
    eq(labels($r), ['1. Adicionar descrição', '2. Cancelar']);

    $troca = new Chat($ctx, 'troca');
    $r = $troca->choose($troca->first, 'Nova escala');
    $r = $troca->say('03/01/2027');
    $r = $troca->choose($r, 'Culto da noite');
    ok(any_msg($r, 'seu perfil não permite cadastrar escalas'));
    eq(count($ctx->events()), 1);
    $r = $troca->choose($r, 'Nova escala');
    $r = $troca->say('27/12/2026');
    $r = $troca->choose($r, 'Culto da noite');
    eq(labels($r), ['1. Trocar descrição', '2. Cancelar']);

    // Administrador muda o perfil; vale na hora, sem novo login.
    $adm = new Chat($ctx, 'gabriel');
    $r = $adm->choose($adm->first, 'Pessoas (cadastro e perfis)');
    $r = $adm->choose($r, 'Alterar o perfil de uma pessoa');
    ok(!has_option_prefix($r, 'Gabriel'), 'não altera o próprio perfil');
    $r = $adm->choose($r, 'Léo (leitor) — Só ver a escala');
    $r = $adm->choose($r, 'Escolher as permissões');
    $r = $adm->choose($r, 'Não');
    $r = $adm->choose($r, 'Não');
    $r = $adm->choose($r, 'Sim');
    ok(any_msg($r, 'Perfil de **Léo** alterado para: **Ver, excluir**'));
    $a = audits($ctx, 'UPDATE_PROFILE')[0];
    eq($a['before']['permissions'], []);
    eq($a['after']['permissions'], ['excluir']);
    // Administrador cria nova senha para quem esqueceu.
    $r = $adm->choose($r, 'Criar nova senha para uma pessoa');
    $r = $adm->choose($r, 'Léo (leitor) — Ver, excluir');
    eq($r['input']['mode'], 'password');
    $r = $adm->say('senha-do-leo-9');
    ok(any_msg($r, 'Nova senha de **Léo** gravada'));
    ok(login_ok($ctx, 'leitor', 'senha-do-leo-9'));
    eq(audits($ctx, 'RESET_PASSWORD')[0]['after'], ['username' => 'leitor']);

    $r = $leitor->say('menu');
    eq(labels($r), ['1. Ver calendário', '2. Escala da semana (WhatsApp)', '3. Cancelar escala', '4. Minha conta (senha e telefone)', '5. Sair']);
});


test('15. treinamento: botão no cabeçalho, três trilhas e todos os prints existem', function () {
    $pub = dirname(__DIR__) . '/public';
    $index = (string) file_get_contents("$pub/index.html");
    matches('#id="training-button"[^>]*href="treinamento.html"#', $index);
    $html = (string) file_get_contents("$pub/treinamento.html");
    foreach (['sec-operador', 'sec-lider', 'sec-admin'] as $id) {
        matches('/id="' . $id . '"/', $html);
    }
    preg_match_all('/src="(treinamento\/[^"]+)"/', $html, $m);
    ok(count($m[1]) >= 30, 'poucos prints');
    foreach (array_unique($m[1]) as $src) {
        ok(is_file("$pub/$src"), "falta $src");
    }
    $u = ['role' => 'lider'];
    eq(\WinCalend\Users::level(['role' => 'admin']), 'admin');
    eq(\WinCalend\Users::level($u), 'lider');
    eq(\WinCalend\Users::level($u + ['permissions' => ['criar', 'alterar', 'excluir']]), 'lider');
    eq(\WinCalend\Users::level($u + ['permissions' => ['criar']]), 'operador');
    eq(\WinCalend\Users::level($u + ['permissions' => []]), 'operador');
});


test('16. editar escala: nome, função, evento e data, com motivo e auditoria', function () {
    $ctx = setup();
    $chat = new Chat($ctx, 'maria');
    nova_escala($chat, ['date' => '27/12/2026', 'event' => 'Culto da noite', 'name' => 'Maria', 'observation' => 'chegar cedo']);
    nova_escala($chat, ['date' => '27/12/2026', 'event' => 'Culto da noite', 'conflict' => 'add', 'name' => 'João', 'role' => 'Teclado']);
    nova_escala($chat, ['date' => '27/12/2026', 'event' => 'Culto da manhã', 'name' => 'Time A']);
    $googleId = null;
    foreach ($ctx->events() as $e) {
        if (str_starts_with($e['summary'], 'Culto da noite')) {
            $googleId = $e['id'];
        }
    }

    // Nome: Maria -> Mariana, mantendo função e observação.
    $r = $chat->say('menu');
    $r = $chat->choose($r, 'Editar escala');
    eq(last_msg($r), 'Toque na escala que você quer editar:');
    $r = $chat->choose($r, 'Culto da noite — Maria e João');
    eq(labels($r), ['1. Descrição', '2. Função', '3. Evento', '4. Data', '5. Cancelar']);
    $r = $chat->choose($r, 'Descrição');
    $r = $chat->choose($r, 'Maria (Vocal)');
    $r = $chat->say('João');
    ok(any_msg($r, 'já está nesta escala'));
    $r = $chat->say('Mariana');
    eq(last_msg($r), 'Qual é o motivo da alteração?');
    $r = $chat->say('');
    ok(any_msg($r, 'motivo é obrigatório'));
    $r = $chat->say('nome digitado errado');
    matches('/Descrição: Maria → Mariana/u', $r['messages'][0]);
    $r = $chat->choose($r, 'Confirmar');
    matches('/Vocal: Mariana — chegar cedo/u', $r['messages'][0]);
    $a = audits($ctx, 'EDIT_NAME')[0];
    eq($a['before'], ['Maria', 'João']);
    eq($a['after'], ['Mariana', 'João']);
    eq($a['reason'], 'nome digitado errado');

    // Função de João: Teclado -> Violão (nova, cadastrada na hora).
    $r = $chat->choose($r, 'Não');
    $r = $chat->choose($r, 'Editar escala');
    $r = $chat->choose($r, 'Culto da noite — Mariana e João');
    $r = $chat->choose($r, 'Função');
    $r = $chat->choose($r, 'João (Teclado)');
    ok(!has_option($r, 'Teclado'));
    $r = $chat->say('Violão');
    ok(any_msg($r, 'Função **Violão** cadastrada'));
    $r = $chat->say('troca de instrumento');
    $r = $chat->choose($r, 'Confirmar');
    matches('/Violão: João/u', $r['messages'][0]);
    eq(audits($ctx, 'EDIT_ROLE')[0]['extra']['toRole'] ?? audits($ctx, 'EDIT_ROLE')[0]['toRole'] ?? null, 'Violão');

    // Evento: para Culto da manhã já ocupado -> recusa sem gravar.
    $r = $chat->choose($r, 'Não');
    $r = $chat->choose($r, 'Editar escala');
    $r = $chat->choose($r, 'Culto da noite — Mariana e João');
    $r = $chat->choose($r, 'Evento');
    ok(!has_option($r, 'Culto da noite'));
    $r = $chat->choose($r, 'Culto da manhã');
    $r = $chat->say('mudou o horário');
    $r = $chat->choose($r, 'Confirmar');
    ok(any_msg($r, 'Já existe escala de **Culto da manhã**'));
    eq(count($ctx->events()), 2);

    // Data: 27/12 -> 03/01/2027, mesmo evento no Google, com pessoas e funções.
    $r = $chat->choose($r, 'Editar escala');
    $r = $chat->choose($r, 'Culto da noite — Mariana e João');
    $r = $chat->choose($r, 'Data');
    eq($r['input']['mode'], 'date');
    $r = $chat->say('27/12/2026');
    ok(any_msg($r, 'já está nessa data'));
    $r = $chat->say('03/01/2027');
    $r = $chat->say('culto adiado');
    matches('/Data: 27\/12\/2026 .* → 03\/01\/2027/u', $r['messages'][0]);
    $r = $chat->choose($r, 'Confirmar');
    ok(any_msg($r, '**Culto da noite** em **03/01/2027**'));
    $ev = $ctx->calendar->events[$googleId];
    eq($ev['start']['date'], '2027-01-03');
    $b = block($ev);
    eq($b['assignees'], ['Mariana', 'João']);
    eq(\WinCalend\Escala::roleFor($b, 'João'), 'Violão');
    eq(\WinCalend\Escala::noteFor($b, 'Mariana'), 'chegar cedo');
    eq(array_column($b['history'], 'action'), ['CREATE', 'ADD', 'RENAME', 'ROLE', 'MOVE']);
    eq(audits($ctx, 'MOVE_EVENT')[0]['extra']['from']['date'] ?? audits($ctx, 'MOVE_EVENT')[0]['from']['date'] ?? null, '2026-12-27');

    // Evento: Culto da noite -> Culto da manhã (livre em 03/01).
    $r = $chat->choose($r, 'Não');
    $r = $chat->choose($r, 'Editar escala');
    $r = $chat->choose($r, 'Culto da noite — Mariana e João');
    $r = $chat->choose($r, 'Evento');
    $r = $chat->choose($r, 'Culto da manhã');
    $r = $chat->say('mudou o horário');
    $r = $chat->choose($r, 'Confirmar');
    $b = block($ctx->calendar->events[$googleId]);
    eq($b['eventName'], 'Culto da manhã');
    ok(str_starts_with($ctx->calendar->events[$googleId]['summary'], 'Culto da manhã'));

    // Sem permissão de alterar: não aparece no menu.
    $ctx2 = setup([['username' => 'cris', 'displayName' => 'Cris', 'permissions' => ['criar', 'excluir']]]);
    $c2 = new Chat($ctx2, 'cris');
    ok(!has_option($c2->first, 'Editar escala'));
});


test('17. pesquisa: tipo de evento, função, período e descrição (contém, 3 letras), sozinhos ou juntos', function () {
    $ctx = setup();
    $chat = new Chat($ctx, 'maria');
    nova_escala($chat, ['date' => '27/12/2026', 'event' => 'Culto da noite', 'name' => 'Mariana']);
    nova_escala($chat, ['date' => '27/12/2026', 'event' => 'Culto da noite', 'conflict' => 'add', 'name' => 'Grupo Jovem']);
    nova_escala($chat, ['date' => '27/12/2026', 'event' => 'Culto da noite', 'conflict' => 'add', 'name' => 'Deus e Eu', 'role' => 'Música']);
    nova_escala($chat, ['date' => '03/01/2027', 'event' => 'Natal', 'type' => 'Anual', 'name' => 'João', 'role' => 'Teclado']);
    nova_escala($chat, ['date' => '10/01/2027', 'event' => 'Culto da noite', 'name' => 'Ana Maria', 'role' => 'Teclado']);
    $b = block(array_values(array_filter($ctx->events(), fn ($e) => $e['start']['date'] === '2026-12-27'))[0]);
    eq($b['assignees'], ['Mariana', 'Grupo Jovem', 'Deus e Eu']); // " e " não separa mais
    eq(\WinCalend\Chatbot::splitNames('Maria, João; Deus e Eu'), ['Maria', 'João', 'Deus e Eu']);

    $api = $ctx->api;
    $s = [];
    $api->handle('POST', 'login', ['username' => 'maria', 'password' => 'senha-forte-123'], $s, '1.1.1.1');
    $search = function (array $f) use ($api, &$s) {
        [$st, $body] = $api->handle('POST', 'search', $f, $s, '1.1.1.1');
        return [$st, $body];
    };
    [$st, $o] = $api->handle('GET', 'search/options', [], $s, '1.1.1.1');
    eq($st, 200);
    eq(array_column($o['eventGroups'], 'type'), ['Regular', 'Anual', 'Novidades']);
    eq($o['roles'], ['Música', 'Teclado', 'Vocal']);

    // Sem filtro: tudo de hoje até 1 ano.
    [$st, $r] = $search([]);
    eq($r['count'], 3);
    eq($r['from'], '2026-12-21');

    // Descrição: contém, sem acento/maiúscula; mínimo 3 letras.
    [$st, $r] = $search(['q' => 'ma']);
    eq($st, 400);
    ok(str_contains($r['error'], 'pelo menos 3'));
    [$st, $r] = $search(['q' => 'MAR']);
    eq($r['count'], 2);
    eq(array_column($r['results'][0]['lines'], 'name'), ['Mariana']);
    eq($r['results'][1]['lines'][0]['name'], 'Ana Maria');
    [$st, $r] = $search(['q' => 'joao']);
    eq($r['results'][0]['lines'][0]['name'], 'João');

    // Função sozinha e junto com descrição.
    [$st, $r] = $search(['role' => 'Teclado']);
    eq($r['count'], 2);
    [$st, $r] = $search(['role' => 'Teclado', 'q' => 'mar']);
    eq($r['count'], 1);
    eq($r['results'][0]['date'], '2027-01-10');

    // Tipo de evento e evento.
    [$st, $r] = $search(['event' => 'type:Anual']);
    eq(array_column($r['results'], 'eventName'), ['Natal']);
    $noite = $ctx->api->catalog->findByName('Culto da noite');
    [$st, $r] = $search(['event' => 'evt:' . $noite['id'], 'role' => 'Música']);
    eq($r['count'], 1);
    eq($r['results'][0]['lines'][0]['name'], 'Deus e Eu');
    ok(!$r['results'][0]['all']);
    [$st, $r] = $search(['event' => 'xyz']);
    eq($st, 400);

    // Período.
    [$st, $r] = $search(['from' => '2027-01-01', 'to' => '2027-01-05']);
    eq(array_column($r['results'], 'eventName'), ['Natal']);
    [$st, $r] = $search(['from' => '2027-01-05', 'to' => '2027-01-01']);
    eq($st, 400);
    [$st, $r] = $search(['from' => '2027-02-30']);
    eq($st, 400);
    [$st, $r] = $search(['from' => '2026-01-01', 'to' => '2028-01-01']);
    eq($st, 400);

    // Precisa estar logado.
    $x = [];
    [$st] = $api->handle('POST', 'search', [], $x, '1.1.1.1');
    eq($st, 401);

    $index = (string) file_get_contents(dirname(__DIR__) . '/public/index.html');
    matches('#id="search-button"[^>]*href="pesquisa.html"#', $index);
});


test('18. lembretes: marcar pela pesquisa (um ou todos), bolinha vermelha na semana, verde fora dela', function () {
    $ctx = setup();
    $chat = new Chat($ctx, 'maria');
    nova_escala($chat, ['date' => '27/12/2026', 'event' => 'Culto da noite', 'name' => 'Mariana']);   // esta semana (21 a 27/12)
    nova_escala($chat, ['date' => '10/01/2027', 'event' => 'Culto da noite', 'name' => 'Ana']);       // outra semana
    nova_escala($chat, ['date' => '17/01/2027', 'event' => 'Culto da noite', 'name' => 'João']);
    $api = $ctx->api;
    $s = [];
    $api->handle('POST', 'login', ['username' => 'maria', 'password' => 'senha-forte-123'], $s, '1.1.1.1');
    $g = [];
    $api->handle('POST', 'login', ['username' => 'gabriel', 'password' => 'senha-forte-123'], $g, '1.1.1.1');
    $call = function (string $m, string $route, array $body = []) use ($api, &$s) {
        return $api->handle($m, $route, $body, $s, '1.1.1.1');
    };

    [, $r] = $call('GET', 'reminders');
    eq($r['dot'], null);
    eq([$r['weekStart'], $r['weekEnd']], ['2026-12-21', '2026-12-27']);

    // Pesquisa traz o id e se já tem lembrete.
    [, $res] = $call('POST', 'search', []);
    eq(count($res['results']), 3);
    ok(!$res['results'][0]['reminded']);
    $ids = array_column($res['results'], 'id');

    // Só a de outra semana: bolinha verde.
    [$st, $o] = $call('POST', 'reminders/set', ['ids' => [$ids[1]], 'on' => true]);
    eq([$st, $o['total']], [200, 1]);
    [, $r] = $call('GET', 'reminders');
    eq($r['dot'], 'green');
    eq($r['weekCount'], 0);
    eq(array_column($r['all'], 'date'), ['2027-01-10']);

    // Todas de uma vez: bolinha vermelha e a da semana aparece.
    $call('POST', 'reminders/set', ['ids' => $ids, 'on' => true]);
    [, $r] = $call('GET', 'reminders');
    eq($r['dot'], 'red');
    eq(array_column($r['week'], 'eventName'), ['Culto da noite']);
    eq($r['week'][0]['lines'][0]['name'], 'Mariana');
    eq($r['total'], 3);
    [, $res] = $call('POST', 'search', ['q' => 'ana']);
    ok($res['results'][0]['reminded']);

    // Lembretes são de cada pessoa.
    [, $rg] = $api->handle('GET', 'reminders', [], $g, '1.1.1.1');
    eq($rg['dot'], null);

    // Edição aparece na hora (mesmo evento do Google).
    $ctx->now = new DateTimeImmutable('2026-12-21T18:00:00Z');
    $r1 = $chat->say('menu');
    $r1 = $chat->choose($r1, 'Editar escala');
    $r1 = $chat->choose($r1, 'Culto da noite — Mariana');
    $r1 = $chat->choose($r1, 'Descrição');
    $r1 = $chat->say('Mariana Souza');
    $r1 = $chat->say('nome completo');
    $chat->choose($r1, 'Confirmar');
    [, $r] = $call('GET', 'reminders');
    eq($r['week'][0]['lines'][0]['name'], 'Mariana Souza');

    // Tirar a da semana: volta a verde. Escala excluída some sozinha.
    $call('POST', 'reminders/set', ['ids' => [$ids[0]], 'on' => false]);
    [, $r] = $call('GET', 'reminders');
    eq($r['dot'], 'green');
    $ctx->calendar->deleteEvent($ids[2]);
    [, $r] = $call('GET', 'reminders');
    eq($r['total'], 1);
    eq($api->reminders->ids('usr_02'), [$ids[1]]);

    // Semana seguinte: a de 10/01 vira "desta semana".
    $ctx->now = new DateTimeImmutable('2027-01-06T12:00:00Z');
    $s = [];
    $api->handle('POST', 'login', ['username' => 'maria', 'password' => 'senha-forte-123'], $s, '1.1.1.1');
    [, $r] = $call('GET', 'reminders');
    eq($r['dot'], 'red');

    [$st] = $call('POST', 'reminders/set', ['ids' => 'x', 'on' => true]);
    eq($st, 400);
    $x = [];
    [$st] = $api->handle('GET', 'reminders', [], $x, '1.1.1.1');
    eq($st, 401);
    $index = (string) file_get_contents(dirname(__DIR__) . '/public/index.html');
    matches('#id="reminders-button"[^>]*href="lembretes.html"#', $index);
});

exit(run_tests());
