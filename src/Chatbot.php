<?php
declare(strict_types=1);

namespace WinCalend;

use Closure;

/**
 * Máquina de estados do chatbot. Roda no servidor; o estado fica na sessão ($session['chat']).
 * Cada etapa tem askX() (monta a pergunta) e handleX() (trata a resposta).
 * Toda resposta tem o formato { messages, options, input }.
 */
final class Chatbot
{
    public const LIMIT_NAME = 80;
    public const LIMIT_TEXT = 500;

    private const MSG_GOOGLE = 'Não consegui falar com o Google Calendar agora. Nada foi gravado.';
    private const MSG_AUDIT = 'A alteração não pôde ser registrada na auditoria, por isso a operação é considerada com falha. Avise o administrador antes de tentar de novo.';
    private const MSG_BROKEN = 'Essa escala foi alterada fora do Win.Calend e não pode ser modificada por aqui. Ajuste-a direto no Google Calendar.';
    private const MSG_CANCELLED = 'Tudo bem, cancelei. Nada foi gravado.';

    private const STEPS = [
        'MENU', 'NE_DATE', 'NE_EVENT', 'NE_NEW_NAME', 'NE_NEW_TYPE', 'NE_CHECK_FAIL', 'NE_CONFLICT', 'NE_OUT', 'NE_ROLE', 'NE_ROLE_NEW', 'NE_NAME',
        'NE_REASON', 'NE_OBS_ASK', 'NE_OBS_TEXT', 'NE_CONFIRM', 'NE_SAVE_FAIL', 'VIEW_ASK', 'V_MODE', 'V_START', 'V_END',
        'V_MONTH', 'V_FAIL', 'V_AFTER', 'W_PICK', 'W_FAIL', 'W_AFTER', 'D_LIST', 'D_DATE', 'D_LOAD_FAIL', 'D_PICK', 'D_SCOPE', 'D_WHO', 'D_REASON', 'D_CONFIRM', 'D_SAVE_FAIL',
    ];

    /** Sessão em uso durante a chamada atual (referência). */
    private array $s = [];

    /** @param Closure():\DateTimeImmutable $now */
    public function __construct(
        private Catalog $catalog,
        private Roles $roles,
        private Escala $escala,
        private Audit $audit,
        private string $tz,
        private int $maxQueryDays,
        private bool $deleteAdminOnly,
        private Closure $now,
    ) {
    }

    // =====================================================================
    // Entrada
    // =====================================================================

    /** Primeira mensagem após o login (ou ao recarregar a página). */
    public function start(array &$session): array
    {
        $this->s = &$session;
        $this->ensure();
        $this->s['chat']['greet'] = true;
        $this->s['chat']['d'] = [];
        $out = $this->go('MENU');
        unset($this->s);
        $this->s = [];
        return $out + ['inFlow' => false];
    }

    /** @param array{text?:string,optionId?:string} $input */
    public function handle(array &$session, array $input): array
    {
        $this->s = &$session;
        $this->ensure();
        try {
            $out = $this->process($input);
            $out['inFlow'] = $this->s['chat']['step'] !== 'MENU';
            return $out;
        } finally {
            unset($this->s);
            $this->s = [];
        }
    }

    private function ensure(): void
    {
        if (empty($this->s['chat']) || !in_array($this->s['chat']['step'] ?? '', self::STEPS, true)) {
            $this->s['chat'] = ['step' => 'MENU', 'd' => [], 'greet' => true, 'used' => [], 'token' => null];
        }
    }

    private function process(array $input): array
    {
        $optionId = isset($input['optionId']) && is_string($input['optionId']) ? $input['optionId'] : null;
        $text = isset($input['text']) && is_string($input['text']) ? substr($input['text'], 0, 2000) : '';
        $norm = Text::normalize($text);

        if ($optionId === 'cancel' || ($optionId === null && in_array($norm, ['cancelar', 'menu'], true))) {
            $inFlow = $this->s['chat']['step'] !== 'MENU';
            return $this->toMenu($inFlow ? [self::MSG_CANCELLED] : []);
        }
        // Confirmação repetida (duplo clique / reenvio): não grava de novo.
        if ($optionId !== null && str_starts_with($optionId, 'confirm:')
            && in_array(substr($optionId, 8), $this->s['chat']['used'], true)) {
            return $this->invalid('Isso já foi gravado. Nada foi duplicado.');
        }

        $a = $this->resolve($optionId, $text);
        if ($a['optionId'] === 'cancel') {
            return $this->toMenu([self::MSG_CANCELLED]);
        }
        $method = 'handle' . $this->method($this->s['chat']['step']);
        return $this->{$method}($a);
    }

    /** Converte a entrada em [optionId, text] usando as opções da etapa atual (aceita o número digitado). */
    private function resolve(?string $optionId, string $text): array
    {
        $options = $this->ask($this->s['chat']['step'])['options'];
        if ($optionId !== null) {
            foreach ($options as $o) {
                if ($o['id'] === $optionId) {
                    return ['optionId' => $o['id'], 'text' => ''];
                }
            }
            return ['optionId' => null, 'text' => ''];
        }
        $t = trim($text);
        if ($options) {
            if (preg_match('/^\d{1,3}$/', $t) && isset($options[(int) $t - 1])) {
                return ['optionId' => $options[(int) $t - 1]['id'], 'text' => $t];
            }
            $n = Text::normalize($t);
            foreach ($options as $o) {
                if (Text::normalize((string) preg_replace('/^\d+\.\s*/', '', $o['label'])) === $n) {
                    return ['optionId' => $o['id'], 'text' => $t];
                }
            }
        }
        return ['optionId' => null, 'text' => $t];
    }

    // =====================================================================
    // Utilidades
    // =====================================================================

    private function method(string $step): string
    {
        return str_replace(' ', '', ucwords(strtolower(str_replace('_', ' ', $step))));
    }

    private function ask(string $step): array
    {
        return $this->{'ask' . $this->method($step)}();
    }

    private static function reply(array $messages, array $options = [], ?array $input = null): array
    {
        return ['messages' => $messages, 'options' => $options, 'input' => $input ?? ['type' => 'none']];
    }

    private static function textInput(string $placeholder, ?string $mode = null): array
    {
        return ['type' => 'text', 'placeholder' => $placeholder] + ($mode ? ['mode' => $mode] : []);
    }

    private static function opt(string $id, string $label, array $extra = []): array
    {
        return ['id' => $id, 'label' => $label] + $extra;
    }

