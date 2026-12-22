<?php
declare(strict_types=1);

use WinCalend\Api;
use WinCalend\Config;
use WinCalend\FakeCalendar;

require_once dirname(__DIR__) . '/src/bootstrap.php';

// ---------- mini executor de testes (sem PHPUnit) ----------

final class AssertionFailed extends Exception
{
}

$GLOBALS['__tests'] = [];

function test(string $name, callable $fn): void
{
    $GLOBALS['__tests'][] = [$name, $fn];
}

function fail_test(string $msg): never
{
    throw new AssertionFailed($msg);
}

function eq(mixed $actual, mixed $expected, string $msg = ''): void
{
    if ($actual !== $expected) {
        fail_test(($msg ? "$msg\n" : '') . "esperado: " . var_export($expected, true) . "\nobtido:   " . var_export($actual, true));
    }
}

function ok(mixed $cond, string $msg = 'condição falsa'): void
{
    if (!$cond) {
        $at = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0];
        fail_test($msg . ' (linha ' . ($at['line'] ?? '?') . ')');
    }
}

function matches(string $pattern, string $subject, string $msg = ''): void
{
    if (!preg_match($pattern, $subject)) {
        fail_test(($msg ? "$msg\n" : '') . "padrão $pattern não encontrado em:\n$subject");
    }
}

function run_tests(): int
{
    $pass = 0;
    $failures = 0;
    foreach ($GLOBALS['__tests'] as [$name, $fn]) {
        try {
            $fn();
            $pass++;
            echo "ok - $name\n";
        } catch (Throwable $e) {
            $failures++;
            echo "FALHOU - $name\n  " . str_replace("\n", "\n  ", $e->getMessage()) . "\n  em " . $e->getFile() . ':' . $e->getLine() . "\n";
            if (!$e instanceof AssertionFailed) {
                echo '  ' . str_replace("\n", "\n  ", $e->getTraceAsString()) . "\n";
            }
        }
    }
    echo "\n# testes: " . ($pass + $failures) . "  passaram: $pass  falharam: $failures\n";
    return $failures ? 1 : 0;
}

// ---------- ambiente de teste ----------

function tmp_dir(): string
{
    $d = sys_get_temp_dir() . '/win-calend-test-' . bin2hex(random_bytes(5));
    mkdir($d, 0700, true);
    return $d;
}

final class Ctx
{
    public DateTimeImmutable $now;

    public function __construct(
        public Api $api,
        public FakeCalendar $calendar,
        public string $dataDir,
        public array $users,
    ) {
    }

    public function audit(): array
    {
        return $this->api->audit->all();
    }

    public function events(): array
    {
        return array_values($this->calendar->events);
    }
}

/** App completo com agenda falsa e relógio fixo (21/12/2026 14:30 em São Paulo). */
function setup(?array $users = null, array $env = []): Ctx
{
    $dataDir = tmp_dir();
    $users ??= [
        ['username' => 'gabriel', 'displayName' => 'Gabriel', 'role' => 'admin'],
        ['username' => 'maria', 'displayName' => 'Maria', 'role' => 'lider'],
    ];
    $list = [];
    foreach ($users as $i => $u) {
        $list[] = [
            'id' => $u['id'] ?? sprintf('usr_%02d', $i + 1),
            'username' => $u['username'],
            'displayName' => $u['displayName'] ?? $u['username'],
            'passwordHash' => password_hash($u['password'] ?? 'senha-forte-123', PASSWORD_BCRYPT, ['cost' => 4]),
            'role' => $u['role'] ?? 'lider',
            'active' => $u['active'] ?? true,
            'createdAt' => '2026-12-21T17:00:00-03:00',
        ] + (isset($u['permissions']) ? ['permissions' => $u['permissions']] : []);
    }
    file_put_contents($dataDir . '/users.json', json_encode(['users' => $list]));
    $config = Config::fromArray($env + ['DATA_DIR' => $dataDir, 'GOOGLE_CALENDAR_ID' => 'teste'], dirname(__DIR__));
    $calendar = new FakeCalendar();
    $ctx = null;
    $clock = static function () use (&$ctx): DateTimeImmutable {
        return $ctx->now;
    };
    $ctx = new Ctx(new Api($config, $calendar, Closure::fromCallable($clock)), $calendar, $dataDir, $list);
    $ctx->now = new DateTimeImmutable('2026-12-21T17:30:00Z');
    return $ctx;
}

/** Sessão de chat direta (sem HTTP), para testar a máquina de estados. */
final class Chat
{
    public array $session;
    public array $first;

