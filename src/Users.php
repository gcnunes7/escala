<?php
declare(strict_types=1);

namespace WinCalend;

use Closure;

/**
 * Cadastro de pessoas (usuários) em data/users.json.
 * Só administradores criam usuários; cada pessoa troca a própria senha e o próprio telefone.
 */
final class Users
{
    public const MIN_PASSWORD = 8;
    public const MAX_PASSWORD = 200;
    public const ROLES = ['lider' => 'Líder', 'admin' => 'Administrador'];
    /** Permissões combináveis. Ver a escala é de todos. */
    public const PERMS = ['criar' => 'cadastrar', 'alterar' => 'alterar', 'excluir' => 'excluir'];
    public const PERM_QUESTIONS = [
        'criar' => 'cadastrar escalas (criar uma escala ou adicionar alguém nela)',
        'alterar' => 'alterar escalas (trocar uma pessoa ou editar nome, função, evento ou data)',
        'excluir' => 'excluir escalas (cancelar a escala ou tirar alguém dela)',
    ];

    /** @param Closure():\DateTimeImmutable $now */
    public function __construct(private Store $store, private string $tz, private Closure $now)
    {
    }

    /** @return list<array> */
    public function all(): array
    {
        $data = $this->store->readJson(Auth::USERS_FILE, ['users' => []]);
        return is_array($data['users'] ?? null) ? $data['users'] : [];
    }

    public function get(string $id): ?array
    {
        foreach ($this->all() as $u) {
            if (($u['id'] ?? null) === $id) {
                return $u;
            }
        }
        return null;
    }

    public function findByUsername(string $username): ?array
    {
        $username = strtolower(trim($username));
        foreach ($this->all() as $u) {
            if (strtolower($u['username']) === $username) {
                return $u;
            }
        }
        return null;
    }

    // ---------- perfis ----------

    /**
     * Permissões do usuário. Administrador tem todas. Usuário sem a lista (criado antes dos perfis
     * ou pelo script) continua com todas, como era antes.
     * @return list<string>
     */
    public static function permissionsOf(array $u): array
    {
        if (($u['role'] ?? null) === 'admin' || !isset($u['permissions']) || !is_array($u['permissions'])) {
            return array_keys(self::PERMS);
        }
        return array_values(array_intersect(array_keys(self::PERMS), $u['permissions']));
    }

    /** Nível para o treinamento: admin, lider (as três permissões) ou operador (o resto). */
    public static function level(array $u): string
    {
        if (($u['role'] ?? null) === 'admin') {
            return 'admin';
        }
        return count(self::permissionsOf($u)) === count(self::PERMS) ? 'lider' : 'operador';
    }

    public static function describe(array $u): string
    {
        if (($u['role'] ?? null) === 'admin') {
            return 'Administrador (tudo, inclusive cadastrar pessoas)';
        }
        return self::describePerms(self::permissionsOf($u));
    }

    /** @param list<string> $perms */
    public static function describePerms(array $perms): string
    {
        if (!$perms) {
            return 'Só ver a escala';
        }
        $names = array_map(static fn ($p) => self::PERMS[$p], array_values(array_intersect(array_keys(self::PERMS), $perms)));
        return 'Ver, ' . Text::joinNames($names);
    }

    // ---------- validações ----------

    public static function validUsername(string $username): ?string
    {
        $u = strtolower(trim($username));
        return preg_match('/^[a-z0-9._-]{2,40}$/', $u) ? $u : null;
    }

    public static function passwordError(string $password): ?string
    {
        if (strlen($password) < self::MIN_PASSWORD) {
            return 'A senha precisa ter pelo menos ' . self::MIN_PASSWORD . ' caracteres.';
        }
        if (strlen($password) > self::MAX_PASSWORD) {
            return 'A senha pode ter no máximo ' . self::MAX_PASSWORD . ' caracteres.';
        }
        return null;
    }

    /** Telefone brasileiro com DDD: guarda só os dígitos (10 ou 11), sem o 55. */
    public static function normalizePhone(string $phone): ?string
    {
        $d = (string) preg_replace('/\D/', '', $phone);
        if (strlen($d) >= 12 && str_starts_with($d, '55')) {
            $d = substr($d, 2);
        }
        if (strlen($d) === 11 && $d[0] === '0') {
            $d = substr($d, 1);
        }
        return preg_match('/^[1-9]{2}\d{8,9}$/', $d) ? $d : null;
    }

    public static function formatPhone(?string $phone): string
    {
        if (!$phone) {
            return '';
        }
        $ddd = substr($phone, 0, 2);
        $rest = substr($phone, 2);
        $cut = strlen($rest) === 9 ? 5 : 4;
        return "($ddd) " . substr($rest, 0, $cut) . '-' . substr($rest, $cut);
    }

    /** Sugestão de usuário a partir do nome: "Maria da Silva" -> "maria.silva". */
    public function suggestUsername(string $displayName): string
    {
        $parts = array_values(array_filter(explode(' ', Text::normalize($displayName)), static fn ($p) => strlen($p) > 2 || !in_array($p, ['da', 'de', 'do', 'das', 'dos', 'e'], true)));
        $parts = array_map(static fn ($p) => (string) preg_replace('/[^a-z0-9]/', '', $p), $parts);
        $parts = array_values(array_filter($parts, static fn ($p) => $p !== ''));
        $base = $parts ? ($parts[0] . (count($parts) > 1 ? '.' . $parts[count($parts) - 1] : '')) : 'usuario';
        $base = substr($base, 0, 36);
        if (strlen($base) < 2) {
            $base = 'usuario';
        }
        $candidate = $base;
        for ($i = 2; $this->findByUsername($candidate); $i++) {
            $candidate = $base . $i;
        }
        return $candidate;
    }

    // ---------- gravação ----------

    /** @return array{ok:bool,user?:array,error?:string} */
    /** @param list<string> $permissions */
    public function create(string $username, string $displayName, string $role, array $permissions, string $passwordHash, ?string $phone): array
    {
        return $this->store->withLock('users', function () use ($username, $displayName, $role, $permissions, $passwordHash, $phone) {
            $data = $this->store->readJson(Auth::USERS_FILE, ['users' => []]);
            $data['users'] ??= [];
            foreach ($data['users'] as $u) {
                if (strtolower($u['username']) === $username) {
                    return ['ok' => false, 'error' => "Já existe um usuário \"$username\"."];
                }
            }
            $user = [
                'id' => 'usr_' . bin2hex(random_bytes(6)),
                'username' => $username,
                'displayName' => $displayName,
                'passwordHash' => $passwordHash,
                'role' => $role,
                'permissions' => $role === 'admin' ? array_keys(self::PERMS) : array_values($permissions),
                'phone' => $phone,
                'active' => true,
                'createdAt' => Dates::stamp(($this->now)(), $this->tz),
            ];
            $data['users'][] = $user;
            $this->store->writeJson(Auth::USERS_FILE, $data);
            return ['ok' => true, 'user' => $user];
        });
    }

    /** Altera campos de um usuário (passwordHash, phone). */
    public function update(string $id, array $changes): bool
    {
        return $this->store->withLock('users', function () use ($id, $changes) {
            $data = $this->store->readJson(Auth::USERS_FILE, ['users' => []]);
            foreach ($data['users'] ?? [] as $i => $u) {
                if (($u['id'] ?? null) === $id) {
                    $data['users'][$i] = array_merge($u, $changes, ['updatedAt' => Dates::stamp(($this->now)(), $this->tz)]);
                    $this->store->writeJson(Auth::USERS_FILE, $data);
                    return true;
                }
            }
            return false;
        });
    }
}
