<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use RoundlyConsulting\PackageToolkit\Enums\KeyType;
use RoundlyConsulting\Posts\DataTransferObjects\CreatePostData;
use RoundlyConsulting\Posts\DataTransferObjects\CreatePostTranslationData;
use RoundlyConsulting\Posts\DataTransferObjects\SeoData;
use RoundlyConsulting\Posts\Enums\PostStatus;
use RoundlyConsulting\Posts\Events\PostArchived;
use RoundlyConsulting\Posts\Events\PostDrafted;
use RoundlyConsulting\Posts\Events\PostPublished;
use RoundlyConsulting\Posts\Events\PostScheduled;
use RoundlyConsulting\Posts\Exceptions\InvalidCategoryParentException;
use RoundlyConsulting\Posts\Exceptions\InvalidPostStatusTransitionException;
use RoundlyConsulting\Posts\Facades\Posts;
use RoundlyConsulting\Posts\Models\Category;
use RoundlyConsulting\Posts\Models\Post;
use RoundlyConsulting\Posts\Models\Tag;
use RoundlyConsulting\Posts\Support\ContentMediaRenderer;
use RoundlyConsulting\Posts\Tests\Support\AuthorTestModel;
use RoundlyConsulting\Posts\Tests\Support\ReaderTestModel;
use RoundlyConsulting\Reports\Facades\Reports;

/*
 * The contract fixtures the Rust twin (posts-for-rust-laravel) copies byte-identical: the posts
 * tables' SQLite schema (slug indexes for `en` + `sk`); the text rules (inline media tokens,
 * translation fallback, generated slugs) and every exception message; and a fixed scenario's
 * stored rows, events, lifecycle, scopes, SEO, JSON-LD and rendered tags. Post, category and tag
 * ids are relative to the scenario's first row of each (1-based); the author is stored under the
 * morph name `AuthorTestModel`, which the Rust twin's fixture model uses. JSON columns are
 * compared decoded. Run with POSTS_WRITE_CONTRACT=1 to rewrite them. Only bigint keys on SQLite
 * produce them.
 */

function postsContract(string $name, string $actual): void
{
    $path = __DIR__.'/../Fixtures/contract/'.$name;

    if (getenv('POSTS_WRITE_CONTRACT') === '1') {
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $actual);
    }

    expect($actual)->toBe((string) file_get_contents($path), "contract fixture [{$name}]");
}

/** @param array<mixed> $value */
function postsContractJson(array $value): string
{
    return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
}

/** The message of the exception `$call` throws. */
function postsContractError(Closure $call): string
{
    try {
        $call();
    } catch (Throwable $e) {
        return $e->getMessage();
    }

    throw new LogicException('Expected the call to throw.');
}

beforeEach(function (): void {
    if (Schema::getConnection()->getDriverName() !== 'sqlite'
        || KeyType::fromConfig('posts.primary_key_type') !== KeyType::BigInt
        || KeyType::fromConfig('posts.key_type') !== KeyType::BigInt) {
        $this->markTestSkipped('The contract fixtures come from SQLite with bigint keys.');
    }

    Relation::morphMap(['AuthorTestModel' => AuthorTestModel::class]);
});

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
    App::setLocale('en');
    Relation::morphMap([], false);
});

