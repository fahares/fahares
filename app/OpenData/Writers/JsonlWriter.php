<?php

namespace App\OpenData\Writers;

/** jsonl/<table>.jsonl: one JSON object a line, with the columns' names as its keys. */
final class JsonlWriter implements TableWriter
{
    /** @var resource|null */
    private $handle = null;

    private array $names = [];

    private array $files = [];

    public function __construct(private readonly string $dir)
    {
    }

    public function begin(array $table): void
    {
        @mkdir("{$this->dir}/jsonl", 0775, true);
        $path = "jsonl/{$table['name']}.jsonl";
        $this->handle = fopen("{$this->dir}/{$path}", 'wb');
        $this->names = array_column($table['columns'], 0);
        $this->files[] = $path;
    }

    public function row(array $values): void
    {
        fwrite($this->handle, json_encode(array_combine($this->names, $values), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }

    public function end(): void
    {
        fclose($this->handle);
        $this->handle = null;
    }

    public function finish(): void
    {
    }

    public function files(): array
    {
        return $this->files;
    }
}