    private static function numbered(array $options): array
    {
        $out = [];
        foreach (array_values($options) as $i => $o) {
            $o['label'] = ($i + 1) . '. ' . $o['label'];
            $out[] = $o;
        }
        return $out;
    }

    private function go(string $step, array $pre = []): array
    {
        $this->s['chat']['step'] = $step;
        $asked = $this->ask($step);
        $asked['messages'] = [...$pre, ...$asked['messages']];
        return $asked;
    }

    private function invalid(string $message): array
    {
        return $this->go($this->s['chat']['step'], [$message]);
    }

    private function toMenu(array $pre = []): array
    {
        $this->s['chat']['d'] = [];
        return $this->go('MENU', $pre);
    }

    private function &d(): array
    {
        return $this->s['chat']['d'];
    }

    private function user(): array
    {
        return $this->s['user'];
    }

    private function newToken(): void
    {
        $this->s['chat']['token'] = bin2hex(random_bytes(9));
    }

    private function markUsed(): void
    {
        $used = $this->s['chat']['used'];
        $used[] = $this->s['chat']['token'];
        $this->s['chat']['used'] = array_slice($used, -50);
    }

    private static function validText(string $text, int $max): ?string
    {
        $t = Text::clean($text);
        $len = Text::length($t);
        return $len >= 1 && $len <= $max ? $t : null;
    }

    private static function lengthMsg(string $what, int $max): string
    {
        return "$what precisa ter de 1 a $max caracteres.";
    }

    private static function dateErr(): string
    {
        return 'Não entendi essa data. Use o formato DD/MM/AAAA com uma data que exista no calendário, por exemplo 12/01/2026.';
    }

    private function readDate(string $text): array
    {
        return Dates::parseDate($text, ($this->now)(), $this->tz);
    }

    private static function assumedNote(array $p): array
    {
        return !empty($p['assumedYear']) ? ['Considerei o ano atual: ' . Dates::label($p['date']) . '.'] : [];
    }

    private function failOptions(string $step, array $pre): array
    {
        $this->s['chat']['step'] = $step;
        return self::reply($pre, $this->retryOptions());
    }

    private function retryOptions(string $cancelLabel = 'Cancelar'): array
    {
        return self::numbered([self::opt('retry', 'Tentar novamente'), self::opt('cancel', $cancelLabel, ['role' => 'cancel'])]);
    }

    private static function pickIndex(?string $optionId, string $prefix): ?int
    {
        return $optionId !== null && str_starts_with($optionId, $prefix) && ctype_digit(substr($optionId, strlen($prefix)))
            ? (int) substr($optionId, strlen($prefix))
            : null;
    }

    // =====================================================================
    // Menu
    // =====================================================================

    private function askMenu(): array
    {
        $first = !empty($this->s['chat']['greet'])
            ? 'Olá, ' . $this->user()['displayName'] . '. O que você quer fazer?'
            : 'O que você quer fazer?';
        $this->s['chat']['greet'] = false;
        $options = [
            self::opt('menu:nova', 'Nova escala'),
            self::opt('menu:ver', 'Ver calendário'),
            self::opt('menu:semana', 'Escala da semana (WhatsApp)'),
        ];
        if (!$this->deleteAdminOnly || $this->user()['role'] === 'admin') {
            $options[] = self::opt('menu:excluir', 'Cancelar escala');
        }
        $options[] = self::opt('menu:sair', 'Sair');
        return self::reply([$first], self::numbered($options));
    }

    private function handleMenu(array $a): array
    {
        $this->s['chat']['d'] = [];
        return match ($a['optionId']) {
            'menu:nova' => $this->go('NE_DATE'),
            'menu:ver' => $this->go('V_MODE'),
            'menu:semana' => $this->go('W_PICK'),
            'menu:excluir' => $this->loadUpcoming(),
            'menu:sair' => self::reply(['Até logo!']) + ['logout' => true],
            default => $this->invalid('Escolha uma das opções abaixo.'),
        };
    }

    // =====================================================================
    // Nova escala
    // =====================================================================

    private function askNeDate(): array
    {
        return self::reply(['Qual é a data da escala? (DD/MM/AAAA)'], [], self::textInput('DD/MM/AAAA', 'date'));
    }

    private function handleNeDate(array $a): array
    {
        $p = $this->readDate($a['text']);
        if (!$p['ok']) {
            return $this->invalid(self::dateErr());
        }
        $d = &$this->d();
        $d['date'] = $p['date'];
        $d['assumedYear'] = $p['assumedYear'];
        $pre = self::assumedNote($p);
        if (!$this->catalog->all()) {
            return $this->go('NE_NEW_NAME', [...$pre, 'Ainda não há eventos cadastrados. Vamos cadastrar o primeiro.']);
        }
        return $this->go('NE_EVENT', $pre);
    }

    private function askNeEvent(): array
    {
        $options = [];
        foreach ($this->catalog->grouped() as $g) {
            foreach ($g['events'] as $e) {
                $options[] = self::opt('evt:' . $e['id'], $e['name'], ['group' => $g['type']]);
            }
        }
        $options[] = self::opt('evt:new', 'Novo evento');
        return self::reply(['Qual é o evento?'], self::numbered($options));
    }

    private function handleNeEvent(array $a): array
    {
        if ($a['optionId'] === 'evt:new') {
            return $this->go('NE_NEW_NAME');
        }
        $event = $a['optionId'] !== null && str_starts_with($a['optionId'], 'evt:') ? $this->catalog->get(substr($a['optionId'], 4)) : null;
        if (!$event) {
            return $this->invalid('Escolha um evento da lista ou "Novo evento".');
        }
        $this->s['chat']['d']['event'] = $event;
        return $this->checkConflict();
    }

    private function askNeNewName(): array
    {
        return self::reply(['Qual é o nome do novo evento?'], [], self::textInput('Nome do evento'));
    }

    private function handleNeNewName(array $a): array
    {
        $name = self::validText($a['text'], self::LIMIT_NAME);
        if ($name === null) {
            return $this->invalid(self::lengthMsg('O nome do evento', self::LIMIT_NAME));
        }
        $existing = $this->catalog->findByName($name);
        if ($existing) {
            $this->s['chat']['d']['event'] = $existing;
            return $this->checkConflict(["O evento **{$existing['name']}** ({$existing['type']}) já existe. Vou usar o que já está cadastrado."]);
        }
        $this->s['chat']['d']['newName'] = $name;
        return $this->go('NE_NEW_TYPE');
    }