it('matches the schema contract fixture', function (): void {
    $tables = [];

    foreach (['posts', 'post_categories', 'category_post', 'post_tags', 'post_tag'] as $table) {
        $indexes = array_map(static fn (array $index): array => [
            'name' => $index['name'],
            'columns' => $index['columns'],
            'unique' => (bool) $index['unique'],
            'primary' => (bool) $index['primary'],
        ], Schema::getIndexes($table));
        usort($indexes, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        $foreignKeys = array_map(static fn (array $key): array => [
            'columns' => $key['columns'],
            'foreign_table' => $key['foreign_table'],
            'foreign_columns' => $key['foreign_columns'],
            'on_update' => strtolower((string) $key['on_update']),
            'on_delete' => strtolower((string) $key['on_delete']),
        ], Schema::getForeignKeys($table));

        $tables[$table] = [
            'columns' => array_map(static fn (array $column): array => [
                'name' => $column['name'],
                'type' => strtolower((string) $column['type']),
                'nullable' => (bool) $column['nullable'],
                'default' => $column['default'],
                'auto_increment' => (bool) $column['auto_increment'],
            ], Schema::getColumns($table)),
            'indexes' => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }

    postsContract('schema.sqlite.json', postsContractJson($tables));
});

it('matches the text contract fixture', function (): void {
    CarbonImmutable::setTestNow('2026-09-28 12:00:00');

    // Inline tokens, rendered against a post with no content media: every token resolves to
    // nothing.
    $uuid = '0a1b2c3d-4e5f-4a6b-8c7d-9e0f1a2b3c4d';
    $other = 'ABCDEF01-2345-6789-ABCD-EF0123456789';
    $body = "<p>See [media:{$uuid}] and [media:{$uuid}|thumb], [media:{$other}|x-1_2], not [media:123] nor [media:{$uuid}|bad variant] or [media:{$uuid}|].</p>";
    $renderer = app(ContentMediaRenderer::class);
    $tokenPost = Post::factory()->create(['content' => ['en' => $body]]);

    $rendering = ['uuids' => $renderer->extractUuids($body)];

    foreach (['strip', 'keep'] as $onMissing) {
        config()->set('posts.media.inline.on_missing', $onMissing);
        $rendering[$onMissing] = $tokenPost->renderContent()->toHtml();
    }

    config()->set('posts.media.inline.enabled', false);
    $rendering['disabled'] = $tokenPost->renderContent()->toHtml();
    config()->set('posts.media.inline.enabled', true);
    config()->set('posts.media.inline.on_missing', 'strip');

    // The translation fallback chain.
    $translated = new Post;
    $translated->title = ['sk' => 'Ahoj', 'de' => 'Hallo', 'aa' => ''];
    $translations = [
        'sk' => $translated->getTranslation('title', 'sk'),
        'en' => $translated->getTranslation('title', 'en'),
        'en_without_fallback' => $translated->getTranslation('title', 'en', false),
        'aa' => $translated->getTranslation('title', 'aa'),
    ];
    config()->set('posts.locales.fallback', 'sk');
    $translations['en_posts_fallback_sk'] = $translated->getTranslation('title', 'en');
    config()->set('translatable.fallback_locale', 'de');
    $translations['en_translatable_fallback_de'] = $translated->getTranslation('title', 'en');
    config()->set('translatable.fallback_locale', null);
    config()->set('posts.locales.fallback', null);
    $translated->title = ['en' => 'Hello', 'sk' => 'Ahoj'];
    $translations['fallback_en'] = $translated->getTranslation('title', 'de');

    // Generated slugs, per locale, with collisions (trashed rows still hold theirs).
    $titles = [
        ['en' => 'Hello World', 'sk' => 'Ahoj svet'],
        ['en' => 'Hello World'],
        ['sk' => 'Ahoj svet'],
        ['en' => 'Žltý kôň & spol.', 'sk' => 'Žltý kôň & spol.'],
        ['en' => '   '],
        ['en' => 'Ünïcödé — ½ price!'],
    ];
    $slugs = [];

    foreach ($titles as $title) {
        $slugs[] = ['title' => $title, 'slug' => Post::factory()->create(['title' => $title])->slug];
    }

    $manual = Post::factory()->create(['title' => ['en' => 'Hello World'], 'slug' => ['en' => 'My Own  Slug!']]);
    $slugs[] = ['title' => ['en' => 'Hello World'], 'manual' => ['en' => 'My Own  Slug!'], 'slug' => $manual->slug];

    Post::query()->firstOrFail()->delete();
    $slugs[] = ['title' => ['en' => 'Hello World'], 'trashed_collision' => true, 'slug' => Post::factory()->create(['title' => ['en' => 'Hello World']])->slug];

    $taxonomy = [];

    foreach ([['en' => 'News', 'sk' => 'Správy'], ['en' => 'News'], ['sk' => 'Správy']] as $name) {
        $taxonomy[] = ['model' => 'category', 'name' => $name, 'slug' => Category::create(['name' => $name])->slug];
        $taxonomy[] = ['model' => 'tag', 'name' => $name, 'slug' => Tag::create(['name' => $name])->slug];
    }

    $seo = new SeoData(
        metaTitle: 'Meta',
        metaDescription: 'Description',
        canonical: 'https://example.com/a',
        ogTitle: 'OG',
        ogDescription: 'OG description',
        ogImage: 'https://example.com/a.png',
        ogType: 'website',
        twitterCard: 'summary',
        twitterSite: '@site',
        twitterCreator: '@creator',
        robots: 'noindex',
        ogSiteName: 'Site',
    );

    $fromBag = SeoData::fromBag(['canonical' => 'https://example.com', 'og_title' => '', 'og_image' => 5, 'robots' => 'index', 'unknown' => 'x'], 'T', null);

    $messages = [
        'archived_to_published' => InvalidPostStatusTransitionException::between(PostStatus::Archived, PostStatus::Published)->getMessage(),
        'archived_to_scheduled' => InvalidPostStatusTransitionException::between(PostStatus::Archived, PostStatus::Scheduled)->getMessage(),
        'scheduled_without_date' => InvalidPostStatusTransitionException::scheduledWithoutDate()->getMessage(),
        'would_cycle' => InvalidCategoryParentException::wouldCycle(tap(new Category, static fn (Category $category) => $category->id = 5), 7)->getMessage(),
    ];

    postsContract('text.json', postsContractJson([
        'rendering' => $rendering,
        'translations' => $translations,
        'slugs' => $slugs,
        'taxonomy' => $taxonomy,
        'seo' => ['to_bag' => $seo->toBag(), 'from_bag' => (array) $fromBag],
        'messages' => $messages,
    ]));
});

it('matches the wire contract fixture', function (): void {
    CarbonImmutable::setTestNow('2026-09-28 12:00:00');
    Carbon::setTestNow('2026-09-28 12:00:00');
    config()->set('reports.threshold', 2);

    $firstPost = null;
    $firstCategory = null;
    $firstTag = null;
    // The first row of each table anchors its relative ids.
    $relative = static function (?int &$first): Closure {
        return static function (mixed $key) use (&$first): ?int {
            if ($key === null) {
                return null;
            }

            $first ??= (int) $key;

            return (int) $key - $first + 1;
        };
    };
    $postId = $relative($firstPost);
    $categoryId = $relative($firstCategory);
    $tagId = $relative($firstTag);
    $ids = static fn (iterable $posts): array => array_values(array_map(
        static fn (Post $post): ?int => $postId($post->getKey()),
        Collection::make($posts)->sortBy('id')->all(),
    ));

    $events = [];

    foreach ([PostPublished::class, PostScheduled::class, PostArchived::class, PostDrafted::class] as $class) {
        Event::listen($class, static function (object $event) use (&$events, $postId, $class): void {
            $events[] = ['event' => class_basename($class), 'post' => $postId($event->postId)];
        });
    }

    $author = AuthorTestModel::create(['name' => 'Jane Doe']);
    $reader = ReaderTestModel::create(['name' => 'Ada']);

    $first = Posts::draft()
        ->title('en', 'Hello World')
        ->title('sk', 'Ahoj svet')
        ->perex('en', 'The intro.')
        ->content('en', '<p>Body & more</p>')
        ->by($author)
        ->tags(['php', 'laravel'])
        ->save();
    $postId($first->getKey());

    $second = Posts::draft()->title('en', 'Hello World')->perex('en', 'Second.')->publish();
    $third = Posts::draft()->title('en', 'Future plans')->schedule(now()->addDay());

    $fourth = Posts::create(new CreatePostData(
        translations: [
            new CreatePostTranslationData(locale: 'en', title: 'Guide <one>', slug: 'Custom Slug!', perex: 'Learn "it".', metaTitle: 'Guide meta'),
            new CreatePostTranslationData(locale: 'sk', title: 'Návod', perex: 'Nauč sa.'),
        ],
        status: PostStatus::Published,
        publishedAt: now()->subHour(),
        authorType: 'AuthorTestModel',
        authorId: $author->getKey(),
        seo: new SeoData(metaTitle: 'SEO title', canonical: 'https://example.com/guide', ogImage: 'https://cdn.example.com/guide.png', robots: 'noindex,follow'),
    ));

    $fifth = Posts::create(new CreatePostData(
        translations: [new CreatePostTranslationData(locale: 'en', title: 'Due soon')],
        status: PostStatus::Scheduled,
        publishedAt: now()->subMinute(),
    ));

    $sixth = Posts::create(new CreatePostData(
        translations: [new CreatePostTranslationData(locale: 'en', title: 'Moderated')],
        status: PostStatus::Published,
    ));

    $errors = [
        'scheduled_without_date' => postsContractError(static fn (): Post => Posts::create(new CreatePostData(translations: [], status: PostStatus::Scheduled))),
    ];

    $lifecycle = [];
    $step = static function (string $name, Post $post) use (&$lifecycle, $postId): void {
        $fresh = Post::withTrashed()->findOrFail($post->getKey());
        $lifecycle[] = [
            'step' => $name,
            'post' => $postId($post->getKey()),
            'status' => $fresh->status->value,
            'published_at' => $fresh->getRawOriginal('published_at'),
        ];
    };

    Posts::publish($first);
    $step('publish', $first);
    Carbon::setTestNow('2026-09-28 12:00:01');
    CarbonImmutable::setTestNow('2026-09-28 12:00:01');
    Posts::publish($first);
    $step('publish again', $first);
    Posts::archive($second);
    $step('archive', $second);
    Posts::archive($second);
    $step('archive again', $second);
    $errors['publish_archived'] = postsContractError(static fn (): Post => Posts::publish($second));
    $errors['schedule_archived'] = postsContractError(static fn (): Post => Posts::schedule($second, now()->addDay()));
    Posts::unpublish($second);
    $step('unpublish', $second);
    Posts::unpublish($second);
    $step('unpublish again', $second);
    Posts::schedule($third, now()->addDays(2));
    $step('reschedule', $third);
    $due = Posts::publishDue();
    $step('publish due', $fifth);
    $step('not due', $third);

    Posts::seo($first, new SeoData(metaTitle: 'Meta EN', ogType: 'website', twitterCreator: '@jane'));

    App::setLocale('sk');
    Posts::seo($fourth, new SeoData(metaDescription: 'Popis', canonical: 'https://example.com/sk/navod'));
    App::setLocale('en');

    $rust = Tag::create(['name' => ['en' => 'rust']]);
    Posts::syncTags($first, ['php', $rust, 'new tag']);
    $first->syncTags(['php', 'rust', 'Rust']);

    $tutorials = Category::create(['name' => ['en' => 'Tutorials', 'sk' => 'Návody']]);
    $categoryId($tutorials->getKey());
    $rustCategory = Category::create(['name' => ['en' => 'Rust'], 'parent_id' => $tutorials->getKey()]);
    $async = Category::create(['name' => ['en' => 'Async'], 'parent_id' => $rustCategory->getKey(), 'position' => 2]);
    $first->categories()->attach($rustCategory);
    $fourth->categories()->attach($tutorials);
    $errors['cycle'] = postsContractError(static fn (): bool => $tutorials->update(['parent_id' => $async->getKey()]));
    $errors['self_parent'] = postsContractError(static fn (): bool => $tutorials->update(['parent_id' => $tutorials->getKey()]));

    $tree = [
        'ancestors' => $async->ancestors()->map(static fn (Category $category): ?int => $categoryId($category->getKey()))->all(),
        'descendants' => $tutorials->fresh()?->descendants()->map(static fn (Category $category): ?int => $categoryId($category->getKey()))->all(),
    ];

    $tagFirst = Tag::query()->orderBy('id')->firstOrFail();
    $tagId($tagFirst->getKey());

    $scopes = [
        'published' => $ids(Posts::published()->get()),
        'draft' => $ids(Post::query()->draft()->get()),
        'scheduled' => $ids(Post::query()->scheduled()->get()),
        'archived' => $ids(Post::query()->archived()->get()),
        'in_category_rust' => $ids(Post::query()->inCategory('rust')->get()),
        'in_category_tutorials' => $ids(Post::query()->inCategory($tutorials)->get()),
        'in_category_navody_sk' => $ids(Post::query()->inCategory('navody')->get()),
        'with_tag_php' => $ids(Post::query()->withTag('php')->get()),
        'with_tag_rust' => $ids(Post::query()->withTag($rust)->get()),
        'find_by_slug' => $postId(Posts::findBySlug('ahoj-svet')?->getKey()),
        'find_by_slug_en_only' => $postId(Posts::findBySlug('ahoj-svet', 'en')?->getKey()),
        'find_by_slug_custom' => $postId(Posts::findBySlug('custom-slug')?->getKey()),
        'find_by_slug_second' => $postId(Posts::findBySlug('hello-world-2')?->getKey()),
    ];

    $tags = Tag::query()->orderBy('id')->get()->map(static fn (Tag $tag): array => [
        'id' => $tagId($tag->getKey()),
        'name' => $tag->name,
        'slug' => $tag->slug,
    ])->all();
    $firstTags = $first->tags()->orderBy('post_tags.id')->get()->map(static fn (Tag $tag): ?int => $tagId($tag->getKey()))->all();

    config()->set('posts.seo.site-name', 'The Blog');
    config()->set('posts.seo.twitter-site', '@blog');
    config()->set('posts.json-ld.publisher.name', 'Roundly & Co');
    config()->set('posts.json-ld.publisher.logo', 'https://example.com/logo.png');
    config()->set('posts.media.featured_fallback_url', 'https://example.com/fallback.png');

    $render = static function (Post $post): array {
        $post = Post::query()->findOrFail($post->getKey());
        $post->load(['tags', 'categories']);

        return [
            'seo' => (array) $post->seo(),
            'json_ld' => $post->toJsonLd(),
            'meta_tags' => $post->renderMetaTags()->toHtml(),
            'json_ld_tag' => $post->renderJsonLd()->toHtml(),
        ];
    };

    $rendered = ['first' => $render($first), 'fourth' => $render($fourth)];
    App::setLocale('sk');
    $rendered['fourth_sk'] = $render($fourth);
    App::setLocale('en');
    config()->set('posts.json-ld.type', 'Article');
    config()->set('posts.media.seo_og_image', false);
    $rendered['second_article'] = $render($second);

    // Moderation: an upheld report archives a published post; the threshold archives another.
    Reports::resolve(Reports::report($fourth)->by($reader)->for('spam')->create());
    Reports::report($sixth)->by($reader)->for('spam')->create();
    Reports::report($sixth)->by(ReaderTestModel::create(['name' => 'Bob']))->for('spam')->create();
    $step('report upheld', $fourth);
    $step('report threshold', $sixth);

    $sixth->delete();

    $rows = DB::table('posts')->orderBy('id')->get()->map(static fn (object $row): array => [
        'id' => $postId($row->id),
        'status' => $row->status,
        'published_at' => $row->published_at,
        'title' => json_decode((string) $row->title, true),
        'slug' => json_decode((string) $row->slug, true),
        'perex' => $row->perex === null ? null : json_decode((string) $row->perex, true),
        'content' => $row->content === null ? null : json_decode((string) $row->content, true),
        'meta_title' => $row->meta_title === null ? null : json_decode((string) $row->meta_title, true),
        'meta_description' => $row->meta_description === null ? null : json_decode((string) $row->meta_description, true),
        'seo' => $row->seo === null ? null : json_decode((string) $row->seo, true),
        'author_type' => $row->author_type,
        'author_id' => $row->author_id === null ? null : (int) $row->author_id - (int) $author->getKey() + 1,
        'created_at' => $row->created_at,
        'updated_at' => $row->updated_at,
        'deleted_at' => $row->deleted_at,
    ])->all();

    $categories = DB::table('post_categories')->orderBy('id')->get()->map(static fn (object $row): array => [
        'id' => $categoryId($row->id),
        'parent_id' => $categoryId($row->parent_id),
        'name' => json_decode((string) $row->name, true),
        'slug' => json_decode((string) $row->slug, true),
        'position' => (int) $row->position,
    ])->all();

    $pivots = [
        'category_post' => DB::table('category_post')->orderBy('post_id')->orderBy('category_id')->get()
            ->map(static fn (object $row): array => ['post_id' => $postId($row->post_id), 'category_id' => $categoryId($row->category_id), 'created_at' => $row->created_at])->all(),
        'post_tag' => DB::table('post_tag')->orderBy('post_id')->orderBy('tag_id')->get()
            ->map(static fn (object $row): array => ['post_id' => $postId($row->post_id), 'tag_id' => $tagId($row->tag_id), 'created_at' => $row->created_at])->all(),
    ];

    postsContract('wire.json', postsContractJson([
        'events' => $events,
        'lifecycle' => $lifecycle,
        'publish_due' => $due,
        'errors' => $errors,
        'tree' => $tree,
        'scopes' => $scopes,
        'tags' => $tags,
        'first_tags' => $firstTags,
        'rendered' => $rendered,
        'posts' => $rows,
        'categories' => $categories,
        'pivots' => $pivots,
    ]));
});
