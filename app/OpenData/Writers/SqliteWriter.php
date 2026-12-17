<?php

namespace App\OpenData\Writers;

use PDO;

/**
 * fahares.sqlite: every table in one database file, an id column as its primary key, an index on each column that
 * names another record (…_id), the array and object columns as JSON text, booleans as 0 and 1.
 */
final class SqliteWriter implements TableWriter
{
    public const FILE = 'fahares.sqlite';

    private const TYPES = ['integer' => 'INTEGER', 'boolean' => 'INTEGER', 'number' => 'REAL'];

    private ?PDO $pdo = null;

    private ?\PDOStatement $insert = null;

    private array $table = [];

    private int $pending = 0;

    public function __construct(private readonly string $dir)
    {
    }

    public function begin(array $table): void
    {
        if (! $this->pdo) {
            $this->pdo = new PDO('sqlite:' . "{$this->dir}/" . self::FILE);
            $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->pdo->exec('PRAGMA journal_mode = OFF; PRAGMA synchronous = OFF;');
        }
        $this->table = $table;
        $defs = array_map(fn ($c) => self::quote($c[0]) . ' ' . (self::TYPES[$c[1]] ?? 'TEXT') . ($c[0] === 'id' ? ' PRIMARY KEY' : ''), $table['columns']);
        $this->pdo->exec('CREATE TABLE ' . self::quote($table['name']) . ' (' . implode(', ', $defs) . ')');
        $names = array_column($table['columns'], 0);
        $this->insert = $this->pdo->prepare('INSERT INTO ' . self::quote($table['name']) . ' (' . implode(', ', array_map(self::quote(...), $names)) . ') VALUES ('
            . implode(', ', array_fill(0, count($names), '?')) . ')');
        $this->pdo->beginTransaction();
        $this->pending = 0;
    }

    public function row(array $values): void
    {
        $this->insert->execute(array_map(fn ($v) => match (true) {
            is_bool($v) => (int) $v,
            is_array($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            default => $v,
        }, $values));
        if (++$this->pending === 5000) {
            $this->pdo->commit();
            $this->pdo->beginTransaction();
            $this->pending = 0;
        }
    }

    public function end(): void
    {
        $this->pdo->commit();
        foreach (array_column($this->table['columns'], 0) as $name) {
            if (str_ends_with($name, '_id')) {
                $this->pdo->exec('CREATE INDEX ' . self::quote("{$this->table['name']}_{$name}") . ' ON ' . self::quote($this->table['name']) . ' (' . self::quote($name) . ')');
            }
        }
        $this->insert = null;
    }

    public function finish(): void
    {
        $this->pdo?->exec('VACUUM');
        $this->pdo = null;
    }

    public function files(): array
    {
        return $this->pdo || is_file("{$this->dir}/" . self::FILE) ? [self::FILE] : [];
    }

    private static function quote(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }
}