    public function __construct(private Ctx $ctx, string $username = 'gabriel')
    {
        foreach ($ctx->users as $u) {
            if ($u['username'] === $username) {
                $this->session = ['user' => ['id' => $u['id'], 'username' => $u['username'], 'displayName' => $u['displayName'], 'role' => $u['role']]];
            }
        }
        $this->first = $ctx->api->chatbot->start($this->session);
    }

    public function say(string $text): array
    {
        return $this->ctx->api->chatbot->handle($this->session, ['text' => $text]);
    }

    public function pick(string $optionId): array
    {
        return $this->ctx->api->chatbot->handle($this->session, ['optionId' => $optionId]);
    }

    public function choose(array $res, string $label): array
    {
        return $this->pick(option_id($res, $label));
    }
}

function strip_num(string $label): string
{
    return (string) preg_replace('/^\d+\.\s*/', '', $label);
}

function labels(array $res): array
{
    return array_map(static fn ($o) => $o['label'], $res['options']);
}

function option_id(array $res, string $label): string
{
    foreach ($res['options'] as $o) {
        if (strip_num($o['label']) === $label) {
            return $o['id'];
        }
    }
    foreach ($res['options'] as $o) {
        if (str_contains($o['label'], $label)) {
            return $o['id'];
        }
    }
    fail_test("Opção \"$label\" não encontrada em: " . implode(' | ', labels($res)));
}

function has_option(array $res, string $label): bool
{
    foreach ($res['options'] as $o) {
        if (strip_num($o['label']) === $label) {
            return true;
        }
    }
    return false;
}

function has_option_prefix(array $res, string $prefix): bool
{
    foreach ($res['options'] as $o) {
        if (str_starts_with(strip_num($o['label']), $prefix)) {
            return true;
        }
    }
    return false;
}

function last_msg(array $res): string
{
    return $res['messages'][count($res['messages']) - 1];
}

function any_msg(array $res, string $needle): bool
{
    foreach ($res['messages'] as $m) {
        if (str_contains($m, $needle)) {
            return true;
        }
    }
    return false;
}

/** Atalho: fluxo completo de nova escala. Devolve [resposta final, resposta da confirmação]. */
function nova_escala(Chat $chat, array $o): array
{
    $o += ['type' => 'Regular', 'observation' => null, 'conflict' => null, 'out' => null, 'reason' => null, 'role' => null];
    $r = $chat->say('cancelar');
    $r = $chat->choose($r, 'Nova escala');
    $r = $chat->say($o['date']);
    if (any_msg($r, 'Ainda não há eventos')) {
        $r = $chat->say($o['event']);
        $r = $chat->choose($r, $o['type']);
    } elseif (has_option($r, $o['event'])) {
        $r = $chat->choose($r, $o['event']);
    } else {
        $r = $chat->choose($r, 'Novo evento');
        $r = $chat->say($o['event']);
        if (has_option($r, $o['type'])) {
            $r = $chat->choose($r, $o['type']);
        }
    }
    if ($o['conflict']) {
        $r = $chat->choose($r, $o['conflict'] === 'add' ? 'Adicionar pessoa/time' : 'Trocar pessoa/time');
        if ($o['out']) {
            $r = $chat->choose($r, $o['out']);
        }
    }
    // Função: escolhe da lista ou digita (cria se não existir). Na troca, "Mesma função" por padrão.
    if ($o['role'] === null && has_option_prefix($r, 'Mesma função')) {
        $r = $chat->choose($r, 'Mesma função');
    } else {
        $role = $o['role'] ?? 'Vocal';
        $r = has_option($r, $role) ? $chat->choose($r, $role) : $chat->say($role);
    }
    $r = $chat->say($o['name']);
    if ($o['reason']) {
        $r = $chat->say($o['reason']);
    }
    if ($o['observation']) {
        $r = $chat->choose($r, 'Sim');
        $r = $chat->say($o['observation']);
    } else {
        $r = $chat->choose($r, 'Não');
    }
    $confirm = $r;
    $r = $chat->choose($r, 'Confirmar');
    return [$r, $confirm];
}

function only_event(Ctx $ctx): array
{
    $evs = $ctx->events();
    eq(count($evs), 1, 'deveria haver exatamente um evento');
    return $evs[0];
}

function block(array $ev): array
{
    $d = \WinCalend\Escala::parseBlock($ev['description']);
    ok(is_array($d), 'bloco [ESCALA_DATA] ilegível');
    return $d;
}

function audits(Ctx $ctx, string $action): array
{
    return array_values(array_filter($ctx->audit(), static fn ($a) => $a['action'] === $action));
}

/** Responde a pergunta de função: escolhe da lista ou digita (cria se não existir). */
function role(Chat $chat, array $r, string $role = 'Vocal'): array
{
    return has_option($r, $role) ? $chat->choose($r, $role) : $chat->say($role);
}
