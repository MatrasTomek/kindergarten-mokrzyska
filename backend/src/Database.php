<?php
declare(strict_types=1);

namespace App;

use MongoDB\Client;
use MongoDB\Collection;
use MongoDB\Driver\Exception\BulkWriteException;

final class Database
{
    private function __construct(private readonly \MongoDB\Database $db)
    {
    }

    public static function connect(Config $config): self
    {
        return new self(self::open($config));
    }

    /**
     * Klient bazy powstaje dopiero przy pierwszym zapytaniu. Dla adresu mongodb+srv (Atlas) już samo jego utworzenie
     * pyta DNS, więc awaria przed startem aplikacji dałaby goły błąd 500 zamiast strony albo odpowiedzi JSON.
     */
    public static function lazy(Config $config): self
    {
        return new self((new \ReflectionClass(\MongoDB\Database::class))->newLazyProxy(fn () => self::open($config)));
    }

    public static function isDuplicateKey(BulkWriteException $e): bool
    {
        return $e->getCode() === 11000;
    }

    private static function open(Config $config): \MongoDB\Database
    {
        $client = new Client($config->mongoUri, [], [
            'typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array'],
        ]);
        return $client->selectDatabase($config->mongoDb);
    }

    public function collection(string $name): Collection
    {
        return (new \ReflectionClass(Collection::class))->newLazyProxy(fn () => $this->db->selectCollection($name));
    }

    public function drop(): void
    {
        $this->db->drop();
    }

    public function ensureIndexes(): void
    {
        $this->collection('users')->createIndex(['email' => 1], ['unique' => true]);
        $this->collection('groups')->createIndex(['slug' => 1], ['unique' => true]);
        $this->collection('posts')->createIndex(['slug' => 1], ['unique' => true]);
        $this->collection('posts')->createIndex(['status' => 1, 'publishedAt' => -1]);
        $this->collection('posts')->createIndex(['targets.groupIds' => 1]);
        $this->collection('content_items')->createIndex(['page' => 1, 'order' => 1]);
        $this->collection('themes')->createIndex(['key' => 1], ['unique' => true]);
        $this->collection('login_attempts')->createIndex(['createdAt' => 1], ['expireAfterSeconds' => 900]);
        $this->collection('login_attempts')->createIndex(['key' => 1]);
        $this->collection('sessions')->createIndex(['userId' => 1]);
        $this->collection('sessions')->createIndex(['expiresAt' => 1]);
    }
}