    private function askNeNewType(): array
    {
        $options = array_map(static fn ($t) => self::opt("type:$t", $t), Catalog::TYPES);
        return self::reply(['Qual é o tipo do evento **' . $this->d()['newName'] . '**?'], self::numbered($options));
    }

    private function handleNeNewType(array $a): array
    {
        $type = $a['optionId'] !== null && str_starts_with($a['optionId'], 'type:') ? substr($a['optionId'], 5) : null;
        if (!in_array($type, Catalog::TYPES, true)) {
            return $this->invalid('Escolha um dos tipos: Regular, Anual ou Novidades.');
        }
        $res = $this->catalog->add($this->d()['newName'], $type, $this->user()['username']);
        $event = $res['event'];
        $this->s['chat']['d']['event'] = $event;
        if ($res['existed']) {
            return $this->checkConflict(["O evento **{$event['name']}** ({$event['type']}) já existe. Vou usar o que já está cadastrado."]);
        }
        try {
            $this->audit->log([
                'userId' => $this->user()['id'],
                'username' => $this->user()['username'],
                'action' => 'CREATE_CATALOG_EVENT',
                'catalogEventId' => $event['id'],
                'eventName' => $event['name'],
                'extra' => ['eventType' => $event['type']],
            ]);
        } catch (\Throwable) {
            return $this->toMenu([self::MSG_AUDIT]);
        }
        return $this->checkConflict(["Evento **{$event['name']}** cadastrado como {$event['type']}."]);
    }

    private function askNeCheckFail(): array
    {
        return self::reply([self::MSG_GOOGLE], $this->retryOptions());
    }

    private function handleNeCheckFail(array $a): array
    {
        return $a['optionId'] === 'retry' ? $this->checkConflict() : $this->invalid('Escolha "Tentar novamente" ou "Cancelar".');
    }

    private function askNeConflict(): array
    {
        $d = $this->d();
        return self::reply([
            "Já existe escala de **{$d['event']['name']}** em **" . Dates::formatBr($d['date']) . '** (' . Dates::weekday($d['date']) . '): **' . Text::joinNames($d['existing']) . '**.',
            'O que você quer fazer?',
        ], self::numbered([
            self::opt('conf:add', 'Adicionar pessoa/time'),
            self::opt('conf:replace', 'Trocar pessoa/time'),
            self::opt('cancel', 'Cancelar', ['role' => 'cancel']),
        ]));
    }

    private function handleNeConflict(array $a): array
    {
        $d = &$this->d();
        if ($a['optionId'] === 'conf:add') {
            $d['mode'] = 'add';
            return $this->goRole();
        }
        if ($a['optionId'] === 'conf:replace') {
            $d['mode'] = 'replace';
            if (count($d['existing']) > 1) {
                return $this->go('NE_OUT');
            }
            $d['out'] = $d['existing'];
            return $this->goRole();
        }
        return $this->invalid('Escolha adicionar, trocar ou cancelar.');
    }

    private function askNeOut(): array
    {
        $options = [];
        foreach ($this->d()['existing'] as $i => $n) {
            $role = Escala::roleFor(['roles' => $this->d()['existingRoles'] ?? []], $n);
            $options[] = self::opt("out:$i", $role ? "$n ($role)" : $n);
        }
        $options[] = self::opt('out:all', 'Todos');
        return self::reply(['Quem vai ser substituído? Escolha a pessoa ou o time que sai; os outros continuam na escala.'], self::numbered($options));
    }

    private function handleNeOut(array $a): array
    {
        $d = &$this->d();
        if ($a['optionId'] === 'out:all') {
            $d['out'] = $d['existing'];
        } else {
            $i = self::pickIndex($a['optionId'], 'out:');
            if ($i === null || !isset($d['existing'][$i])) {
                return $this->invalid('Escolha quem vai ser substituído.');
            }
            $d['out'] = [$d['existing'][$i]];
        }
        return $this->goRole();
    }

    /** Função de quem sai, quando todos que saem têm a mesma. */
    private function sameRole(): ?string
    {
        $d = $this->d();
        if (($d['mode'] ?? null) !== 'replace' || empty($d['out'])) {
            return null;
        }
        $found = [];
        foreach ($d['out'] as $p) {
            $found[] = Escala::roleFor(['roles' => $d['existingRoles'] ?? []], $p);
        }
        $found = array_unique($found);
        return count($found) === 1 && $found[0] ? $found[0] : null;
    }

    /** Pergunta a função; sem funções cadastradas, vai direto para o cadastro. */
    private function goRole(array $pre = []): array
    {
        if (!$this->roles->all() && !$this->sameRole()) {
            return $this->go('NE_ROLE_NEW', [...$pre, 'Ainda não há funções cadastradas. Vamos cadastrar a primeira.']);
        }
        return $this->go('NE_ROLE', $pre);
    }

    private function askNeRole(): array
    {
        $options = [];
        $same = $this->sameRole();
        if ($same) {
            $options[] = self::opt('role:same', "Mesma função ($same)");
        }
        foreach ($this->roles->all() as $r) {
            if ($r['name'] !== $same) {
                $options[] = self::opt('role:' . $r['id'], $r['name']);
            }
        }
        $options[] = self::opt('role:new', 'Nova função');
        $q = ($this->d()['mode'] ?? null) === 'replace' ? 'Qual é a função de quem entra?' : 'Qual é a função?';
        return self::reply([$q], self::numbered($options), self::textInput('Ou digite a função'));
    }

    private function handleNeRole(array $a): array
    {
        if ($a['optionId'] === 'role:new') {
            return $this->go('NE_ROLE_NEW');
        }
        if ($a['optionId'] === 'role:same') {
            $this->s['chat']['d']['role'] = $this->sameRole();
            return $this->go('NE_NAME');
        }
        if ($a['optionId'] !== null && str_starts_with($a['optionId'], 'role:')) {
            $role = $this->roles->get(substr($a['optionId'], 5));
            if ($role) {
                $this->s['chat']['d']['role'] = $role['name'];
                return $this->go('NE_NAME');
            }
        }
        if ($a['text'] !== '') {
            return $this->useRoleName($a['text']);
        }
        return $this->invalid('Escolha uma função da lista ou digite uma nova.');
    }

    private function askNeRoleNew(): array
    {
        return self::reply(['Qual é o nome da nova função? (ex.: Vocal, Teclado, Som)'], [], self::textInput('Nome da função'));
    }

