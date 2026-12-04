<?php

namespace Atldays\HashIds;

use Atldays\HashIds\Concerns\HasHashId;
use Atldays\HashIds\Contracts\HasHashIdModel;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use InvalidArgumentException;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * @internal
 *
 * @phpstan-type RelationDefinition array{foreignKey: string, related: class-string<Model&HasHashIdModel>, ownerKey: string}
 */
final class HashIdModelCache
{
    /** @var array<class-string<Model>, array<string, RelationDefinition>> */
    private array $relations = [];

    /** @var array<class-string<Model>, string> */
    private array $columns = [];

    /** @var array<string, HashId> */
    private array $encoders = [];

    /** @var array<class-string<Model>, Closure(string, int): (int|string|null)> */
    private array $formatters = [];

    public function getEncoder(string $key): ?HashId
    {
        return $this->encoders[$key] ?? null;
    }

    /**
     * @param Closure(): HashId $resolve
     */
    public function rememberEncoder(string $key, Closure $resolve): HashId
    {
        return $this->encoders[$key] ??= $resolve();
    }

    /**
     * @param RelationDefinition $definition
     */
    public function formatRelatedInput(array $definition, int $key): int|string|null
    {
        $model = $definition['related'];
        $format = $this->formatters[$model] ??= $this->inputFormatter($model);

        return $format($definition['ownerKey'], $key);
    }

    /**
     * @param class-string<Model&HasHashIdModel> $model
     * @return Closure(string, int): (int|string|null)
     */
    private function inputFormatter(string $model): Closure
    {
        $getter = new ReflectionMethod($model, 'getHashIdInput');
        $default = new ReflectionMethod(HasHashId::class, 'getHashIdInput');

        // Trait methods are reflected as members of the model that uses them.
        if ($getter->getFileName() === $default->getFileName() && $getter->getStartLine() === $default->getStartLine()) {
            $format = new ReflectionMethod($model, 'formatHashIdInputValue');

            return static function (string $column, int $key) use ($format): int|string|null {
                // invoke() preserves the called class for inherited static methods.
                /** @var int|string|null $value */
                $value = $format->invoke(null, $key);

                return $value;
            };
        }

        $format = new ReflectionMethod($model, 'getHashIdInputWithColumn');

        return static function (string $column, int $key) use ($model, $format): int|string|null {
            /** @var int|string|null $value */
            $value = $format->invoke(new $model, $column, $key);

            return $value;
        };
    }

    /**
     * @return RelationDefinition
     */
    public function relation(Model $source, string $name, bool $cache): array
    {
        $sourceClass = $source::class;
        $definition = $cache ? ($this->relations[$sourceClass][$name] ?? null) : null;

        if ($definition === null) {
            $resolver = method_exists($source, $name) ? null : $source->relationResolver($sourceClass, $name);
            $definition = $this->describeRelation($source, $name, $resolver);

            if ($cache && $resolver === null) {
                $this->relations[$sourceClass][$name] = $definition;
            }
        }

        $related = $definition['related'];
        $column = $this->hashIdColumn($related);

        if ($definition['ownerKey'] !== $column) {
            throw new InvalidArgumentException(sprintf(
                'Relation `%s::%s` points to `%s.%s`, but the Hashids column is `%s`.',
                $sourceClass,
                $name,
                $related,
                $definition['ownerKey'],
                $column,
            ));
        }

        return $definition;
    }

    /**
     * @return RelationDefinition
     */
    private function describeRelation(Model $source, string $name, ?Closure $resolver): array
    {
        if ($resolver === null) {
            if (!method_exists($source, $name) || method_exists(Model::class, $name)) {
                throw new InvalidArgumentException(sprintf('Unknown relation `%s::%s`.', $source::class, $name));
            }

            $method = new ReflectionMethod($source, $name);

            if (!$method->isPublic() || $method->isStatic() || $method->getNumberOfRequiredParameters() > 0) {
                throw new InvalidArgumentException(sprintf('Unknown relation `%s::%s`.', $source::class, $name));
            }

            if (!$this->declaresBelongsTo($method)) {
                throw new InvalidArgumentException(sprintf(
                    'Relation `%s::%s` must declare a non-polymorphic BelongsTo or Relation return type.',
                    $source::class,
                    $name,
                ));
            }

            $resolver = static fn (Model $source): mixed => $method->invoke($source);
        }

        $relation = Relation::noConstraints(static fn (): mixed => $resolver($source));

        if (!$relation instanceof BelongsTo || $relation instanceof MorphTo) {
            throw new InvalidArgumentException(sprintf(
                'Relation `%s::%s` must be a non-polymorphic BelongsTo relation, %s given.',
                $source::class,
                $name,
                get_debug_type($relation),
            ));
        }

        $related = $relation->getRelated()::class;

        if (!in_array(HasHashId::class, class_uses_recursive($related), true)) {
            throw new InvalidArgumentException(sprintf(
                'Relation `%s::%s` targets `%s`, which must use the `%s` trait.',
                $source::class,
                $name,
                $related,
                HasHashId::class,
            ));
        }

        /** @var class-string<Model&HasHashIdModel> $related */
        return [
            'foreignKey' => $relation->getForeignKeyName(),
            'related' => $related,
            'ownerKey' => $relation->getOwnerKeyName(),
        ];
    }

    private function declaresBelongsTo(ReflectionMethod $method): bool
    {
        $returnType = $method->getReturnType();

        if (!$returnType instanceof ReflectionNamedType) {
            return false;
        }

        $type = $returnType->getName();

        return $type === Relation::class || (is_a($type, BelongsTo::class, true) && !is_a($type, MorphTo::class, true));
    }

    /**
     * @param class-string<Model> $model
     */
    private function hashIdColumn(string $model): string
    {
        $cache = (new ReflectionMethod($model, 'shouldCacheHashIdSettings'))->invoke(null);

        if ($cache && isset($this->columns[$model])) {
            return $this->columns[$model];
        }

        /** @var string $column */
        $column = (new ReflectionMethod($model, 'getHashIdColumn'))->invoke(null);

        if ($cache) {
            $this->columns[$model] = $column;
        }

        return $column;
    }
}
