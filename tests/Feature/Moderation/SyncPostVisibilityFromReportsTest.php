<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use RoundlyConsulting\Approvals\Enums\ApprovalRule;
use RoundlyConsulting\PackageToolkit\Exceptions\InvalidConfigurationException;
use RoundlyConsulting\Posts\Enums\PostStatus;
use RoundlyConsulting\Posts\Events\PostArchived;
use RoundlyConsulting\Posts\Events\PostDrafted;
use RoundlyConsulting\Posts\Facades\Posts;
use RoundlyConsulting\Posts\Listeners\SyncPostVisibilityFromReports;
use RoundlyConsulting\Posts\Models\Post;
use RoundlyConsulting\Posts\Tests\Support\ModeratorTestModel;
use RoundlyConsulting\Posts\Tests\Support\ReaderTestModel;
use RoundlyConsulting\Reports\Enums\Status;
use RoundlyConsulting\Reports\Events\ReportResolved;
use RoundlyConsulting\Reports\Exceptions\MissingModeratorsException;
use RoundlyConsulting\Reports\Exceptions\ModeratorRequiredException;
use RoundlyConsulting\Reports\Facades\Reports;
use RoundlyConsulting\Reports\Models\Report;

function reportAndResolve(Post $post): void
{
    $report = Reports::report($post)
        ->by(ReaderTestModel::create(['name' => 'Ada']))
        ->for('spam')
        ->create();

    Reports::resolve($report);
}

it('archives a published post when a report is upheld', function (): void {
    Event::fake([PostArchived::class]);

    $post = Post::factory()->published()->create();

    reportAndResolve($post);

    expect($post->fresh()->status)->toBe(PostStatus::Archived);
    Event::assertDispatched(PostArchived::class);
});

it('drafts the post instead when configured', function (): void {
    config()->set('posts.moderation.on_resolved', 'draft');
    Event::fake([PostDrafted::class]);

    $post = Post::factory()->published()->create();

    reportAndResolve($post);

    expect($post->fresh()->status)->toBe(PostStatus::Draft);
    Event::assertDispatched(PostDrafted::class);
});

it('leaves the post published when the resolved sync is disabled', function (): void {
    config()->set('posts.moderation.on_resolved', null);

    $post = Post::factory()->published()->create();

    reportAndResolve($post);

    expect($post->fresh()->status)->toBe(PostStatus::Published);
});

it('ignores a non-post subject', function (): void {
    $subject = ReaderTestModel::create(['name' => 'Not a post']);

    $report = Reports::report($subject)
        ->by(ReaderTestModel::create(['name' => 'Ada']))
        ->for('spam')
        ->create();

    Reports::resolve($report);

    expect($report->fresh()->status)->toBe(Status::Resolved)
        ->and($subject->exists)->toBeTrue();
});

it('is idempotent for an already-archived post', function (): void {
    Event::fake([PostArchived::class]);

    $post = Post::factory()->archived()->create();

    reportAndResolve($post);

    expect($post->fresh()->status)->toBe(PostStatus::Archived);
    Event::assertNotDispatched(PostArchived::class);
});

it('archives a post when it crosses the report threshold', function (): void {
    config()->set('reports.threshold', 2);

    $post = Post::factory()->published()->create();

    Reports::report($post)->by(ReaderTestModel::create(['name' => 'A']))->for('spam')->create();
    Reports::report($post)->by(ReaderTestModel::create(['name' => 'B']))->for('spam')->create();

    expect($post->fresh()->status)->toBe(PostStatus::Archived);
});

it('leaves the post published on threshold when auto-unpublish is off', function (): void {
    config()->set('reports.threshold', 2);
    config()->set('posts.moderation.auto_unpublish', false);

    $post = Post::factory()->published()->create();

    Reports::report($post)->by(ReaderTestModel::create(['name' => 'A']))->for('spam')->create();
    Reports::report($post)->by(ReaderTestModel::create(['name' => 'B']))->for('spam')->create();

    expect($post->fresh()->status)->toBe(PostStatus::Published);
});

it('archives the post through a multi-moderator sign-off', function (): void {
    $post = Post::factory()->published()->create();

    $report = Reports::report($post)
        ->by(ReaderTestModel::create(['name' => 'Ada']))
        ->for('spam')
        ->create();

    $alice = ModeratorTestModel::create(['name' => 'Alice']);
    $bob = ModeratorTestModel::create(['name' => 'Bob']);

    Reports::moderate($report)
        ->requiring([$alice, $bob])
        ->rule(ApprovalRule::Quorum)
        ->quorum(2)
        ->open();

    Reports::resolve($report, by: $alice);

    // One of two — quorum not yet met, so the post stays published.
    expect($post->fresh()->status)->toBe(PostStatus::Published);

    Reports::resolve($report, by: $bob, note: 'Spam');

    // Quorum reached → ReportResolved → post archived.
    expect($post->fresh()->status)->toBe(PostStatus::Archived);
});