    private function handleNeRoleNew(array $a): array
    {
        return $this->useRoleName($a['text']);
    }

    /** Usa a função com esse nome; se não existir, cadastra. */
    private function useRoleName(string $text): array
    {
        $name = self::validText($text, self::LIMIT_NAME);
        if ($name === null) {
            return $this->invalid(self::lengthMsg('O nome da função', self::LIMIT_NAME));
        }
        $res = $this->roles->add($name, $this->user()['username']);
        $role = $res['role'];
        $this->s['chat']['d']['role'] = $role['name'];
        if ($res['existed']) {
            return $this->go('NE_NAME');
        }
        try {
            $this->audit->log([
                'userId' => $this->user()['id'],
                'username' => $this->user()['username'],
                'action' => 'CREATE_ROLE',
                'extra' => ['roleId' => $role['id'], 'roleName' => $role['name']],
            ]);
        } catch (\Throwable) {
            return $this->toMenu([self::MSG_AUDIT]);
        }
        return $this->go('NE_NAME', ["Função **{$role['name']}** cadastrada."]);
    }

    /** "Maria, João e Ana" -> ["Maria", "João", "Ana"] (sem repetir). @return list<string> */
    public static function splitNames(string $text): array
    {
        $parts = preg_split('/\s*[,;\n]\s*|\s+e\s+/iu', Text::clean($text)) ?: [];
        $out = [];
        foreach ($parts as $p) {
            $p = Text::clean($p);
            if ($p !== '' && !Text::includesName($out, $p)) {
                $out[] = $p;
            }
        }
        return $out;
    }

    private function askNeName(): array
    {
        $d = $this->d();
        if (($d['mode'] ?? null) === 'replace') {
            $q = 'Quem entra no lugar de **' . Text::joinNames($d['out']) . '**?';
        } else {
            $q = 'Qual é o nome da pessoa ou do time' . (!empty($d['role']) ? " para **{$d['role']}**" : '') . '?';
        }
        return self::reply([$q], [], self::textInput('Ex.: Maria ou Maria, João'));
    }

    private function handleNeName(array $a): array
    {
        $d = &$this->d();
        $names = self::splitNames($a['text']);
        if (!$names) {
            return $this->invalid(self::lengthMsg('O nome', self::LIMIT_NAME));
        }
        foreach ($names as $name) {
            if (Text::length($name) > self::LIMIT_NAME) {
                return $this->invalid(self::lengthMsg('Cada nome', self::LIMIT_NAME));
            }
            if ($d['mode'] === 'add' && Text::includesName($d['existing'], $name)) {
                return $this->invalid("**$name** já está nesta escala. Digite outro nome.");
            }
            if ($d['mode'] === 'replace') {
                if (Text::includesName($d['out'], $name)) {
                    return $this->invalid("**$name** é quem está saindo. Digite o nome de quem entra.");
                }
                $staying = array_values(array_filter($d['existing'], static fn ($n) => !Text::includesName($d['out'], $n)));
                if (Text::includesName($staying, $name)) {
                    return $this->invalid("**$name** já está nesta escala. Digite outro nome.");
                }
            }
        }
        $d['names'] = $names;
        $d['notes'] = [];
        $d['obsIdx'] = 0;
        return $this->go($d['mode'] === 'replace' ? 'NE_REASON' : 'NE_OBS_ASK');
    }

    private function askNeReason(): array
    {
        return self::reply(['Qual é o motivo da troca?'], [], self::textInput('Motivo'));
    }

    private function handleNeReason(array $a): array
    {
        $reason = self::validText($a['text'], self::LIMIT_TEXT);
        if ($reason === null) {
            return $this->invalid('O motivo é obrigatório. ' . self::lengthMsg('Ele', self::LIMIT_TEXT));
        }
        $this->s['chat']['d']['reason'] = $reason;
        return $this->go('NE_OBS_ASK');
    }

    private function currentObsName(): string
    {
        $d = $this->d();
        return $d['names'][$d['obsIdx'] ?? 0] ?? '';
    }

    /** Próxima pessoa para perguntar a observação, ou a confirmação. */
    private function nextObs(): array
    {
        $this->s['chat']['d']['obsIdx'] = ($this->d()['obsIdx'] ?? 0) + 1;
        if ($this->d()['obsIdx'] < count($this->d()['names'])) {
            return $this->go('NE_OBS_ASK');
        }
        $this->newToken();
        return $this->go('NE_CONFIRM');
    }

    private function askNeObsAsk(): array
    {
        return self::reply(['Quer adicionar alguma observação para **' . $this->currentObsName() . '**?'], self::numbered([self::opt('obs:yes', 'Sim'), self::opt('obs:no', 'Não')]));
    }

    private function handleNeObsAsk(array $a): array
    {
        if ($a['optionId'] === 'obs:yes') {
            return $this->go('NE_OBS_TEXT');
        }
        if ($a['optionId'] === 'obs:no') {
            return $this->nextObs();
        }
        return $this->invalid('Responda Sim ou Não.');
    }

    private function askNeObsText(): array
    {
        return self::reply(['Digite a observação para **' . $this->currentObsName() . '**:'], [], self::textInput('Observação'));
    }

    private function handleNeObsText(array $a): array
    {
        $obs = self::validText($a['text'], self::LIMIT_TEXT);
        if ($obs === null) {
            return $this->invalid(self::lengthMsg('A observação', self::LIMIT_TEXT));
        }
        $this->s['chat']['d']['notes'][$this->currentObsName()] = $obs;
        return $this->nextObs();
    }

