<?php
declare(strict_types=1);

namespace WinCalend;

use Closure;
use InvalidArgumentException;

/** Catálogo de eventos (data/eventos.json). */
final class Catalog
{
    public const FILE = 'eventos.json';
    public const TYPES = ['Regular', 'Anual', 'Novidades'];

    /** @param Closure():\DateTimeImmutable $now */
    public function __construct(private Store $store, private string $tz, private Closure $now)
    {
    }

    /** @return list<array{id:string,name:string,type:string,createdBy:string,createdAt:string}> */
    public function all(): array
    {
        $data = $this->store->readJson(self::FILE, ['events' => []]);
        return is_array($data['events'] ?? null) ? array_values($data['events']) : [];
    }

    public function get(string $id): ?array
    {
        foreach ($this->all() as $e) {
            if ($e['id'] === $id) {
                return $e;
            }
        }
        return null;
    }

    public function findByName(string $name): ?array
    {
        $n = Text::normalize($name);
        foreach ($this->all() as $e) {
            if (Text::normalize($e['name']) === $n) {
                return $e;
            }
        }
        return null;
    }

    /** Agrupado por tipo na ordem Regular, Anual, Novidades; grupos vazios somem. */
    public function grouped(): array
    {
        $all = $this->all();
        $out = [];
        foreach (self::TYPES as $type) {
            $events = array_values(array_filter($all, static fn ($e) => $e['type'] === $type));
            usort($events, static fn ($a, $b) => strcmp(Text::normalize($a['name']), Text::normalize($b['name'])));
            if ($events) {
                $out[] = ['type' => $type, 'events' => $events];
            }
        }
        return $out;
    }

    /** Cria se não existir (nome normalizado). @return array{event:array,existed:bool} */
    public function add(string $name, string $type, string $username): array
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException("Tipo inválido: $type");
        }
        return $this->store->withLock('catalog', function () use ($name, $type, $username) {
            $existing = $this->findByName($name);
            if ($existing) {
                return ['event' => $existing, 'existed' => true];
            }
            $all = $this->all();
            $ids = array_column($all, 'id');
            $base = 'evt_' . Text::slugify($name);
            $id = $base;
            for ($i = 2; in_array($id, $ids, true); $i++) {
                $id = "$base-$i";
            }
            $event = [
                'id' => $id,
                'name' => Text::clean($name),
                'type' => $type,
                'createdBy' => $username,
                'createdAt' => Dates::stamp(($this->now)(), $this->tz),
            ];
            $all[] = $event;
            $this->store->writeJson(self::FILE, ['events' => $all]);
            return ['event' => $event, 'existed' => false];
        });
    }
}
