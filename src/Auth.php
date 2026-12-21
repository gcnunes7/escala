<?php
declare(strict_types=1);

namespace WinCalend;

use Closure;

/** Login com usuários em data/users.json, senhas com bcrypt e limite de tentativas. */
final class Auth
{
    public const USERS_FILE = 'users.json';
    private const ATTEMPTS_FILE = 'login_attempts.json';
    // Hash de uma senha aleatória: usado quando o usuário não existe, para o tempo de resposta não revelar isso.
    private const DUMMY_HASH = '$2y$10$4znLPSMloMxr4lXOiSPhm.fkYI1XcrSYp4hoS/pPssHrN4nyNxRyG';

    /** @param Closure():\DateTimeImmutable $now */
    public function __construct(private Store $store, private Audit $audit, private Config $config, private Closure $now)
    {
    }

    /** @return list<array> */
    public function users(): array
    {
        $data = $this->store->readJson(self::USERS_FILE, ['users' => []]);
        return is_array($data['users'] ?? null) ? $data['users'] : [];
    }

    public function findById(string $id): ?array
    {
        foreach ($this->users() as $u) {
            if (($u['id'] ?? null) === $id) {
                return $u;
            }
        }
        return null;
    }

    private static function publicUser(array $u): array
    {
        return ['id' => $u['id'], 'username' => $u['username'], 'displayName' => $u['displayName'], 'role' => $u['role']];
    }

    private function nowTs(): int
    {
        return ($this->now)()->getTimestamp();
    }

    /** @return list<string> */
    private static function keys(string $username, string $ip): array
    {
        return ['u:' . $username, 'ip:' . $ip];
    }

    private function isBlocked(string $username, string $ip): bool
    {
        $all = $this->store->readJson(self::ATTEMPTS_FILE, []);
        $t = $this->nowTs();
        foreach (self::keys($username, $ip) as $k) {
            if (($all[$k]['blockedUntil'] ?? 0) > $t) {
                return true;
            }
        }
        return false;
    }

    private function registerFailure(string $username, string $ip): void
    {
        $this->store->withLock('login-attempts', function () use ($username, $ip) {
            $all = $this->store->readJson(self::ATTEMPTS_FILE, []);
            $t = $this->nowTs();
            $window = $this->config->loginWindowMinutes * 60;
            foreach (self::keys($username, $ip) as $k) {
                $f = $all[$k] ?? ['times' => [], 'blockedUntil' => 0];
                $f['times'] = array_values(array_filter($f['times'], static fn ($x) => $t - $x < $window));
                $f['times'][] = $t;
                if (count($f['times']) >= $this->config->loginMaxFailures) {
                    $f['blockedUntil'] = $t + $this->config->loginBlockMinutes * 60;
                    $f['times'] = [];
                }
                $all[$k] = $f;
            }
            // Limpa registros antigos.
            foreach ($all as $k => $f) {
                if (($f['blockedUntil'] ?? 0) <= $t && !array_filter($f['times'] ?? [], static fn ($x) => $t - $x < $window)) {
                    unset($all[$k]);
                }
            }
            $this->store->writeJson(self::ATTEMPTS_FILE, $all ?: new \stdClass());
        });
    }

    private function clearFailures(string $username): void
    {
        $this->store->withLock('login-attempts', function () use ($username) {
            $all = $this->store->readJson(self::ATTEMPTS_FILE, []);
            if (isset($all['u:' . $username])) {
                unset($all['u:' . $username]);
                $this->store->writeJson(self::ATTEMPTS_FILE, $all ?: new \stdClass());
            }
        });
    }

    /** @return array{ok:bool,user?:array,status?:int,error?:string} */
    public function login(mixed $username, mixed $password, string $ip): array
    {
        $uname = strtolower(Text::cut(trim(is_string($username) ? $username : ''), 80));
        $pwd = substr(is_string($password) ? $password : '', 0, 200);
        if ($this->isBlocked($uname, $ip)) {
            $this->audit->log(['username' => $uname ?: null, 'action' => 'LOGIN_FAIL', 'extra' => ['ip' => $ip, 'blocked' => true]]);
            return ['ok' => false, 'status' => 429, 'error' => 'Muitas tentativas. Tente novamente em alguns minutos.'];
        }
        $user = null;
        foreach ($this->users() as $u) {
            if (strtolower($u['username']) === $uname) {
                $user = $u;
                break;
            }
        }
        $match = password_verify($pwd, $user['passwordHash'] ?? self::DUMMY_HASH);
        if (!$user || !$match || ($user['active'] ?? true) === false) {
            $this->registerFailure($uname, $ip);
            $this->audit->log(['userId' => $user['id'] ?? null, 'username' => $uname ?: null, 'action' => 'LOGIN_FAIL', 'extra' => ['ip' => $ip]]);
            return ['ok' => false, 'status' => 401, 'error' => 'Usuário ou senha inválidos'];
        }
        $this->clearFailures($uname);
        $this->audit->log(['userId' => $user['id'], 'username' => $user['username'], 'action' => 'LOGIN_OK', 'extra' => ['ip' => $ip]]);
        return ['ok' => true, 'user' => self::publicUser($user)];
    }

    /** Sessão válida: dentro do prazo e usuário ainda ativo. */
    public function sessionUser(array $session): ?array
    {
        if (empty($session['user']['id']) || ($session['expiresAt'] ?? 0) <= $this->nowTs()) {
            return null;
        }
        $u = $this->findById($session['user']['id']);
        if (!$u || ($u['active'] ?? true) === false) {
            return null;
        }
        return self::publicUser($u);
    }

    public function expiresAt(): int
    {
        return $this->nowTs() + $this->config->sessionHours * 3600;
    }
}