    private function askNeConfirm(): array
    {
        $d = $this->d();
        $notes = $d['notes'] ?? [];
        $lineFor = static function (string $p) use ($notes, $d): string {
            $isNew = Text::includesName($d['names'], $p);
            $note = $notes[$p] ?? ($isNew ? null : Escala::noteFor(['notes' => $d['existingNotes'] ?? []], $p));
            $role = $isNew ? ($d['role'] ?? null) : Escala::roleFor(['roles' => $d['existingRoles'] ?? []], $p);
            return Escala::formatLine($p, $role, $note);
        };
        $lines = ['Confira antes de gravar:'];
        $dateLine = 'Data: ' . Dates::label($d['date']);
        if ($d['date'] < Dates::today(($this->now)(), $this->tz)) {
            $dateLine .= ' ⚠️ data no passado';
        }
        if (!empty($d['assumedYear'])) {
            $dateLine .= ' (ano atual assumido)';
        }
        $lines[] = $dateLine;
        $lines[] = "Evento: {$d['event']['name']} ({$d['event']['type']})";
        if ($d['mode'] === 'create') {
            $lines[] = 'Ação: inserir escala';
            if (count($d['names']) === 1) {
                $lines[] = 'Pessoa/time: ' . $lineFor($d['names'][0]);
            } else {
                $lines[] = 'Pessoas/times:';
                foreach ($d['names'] as $p) {
                    $lines[] = '   • ' . $lineFor($p);
                }
            }
        } else {
            if ($d['mode'] === 'add') {
                $lines[] = 'Ação: adicionar ' . Text::joinNames($d['names']);
                $after = [...$d['existing'], ...$d['names']];
            } else {
                $lines[] = 'Ação: trocar ' . Text::joinNames($d['out']) . ' por ' . Text::joinNames($d['names']);
                $lines[] = "Motivo: {$d['reason']}";
                $after = Escala::replacedList($d['existing'], $d['out'], $d['names']);
            }
            $lines[] = 'Ficará:';
            foreach ($after as $p) {
                $lines[] = '   • ' . $lineFor($p);
            }
        }
        return self::reply([implode("\n", $lines)], self::numbered([
            self::opt('confirm:' . $this->s['chat']['token'], 'Confirmar', ['role' => 'primary']),
            self::opt('cancel', 'Cancelar', ['role' => 'cancel']),
        ]));
    }

    private function handleNeConfirm(array $a): array
    {
        return $a['optionId'] === 'confirm:' . $this->s['chat']['token']
            ? $this->executeNew()
            : $this->invalid('Escolha Confirmar ou Cancelar.');
    }

    private function askNeSaveFail(): array
    {
        return self::reply([self::MSG_GOOGLE], $this->retryOptions());
    }

    private function handleNeSaveFail(array $a): array
    {
        return $a['optionId'] === 'retry' ? $this->executeNew() : $this->invalid('Escolha "Tentar novamente" ou "Cancelar".');
    }

    private function askViewAsk(): array
    {
        return self::reply(['Quer ver o calendário?'], self::numbered([self::opt('view:yes', 'Sim'), self::opt('view:no', 'Não')]));
    }

    private function handleViewAsk(array $a): array
    {
        if ($a['optionId'] === 'view:yes') {
            $this->s['chat']['d'] = [];
            return $this->go('V_MODE');
        }
        if ($a['optionId'] === 'view:no') {
            return $this->toMenu();
        }
        return $this->invalid('Responda Sim ou Não.');
    }

    // =====================================================================
    // Ver calendário
    // =====================================================================

    private function askVMode(): array
    {
        return self::reply(['Como você quer ver o calendário?'], self::numbered([
            self::opt('vmode:range', 'Período (data inicial e final)'),
            self::opt('vmode:month', 'Mês inteiro'),
        ]));
    }

    private function handleVMode(array $a): array
    {
        return match ($a['optionId']) {
            'vmode:range' => $this->go('V_START'),
            'vmode:month' => $this->go('V_MONTH'),
            default => $this->invalid('Escolha período ou mês inteiro.'),
        };
    }

    private function askVStart(): array
    {
        return self::reply(['Qual é a data inicial? (DD/MM/AAAA)'], [], self::textInput('DD/MM/AAAA', 'date'));
    }

    private function handleVStart(array $a): array
    {
        $p = $this->readDate($a['text']);
        if (!$p['ok']) {
            return $this->invalid(self::dateErr());
        }
        $this->s['chat']['d']['from'] = $p['date'];
        return $this->go('V_END', self::assumedNote($p));
    }

    private function askVEnd(): array
    {
        return self::reply(['Qual é a data final? (DD/MM/AAAA)'], [], self::textInput('DD/MM/AAAA', 'date'));
    }

    private function handleVEnd(array $a): array
    {
        $p = $this->readDate($a['text']);
        if (!$p['ok']) {
            return $this->invalid(self::dateErr());
        }
        $from = $this->d()['from'];
        if ($p['date'] < $from) {
            return $this->invalid('A data final não pode ser anterior à inicial (' . Dates::formatBr($from) . ').');
        }
        if (Dates::daysBetween($from, $p['date']) + 1 > $this->maxQueryDays) {
            return $this->invalid("O período pode ter no máximo {$this->maxQueryDays} dias.");
        }
        $this->s['chat']['d']['to'] = $p['date'];
        return $this->runQuery(self::assumedNote($p));
    }

    private function askVMonth(): array
    {
        return self::reply(['Qual mês e ano? (MM/AAAA)'], [], self::textInput('MM/AAAA', 'month'));
    }

    private function handleVMonth(array $a): array
    {
        $p = Dates::parseMonth($a['text']);
        if (!$p['ok']) {
            return $this->invalid('Não entendi. Use o formato MM/AAAA, por exemplo 01/2026.');
        }
        $this->s['chat']['d']['from'] = $p['start'];
        $this->s['chat']['d']['to'] = $p['end'];
        return $this->runQuery();
    }

    private function askVFail(): array
    {
        return self::reply([self::MSG_GOOGLE], $this->retryOptions('Menu principal'));
    }

    private function handleVFail(array $a): array
    {
        return $a['optionId'] === 'retry' ? $this->runQuery() : $this->invalid('Escolha "Tentar novamente" ou "Menu principal".');
    }

    private function askVAfter(): array
    {
        return self::reply(['O que você quer fazer agora?'], self::numbered([
            self::opt('after:nova', 'Nova escala'),
            self::opt('after:outro', 'Ver outro período'),
            self::opt('after:menu', 'Menu principal'),
        ]));
    }

    private function handleVAfter(array $a): array
    {
        $this->s['chat']['d'] = [];
        return match ($a['optionId']) {
            'after:nova' => $this->go('NE_DATE'),
            'after:outro' => $this->go('V_MODE'),
            'after:menu' => $this->toMenu(),
            default => $this->invalid('Escolha uma das opções.'),
        };
    }

    // =====================================================================
    // Escala da semana (texto para WhatsApp)
    // =====================================================================

    /** Segunda-feira da semana de $iso (semana de segunda a domingo). */
    private static function monday(string $iso): string
    {
        $dow = (int) (new \DateTimeImmutable($iso . 'T00:00:00', new \DateTimeZone('UTC')))->format('N');
        return Dates::addDays($iso, 1 - $dow);
    }