it('refuses an unrecognised action instead of skipping the unpublish (strict config)', function (): void {
    config()->set('posts.moderation.on_resolved', 'archvie');

    $post = Post::factory()->published()->create();

    expect(fn () => reportAndResolve($post))->toThrow(
        InvalidConfigurationException::class,
        'Configuration value [posts.moderation.on_resolved] must be one of [archive, draft], [archvie] given.',
    );
});

it('ignores a report whose subject is missing', function (): void {
    $report = new Report(['reason' => 'spam', 'status' => Status::Pending->value]);
    $report->save();

    $listener = new SyncPostVisibilityFromReports;

    $listener->handleResolved(new ReportResolved($report));

    expect($report->reported)->toBeNull();
});

it('surfaces the missing-moderators error unchanged', function (): void {
    $post = Post::factory()->published()->create();

    $report = Reports::report($post)
        ->by(ReaderTestModel::create(['name' => 'Ada']))
        ->for('spam')
        ->create();

    Reports::moderate($report)->open();
})->throws(MissingModeratorsException::class);

it('refuses moderators the sign-off does not name and keeps the post published', function (): void {
    $post = Post::factory()->published()->create();

    $report = Reports::report($post)
        ->by(ReaderTestModel::create(['name' => 'Ada']))
        ->for('spam')
        ->create();

    $alice = ModeratorTestModel::create(['name' => 'Alice']);
    $bob = ModeratorTestModel::create(['name' => 'Bob']);
    $mallory = ModeratorTestModel::create(['name' => 'Mallory']);
    $trudy = ModeratorTestModel::create(['name' => 'Trudy']);

    Reports::moderate($report)
        ->requiring([$alice, $bob])
        ->rule(ApprovalRule::Unanimous)
        ->open();

    foreach ([$mallory, $trudy] as $outsider) {
        expect(fn () => Reports::resolve($report, by: $outsider))
            ->toThrow(ModeratorRequiredException::class);
    }

    expect(fn () => Reports::resolve($report))->toThrow(ModeratorRequiredException::class);

    expect($report->fresh()->status)->not->toBe(Status::Resolved)
        ->and($post->fresh()->status)->toBe(PostStatus::Published);

    Reports::resolve($report, by: $alice);
    Reports::resolve($report, by: $bob);

    expect($report->fresh()->status)->toBe(Status::Resolved)
        ->and($post->fresh()->status)->toBe(PostStatus::Archived);
});

it('takes a scheduled post off the schedule when its report is upheld', function (): void {
    Event::fake([PostArchived::class]);

    $post = Post::factory()->scheduled()->create();

    reportAndResolve($post);

    expect($post->fresh()->status)->toBe(PostStatus::Archived);
    Event::assertDispatched(PostArchived::class);

    $this->travel(2)->days();

    expect(Posts::publishDue())->toBe(0)
        ->and($post->fresh()->status)->toBe(PostStatus::Archived);
});

it('drafts an upheld scheduled post when configured, clearing its date', function (): void {
    config()->set('posts.moderation.on_resolved', 'draft');

    $post = Post::factory()->scheduled()->create();

    reportAndResolve($post);

    expect($post->fresh()->status)->toBe(PostStatus::Draft)
        ->and($post->fresh()->published_at)->toBeNull();

    $this->travel(2)->days();

    expect(Posts::publishDue())->toBe(0);
});

it('archives a scheduled post that crosses the report threshold', function (): void {
    config()->set('reports.threshold', 2);

    $post = Post::factory()->scheduled()->create();

    Reports::report($post)->by(ReaderTestModel::create(['name' => 'A']))->for('spam')->create();
    Reports::report($post)->by(ReaderTestModel::create(['name' => 'B']))->for('spam')->create();

    expect($post->fresh()->status)->toBe(PostStatus::Archived);
});

it('leaves a draft untouched when its report is upheld', function (): void {
    Event::fake([PostArchived::class, PostDrafted::class]);

    $post = Post::factory()->draft()->create();

    reportAndResolve($post);

    expect($post->fresh()->status)->toBe(PostStatus::Draft);
    Event::assertNotDispatched(PostArchived::class);
    Event::assertNotDispatched(PostDrafted::class);
});

it('never revives a post archived after the report loaded it', function (): void {
    config()->set('posts.moderation.on_resolved', 'draft');
    Event::fake([PostDrafted::class]);

    $post = Post::factory()->published()->create();
    $report = Reports::report($post)
        ->by(ReaderTestModel::create(['name' => 'Ada']))
        ->for('spam')
        ->create();

    // A moderator archives the post after the report's copy was loaded.
    $report->setRelation('reported', $post);
    Post::query()->whereKey($post->getKey())->update(['status' => PostStatus::Archived->value]);

    app(SyncPostVisibilityFromReports::class)->handleResolved(new ReportResolved($report));

    expect($post->fresh()?->status)->toBe(PostStatus::Archived);
    Event::assertNotDispatched(PostDrafted::class);
});
