<?php
declare(strict_types=1);

namespace WinCalend;

use Closure;

/** Catálogo de funções (data/funcoes.json): vocal, teclado, som... Nasce pelo uso. */
final class Roles
{
    public const FILE = 'funcoes.json';

    /** @param Closure():\DateTimeImmutable $now */
    public function __construct(private Store $store, private string $tz, private Closure $now)
    {
    }

    /** @return list<array{id:string,name:string,createdBy:string,createdAt:string}> em ordem alfabética */
    public function all(): array
    {
        $data = $this->store->readJson(self::FILE, ['roles' => []]);
        $list = is_array($data['roles'] ?? null) ? array_values($data['roles']) : [];
        usort($list, static fn ($a, $b) => strcmp(Text::normalize($a['name']), Text::normalize($b['name'])));
        return $list;
    }

    public function get(string $id): ?array
    {
        foreach ($this->all() as $r) {
            if ($r['id'] === $id) {
                return $r;
            }
        }
        return null;
    }

    public function findByName(string $name): ?array
    {
        $n = Text::normalize($name);
        foreach ($this->all() as $r) {
            if (Text::normalize($r['name']) === $n) {
                return $r;
            }
        }
        return null;
    }

    /** Cria se não existir (nome normalizado). @return array{role:array,existed:bool} */
    public function add(string $name, string $username): array
    {
        return $this->store->withLock('roles', function () use ($name, $username) {
            $existing = $this->findByName($name);
            if ($existing) {
                return ['role' => $existing, 'existed' => true];
            }
            $data = $this->store->readJson(self::FILE, ['roles' => []]);
            $all = is_array($data['roles'] ?? null) ? array_values($data['roles']) : [];
            $ids = array_column($all, 'id');
            $base = 'fn_' . Text::slugify($name);
            $id = $base;
            for ($i = 2; in_array($id, $ids, true); $i++) {
                $id = "$base-$i";
            }
            $role = [
                'id' => $id,
                'name' => Text::clean($name),
                'createdBy' => $username,
                'createdAt' => Dates::stamp(($this->now)(), $this->tz),
            ];
            $all[] = $role;
            $this->store->writeJson(self::FILE, ['roles' => $all]);
            return ['role' => $role, 'existed' => false];
        });
    }
}