    private static function shortRange(string $monday): string
    {
        return substr(Dates::formatBr($monday), 0, 5) . ' a ' . substr(Dates::formatBr(Dates::addDays($monday, 6)), 0, 5);
    }

    private function askWPick(): array
    {
        $this0 = self::monday(Dates::today(($this->now)(), $this->tz));
        $next = Dates::addDays($this0, 7);
        return self::reply(
            ['De qual semana? Escolha abaixo, ou digite ou escolha no calendário qualquer data da semana.'],
            self::numbered([
                self::opt("week:$this0", 'Esta semana (' . self::shortRange($this0) . ')'),
                self::opt("week:$next", 'Próxima semana (' . self::shortRange($next) . ')'),
            ]),
            self::textInput('DD/MM/AAAA', 'date'),
        );
    }

    private function handleWPick(array $a): array
    {
        if ($a['optionId'] !== null && str_starts_with($a['optionId'], 'week:')) {
            $monday = substr($a['optionId'], 5);
        } else {
            $p = $this->readDate($a['text']);
            if (!$p['ok']) {
                return $this->invalid(self::dateErr());
            }
            $monday = self::monday($p['date']);
        }
        $this->s['chat']['d']['monday'] = $monday;
        return $this->runWeek();
    }

    private function askWFail(): array
    {
        return self::reply([self::MSG_GOOGLE], $this->retryOptions('Menu principal'));
    }

    private function handleWFail(array $a): array
    {
        return $a['optionId'] === 'retry' ? $this->runWeek() : $this->invalid('Escolha "Tentar novamente" ou "Menu principal".');
    }

    private function askWAfter(): array
    {
        return self::reply(['O que você quer fazer agora?'], self::numbered([
            self::opt('wafter:outra', 'Outra semana'),
            self::opt('wafter:menu', 'Menu principal'),
        ]));
    }

    private function handleWAfter(array $a): array
    {
        $this->s['chat']['d'] = [];
        return match ($a['optionId']) {
            'wafter:outra' => $this->go('W_PICK'),
            'wafter:menu' => $this->toMenu(),
            default => $this->invalid('Escolha uma das opções.'),
        };
    }

    /** Texto da escala semanal, formatado para colar no WhatsApp (*negrito*). */
    public static function weeklyText(string $monday, array $list): string
    {
        $sunday = Dates::addDays($monday, 6);
        $lines = ['*ESCALA SEMANAL*', Dates::formatBr($monday) . ' a ' . Dates::formatBr($sunday)];
        $lastDate = null;
        foreach ($list as $e) {
            if ($e['date'] !== $lastDate) {
                $lines[] = '';
                $lines[] = '*' . Dates::formatBr($e['date']) . ' — ' . ucfirst(Dates::weekday($e['date'])) . '*';
                $lastDate = $e['date'];
            }
            foreach (self::eventLines($e, '      ') as $i => $l) {
                $lines[] = $i === 0 ? '   ' . $l : $l;
            }
        }
        return implode("\n", $lines);
    }

    private function runWeek(): array
    {
        $monday = $this->d()['monday'];
        $sunday = Dates::addDays($monday, 6);
        try {
            $list = $this->escala->listRange($monday, $sunday);
        } catch (CalendarException $e) {
            error_log('[win-calend] ' . $e->getMessage());
            return $this->failOptions('W_FAIL', [self::MSG_GOOGLE]);
        }
        if (!$list) {
            return $this->go('W_AFTER', ['Nenhuma escala encontrada na semana de ' . Dates::formatBr($monday) . ' a ' . Dates::formatBr($sunday) . '.']);
        }
        $text = self::weeklyText($monday, $list);
        $this->s['chat']['d'] = [];
        $out = $this->go('W_AFTER', ['Escala da semana pronta. Toque em **Copiar** e cole no WhatsApp, ou toque em **WhatsApp** para enviar direto.']);
        return $out + ['share' => ['title' => 'Escala semanal', 'text' => $text]];
    }

    // =====================================================================
    // Excluir escala
    // =====================================================================

    private const UPCOMING_DAYS = 60;
    private const UPCOMING_MAX = 30;

    /** Próximas escalas (de hoje a 60 dias), para tocar e cancelar. */
    private function loadUpcoming(): array
    {
        $this->s['chat']['d'] = ['load' => 'upcoming'];
        $from = Dates::today(($this->now)(), $this->tz);
        $to = Dates::addDays($from, self::UPCOMING_DAYS);
        try {
            $list = $this->escala->listRange($from, $to);
        } catch (CalendarException $e) {
            error_log('[win-calend] ' . $e->getMessage());
            return $this->failOptions('D_LOAD_FAIL', [self::MSG_GOOGLE]);
        }
        $items = [];
        foreach ($list as $e) {
            if (!$e['broken']) {
                $items[] = self::deletable($e);
            }
        }
        if (!$items) {
            return $this->go('D_DATE', ['Não há escalas nos próximos ' . self::UPCOMING_DAYS . ' dias.']);
        }
        $pre = [];
        if (count($items) > self::UPCOMING_MAX) {
            $items = array_slice($items, 0, self::UPCOMING_MAX);
            $pre[] = 'Mostrando as ' . self::UPCOMING_MAX . ' próximas. Para outra, toque em "Outra data".';
        }
        $this->s['chat']['d']['day'] = $items;
        return $this->go('D_LIST', $pre);
    }

    private static function deletable(array $e): array
    {
        return [
            'date' => $e['date'],
            'catalogEventId' => $e['catalogEventId'],
            'eventName' => $e['data']['eventName'],
            'assignees' => $e['data']['assignees'],
            'roles' => $e['data']['roles'] ?? [],
        ];
    }

    private function askDList(): array
    {
        $options = [];
        foreach ($this->d()['day'] as $i => $e) {
            $group = ucfirst(Dates::weekday($e['date'])) . ', ' . Dates::formatBr($e['date']);
            $options[] = self::opt("pick:$i", $e['eventName'] . ' — ' . Text::joinNames($e['assignees']), ['group' => $group]);
        }
        $options[] = self::opt('d:other', 'Outra data');
        $options[] = self::opt('cancel', 'Voltar', ['role' => 'cancel']);
        return self::reply(['Toque na escala que você quer cancelar:'], self::numbered($options), self::textInput('Ou digite a data', 'date'));
    }

