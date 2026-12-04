<?php

namespace Atldays\HashIds\Tests\Concerns;

use Atldays\HashIds\Attributes\HashIdSalt;
use Atldays\HashIds\Concerns\HasHashId;
use Atldays\HashIds\HashId;
use Atldays\HashIds\HashIdModelCache;
use Atldays\HashIds\HashIdRegistry;
use Atldays\HashIds\HashIdVault;
use Atldays\HashIds\Tests\Fixtures\Models\TestUser;
use Atldays\HashIds\Tests\Fixtures\Models\TestUserByPublicId;
use Atldays\HashIds\Tests\Fixtures\Models\TestUserWithoutHashId;
use Atldays\HashIds\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

class RelatedHashIdTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        HashIdArticle::$relationCalls = [];
        HashIdAuthor::$salt = 'author-salt';
        HashIdAuthor::$column = 'public_id';
        HashIdAuthor::$columnResolutions = 0;
        HashIdAuthor::$saltResolutions = 0;
        HashIdAuthor::$cacheSettings = true;
    }

    public function test_it_formats_the_current_foreign_key_with_the_related_model_settings_without_queries(): void
    {
        config()->set('hashid.enabled', true);
        Schema::table('test_users', function ($table) {
            $table->unsignedBigInteger('writer_public_id')->nullable();
        });

        $author = HashIdAuthor::query()->create(['name' => 'Author', 'public_id' => 42]);
        $nextAuthor = HashIdAuthor::query()->create(['name' => 'Next author', 'public_id' => 84]);
        $article = HashIdArticle::query()->create(['name' => 'Article', 'writer_public_id' => 42]);
        $withAuthor = HashIdArticle::with('author')->findOrFail($article->getKey());
        $expected = $author->getHashIdInput();
        $nextExpected = $nextAuthor->getHashIdInput();

        DB::enableQueryLog();

        $this->assertIsString($expected);
        $this->assertNotSame(HashIdArticle::encodeHashId(42), $expected);
        $this->assertSame($expected, $article->getRelatedHashIdInput('author'));
        $this->assertFalse($article->relationLoaded('author'));
        $this->assertTrue($withAuthor->relationLoaded('author'));
        $this->assertSame($expected, $withAuthor->getRelatedHashIdInput('author'));
        $this->assertSame($expected, $withAuthor->author_hash_id_input);

        $withAuthor->writer_public_id = '84';
        $this->assertSame($nextExpected, $withAuthor->getRelatedHashIdInput('author'));
        $this->assertSame(42, $withAuthor->getRelation('author')->public_id);

        config()->set('hashid.enabled', false);
        $this->assertSame(84, $withAuthor->getRelatedHashIdInput('author'));
        config()->set('hashid.enabled', true);
        $this->assertSame($nextExpected, $withAuthor->getRelatedHashIdInput('author'));

        $withAuthor->writer_public_id = null;
        $this->assertNull($withAuthor->getRelatedHashIdInput('author'));
        $this->assertNull((new HashIdArticle)->getRelatedHashIdInput('author'));
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_it_resolves_each_relation_once_and_reuses_the_target_settings_across_relations(): void
    {
        config()->set('hashid.enabled', true);
        $expectedEncoder = HashId::make(salt: HashIdAuthor::$salt);
        $encoderResolutions = 0;
        $this->app->resolving(HashId::class, static function () use (&$encoderResolutions): void {
            $encoderResolutions++;
        });

        DB::enableQueryLog();

        foreach (range(1, 100) as $key) {
            $article = new HashIdArticle(['writer_public_id' => $key]);
            $this->assertSame($expectedEncoder->encode($key), $article->getRelatedHashIdInput('author'));
        }

        $article = new HashIdArticle(['editor_public_id' => 101]);
        $this->assertSame($expectedEncoder->encode(101), $article->getRelatedHashIdInput('editor'));
        $this->assertSame($expectedEncoder->encode(101), $article->getRelatedHashIdInput('editor'));
        $this->assertSame(['author' => 1, 'editor' => 1], HashIdArticle::$relationCalls);
        $this->assertSame(1, HashIdAuthor::$columnResolutions);
        $this->assertSame(1, HashIdAuthor::$saltResolutions);
        $this->assertSame(1, $encoderResolutions);
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_it_resolves_fresh_metadata_and_encoder_after_the_laravel_scope_is_reset(): void
    {
        config()->set('hashid.enabled', true);
        $firstCache = $this->app->make(HashIdModelCache::class);
        $first = (new HashIdArticle(['writer_public_id' => 42]))->getRelatedHashIdInput('author');
        $firstEncoder = $firstCache->getEncoder(HashIdAuthor::class);
        $this->assertInstanceOf(HashId::class, $firstEncoder);
        $this->assertSame($firstEncoder->encode(42), $first);

        $this->app->forgetScopedInstances();
        HashIdAuthor::$salt = 'next-request-salt';

        $this->assertNotSame($firstCache, $this->app->make(HashIdModelCache::class));
        $second = (new HashIdArticle(['writer_public_id' => 84]))->getRelatedHashIdInput('author');
        $this->assertSame(HashId::make(salt: HashIdAuthor::$salt)->encode(84), $second);
        $this->assertNotSame($firstEncoder->encode(84), $second);
        $this->assertSame(84, HashIdAuthor::decodeHashId($second));
        $this->assertSame(['author' => 2], HashIdArticle::$relationCalls);
        $this->assertSame(2, HashIdAuthor::$columnResolutions);
        $this->assertSame(2, HashIdAuthor::$saltResolutions);
    }

    public function test_it_preserves_explicit_registry_mappings_across_scopes(): void
    {
        config()->set('hashid.enabled', true);
        $legacyEncoder = HashIdRegistry::make('legacy-author-salt', HashIdAuthor::class);
        $expected = $legacyEncoder->encode(42);
        $article = new HashIdArticle(['writer_public_id' => 42]);

        $this->assertSame($expected, $article->getRelatedHashIdInput('author'));
        $this->app->forgetScopedInstances();

        $this->assertSame($legacyEncoder, HashIdRegistry::make(HashIdAuthor::class));
        $this->assertSame($expected, $article->getRelatedHashIdInput('author'));
        $this->assertSame($expected, HashIdAuthor::encodeHashId(42));
        $this->assertSame(42, HashIdAuthor::decodeHashId($expected));
    }

    public function test_a_registry_lookup_keeps_the_model_encoder_scoped(): void
    {
        $first = HashIdAuthor::encodeHashId(42);
        $firstEncoder = $this->app->make(HashIdModelCache::class)->getEncoder(HashIdAuthor::class);
        $this->assertInstanceOf(HashId::class, $firstEncoder);
        $this->assertSame($firstEncoder, HashIdRegistry::make(HashIdAuthor::class));

        $this->app->forgetScopedInstances();
        HashIdAuthor::$salt = 'next-request-salt';
        $second = HashIdAuthor::encodeHashId(42);

        $this->assertSame(HashId::make(salt: HashIdAuthor::$salt)->encode(42), $second);
        $this->assertNotSame($first, $second);
        $this->assertNotSame($firstEncoder, HashIdRegistry::make(HashIdAuthor::class));
    }

    public function test_a_registry_lookup_resolves_model_settings_before_the_model_encodes_an_id(): void
    {
        $first = HashIdAuthor::encodeHashId(42);
        $this->app->forgetScopedInstances();
        HashIdAuthor::$salt = 'registry-first-salt';

        $encoder = HashIdRegistry::make(HashIdAuthor::class);
        $expected = HashId::make(salt: HashIdAuthor::$salt)->encode(42);
        $this->assertSame($expected, $encoder->encode(42));
        $this->assertSame($expected, HashIdAuthor::encodeHashId(42));
        $this->assertSame($encoder, $this->app->make(HashIdModelCache::class)->getEncoder(HashIdAuthor::class));
        $this->assertNotSame($first, $expected);
        $this->assertSame(2, HashIdAuthor::$saltResolutions);

        $this->app->forgetScopedInstances();
        HashIdAuthor::$salt = 'following-request-salt';

        $this->assertSame(HashId::make(salt: HashIdAuthor::$salt)->encode(42), HashIdAuthor::encodeHashId(42));
        $this->assertNotSame($encoder, HashIdRegistry::make(HashIdAuthor::class));
        $this->assertSame(3, HashIdAuthor::$saltResolutions);
    }

    public function test_a_registry_lookup_honors_uncached_model_settings(): void
    {
        HashIdAuthor::$cacheSettings = false;
        $firstEncoder = HashIdRegistry::make(HashIdAuthor::class);
        $this->assertSame(HashId::make(salt: HashIdAuthor::$salt)->encode(42), $firstEncoder->encode(42));

        HashIdAuthor::$salt = 'different-salt';
        $secondEncoder = HashIdRegistry::make(HashIdAuthor::class);

        $this->assertNotSame($firstEncoder, $secondEncoder);
        $this->assertSame(HashIdAuthor::encodeHashId(42), $secondEncoder->encode(42));
        $this->assertNull($this->app->make(HashIdModelCache::class)->getEncoder(HashIdAuthor::class));
    }

    public function test_the_registry_can_resolve_a_model_with_a_private_salt_method(): void
    {
        $encoder = HashIdRegistry::make(HashIdAuthorWithPrivateSalt::class);
        $expected = HashId::make(salt: 'private-author-salt')->encode(42);

        $this->assertSame($expected, $encoder->encode(42));
        $this->assertSame($expected, HashIdAuthorWithPrivateSalt::encodeHashId(42));
    }

    public function test_it_preserves_the_first_encoder_when_a_mapping_is_registered_after_model_encoding(): void
    {
        config()->set('hashid.enabled', true);
        $original = HashIdAuthor::encodeHashId(42);
        $encoder = HashIdRegistry::make('late-legacy-author-salt', HashIdAuthor::class);
        $this->assertSame($original, $encoder->encode(42));

        $this->app->forgetScopedInstances();
        HashIdAuthor::$salt = 'next-request-salt';

        $this->assertSame($encoder, HashIdRegistry::make(HashIdAuthor::class));
        $this->assertSame($original, HashIdAuthor::encodeHashId(42));
        $this->assertSame(42, HashIdAuthor::decodeHashId($original));
        $this->assertSame($original, (new HashIdArticle(['writer_public_id' => 42]))->getRelatedHashIdInput('author'));
    }

    public function test_request_container_clones_share_explicit_registry_mappings(): void
    {
        $firstRequest = clone $this->app;
        $secondRequest = clone $this->app;
        $encoder = $firstRequest->make(HashIdVault::class)->make('legacy-author-salt', HashIdAuthor::class);

        $this->assertSame($encoder, $secondRequest->make(HashIdVault::class)->make(HashIdAuthor::class));
    }

    public function test_it_uses_the_same_formatter_for_model_and_related_input(): void
    {
        config()->set('hashid.enabled', true);
        $author = new HashIdAuthorWithFormatter(['public_id' => 42]);
        $article = new HashIdArticle(['writer_public_id' => 42]);

        DB::enableQueryLog();

        $expected = 'formatted-' . HashIdAuthorWithFormatter::encodeHashId(42);
        $this->assertSame($expected, $author->getHashIdInput());
        $this->assertSame($expected, $article->getRelatedHashIdInput('formattedAuthor'));

        config()->set('hashid.enabled', false);
        $this->assertSame(42, $author->getHashIdInput());
        $this->assertSame(42, $article->getRelatedHashIdInput('formattedAuthor'));
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_it_honors_existing_related_model_input_getter_overrides(): void
    {
        config()->set('hashid.enabled', true);
        $author = (new HashIdAuthorWithInputGetter)->setRawAttributes(['public_id' => 42], true);
        $article = new HashIdArticle(['writer_public_id' => 42]);

        DB::enableQueryLog();

        $expected = 'legacy-42-' . HashIdAuthorWithInputGetter::encodeHashId(42);
        $this->assertSame($expected, $author->getHashIdInput());
        HashIdAuthor::$columnResolutions = 0;

        $this->assertSame($expected, $article->getRelatedHashIdInput('authorWithInputGetter'));

        $article->writer_public_id = 84;
        $this->assertSame('legacy-84-' . HashIdAuthorWithInputGetter::encodeHashId(84), $article->getRelatedHashIdInput('authorWithInputGetter'));

        config()->set('hashid.enabled', false);
        $this->assertSame(84, $article->getRelatedHashIdInput('authorWithInputGetter'));
        $this->assertSame(1, HashIdAuthor::$columnResolutions);
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_it_resolves_instance_dependent_and_registered_dynamic_relations_for_each_call(): void
    {
        $resolverCalls = 0;
        HashIdArticle::resolveRelationUsing('dynamicAuthor', static function (HashIdArticle $article) use (&$resolverCalls): BelongsTo {
            $resolverCalls++;

            return $article->contextualAuthor();
        });

        $writer = new HashIdArticle(['writer_public_id' => 42, 'editor_public_id' => 84]);
        $editor = new HashIdArticle(['writer_public_id' => 42, 'editor_public_id' => 84, 'use_editor' => true]);

        DB::enableQueryLog();

        $this->assertSame(42, $writer->getRelatedHashIdInput('contextualAuthor'));
        $this->assertSame(84, $editor->getRelatedHashIdInput('contextualAuthor'));
        $this->assertSame(42, $writer->getRelatedHashIdInput('dynamicAuthor'));
        $this->assertSame(84, $editor->getRelatedHashIdInput('dynamicAuthor'));
        $this->assertSame(2, $resolverCalls);
        $this->assertSame(1, HashIdAuthor::$columnResolutions);
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_it_resolves_context_dependent_hashids_settings_without_caching_them(): void
    {
        config()->set('hashid.enabled', true);
        HashIdAuthor::$cacheSettings = false;
        $article = new HashIdArticle(['writer_public_id' => 42]);
        $first = $article->getRelatedHashIdInput('author');

        HashIdAuthor::$salt = 'context-salt';

        $second = $article->getRelatedHashIdInput('author');
        $this->assertNotSame($first, $second);
        $this->assertSame(HashId::make(salt: 'context-salt')->encode(42), $second);
        $this->assertSame($second, HashIdAuthor::encodeHashId(42));

        HashIdAuthor::$column = 'id';

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('public_id`, but the Hashids column is `id`');

        $article->getRelatedHashIdInput('author');
    }

    public function test_it_rejects_unknown_and_unsupported_relation_definitions_without_queries(): void
    {
        $article = new HashIdArticle;
        $invalidRelations = [
            'unknownAuthor' => 'Unknown relation',
            'delete' => 'Unknown relation',
            'articles' => 'non-polymorphic BelongsTo',
            'subject' => 'non-polymorphic BelongsTo',
            'ordinaryMethod' => 'must declare',
            'untypedMethod' => 'must declare',
            'plainAuthor' => 'which must use the',
            'wrongKeyAuthor' => 'id`, but the Hashids column is `public_id`',
        ];

        DB::enableQueryLog();

        foreach ($invalidRelations as $name => $reason) {
            try {
                $article->getRelatedHashIdInput($name);
                $this->fail("Expected an invalid relation exception for $name.");
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString(HashIdArticle::class . '::' . $name, $exception->getMessage());
                $this->assertStringContainsString($reason, $exception->getMessage());
            }
        }

        $this->assertSame(0, $article->ordinaryMethodCalls);
        $this->assertSame([], DB::getQueryLog());
    }
}

#[HashIdSalt('article-salt')]
class HashIdArticle extends TestUser
{
    public static array $relationCalls = [];

    public int $ordinaryMethodCalls = 0;

    protected $casts = ['writer_public_id' => 'integer', 'editor_public_id' => 'integer'];

    public function author(): BelongsTo
    {
        self::$relationCalls['author'] = (self::$relationCalls['author'] ?? 0) + 1;

        return $this->belongsTo(HashIdAuthor::class, 'writer_public_id', 'public_id');
    }

    public function editor(): BelongsTo
    {
        self::$relationCalls['editor'] = (self::$relationCalls['editor'] ?? 0) + 1;

        return $this->belongsTo(HashIdAuthor::class, 'editor_public_id', 'public_id');
    }

    public function contextualAuthor(): BelongsTo
    {
        $column = $this->use_editor ? 'editor_public_id' : 'writer_public_id';

        return $this->belongsTo(HashIdAuthor::class, $column, 'public_id');
    }

    public function getAuthorHashIdInputAttribute(): int|string|null
    {
        return $this->getRelatedHashIdInput('author');
    }

    public function formattedAuthor(): BelongsTo
    {
        return $this->belongsTo(HashIdAuthorWithFormatter::class, 'writer_public_id', 'public_id');
    }

    public function authorWithInputGetter(): BelongsTo
    {
        return $this->belongsTo(HashIdAuthorWithInputGetter::class, 'writer_public_id', 'public_id');
    }

    public function ordinaryMethod(): string
    {
        $this->ordinaryMethodCalls++;

        return 'side effect';
    }

    public function untypedMethod()
    {
        $this->ordinaryMethodCalls++;
    }

    public function articles(): HasMany
    {
        return $this->hasMany(self::class, 'writer_public_id');
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    public function plainAuthor(): BelongsTo
    {
        return $this->belongsTo(TestUserWithoutHashId::class, 'writer_public_id');
    }

    public function wrongKeyAuthor(): BelongsTo
    {
        return $this->belongsTo(HashIdAuthor::class, 'writer_public_id');
    }

    protected function shouldCacheRelatedHashIdRelation(string $relation): bool
    {
        return $relation !== 'contextualAuthor';
    }
}

class HashIdAuthor extends TestUserByPublicId
{
    public static string $salt;

    public static string $column;

    public static int $columnResolutions;

    public static int $saltResolutions;

    public static bool $cacheSettings;

    protected $casts = ['public_id' => 'integer'];

    public static function getHashIdSalt(): string
    {
        self::$saltResolutions++;

        return self::$salt;
    }

    protected static function getHashIdColumn(): string
    {
        self::$columnResolutions++;

        return self::$column;
    }

    protected static function shouldCacheHashIdSettings(): bool
    {
        return self::$cacheSettings;
    }
}

class HashIdAuthorWithFormatter extends HashIdAuthor
{
    protected static function formatHashIdInputValue(int $key): int|string|null
    {
        $value = parent::formatHashIdInputValue($key);

        return is_string($value) ? 'formatted-' . $value : $value;
    }
}

class HashIdAuthorWithInputGetter extends HashIdAuthor
{
    public function getHashIdInput(): int|string|null
    {
        $value = parent::getHashIdInput();

        return is_string($value) ? 'legacy-' . $this->getRawOriginal('public_id') . '-' . $value : $value;
    }
}

class HashIdAuthorWithPrivateSalt extends Model
{
    use HasHashId;

    private static function getHashIdSalt(): string
    {
        return 'private-author-salt';
    }
}
