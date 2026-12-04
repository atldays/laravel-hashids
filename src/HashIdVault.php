<?php

namespace Atldays\HashIds;

use Atldays\HashIds\Concerns\HasHashId;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\App;
use ReflectionMethod;

class HashIdVault
{
    /**
     * @var array<string|class-string, HashId>
     */
    private array $items = [];

    /**
     * @throws BindingResolutionException
     */
    public function make(string $salt, ?string $key = null): HashId
    {
        $registerMapping = $key !== null && $key !== '';
        $key = $registerMapping ? $key : $salt;

        if (isset($this->items[$key])) {
            return $this->items[$key];
        }

        $scopedEncoder = $registerMapping
            ? App::make(HashIdModelCache::class)->getEncoder($key)
            : $this->forModel($key);

        if ($scopedEncoder !== null && !$registerMapping) {
            return $scopedEncoder;
        }

        // The first encoder for a key also wins when registration follows model encoding.
        return $this->items[$key] = $scopedEncoder ?? HashId::make(salt: $salt);
    }

    public function forModel(string $model): ?HashId
    {
        if (!is_subclass_of($model, Model::class) || !in_array(HasHashId::class, class_uses_recursive($model), true)) {
            return null;
        }

        $resolve = function () use ($model): HashId {
            /** @var string $salt */
            $salt = (new ReflectionMethod($model, 'getHashIdSalt'))->invoke(null);

            return $this->items[$model] ?? HashId::make(salt: $salt);
        };

        $cache = (new ReflectionMethod($model, 'shouldCacheHashIdSettings'))->invoke(null);

        return $cache
            ? App::make(HashIdModelCache::class)->rememberEncoder($model, $resolve)
            : $resolve();
    }
}