    private function handleDList(array $a): array
    {
        if ($a['optionId'] === 'd:other') {
            return $this->go('D_DATE');
        }
        if ($a['optionId'] === null && $a['text'] !== '') {
            return $this->handleDDate($a);
        }
        return $this->pickTarget($a);
    }

    private function askDDate(): array
    {
        return self::reply(['Qual é a data da escala que você quer excluir? (DD/MM/AAAA)'], [], self::textInput('DD/MM/AAAA', 'date'));
    }

    private function handleDDate(array $a): array
    {
        $p = $this->readDate($a['text']);
        if (!$p['ok']) {
            return $this->invalid(self::dateErr());
        }
        $this->s['chat']['d']['date'] = $p['date'];
        $this->s['chat']['d']['load'] = 'day';
        return $this->loadDay(self::assumedNote($p));
    }

    private function askDLoadFail(): array
    {
        return self::reply([self::MSG_GOOGLE], $this->retryOptions());
    }

    private function handleDLoadFail(array $a): array
    {
        if ($a['optionId'] !== 'retry') {
            return $this->invalid('Escolha "Tentar novamente" ou "Cancelar".');
        }
        return ($this->d()['load'] ?? 'day') === 'upcoming' ? $this->loadUpcoming() : $this->loadDay();
    }

    private function askDPick(): array
    {
        $d = $this->d();
        $options = [];
        foreach ($d['day'] as $i => $e) {
            $options[] = self::opt("pick:$i", $e['eventName'] . ' — ' . Text::joinNames($e['assignees']));
        }
        $options[] = self::opt('cancel', 'Cancelar', ['role' => 'cancel']);
        return self::reply(['Escalas de ' . Dates::label($d['date']) . '. Qual você quer excluir?'], self::numbered($options));
    }

    private function handleDPick(array $a): array
    {
        return $this->pickTarget($a);
    }

    private function pickTarget(array $a): array
    {
        $d = &$this->d();
        $i = self::pickIndex($a['optionId'], 'pick:');
        if ($i === null || !isset($d['day'][$i])) {
            return $this->invalid('Escolha uma das escalas da lista.');
        }
        $d['target'] = $d['day'][$i];
        $d['date'] = $d['target']['date'];
        if (count($d['target']['assignees']) > 1) {
            return $this->go('D_SCOPE');
        }
        $d['scope'] = 'all';
        return $this->go('D_REASON');
    }

    private function askDScope(): array
    {
        $t = $this->d()['target'];
        return self::reply(["**{$t['eventName']}** tem " . Text::joinNames($t['assignees']) . '. O que você quer fazer?'], self::numbered([
            self::opt('scope:all', 'Excluir a escala inteira'),
            self::opt('scope:one', 'Remover só uma pessoa/time'),
            self::opt('cancel', 'Cancelar', ['role' => 'cancel']),
        ]));
    }

    private function handleDScope(array $a): array
    {
        if ($a['optionId'] === 'scope:all') {
            $this->s['chat']['d']['scope'] = 'all';
            return $this->go('D_REASON');
        }
        if ($a['optionId'] === 'scope:one') {
            $this->s['chat']['d']['scope'] = 'one';
            return $this->go('D_WHO');
        }
        return $this->invalid('Escolha uma das opções.');
    }

    private function askDWho(): array
    {
        $options = [];
        foreach ($this->d()['target']['assignees'] as $i => $n) {
            $role = Escala::roleFor(['roles' => $this->d()['target']['roles'] ?? []], $n);
            $options[] = self::opt("who:$i", $role ? "$n ($role)" : $n);
        }
        return self::reply(['Quem sai da escala?'], self::numbered($options));
    }

    private function handleDWho(array $a): array
    {
        $d = &$this->d();
        $i = self::pickIndex($a['optionId'], 'who:');
        if ($i === null || !isset($d['target']['assignees'][$i])) {
            return $this->invalid('Escolha quem sai da escala.');
        }
        $d['who'] = $d['target']['assignees'][$i];
        return $this->go('D_REASON');
    }

    private function askDReason(): array
    {
        return self::reply(['Qual é o motivo da exclusão?'], [], self::textInput('Motivo'));
    }

    private function handleDReason(array $a): array
    {
        $reason = self::validText($a['text'], self::LIMIT_TEXT);
        if ($reason === null) {
            return $this->invalid('O motivo é obrigatório. ' . self::lengthMsg('Ele', self::LIMIT_TEXT));
        }
        $this->s['chat']['d']['reason'] = $reason;
        $this->newToken();
        return $this->go('D_CONFIRM');
    }

    private function askDConfirm(): array
    {
        $d = $this->d();
        $t = $d['target'];
        $action = $d['scope'] === 'all'
            ? 'Ação: excluir a escala inteira (' . implode(', ', $t['assignees']) . ')'
            : "Ação: remover {$d['who']} (ficará: " . implode(', ', array_values(array_filter($t['assignees'], static fn ($n) => $n !== $d['who']))) . ')';
        return self::reply([implode("\n", [
            'Confira antes de excluir:',
            'Data: ' . Dates::label($d['date']),
            "Evento: {$t['eventName']}",
            $action,
            "Motivo: {$d['reason']}",
        ])], self::numbered([
            self::opt('confirm:' . $this->s['chat']['token'], 'Confirmar exclusão', ['role' => 'destructive']),
            self::opt('cancel', 'Cancelar', ['role' => 'cancel']),
        ]));
    }

    private function handleDConfirm(array $a): array
    {
        return $a['optionId'] === 'confirm:' . $this->s['chat']['token']
            ? $this->executeDelete()
            : $this->invalid('Escolha "Confirmar exclusão" ou "Cancelar".');
    }

    private function askDSaveFail(): array
    {
        return self::reply([self::MSG_GOOGLE], $this->retryOptions());
    }

    private function handleDSaveFail(array $a): array
    {
        return $a['optionId'] === 'retry' ? $this->executeDelete() : $this->invalid('Escolha "Tentar novamente" ou "Cancelar".');
    }

    // =====================================================================
    // Ações que falam com o Google
    // =====================================================================

