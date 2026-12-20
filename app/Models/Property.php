<?php

namespace App\Models;

use App\Statements\PropertyDefinition;
use App\Statements\Registry;
use Illuminate\Database\Eloquent\Model;

/**
 * A property's row (backlog item 206). What the property is and does is its definition in code
 * (App\Statements\Registry); the row gives it an id for attestations and statements to point at, and follows the
 * definition (`statements:sync-properties`).
 */
class Property extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['absence_meaningful' => 'boolean', 'is_core' => 'boolean'];
    }

    public function definition(): PropertyDefinition
    {
        return Registry::get($this->key);
    }

    public static function byKey(string $key): self
    {
        return self::query()->where('key', $key)->firstOrFail();
    }
}
