# Laravel Hashids

[![Latest Version on Packagist](https://img.shields.io/packagist/v/atldays/laravel-hashids.svg?logo=packagist&style=for-the-badge)](https://packagist.org/packages/atldays/laravel-hashids)
[![Total Downloads](https://img.shields.io/packagist/dt/atldays/laravel-hashids.svg?style=for-the-badge&color=blue)](https://packagist.org/packages/atldays/laravel-hashids/stats)
[![CI](https://img.shields.io/github/actions/workflow/status/atldays/laravel-hashids/ci.yml?style=for-the-badge&label=CI)](https://github.com/atldays/laravel-hashids/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg?style=for-the-badge)](LICENSE.md)

`atldays/laravel-hashids` helps Laravel apps use hash IDs as one clean, consistent flow.

Instead of handling encoding, decoding, validation, routing and API output in different places, the package keeps everything working together:

- generating hash IDs on models
- resolving models from hash IDs
- route model binding
- validation rules
- request decoding in `FormRequest`
- serialized API output
- model-aware artisan commands

Under the hood, it is powered by [`hashids/hashids`](https://packagist.org/packages/hashids/hashids), while adding a Laravel-first developer experience around models, requests, validation and routing.

Your application can keep working with plain numeric values internally, while the outside world works with hash IDs in a predictable way.

## Features

- Model trait for generating and resolving hash IDs
- Query helpers like `findByHashId()` and `whereHashId()`
- Optional route model binding with hash IDs
- Validation rules for single and multiple values
- `FormRequest` integration for automatic decoding
- Wildcard request field support like `items.*.author`
- Optional serialized output that replaces the source column with a hash ID
- Model attributes for configuring hash ID source column and salt
- Legacy registry support for custom and old salts
- Artisan commands for model-specific encode and decode

## Installation

Install the package via Composer:

```bash
composer require atldays/laravel-hashids
```

Publish the config file if you want to customize the defaults:

```bash
php artisan vendor:publish --provider="Atldays\\HashIds\\HashIdServiceProvider" --tag="laravel-hashids-config"
```

If you plan to contribute, please also read [CONTRIBUTING.md](CONTRIBUTING.md).

## Quick Start

Add `HasHashId` to your model:

```php
<?php

namespace App\Models;

use Atldays\HashIds\Concerns\HasHashId;
use Illuminate\Database\Eloquent\Model;

class User extends Model
{
    use HasHashId;
}
```

Now you can:

```php
$user = User::findOrFail(123);

$user->getHashId();
$user->getHashIdInput();
$user->hash_id;

User::findByHashId($user->hash_id);
User::findOrFailByHashId($user->hash_id);

User::query()->whereHashId($user->hash_id)->first();
```

### Optional Model Contract

The `HasHashId` trait is enough for normal package usage. You do not need an interface just to generate hash IDs, resolve route bindings, validate request fields, or use the request helpers.

If you want a full typed contract for your own services, package integrations or PHPStan-friendly dynamic model classes, also implement `HasHashIdModel`:

```php
<?php

namespace App\Models;

use Atldays\HashIds\Concerns\HasHashId;
use Atldays\HashIds\Contracts\HasHashIdModel;
use Illuminate\Database\Eloquent\Model;

class User extends Model implements HasHashIdModel
{
    use HasHashId;
}
```

This is useful when your own code accepts hash ID capable models through type hints:

```php
use Atldays\HashIds\Contracts\HasHashIdModel;
use Illuminate\Database\Eloquent\Model;

/**
 * @param Model&HasHashIdModel $model
 */
function exposeHashId(Model $model): ?string
{
    return $model->getHashId();
}
```

## Core Concept

The package is built around two layers:

1. Internal application values
   Your models and database keep using numeric values.

2. External application values
   Routes, requests, validation and serialized output can use hash IDs instead.

The `hashid.enabled` config option controls that external behavior.

When it is enabled:

- routes use hash IDs
- validation expects hash IDs
- `FormRequest` decoding expects hash IDs
- serialized output can expose hash IDs

When it is disabled:

- the core `HashId` service still works
- model methods still work
- external integrations use plain numeric values instead

That makes local debugging and gradual adoption much easier.

For a full request-response cycle, use `getHashIdInput()` when sending model identifiers to the client and `findByHashIdInput()` when accepting them back:

```php
$value = $user->getHashIdInput();

$user = User::findByHashIdInput($value);
```

When `hashid.enabled` is `true`, `getHashIdInput()` returns a hash ID string. When it is `false`, it returns the plain numeric source value.

## Basic Model Usage

### Generate Hash IDs

```php
$user = User::findOrFail(123);

$user->hash_id;
$user->getHashId();
$user->getHashIdInput();

User::encodeHashId(123);
User::decodeHashId($user->hash_id);
```

`getHashId()` always returns the hashed representation when the model has a source value. `getHashIdInput()` follows `hashid.enabled` and is the safer choice for identifiers you send to a client and expect back in a request.

### Get the Public ID of a `BelongsTo` Relation

When an article already has its author's foreign key, use the author's Hashids settings to format that key without querying for the author:

```php
$authorId = $article->getRelatedHashIdInput('author');
```

For convenient attribute access, add an Eloquent accessor to `Article`:

```php
public function getAuthorHashIdInputAttribute(): int|string|null
{
    return $this->getRelatedHashIdInput('author');
}
```

You can then read `$article->author_hash_id_input`. The accessor uses the current foreign key even when `author` is already loaded. A null key returns `null`. An integer key returns a hash ID string when `hashid.enabled` is `true` and the integer when it is `false`.

Both models use `HasHashId`. The foreign key may have a custom name, and the related column must match the author's Hashids source column. Add an Eloquent integer cast such as `'writer_id' => 'integer'` if your driver returns the foreign key as a string. Invalid relation definitions raise `InvalidArgumentException`. The application handles existence and authorization checks.

Declare a `BelongsTo` return type on the relation method so the package can verify the method before calling it. A generic Eloquent `Relation` declaration also works when the method returns a non-polymorphic `BelongsTo`.

To customize the public format for both model and related IDs, override `protected static function formatHashIdInputValue(int $key): int|string|null` on the target model. Existing `getHashIdInput()` overrides receive an in-memory target model with the referenced ID set as both the current and original value. Custom formatting for a related ID should depend only on that value and the model's settings.

The package shares relation definitions and encoder settings for one Laravel request or queue job. Relations registered with `resolveRelationUsing()` are resolved on each call. If a relation method selects its keys or target from the source model's attributes, override `shouldCacheRelatedHashIdRelation(string $relation): bool` to return `false` for that relation. If a model's Hashids column or salt can change during the same request or job, override its static `shouldCacheHashIdSettings(): bool` to return `false`.

### Find Models By Hash ID

```php
User::findByHashId($hashId);
User::findOrFailByHashId($hashId);
User::findManyByHashId([$firstHashId, $secondHashId]);
User::findOrByHashId($hashId, fn () => null);
User::findOrNewByHashId($hashId);
```

### Find Models By External Input

Use these helpers when the value comes from a request, route or another external input and should follow the `hashid.enabled` config:

```php
User::findByHashIdInput($value);
User::findOrFailByHashIdInput($value);
User::findManyByHashIdInput([$firstValue, $secondValue]);
```

When `hashid.enabled` is `true`, the input is decoded as a hash ID. When it is `false`, the input is resolved as a plain numeric value.

For symmetry, send values out with `getHashIdInput()`:

```php
return [
    'id' => $user->getHashIdInput(),
];
```

### Query Builder Helpers

```php
User::query()->whereHashId($hashId)->first();
User::query()->whereHashIdNot($hashId)->get();

User::query()->whereHashIds([$firstHashId, $secondHashId])->get();
User::query()->whereHashIdsNot([$firstHashId, $secondHashId])->get();

User::query()->whereHashIdInput($value)->first();
User::query()->whereHashIdInputNot($value)->get();

User::query()->whereHashIdInputs([$firstValue, $secondValue])->get();
User::query()->whereHashIdInputsNot([$firstValue, $secondValue])->get();
```

## Route Model Binding

If you want route model binding to work with hash IDs, add `HasHashIdRouting`:

```php
<?php

namespace App\Models;

use Atldays\HashIds\Concerns\HasHashId;
use Atldays\HashIds\Concerns\HasHashIdRouting;
use Illuminate\Database\Eloquent\Model;

class User extends Model
{
    use HasHashId;
    use HasHashIdRouting;
}
```

Then standard Laravel route model binding works:

```php
// GET /users/jR8k2PqL

Route::get('/users/{user}', function (User $user) {
    return $user;
})->name('users.show');
```

And route generation also uses the hash ID:

```php
route('users.show', $user);
```

## Validation

The package provides two rules:

- `HashId` — validates that the value is a valid hash ID
- `HashIdExists` — validates that the hash ID is valid and the model exists

### Single Value

```php
use App\Models\User;
use Atldays\HashIds\Rules\HashId;
use Atldays\HashIds\Rules\HashIdExists;

$request->validate([
    'user' => ['required', new HashId(User::class)],
    'existing_user' => ['required', new HashIdExists(User::class)],
]);
```

### Arrays

```php
$request->validate([
    'users' => ['required', 'array', new HashId(User::class)],
    'existing_users' => ['required', 'array', new HashIdExists(User::class)],
]);
```

The rules are `nullable`-friendly by design, so they work naturally with Laravel rules like `required` and `nullable`.

Validation messages are translated through the package translation files, and you can override them in your application the same way you override other Laravel package translations.

First publish the package translations:

```bash
php artisan vendor:publish --tag=hashids-translations
```

Example:

```php
// lang/vendor/laravel-hashids/en/validation.php

return [
    'hash_id' => 'The :attribute must be a valid hash ID.',
    'hash_ids' => 'The :attribute must contain only valid hash IDs.',
    'hash_id_exists' => 'The selected :attribute is invalid.',
    'hash_ids_exist' => 'One or more selected :attribute values are invalid.',
];
```

## Form Requests

For API-heavy projects, `FormRequest` integration is one of the most useful parts of the package.

It lets you accept hash IDs from the outside world, validate them, and then work with plain numeric values or resolved models inside your request and controllers.

Use the `InteractsWithHashIds` trait:

```php
<?php

namespace App\Http\Requests;

use App\Models\Post;
use App\Models\User;
use Atldays\HashIds\Http\Attributes\HashIdField;
use Atldays\HashIds\Http\Concerns\InteractsWithHashIds;
use Atldays\HashIds\Rules\HashId;
use Illuminate\Foundation\Http\FormRequest;

#[HashIdField('posts', Post::class)]
class IndexPostsRequest extends FormRequest
{
    use InteractsWithHashIds;

    protected array $hashIdFields = [
        'author' => User::class,
    ];

    public function rules(): array
    {
        return [
            'author' => ['nullable', new HashId(User::class)],
            'posts' => ['nullable', 'array', new HashId(Post::class)],
        ];
    }
}
```

After validation:

- `author` becomes an integer model value
- `posts` becomes an array of integer model values

### Resolve Models From Request Fields

```php
$author = $request->hashedModel('author');
$author = $request->hashedModelOrFail('author');
$posts = $request->hashedModels('posts');
```

### Dot Notation And Wildcards

The request layer supports nested fields:

```php
protected array $hashIdFields = [
    'filters.author' => User::class,
    'items.*.users' => User::class,
];
```

And then:

```php
$request->hashedModel('filters.author');
$request->hashedModels('items.0.users');
```

## Serialized Output

If you want your model to expose hash IDs in serialized output, add `SerializesHashId`:

```php
<?php

namespace App\Models;

use Atldays\HashIds\Concerns\HasHashId;
use Atldays\HashIds\Concerns\SerializesHashId;
use Illuminate\Database\Eloquent\Model;

class User extends Model
{
    use HasHashId;
    use SerializesHashId;
}
```

When `hashid.enabled` is `true`, the source column used by the model is replaced in serialized output:

```php
$user->toArray();
```

Instead of:

```json
{
  "id": 123,
  "name": "Alice"
}
```

you get:

```json
{
  "id": "jR8k2PqL",
  "name": "Alice"
}
```

When `hashid.enabled` is `false`, serialization stays plain and returns numeric values.

## Model Attributes

The package supports PHP attributes for model configuration.

### Custom Source Column

```php
use Atldays\HashIds\Attributes\HashIdColumn;

#[HashIdColumn('public_id')]
class User extends Model
{
    use HasHashId;
}
```

### Custom Salt

```php
use Atldays\HashIds\Attributes\HashIdSalt;

#[HashIdSalt('custom-user-salt')]
class User extends Model
{
    use HasHashId;
}
```

### Salt From Class Name

```php
use Atldays\HashIds\Attributes\HashIdSaltFromClass;

#[HashIdSaltFromClass]
class User extends Model
{
    use HasHashId;
}
```

### Salt From Table Name

```php
use Atldays\HashIds\Attributes\HashIdSaltFromTable;

#[HashIdSaltFromTable]
class User extends Model
{
    use HasHashId;
}
```

### Trait-Level Defaults

Attributes can also live on traits, which is useful when you want shared behavior across multiple models.

Model-level attributes still take priority over trait-level attributes.

## Legacy And Custom Salt Mapping

If you need to support old salts, old namespaces or legacy model mappings, use `HashIdRegistry`.

Example:

```php
use App\Models\User;
use Atldays\HashIds\HashIdRegistry;

HashIdRegistry::make('App\\Old\\Models\\User', User::class);
```

This is especially useful when you moved models between namespaces or repositories but still need old hash IDs to keep working.

The first encoder resolved for a registry key wins. Register the legacy salt before encoding the first ID for that model when the mapping should select the encoder.

Looking up a model that uses `HasHashId` with `HashIdRegistry::make(User::class)` uses the model's own Hashids settings, even before its first ID is encoded. The automatic encoder stays scoped to the request or job. Passing a salt and a model key explicitly retains the mapping across scopes.

## Artisan Commands

The package provides model-aware commands:

```bash
php artisan hashid:encode "App\\Models\\User" 123
php artisan hashid:decode "App\\Models\\User" jR8k2PqL
```

These commands use the model's own hash ID configuration, including its salt logic.

## Configuration

```php
return [
    'enabled' => (bool) env('HASH_ID_ENABLED', !env('APP_DEBUG')),
    'salt' => env('HASH_ID_SALT', 'secret-salt'),
    'length' => (int) env('HASH_ID_LENGTH', 12),
    'alphabet' => env('HASH_ID_ALPHABET', 'abcdefghjklmnopqrstuvwxyzABCDEFGHJKLMNOPQRSTUVWXYZ234567890'),
];
```

### `enabled`

Controls the package's external behavior.

When enabled, the package uses hash IDs in:

- route model binding
- validation
- request decoding
- serialized output

When disabled, those integrations use plain numeric values instead.

### `salt`

Default salt for the core `HashId` service.

### `length`

The generated hash ID length.

### `alphabet`

The alphabet passed to the underlying `hashids/hashids` encoder.

## Core `HashId` Service

If you need the low-level service directly, you can use the `HashId` facade:

```php
use Atldays\HashIds\Facades\HashId;

$encoded = HashId::encode(123);
$decoded = HashId::decode($encoded);
```

If you need a custom runtime configuration, you can create a configured `HashId` instance directly:

```php
use Atldays\HashIds\HashId;

$hashId = HashId::make(
    salt: 'custom-salt',
    length: 16,
    alphabet: 'abcdefghijklmnopqrstuvwxyz1234567890',
);
```

You can also override only the values you need:

```php
$hashId = HashId::make(salt: 'custom-salt');
```

## Local Development

Install dependencies in the same Docker-based environment used by the project:

```bash
./bin/docker-php "composer update --prefer-dist --no-interaction"
```

Run formatting and tests:

```bash
./bin/docker-php "vendor/bin/pint --test"
./bin/docker-php "composer test"
```
