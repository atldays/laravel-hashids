<?php

namespace Atldays\HashIds\Concerns;

use Atldays\HashIds\Attributes\Support\ColumnResolver;
use Atldays\HashIds\Attributes\Support\SaltResolver;
use Atldays\HashIds\Exceptions\InvalidHashIdException;
use Atldays\HashIds\HashId;
use Atldays\HashIds\HashIdModelCache;
use Atldays\HashIds\HashIdRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

/**
 * @mixin Model
 *
 * @phpstan-require-extends Model
 */
trait HasHashId
{
    use HasHashIdQueries;

    private ?string $hashIdInputColumn = null;

    /**
     * Get the salt used to build hash IDs for the current model.
     */
    public static function getHashIdSalt(): string
    {
        return SaltResolver::resolve(static::class);
    }

    /**
     * Encode a numeric source value into a hash ID.
     */
    public static function encodeHashId(?int $id): ?string
    {
        if ($id === null) {
            return null;
        }

        return static::hashIdInstance()->encode($id);
    }

    /**
     * Decode a raw route or input value into the numeric source value.
     *
     * @throws InvalidHashIdException
     */
    public static function decodeHashId(int|string|null $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (!is_string($value)) {
            throw InvalidHashIdException::forModel(static::class, $value);
        }

        return static::hashIdInstance()->decode($value);
    }

    /**
     * Create or reuse the hash ID service instance for the current model.
     */
    protected static function hashIdInstance(): HashId
    {
        return HashIdRegistry::forModel(static::class);
    }

    /**
     * Allow model settings to be shared for the duration of a request or job.
     */
    protected static function shouldCacheHashIdSettings(): bool
    {
        return true;
    }

    /**
     * Get the database column used for reverse lookups from hash IDs.
     */
    protected static function getHashIdColumn(): string
    {
        return ColumnResolver::resolve(static::class);
    }

    /**
     * Get the fully qualified database column used for reverse lookups from hash IDs.
     */
    protected static function getQualifiedHashIdColumn(): string
    {
        return static::query()->getModel()->qualifyColumn(static::getHashIdColumn());
    }

    /**
     * Get the hashed representation for the current model instance.
     */
    public function getHashId(): ?string
    {
        $key = $this->getHashIdValue();

        return is_int($key) ? static::encodeHashId($key) : null;
    }

    /**
     * Get the config-aware external value for the current model instance.
     */
    public function getHashIdInput(): int|string|null
    {
        $key = $this->getHashIdValue();

        return $key === null ? null : static::formatHashIdInputValue($key);
    }

    /**
     * Run a legacy input getter on a temporary model with a known ID column.
     */
    private function getHashIdInputWithColumn(string $column, int $key): int|string|null
    {
        $this->hashIdInputColumn = $column;
        $this->setRawAttributes([$column => $key], true);

        return $this->getHashIdInput();
    }

    /**
     * Get the related model's external ID from this model's current foreign key.
     *
     * @throws InvalidArgumentException
     */
    public function getRelatedHashIdInput(string $relation): int|string|null
    {
        $cache = App::make(HashIdModelCache::class);
        $definition = $cache->relation($this, $relation, $this->shouldCacheRelatedHashIdRelation($relation));
        $key = $this->getAttributeValue($definition['foreignKey']);

        return is_int($key) ? $cache->formatRelatedInput($definition, $key) : null;
    }

    /**
     * Allow a relation definition to be shared by instances of the same model.
     */
    protected function shouldCacheRelatedHashIdRelation(string $relation): bool
    {
        return true;
    }

    /**
     * Format a known numeric ID for external use, including when read from a foreign key.
     */
    protected static function formatHashIdInputValue(int $key): int|string|null
    {
        if (!Config::get('hashid.enabled', true)) {
            return $key;
        }

        return static::encodeHashId($key);
    }

    /**
     * Accessor for the computed hash ID attribute.
     */
    public function getHashIdAttribute(): ?string
    {
        return $this->getHashId();
    }

    /**
     * Accessor for the config-aware hash ID input attribute.
     */
    public function getHashIdInputAttribute(): int|string|null
    {
        return $this->getHashIdInput();
    }

    /**
     * Get the numeric source value that should be encoded for the current model.
     */
    protected function getHashIdValue(): ?int
    {
        $key = $this->getAttribute($this->hashIdInputColumn ?? static::getHashIdColumn());

        return is_int($key) ? $key : null;
    }
}
