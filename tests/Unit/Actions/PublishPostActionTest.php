<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use RoundlyConsulting\Posts\Actions\PublishPostAction;
use RoundlyConsulting\Posts\Enums\PostStatus;
use RoundlyConsulting\Posts\Events\PostArchived;
use RoundlyConsulting\Posts\Events\PostPublished;
use RoundlyConsulting\Posts\Events\PostScheduled;
use RoundlyConsulting\Posts\Facades\Posts;
use RoundlyConsulting\Posts\Models\Post;

afterEach(fn () => CarbonImmutable::setTestNow());

it('publishes a post through the action', function (): void {
    CarbonImmutable::setTestNow('2026-03-03 15:00:00');

    $post = Post::factory()->draft()->create();

    $result = app(PublishPostAction::class)->execute($post);

    expect($result->status)->toBe(PostStatus::Published)
        ->and($result->published_at->toDateTimeString())->toBe('2026-03-03 15:00:00');
});

it('moves nothing and fires nothing for a post deleted meanwhile', function (): void {
    Event::fake([PostPublished::class, PostScheduled::class, PostArchived::class]);

    $post = Post::factory()->draft()->create();
    Post::query()->withTrashed()->whereKey($post->getKey())->forceDelete();

    Posts::publish($post);
    Posts::schedule($post, now()->addDay());
    Posts::archive($post);

    Event::assertNotDispatched(PostPublished::class);
    Event::assertNotDispatched(PostScheduled::class);
    Event::assertNotDispatched(PostArchived::class);
});
