<?php

declare(strict_types=1);

namespace Nex\Database;

use JsonSerializable;
use Nex\Container\Container;
use Nex\Database\Contracts\DatabaseManagerInterface;

abstract class Model implements JsonSerializable
{
    protected static string $table = '';
    protected static string $primaryKey = 'id';

    /**
     * @var list<string>
     */
    protected array $fillable = [];

    /**
     * @var list<string>
     */
    protected array $hidden = [];

    /**
     * @var array<string, mixed>
     */
    protected array $attributes = [];

    protected bool $exists = false;

    /**
     * @param array<string, mixed> $attributes
     */
    public function __construct(array $attributes = [], bool $exists = false)
    {
        $this->exists = $exists;
        if ($exists) {
            $this->attributes = $attributes;
        } else {
            $this->fill($attributes);
        }
    }

    public static function getTable(): string
    {
        if (static::$table !== '') {
            return static::$table;
        }

        $parts = explode('\\', static::class);
        $name = strtolower(end($parts));
        return $name . 's';
    }

    public static function query(): QueryBuilder
    {
        /** @var DatabaseManagerInterface $db */
        $db = Container::getInstance()->make(DatabaseManagerInterface::class);
        $qb = $db->table(static::getTable());

        return $qb;
    }

    public static function find(int|string $id): ?static
    {
        $record = static::query()->where(static::$primaryKey, $id)->first();

        if ($record === null) {
            return null;
        }

        return new static($record, exists: true);
    }

    public static function where(string $column, mixed $operator = null, mixed $value = null): QueryBuilder
    {
        $qb = static::query();
        return func_num_args() === 2 ? $qb->where($column, $operator) : $qb->where($column, $operator, $value);
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public static function create(array $attributes): static
    {
        $instance = new static($attributes);
        $instance->save();

        return $instance;
    }

    /**
     * Mass-assign attributes. Fails closed unless keys are explicitly listed in $fillable.
     *
     * @param array<string, mixed> $attributes
     */
    public function fill(array $attributes): static
    {
        if (empty($this->fillable)) {
            return $this;
        }

        foreach ($attributes as $key => $value) {
            if (in_array($key, $this->fillable, true)) {
                $this->attributes[$key] = $value;
            }
        }

        return $this;
    }

    public function save(): bool
    {
        $pk = static::$primaryKey;

        if ($this->exists) {
            if (!isset($this->attributes[$pk])) {
                return false;
            }

            $updateData = $this->attributes;
            unset($updateData[$pk]);

            if (empty($updateData)) {
                return true;
            }

            $affected = static::query()->where($pk, $this->attributes[$pk])->update($updateData);
            return $affected > 0;
        }

        if (empty($this->attributes)) {
            return false;
        }

        $id = static::query()->insertGetId($this->attributes);
        if ($id !== false) {
            if (!isset($this->attributes[$pk])) {
                $this->attributes[$pk] = $id;
            }
            $this->exists = true;
            return true;
        }

        return false;
    }

    public function delete(): bool
    {
        $pk = static::$primaryKey;

        if (!$this->exists || !isset($this->attributes[$pk])) {
            return false;
        }

        $affected = static::query()->where($pk, $this->attributes[$pk])->delete();
        if ($affected > 0) {
            $this->exists = false;
            return true;
        }

        return false;
    }

    public function __get(string $key): mixed
    {
        return $this->attributes[$key] ?? null;
    }

    public function __set(string $key, mixed $value): void
    {
        $this->attributes[$key] = $value;
    }

    public function __isset(string $key): bool
    {
        return isset($this->attributes[$key]);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        if (empty($this->hidden)) {
            return $this->attributes;
        }

        return array_diff_key($this->attributes, array_flip($this->hidden));
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
