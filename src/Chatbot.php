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
    private const MSG_NO_PERM = 'Seu perfil não permite fazer isso. Fale com um administrador.';

    private const STEPS = [
        'MENU', 'NE_DATE', 'NE_EVENT', 'NE_NEW_NAME', 'NE_NEW_TYPE', 'NE_CHECK_FAIL', 'NE_CONFLICT', 'NE_OUT', 'NE_ROLE', 'NE_ROLE_NEW', 'NE_NAME',
        'NE_REASON', 'NE_OBS_ASK', 'NE_OBS_TEXT', 'NE_CONFIRM', 'NE_SAVE_FAIL', 'VIEW_ASK', 'V_MODE', 'V_START', 'V_END',
        'V_MONTH', 'V_FAIL', 'V_AFTER', 'W_PICK', 'W_FAIL', 'W_AFTER', 'D_LIST', 'D_DATE', 'D_LOAD_FAIL', 'D_PICK', 'D_SCOPE', 'D_WHO', 'D_REASON', 'D_CONFIRM', 'D_SAVE_FAIL',
        'E_WHAT', 'E_WHO', 'E_NAME', 'E_ROLE', 'E_EVENT', 'E_DATE', 'E_REASON', 'E_CONFIRM', 'E_SAVE_FAIL',
        'A_MENU', 'A_PW_CUR', 'A_PW_NEW', 'A_PW_REP', 'A_PHONE',
        'U_NAME', 'U_USER', 'U_ROLE', 'U_PERM', 'U_PHONE', 'U_PW', 'U_CONFIRM', 'P_MENU', 'P_PICK', 'P_RESET_PW',
    ];

    /** Etapas em que a resposta é uma senha: o texto vai inteiro para a etapa (não vira comando nem número de opção). */
    private const PASSWORD_STEPS = ['A_PW_CUR', 'A_PW_NEW', 'A_PW_REP', 'U_PW', 'P_RESET_PW'];
    private const MAX_PASSWORD_TRIES = 5;

    /** Sessão em uso durante a chamada atual (referência). */
    private array $s = [];

    /** @param Closure():\DateTimeImmutable $now */
    public function __construct(
        private Catalog $catalog,
        private Roles $roles,
        private Escala $escala,
        private Audit $audit,
        private Users $users,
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

        if (in_array($this->s['chat']['step'], self::PASSWORD_STEPS, true)) {
            if ($optionId === 'cancel') {
                return $this->toMenu([self::MSG_CANCELLED]);
            }
            $method = 'handle' . $this->method($this->s['chat']['step']);
            return $this->{$method}(['optionId' => null, 'text' => $optionId === null ? $text : '']);
        }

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

    /** Permissão lida do cadastro atual (vale na hora, mesmo que o perfil mude durante a sessão). */
    private function can(string $perm): bool
    {
        $u = $this->users->get($this->user()['id']) ?? $this->user();
        if ($perm === 'excluir' && $this->deleteAdminOnly && ($u['role'] ?? null) !== 'admin') {
            return false;
        }
        return in_array($perm, Users::permissionsOf($u), true);
    }

    private function isAdmin(): bool
    {
        $u = $this->users->get($this->user()['id']) ?? $this->user();
        return ($u['role'] ?? null) === 'admin';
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
        $options = [];
        if ($this->can('criar') || $this->can('alterar')) {
            $options[] = self::opt('menu:nova', 'Nova escala');
        }
        if ($this->can('alterar')) {
            $options[] = self::opt('menu:editar', 'Editar escala');
        }
        $options[] = self::opt('menu:ver', 'Ver calendário');
        $options[] = self::opt('menu:semana', 'Escala da semana (WhatsApp)');
        if ($this->can('excluir')) {
            $options[] = self::opt('menu:excluir', 'Cancelar escala');
        }
        if ($this->isAdmin()) {
            $options[] = self::opt('menu:usuario', 'Pessoas (cadastro e perfis)');
        }
        $options[] = self::opt('menu:conta', 'Minha conta (senha e telefone)');
        $options[] = self::opt('menu:sair', 'Sair');
        return self::reply([$first], self::numbered($options));
    }

    private function handleMenu(array $a): array
    {
        $this->s['chat']['d'] = [];
        return match ($a['optionId']) {
            'menu:nova' => $this->can('criar') || $this->can('alterar') ? $this->go('NE_DATE') : $this->toMenu([self::MSG_NO_PERM]),
            'menu:ver' => $this->go('V_MODE'),
            'menu:semana' => $this->go('W_PICK'),
            'menu:excluir' => $this->can('excluir') ? $this->loadUpcoming() : $this->toMenu([self::MSG_NO_PERM]),
            'menu:editar' => $this->can('alterar') ? $this->loadUpcoming('edit') : $this->toMenu([self::MSG_NO_PERM]),
            'menu:usuario' => $this->isAdmin() ? $this->go('P_MENU') : $this->toMenu(['Só administradores podem cadastrar pessoas.']),
            'menu:conta' => $this->go('A_MENU'),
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
        ], self::numbered(array_values(array_filter([
            $this->can('criar') ? self::opt('conf:add', 'Adicionar descrição') : null,
            $this->can('alterar') ? self::opt('conf:replace', 'Trocar descrição') : null,
            self::opt('cancel', 'Cancelar', ['role' => 'cancel']),
        ]))));
    }

    private function handleNeConflict(array $a): array
    {
        $d = &$this->d();
        if (($a['optionId'] === 'conf:add' && !$this->can('criar')) || ($a['optionId'] === 'conf:replace' && !$this->can('alterar'))) {
            return $this->toMenu([self::MSG_NO_PERM]);
        }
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
        return self::reply(['Qual descrição vai ser substituída? Escolha a que sai; as outras continuam na escala.'], self::numbered($options));
    }

    private function handleNeOut(array $a): array
    {
        $d = &$this->d();
        if ($a['optionId'] === 'out:all') {
            $d['out'] = $d['existing'];
        } else {
            $i = self::pickIndex($a['optionId'], 'out:');
            if ($i === null || !isset($d['existing'][$i])) {
                return $this->invalid('Escolha a descrição que vai ser substituída.');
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
        $parts = preg_split('/\s*[,;\n]\s*/u', Text::clean($text)) ?: [];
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
            $q = 'Qual descrição entra no lugar de **' . Text::joinNames($d['out']) . '**? (pessoa, grupo, música ou outra)';
        } else {
            $q = 'Qual é a descrição' . (!empty($d['role']) ? " para **{$d['role']}**" : '') . '? Pode ser pessoa, grupo, música ou outra descrição. Para mais de uma, separe por vírgula.';
        }
        return self::reply([$q], [], self::textInput('Ex.: Maria, Grupo Jovem'));
    }

    private function handleNeName(array $a): array
    {
        $d = &$this->d();
        $names = self::splitNames($a['text']);
        if (!$names) {
            return $this->invalid(self::lengthMsg('A descrição', self::LIMIT_NAME));
        }
        foreach ($names as $name) {
            if (Text::length($name) > self::LIMIT_NAME) {
                return $this->invalid(self::lengthMsg('Cada descrição', self::LIMIT_NAME));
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
                $lines[] = 'Descrição: ' . $lineFor($d['names'][0]);
            } else {
                $lines[] = 'Descrições:';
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
    private function loadUpcoming(string $purpose = 'delete'): array
    {
        $this->s['chat']['d'] = ['load' => 'upcoming', 'purpose' => $purpose];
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
        return self::reply([$this->isEdit() ? 'Toque na escala que você quer editar:' : 'Toque na escala que você quer cancelar:'], self::numbered($options), self::textInput('Ou digite a data', 'date'));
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

    private function isEdit(): bool
    {
        return ($this->d()['purpose'] ?? 'delete') === 'edit';
    }

    private function askDDate(): array
    {
        return self::reply(['Qual é a data da escala que você quer ' . ($this->isEdit() ? 'editar' : 'excluir') . '? (DD/MM/AAAA)'], [], self::textInput('DD/MM/AAAA', 'date'));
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
        return self::reply(['Escalas de ' . Dates::label($d['date']) . '. Qual você quer ' . ($this->isEdit() ? 'editar' : 'excluir') . '?'], self::numbered($options));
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
        if ($this->isEdit()) {
            return $this->go('E_WHAT');
        }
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
            self::opt('scope:one', 'Remover só uma descrição'),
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
        return self::reply(['Qual descrição sai da escala?'], self::numbered($options));
    }

    private function handleDWho(array $a): array
    {
        $d = &$this->d();
        $i = self::pickIndex($a['optionId'], 'who:');
        if ($i === null || !isset($d['target']['assignees'][$i])) {
            return $this->invalid('Escolha a descrição que sai da escala.');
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
        if (!$this->can('excluir')) {
            return $this->toMenu([self::MSG_NO_PERM]);
        }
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
        if (!$this->can('criar')) {
            return $this->toMenu([...$pre, 'Não há escala de **' . $d['event']['name'] . '** em **' . Dates::formatBr($d['date']) . '** para alterar, e seu perfil não permite cadastrar escalas.']);
        }
        $d['existing'] = [];
        $d['existingRoles'] = [];
        $d['mode'] = 'create';
        return $this->goRole($pre);
    }

    private function executeNew(): array
    {
        $d = $this->d();
        if (!$this->can($d['mode'] === 'replace' ? 'alterar' : 'criar')) {
            return $this->toMenu([self::MSG_NO_PERM]);
        }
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
                $notes = ['Há escala nesta data alterada fora do Win.Calend; ela não pode ser ' . ($this->isEdit() ? 'editada' : 'excluída') . ' por aqui.'];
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

    // =====================================================================
    // Minha conta: trocar senha e telefone
    // =====================================================================

    private function me(): array
    {
        return $this->users->get($this->user()['id']) ?? [];
    }

    private static function passwordInput(string $placeholder): array
    {
        return self::textInput($placeholder, 'password');
    }

    private static function phoneInput(): array
    {
        return self::textInput('(11) 98765-4321', 'phone');
    }

    private function askAMenu(): array
    {
        $me = $this->me();
        $phone = Users::formatPhone($me['phone'] ?? null);
        $lines = [
            '**Minha conta**',
            'Nome: ' . ($me['displayName'] ?? ''),
            'Usuário: ' . ($me['username'] ?? ''),
            'Perfil: ' . Users::describe($me),
            'Telefone: ' . ($phone !== '' ? $phone : 'não cadastrado'),
        ];
        $options = [
            self::opt('a:senha', 'Trocar minha senha'),
            self::opt('a:fone', $phone !== '' ? 'Alterar meu telefone' : 'Cadastrar meu telefone'),
            self::opt('cancel', 'Voltar', ['role' => 'cancel']),
        ];
        return self::reply([implode("\n", $lines), 'O que você quer fazer?'], self::numbered($options));
    }

    private function handleAMenu(array $a): array
    {
        return match ($a['optionId']) {
            'a:senha' => $this->go('A_PW_CUR'),
            'a:fone' => $this->go('A_PHONE'),
            default => $this->invalid('Escolha uma das opções abaixo.'),
        };
    }

    private function askAPwCur(): array
    {
        return self::reply(['Digite sua senha atual:'], [self::opt('cancel', 'Cancelar', ['role' => 'cancel'])], self::passwordInput('Senha atual'));
    }

    private function handleAPwCur(array $a): array
    {
        $me = $this->me();
        if (!password_verify(substr($a['text'], 0, Users::MAX_PASSWORD), $me['passwordHash'] ?? '')) {
            $d = &$this->d();
            $d['tries'] = ($d['tries'] ?? 0) + 1;
            $this->audit->log(['userId' => $me['id'] ?? null, 'username' => $me['username'] ?? null, 'action' => 'CHANGE_PASSWORD_FAIL']);
            if ($d['tries'] >= self::MAX_PASSWORD_TRIES) {
                return $this->toMenu(['Senha atual incorreta muitas vezes. Nada foi alterado.']);
            }
            return $this->invalid('Senha atual incorreta.');
        }
        return $this->go('A_PW_NEW');
    }

    private function askAPwNew(): array
    {
        return self::reply(['Digite a nova senha (mínimo ' . Users::MIN_PASSWORD . ' caracteres):'], [self::opt('cancel', 'Cancelar', ['role' => 'cancel'])], self::passwordInput('Nova senha'));
    }

    private function handleAPwNew(array $a): array
    {
        if ($err = Users::passwordError($a['text'])) {
            return $this->invalid($err);
        }
        if (password_verify($a['text'], $this->me()['passwordHash'] ?? '')) {
            return $this->invalid('A nova senha precisa ser diferente da atual.');
        }
        // Só o hash fica guardado na sessão, nunca a senha.
        $this->s['chat']['d']['newHash'] = password_hash($a['text'], PASSWORD_BCRYPT);
        return $this->go('A_PW_REP');
    }

    private function askAPwRep(): array
    {
        return self::reply(['Repita a nova senha:'], [self::opt('cancel', 'Cancelar', ['role' => 'cancel'])], self::passwordInput('Repita a nova senha'));
    }

    private function handleAPwRep(array $a): array
    {
        $hash = $this->d()['newHash'] ?? '';
        if (!password_verify($a['text'], $hash)) {
            unset($this->s['chat']['d']['newHash']);
            return $this->go('A_PW_NEW', ['As senhas não conferem. Vamos de novo.']);
        }
        $me = $this->me();
        $this->users->update($me['id'], ['passwordHash' => $hash]);
        $this->audit->log(['userId' => $me['id'], 'username' => $me['username'], 'action' => 'CHANGE_PASSWORD']);
        return $this->toMenu(['Senha alterada. Use a nova senha no próximo login.']);
    }

    private function askAPhone(): array
    {
        $current = Users::formatPhone($this->me()['phone'] ?? null);
        $options = [];
        if ($current !== '') {
            $options[] = self::opt('a:remover', 'Remover telefone');
        }
        $options[] = self::opt('cancel', 'Cancelar', ['role' => 'cancel']);
        $msg = $current !== '' ? "Seu telefone é **$current**. Digite o novo, com DDD:" : 'Digite seu telefone com DDD:';
        return self::reply([$msg], self::numbered($options), self::phoneInput());
    }

    private function handleAPhone(array $a): array
    {
        $me = $this->me();
        if ($a['optionId'] === 'a:remover') {
            $this->users->update($me['id'], ['phone' => null]);
            $this->audit->log(['userId' => $me['id'], 'username' => $me['username'], 'action' => 'SET_PHONE', 'before' => $me['phone'] ?? null, 'after' => null]);
            return $this->go('A_MENU', ['Telefone removido.']);
        }
        $phone = Users::normalizePhone($a['text']);
        if ($phone === null) {
            return $this->invalid('Não entendi esse telefone. Digite com DDD, por exemplo (11) 98765-4321.');
        }
        $this->users->update($me['id'], ['phone' => $phone]);
        $this->audit->log(['userId' => $me['id'], 'username' => $me['username'], 'action' => 'SET_PHONE', 'before' => $me['phone'] ?? null, 'after' => $phone]);
        return $this->go('A_MENU', ['Telefone salvo: **' . Users::formatPhone($phone) . '**.']);
    }

    // =====================================================================
    // Cadastrar pessoa (somente administradores)
    // =====================================================================

    private function adminOnly(): ?array
    {
        $me = $this->me();
        return ($me['role'] ?? null) === 'admin' ? null : $this->toMenu(['Só administradores podem cadastrar pessoas.']);
    }

    private function askUName(): array
    {
        return self::reply(['Qual é o nome da pessoa?'], [self::opt('cancel', 'Cancelar', ['role' => 'cancel'])], self::textInput('Ex.: Maria Silva'));
    }

    private function handleUName(array $a): array
    {
        if ($deny = $this->adminOnly()) {
            return $deny;
        }
        $name = self::validText($a['text'], self::LIMIT_NAME);
        if ($name === null) {
            return $this->invalid(self::lengthMsg('O nome', self::LIMIT_NAME));
        }
        $this->s['chat']['d']['name'] = $name;
        $this->s['chat']['d']['suggest'] = $this->users->suggestUsername($name);
        return $this->go('U_USER');
    }

    private function askUUser(): array
    {
        $sug = $this->d()['suggest'] ?? '';
        return self::reply(
            ['Qual será o usuário para entrar no Win.Calend? Use letras minúsculas, números, ponto ou hífen.'],
            self::numbered([self::opt('u:sug', "Usar \"$sug\""), self::opt('cancel', 'Cancelar', ['role' => 'cancel'])]),
            self::textInput('Ou digite o usuário'),
        );
    }

    private function handleUUser(array $a): array
    {
        $raw = $a['optionId'] === 'u:sug' ? ($this->d()['suggest'] ?? '') : $a['text'];
        $username = Users::validUsername($raw);
        if ($username === null) {
            return $this->invalid('O usuário precisa ter de 2 a 40 caracteres: letras minúsculas, números, ponto, hífen ou sublinhado, sem espaços.');
        }
        if ($this->users->findByUsername($username)) {
            return $this->invalid("Já existe o usuário \"$username\". Escolha outro.");
        }
        $this->s['chat']['d']['username'] = $username;
        return $this->go('U_ROLE');
    }

    private function askURole(): array
    {
        $d = $this->d();
        $who = ($d['flow'] ?? 'new') === 'edit' ? "Qual será o novo perfil de **{$d['name']}**?" : 'Qual é o perfil?';
        return self::reply([$who], self::numbered([
            self::opt('u:admin', 'Administrador (tudo, inclusive cadastrar pessoas)'),
            self::opt('u:full', 'Líder (ver, cadastrar, alterar e excluir)'),
            self::opt('u:view', 'Só ver a escala'),
            self::opt('u:custom', 'Escolher as permissões'),
            self::opt('cancel', 'Cancelar', ['role' => 'cancel']),
        ]));
    }

    private function handleURole(array $a): array
    {
        $d = &$this->d();
        switch ($a['optionId']) {
            case 'u:admin':
                $d['role'] = 'admin';
                $d['perms'] = array_keys(Users::PERMS);
                return $this->afterProfile();
            case 'u:full':
                $d['role'] = 'lider';
                $d['perms'] = array_keys(Users::PERMS);
                return $this->afterProfile();
            case 'u:view':
                $d['role'] = 'lider';
                $d['perms'] = [];
                return $this->afterProfile();
            case 'u:custom':
                $d['role'] = 'lider';
                $d['perms'] = [];
                $d['permIdx'] = 0;
                return $this->go('U_PERM');
        }
        return $this->invalid('Escolha um dos perfis.');
    }

    private function askUPerm(): array
    {
        $key = array_keys(Users::PERMS)[$this->d()['permIdx'] ?? 0];
        return self::reply(['Pode ' . Users::PERM_QUESTIONS[$key] . '?'], self::numbered([
            self::opt('perm:yes', 'Sim'),
            self::opt('perm:no', 'Não'),
            self::opt('cancel', 'Cancelar', ['role' => 'cancel']),
        ]));
    }

    private function handleUPerm(array $a): array
    {
        if ($a['optionId'] !== 'perm:yes' && $a['optionId'] !== 'perm:no') {
            return $this->invalid('Responda Sim ou Não.');
        }
        $d = &$this->d();
        $keys = array_keys(Users::PERMS);
        if ($a['optionId'] === 'perm:yes') {
            $d['perms'][] = $keys[$d['permIdx']];
        }
        $d['permIdx']++;
        return $d['permIdx'] < count($keys) ? $this->go('U_PERM') : $this->afterProfile();
    }

    private function profileLabel(): string
    {
        $d = $this->d();
        return $d['role'] === 'admin' ? Users::describe(['role' => 'admin']) : Users::describePerms($d['perms']);
    }

    /** Depois do perfil: no cadastro segue para o telefone; na alteração, grava. */
    private function afterProfile(): array
    {
        $d = $this->d();
        if (($d['flow'] ?? 'new') !== 'edit') {
            return $this->go('U_PHONE');
        }
        if ($deny = $this->adminOnly()) {
            return $deny;
        }
        $before = $this->users->get($d['target']);
        if (!$before) {
            return $this->go('P_MENU', ['Essa pessoa não foi encontrada.']);
        }
        $perms = $d['role'] === 'admin' ? array_keys(Users::PERMS) : array_values($d['perms']);
        $this->users->update($d['target'], ['role' => $d['role'], 'permissions' => $perms]);
        $me = $this->user();
        $this->audit->log([
            'userId' => $me['id'], 'username' => $me['username'], 'action' => 'UPDATE_PROFILE',
            'before' => ['username' => $before['username'], 'role' => $before['role'], 'permissions' => Users::permissionsOf($before)],
            'after' => ['username' => $before['username'], 'role' => $d['role'], 'permissions' => $perms],
        ]);
        $label = $this->profileLabel();
        $this->s['chat']['d'] = [];
        return $this->go('P_MENU', ["Perfil de **{$before['displayName']}** alterado para: **$label**."]);
    }

    // ---------- Pessoas (menu do administrador) ----------

    private function askPMenu(): array
    {
        return self::reply(['**Pessoas.** O que você quer fazer?'], self::numbered([
            self::opt('p:novo', 'Cadastrar pessoa'),
            self::opt('p:perfil', 'Alterar o perfil de uma pessoa'),
            self::opt('p:senha', 'Criar nova senha para uma pessoa'),
            self::opt('cancel', 'Voltar', ['role' => 'cancel']),
        ]));
    }

    private function handlePMenu(array $a): array
    {
        if ($deny = $this->adminOnly()) {
            return $deny;
        }
        $this->s['chat']['d'] = [];
        return match ($a['optionId']) {
            'p:novo' => $this->go('U_NAME'),
            'p:perfil', 'p:senha' => $this->others()
                ? $this->goPick($a['optionId'] === 'p:senha' ? 'senha' : 'perfil')
                : $this->go('P_MENU', ['Ainda não há outras pessoas cadastradas.']),
            default => $this->invalid('Escolha uma das opções abaixo.'),
        };
    }

    /** @return list<array> Pessoas ativas, menos quem está usando (ninguém altera o próprio perfil). */
    private function others(): array
    {
        $list = array_values(array_filter($this->users->all(), fn ($u) => ($u['active'] ?? true) !== false && $u['id'] !== $this->user()['id']));
        usort($list, static fn ($a, $b) => strcmp(Text::normalize($a['displayName']), Text::normalize($b['displayName'])));
        return $list;
    }

    private function goPick(string $action): array
    {
        $this->s['chat']['d'] = ['action' => $action];
        return $this->go('P_PICK');
    }

    private function askPPick(): array
    {
        $options = [];
        foreach ($this->others() as $u) {
            $options[] = self::opt('pp:' . $u['id'], "{$u['displayName']} ({$u['username']}) — " . Users::describe($u));
        }
        $options[] = self::opt('cancel', 'Voltar', ['role' => 'cancel']);
        $q = ($this->d()['action'] ?? 'perfil') === 'senha' ? 'Para quem você quer criar uma nova senha?' : 'De quem você quer alterar o perfil?';
        return self::reply([$q], self::numbered($options));
    }

    private function handlePPick(array $a): array
    {
        $id = $a['optionId'] !== null && str_starts_with($a['optionId'], 'pp:') ? substr($a['optionId'], 3) : null;
        $u = $id ? $this->users->get($id) : null;
        if (!$u || $u['id'] === $this->user()['id']) {
            return $this->invalid('Escolha uma das pessoas da lista.');
        }
        $action = $this->d()['action'] ?? 'perfil';
        $this->s['chat']['d'] = ['flow' => 'edit', 'target' => $u['id'], 'name' => $u['displayName']];
        return $this->go($action === 'senha' ? 'P_RESET_PW' : 'U_ROLE');
    }

    private function askPResetPw(): array
    {
        return self::reply(
            ['Digite a nova senha de **' . $this->d()['name'] . '** (mínimo ' . Users::MIN_PASSWORD . ' caracteres). Depois passe para a pessoa; ela pode trocar em "Minha conta".'],
            [self::opt('cancel', 'Cancelar', ['role' => 'cancel'])],
            self::passwordInput('Nova senha'),
        );
    }

    private function handlePResetPw(array $a): array
    {
        if ($deny = $this->adminOnly()) {
            return $deny;
        }
        if ($err = Users::passwordError($a['text'])) {
            return $this->invalid($err);
        }
        $d = $this->d();
        $target = $this->users->get($d['target']);
        if (!$target) {
            return $this->go('P_MENU', ['Essa pessoa não foi encontrada.']);
        }
        $this->users->update($target['id'], ['passwordHash' => password_hash($a['text'], PASSWORD_BCRYPT)]);
        $me = $this->user();
        $this->audit->log(['userId' => $me['id'], 'username' => $me['username'], 'action' => 'RESET_PASSWORD', 'after' => ['username' => $target['username']]]);
        $this->s['chat']['d'] = [];
        return $this->go('P_MENU', ["Nova senha de **{$target['displayName']}** gravada."]);
    }

    private function askUPhone(): array
    {
        return self::reply(
            ['Qual é o telefone da pessoa, com DDD? (opcional)'],
            self::numbered([self::opt('u:semfone', 'Pular'), self::opt('cancel', 'Cancelar', ['role' => 'cancel'])]),
            self::phoneInput(),
        );
    }

    private function handleUPhone(array $a): array
    {
        if ($a['optionId'] === 'u:semfone') {
            $this->s['chat']['d']['phone'] = null;
            return $this->go('U_PW');
        }
        $phone = Users::normalizePhone($a['text']);
        if ($phone === null) {
            return $this->invalid('Não entendi esse telefone. Digite com DDD, por exemplo (11) 98765-4321, ou toque em "Pular".');
        }
        $this->s['chat']['d']['phone'] = $phone;
        return $this->go('U_PW');
    }

    private function askUPw(): array
    {
        return self::reply(
            ['Digite uma senha inicial para a pessoa (mínimo ' . Users::MIN_PASSWORD . ' caracteres). Depois ela pode trocar em "Minha conta".'],
            [self::opt('cancel', 'Cancelar', ['role' => 'cancel'])],
            self::passwordInput('Senha inicial'),
        );
    }

    private function handleUPw(array $a): array
    {
        if ($err = Users::passwordError($a['text'])) {
            return $this->invalid($err);
        }
        $this->s['chat']['d']['hash'] = password_hash($a['text'], PASSWORD_BCRYPT);
        $this->newToken();
        return $this->go('U_CONFIRM');
    }

    private function askUConfirm(): array
    {
        $d = $this->d();
        $phone = Users::formatPhone($d['phone'] ?? null);
        $lines = [
            'Confira antes de cadastrar:',
            'Nome: ' . $d['name'],
            'Usuário: ' . $d['username'],
            'Perfil: ' . $this->profileLabel(),
            'Telefone: ' . ($phone !== '' ? $phone : 'não informado'),
        ];
        return self::reply([implode("\n", $lines)], self::numbered([
            self::opt('confirm:' . $this->s['chat']['token'], 'Cadastrar', ['role' => 'primary']),
            self::opt('cancel', 'Cancelar', ['role' => 'cancel']),
        ]));
    }

    private function handleUConfirm(array $a): array
    {
        if ($a['optionId'] !== 'confirm:' . $this->s['chat']['token']) {
            return $this->invalid('Toque em "Cadastrar" ou "Cancelar".');
        }
        if ($deny = $this->adminOnly()) {
            return $deny;
        }
        $d = $this->d();
        $r = $this->users->create($d['username'], $d['name'], $d['role'], $d['perms'] ?? [], $d['hash'], $d['phone'] ?? null);
        if (!$r['ok']) {
            return $this->go('U_USER', [$r['error'] . ' Escolha outro usuário.']);
        }
        $this->markUsed();
        $me = $this->user();
        $this->audit->log([
            'userId' => $me['id'], 'username' => $me['username'], 'action' => 'CREATE_USER',
            'after' => ['id' => $r['user']['id'], 'username' => $d['username'], 'displayName' => $d['name'], 'role' => $d['role'], 'permissions' => $r['user']['permissions'], 'phone' => $d['phone'] ?? null],
        ]);
        return $this->toMenu(["Pronto: **{$d['name']}** cadastrado(a) com o perfil **" . $this->profileLabel() . "**, usuário **{$d['username']}**. Passe a senha inicial para a pessoa; ela pode trocar em \"Minha conta\"."]);
    }

    // =====================================================================
    // Editar escala: nome, função, evento ou data (permissão "alterar")
    // =====================================================================

    private function targetLines(): string
    {
        $t = $this->d()['target'];
        $lines = ["**{$t['eventName']}** em **" . Dates::formatBr($t['date']) . '** (' . Dates::weekday($t['date']) . '):'];
        foreach ($t['assignees'] as $n) {
            $lines[] = '   • ' . Escala::formatLine($n, Escala::roleFor(['roles' => $t['roles']], $n), null);
        }
        return implode("\n", $lines);
    }

    private function askEWhat(): array
    {
        $many = count($this->d()['target']['assignees']) > 1;
        return self::reply([$this->targetLines(), 'O que você quer editar?'], self::numbered([
            self::opt('e:nome', 'Descrição'),
            self::opt('e:funcao', 'Função'),
            self::opt('e:evento', 'Evento'),
            self::opt('e:data', 'Data'),
            self::opt('cancel', 'Cancelar', ['role' => 'cancel']),
        ]));
    }

    private function handleEWhat(array $a): array
    {
        $d = &$this->d();
        $field = match ($a['optionId']) {
            'e:nome' => 'name',
            'e:funcao' => 'role',
            'e:evento' => 'event',
            'e:data' => 'date',
            default => null,
        };
        if ($field === null) {
            return $this->invalid('Escolha o que você quer editar.');
        }
        $d['field'] = $field;
        if ($field === 'event') {
            return $this->editEvents() ? $this->go('E_EVENT') : $this->invalid('Não há outro evento cadastrado. Cadastre o evento em "Nova escala" e volte aqui.');
        }
        if ($field === 'date') {
            return $this->go('E_DATE');
        }
        if (count($d['target']['assignees']) > 1) {
            return $this->go('E_WHO');
        }
        $d['who'] = $d['target']['assignees'][0];
        return $this->go($field === 'name' ? 'E_NAME' : 'E_ROLE');
    }

    private function askEWho(): array
    {
        $t = $this->d()['target'];
        $options = [];
        foreach ($t['assignees'] as $i => $n) {
            $role = Escala::roleFor(['roles' => $t['roles']], $n);
            $options[] = self::opt("who:$i", $role ? "$n ($role)" : $n);
        }
        $options[] = self::opt('cancel', 'Cancelar', ['role' => 'cancel']);
        $q = $this->d()['field'] === 'name' ? 'Qual descrição você quer corrigir?' : 'De qual descrição você quer trocar a função?';
        return self::reply([$q], self::numbered($options));
    }

    private function handleEWho(array $a): array
    {
        $d = &$this->d();
        $i = self::pickIndex($a['optionId'], 'who:');
        if ($i === null || !isset($d['target']['assignees'][$i])) {
            return $this->invalid('Escolha uma descrição da lista.');
        }
        $d['who'] = $d['target']['assignees'][$i];
        return $this->go($d['field'] === 'name' ? 'E_NAME' : 'E_ROLE');
    }

    private function askEName(): array
    {
        return self::reply(['Qual é a descrição correta no lugar de **' . $this->d()['who'] . '**? A função e a observação continuam as mesmas.'],
            [self::opt('cancel', 'Cancelar', ['role' => 'cancel'])], self::textInput('Descrição correta'));
    }

    private function handleEName(array $a): array
    {
        $d = &$this->d();
        $name = self::validText($a['text'], self::LIMIT_NAME);
        if ($name === null) {
            return $this->invalid(self::lengthMsg('A descrição', self::LIMIT_NAME));
        }
        if ($name === $d['who']) {
            return $this->invalid('Essa já é a descrição que está na escala. Digite a correta.');
        }
        if (Text::normalize($name) !== Text::normalize($d['who']) && Text::includesName($d['target']['assignees'], $name)) {
            return $this->invalid("**$name** já está nesta escala.");
        }
        $d['newName'] = $name;
        return $this->go('E_REASON');
    }

    private function currentRole(): ?string
    {
        $d = $this->d();
        return Escala::roleFor(['roles' => $d['target']['roles']], $d['who']);
    }

    private function askERole(): array
    {
        $current = $this->currentRole();
        $options = [];
        foreach ($this->roles->all() as $r) {
            if ($r['name'] !== $current) {
                $options[] = self::opt('role:' . $r['id'], $r['name']);
            }
        }
        $options[] = self::opt('cancel', 'Cancelar', ['role' => 'cancel']);
        $now = $current ? " (hoje: **$current**)" : '';
        return self::reply(['Qual é a nova função de **' . $this->d()['who'] . "**$now? Escolha da lista ou digite uma nova."],
            self::numbered($options), self::textInput('Ou digite a função'));
    }

    private function handleERole(array $a): array
    {
        $pre = [];
        $role = null;
        if ($a['optionId'] !== null && str_starts_with($a['optionId'], 'role:')) {
            $role = $this->roles->get(substr($a['optionId'], 5))['name'] ?? null;
        } elseif ($a['text'] !== '') {
            $name = self::validText($a['text'], self::LIMIT_NAME);
            if ($name === null) {
                return $this->invalid(self::lengthMsg('O nome da função', self::LIMIT_NAME));
            }
            $res = $this->roles->add($name, $this->user()['username']);
            $role = $res['role']['name'];
            if (!$res['existed']) {
                try {
                    $this->audit->log(['userId' => $this->user()['id'], 'username' => $this->user()['username'], 'action' => 'CREATE_ROLE',
                        'extra' => ['roleId' => $res['role']['id'], 'roleName' => $role]]);
                } catch (\Throwable) {
                    return $this->toMenu([self::MSG_AUDIT]);
                }
                $pre[] = "Função **$role** cadastrada.";
            }
        }
        if ($role === null) {
            return $this->invalid('Escolha uma função da lista ou digite uma nova.');
        }
        if ($role === $this->currentRole()) {
            return $this->invalid("**$role** já é a função de {$this->d()['who']}.");
        }
        $this->s['chat']['d']['newRole'] = $role;
        return $this->go('E_REASON', $pre);
    }

    /** @return list<array> eventos do catálogo, menos o da escala */
    private function editEvents(): array
    {
        $current = $this->d()['target']['catalogEventId'];
        $out = [];
        foreach ($this->catalog->grouped() as $g) {
            foreach ($g['events'] as $e) {
                if ($e['id'] !== $current) {
                    $out[] = $e + ['groupType' => $g['type']];
                }
            }
        }
        return $out;
    }

    private function askEEvent(): array
    {
        $options = [];
        foreach ($this->editEvents() as $e) {
            $options[] = self::opt('evt:' . $e['id'], $e['name'], ['group' => $e['groupType']]);
        }
        $options[] = self::opt('cancel', 'Cancelar', ['role' => 'cancel']);
        return self::reply(['Para qual evento? Hoje é **' . $this->d()['target']['eventName'] . '**.'], self::numbered($options));
    }

    private function handleEEvent(array $a): array
    {
        $event = $a['optionId'] !== null && str_starts_with($a['optionId'], 'evt:') ? $this->catalog->get(substr($a['optionId'], 4)) : null;
        if (!$event || $event['id'] === $this->d()['target']['catalogEventId']) {
            return $this->invalid('Escolha um evento da lista.');
        }
        $this->s['chat']['d']['newEvent'] = $event;
        return $this->go('E_REASON');
    }

    private function askEDate(): array
    {
        return self::reply(['Para qual data? Hoje está em **' . Dates::label($this->d()['target']['date']) . '**.'],
            [self::opt('cancel', 'Cancelar', ['role' => 'cancel'])], self::textInput('DD/MM/AAAA', 'date'));
    }

    private function handleEDate(array $a): array
    {
        $p = $this->readDate($a['text']);
        if (!$p['ok']) {
            return $this->invalid(self::dateErr());
        }
        if ($p['date'] === $this->d()['target']['date']) {
            return $this->invalid('A escala já está nessa data. Escolha outra.');
        }
        $this->s['chat']['d']['newDate'] = $p['date'];
        return $this->go('E_REASON', self::assumedNote($p));
    }

    private function askEReason(): array
    {
        return self::reply(['Qual é o motivo da alteração?'], [self::opt('cancel', 'Cancelar', ['role' => 'cancel'])], self::textInput('Motivo'));
    }

    private function handleEReason(array $a): array
    {
        $reason = self::validText($a['text'], self::LIMIT_TEXT);
        if ($reason === null) {
            return $this->invalid('O motivo é obrigatório (até ' . self::LIMIT_TEXT . ' caracteres).');
        }
        $this->s['chat']['d']['reason'] = $reason;
        $this->newToken();
        return $this->go('E_CONFIRM');
    }

    private function changeLine(): string
    {
        $d = $this->d();
        $t = $d['target'];
        return match ($d['field']) {
            'name' => "Descrição: {$d['who']} → {$d['newName']}",
            'role' => "Função de {$d['who']}: " . ($this->currentRole() ?? 'sem função') . " → {$d['newRole']}",
            'event' => "Evento: {$t['eventName']} → {$d['newEvent']['name']}",
            default => 'Data: ' . Dates::label($t['date']) . ' → ' . Dates::label($d['newDate']),
        };
    }

    private function askEConfirm(): array
    {
        $d = $this->d();
        $t = $d['target'];
        $lines = [
            'Confira antes de gravar:',
            "Escala: {$t['eventName']} em " . Dates::label($t['date']),
            $this->changeLine(),
            'Motivo: ' . $d['reason'],
        ];
        return self::reply([implode("\n", $lines)], self::numbered([
            self::opt('confirm:' . $this->s['chat']['token'], 'Confirmar', ['role' => 'primary']),
            self::opt('cancel', 'Cancelar', ['role' => 'cancel']),
        ]));
    }

    private function handleEConfirm(array $a): array
    {
        return $a['optionId'] === 'confirm:' . $this->s['chat']['token']
            ? $this->executeEdit()
            : $this->invalid('Escolha Confirmar ou Cancelar.');
    }

    private function askESaveFail(): array
    {
        return self::reply([self::MSG_GOOGLE], $this->retryOptions());
    }

    private function handleESaveFail(array $a): array
    {
        return $a['optionId'] === 'retry' ? $this->executeEdit() : $this->invalid('Escolha "Tentar novamente" ou "Cancelar".');
    }

    private function executeEdit(): array
    {
        if (!$this->can('alterar')) {
            return $this->toMenu([self::MSG_NO_PERM]);
        }
        $d = $this->d();
        $t = $d['target'];
        $user = $this->user();
        try {
            $result = match ($d['field']) {
                'name' => $this->escala->rename($t['date'], $t['catalogEventId'], $t['assignees'], $d['who'], $d['newName'], $d['reason'], $user),
                'role' => $this->escala->changeRole($t['date'], $t['catalogEventId'], $t['assignees'], $d['who'], $d['newRole'], $d['reason'], $user),
                'event' => $this->escala->move($t['date'], $t['catalogEventId'], $t['assignees'], $t['date'], $d['newEvent'], $d['reason'], $user),
                default => $this->escala->move($t['date'], $t['catalogEventId'], $t['assignees'], $d['newDate'], null, $d['reason'], $user),
            };
        } catch (TargetTakenException $e) {
            $x = $e->existing;
            $this->s['chat']['d'] = [];
            return $this->toMenu(['Já existe escala de **' . ($x['data']['eventName'] ?? '') . '** em **' . Dates::label($x['date']) . '** (' . Text::joinNames($x['data']['assignees'] ?? []) . '). Nada foi alterado. Para juntar, use "Nova escala" e "Adicionar descrição".']);
        } catch (\Throwable $e) {
            return $this->writeError($e, 'E_SAVE_FAIL', fn () => $this->toMenu(['Enquanto você respondia, essa escala foi alterada por outra pessoa. Nada foi gravado. Abra de novo em "Editar escala" para ver como ela está.']));
        }
        $this->markUsed();
        $data = $result['data'];
        $date = $d['field'] === 'date' ? $d['newDate'] : $t['date'];
        $lines = ["Pronto, escala atualizada: **{$data['eventName']}** em **" . Dates::formatBr($date) . '** (' . Dates::weekday($date) . ').'];
        foreach (Escala::assigneeLines($data) as $l) {
            $lines[] = '   • ' . $l;
        }
        $this->s['chat']['d'] = [];
        return $this->go('VIEW_ASK', [implode("\n", $lines)]);
    }
}