    private function checkConflict(array $pre = []): array
    {
        $d = &$this->d();
        try {
            $existing = $this->escala->findExisting($d['date'], $d['event']['id']);
        } catch (CalendarException $e) {
            error_log('[win-calend] ' . $e->getMessage());
            return $this->failOptions('NE_CHECK_FAIL', [...$pre, self::MSG_GOOGLE]);
        }
        if ($existing && $existing['broken']) {
            return $this->toMenu([...$pre, self::MSG_BROKEN]);
        }
        if ($existing) {
            $d['existing'] = $existing['data']['assignees'];
            $d['existingNotes'] = $existing['data']['notes'] ?? [];
            $d['existingRoles'] = $existing['data']['roles'] ?? [];
            $d['mode'] = null;
            $d['out'] = null;
            return $this->go('NE_CONFLICT', $pre);
        }
        $d['existing'] = [];
        $d['existingRoles'] = [];
        $d['mode'] = 'create';
        return $this->goRole($pre);
    }

    private function executeNew(): array
    {
        $d = $this->d();
        $notes = $d['notes'] ?? [];
        $roles = [];
        foreach ($d['names'] as $n) {
            if (!empty($d['role'])) {
                $roles[$n] = $d['role'];
            }
        }
        try {
            $result = match ($d['mode']) {
                'create' => $this->escala->create($d['date'], $d['event'], $d['names'], $notes, $this->user(), $roles),
                'add' => $this->escala->add($d['date'], $d['event']['id'], $d['existing'], $d['names'], $notes, $this->user(), $roles),
                default => $this->escala->replace($d['date'], $d['event']['id'], $d['existing'], $d['out'], $d['names'], $d['reason'], $notes, $this->user(), $roles),
            };
        } catch (\Throwable $e) {
            return $this->writeError($e, 'NE_SAVE_FAIL', fn () => $this->checkConflict(['Enquanto você respondia, a escala deste evento nesta data mudou. Veja como ela está agora:']));
        }
        $this->markUsed();
        $msg = "Pronto: **{$d['event']['name']}** em **" . Dates::formatBr($d['date']) . '** (' . Dates::weekday($d['date']) . ') — **' . implode(', ', $result['after']) . '**.';
        $this->s['chat']['d'] = [];
        return $this->go('VIEW_ASK', [$msg]);
    }

    private function loadDay(array $pre = []): array
    {
        $d = &$this->d();
        try {
            $day = $this->escala->listDay($d['date']);
        } catch (CalendarException $e) {
            error_log('[win-calend] ' . $e->getMessage());
            return $this->failOptions('D_LOAD_FAIL', [...$pre, self::MSG_GOOGLE]);
        }
        $editable = [];
        $notes = [];
        foreach ($day as $e) {
            if ($e['broken']) {
                $notes = ['Há escala nesta data alterada fora do Win.Calend; ela não pode ser excluída por aqui.'];
                continue;
            }
            $editable[] = self::deletable($e);
        }
        if (!$editable) {
            return $this->toMenu([...$pre, ...$notes, 'Nenhuma escala encontrada em ' . Dates::label($d['date']) . '.']);
        }
        $d['day'] = $editable;
        return $this->go('D_PICK', [...$pre, ...$notes]);
    }

    private function executeDelete(): array
    {
        $d = $this->d();
        $t = $d['target'];
        try {
            $result = $d['scope'] === 'all'
                ? $this->escala->delete($d['date'], $t['catalogEventId'], $t['assignees'], $d['reason'], $this->user())
                : $this->escala->removeAssignee($d['date'], $t['catalogEventId'], $t['assignees'], $d['who'], $d['reason'], $this->user());
        } catch (\Throwable $e) {
            return $this->writeError($e, 'D_SAVE_FAIL', fn () => $this->loadDay(['Enquanto você respondia, as escalas desta data mudaram. Veja como estão agora:']));
        }
        $this->markUsed();
        $when = '**' . Dates::formatBr($d['date']) . '** (' . Dates::weekday($d['date']) . ')';
        $msg = $d['scope'] === 'all'
            ? "Escala excluída: **{$t['eventName']}** em $when. Estavam escalados: " . implode(', ', $result['before']) . '.'
            : "Pronto: **{$d['who']}** saiu de **{$t['eventName']}** em $when. Ficou: **" . implode(', ', $result['after']) . '**.';
        return $this->toMenu([$msg]);
    }

    private function writeError(\Throwable $e, string $failStep, callable $onConflict): array
    {
        if ($e instanceof CalendarException) {
            error_log('[win-calend] ' . $e->getMessage());
            return $this->failOptions($failStep, [self::MSG_GOOGLE]);
        }
        if ($e instanceof AuditException) {
            error_log('[win-calend] auditoria: ' . ($e->getPrevious()?->getMessage() ?? ''));
            return $this->toMenu([self::MSG_AUDIT]);
        }
        if ($e instanceof BrokenEventException) {
            return $this->toMenu([self::MSG_BROKEN]);
        }
        if ($e instanceof ConflictException) {
            return $onConflict();
        }
        throw $e;
    }

    private function runQuery(array $pre = []): array
    {
        $from = $this->d()['from'];
        $to = $this->d()['to'];
        try {
            $list = $this->escala->listRange($from, $to);
        } catch (CalendarException $e) {
            error_log('[win-calend] ' . $e->getMessage());
            return $this->failOptions('V_FAIL', [...$pre, self::MSG_GOOGLE]);
        }
        if (!$list) {
            return $this->toMenu([...$pre, 'Nenhuma escala encontrada no período.']);
        }
        $lines = ['Calendário de ' . Dates::formatBr($from) . ' a ' . Dates::formatBr($to) . ':'];
        $lastDate = null;
        foreach ($list as $e) {
            if ($e['date'] !== $lastDate) {
                $lines[] = '';
                $lines[] = '**' . Dates::formatBr($e['date']) . ' — ' . Dates::weekday($e['date']) . '**';
                $lastDate = $e['date'];
            }
            foreach (self::eventLines($e) as $l) {
                $lines[] = $l;
            }
        }
        $this->s['chat']['d'] = [];
        return $this->go('V_AFTER', [...$pre, implode("\n", $lines)]);
    }

    /** Evento e, abaixo, uma linha por pessoa/time com a observação dela. @return list<string> */
    private static function eventLines(array $e, string $indent = '   '): array
    {
        if ($e['broken']) {
            return [$e['summary'] . ' (alterada fora do Win.Calend; somente leitura)'];
        }
        $name = $e['data']['eventName'];
        if ($e['data']['observations']) {
            $name .= ' (obs.: ' . implode('; ', $e['data']['observations']) . ')';
        }
        $out = [$name];
        foreach (Escala::assigneeLines($e['data']) as $l) {
            $out[] = $indent . '• ' . $l;
        }
        return $out;
    }
}
