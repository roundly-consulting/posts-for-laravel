# Changelog

All notable changes to `posts-for-laravel` are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## Unreleased

## 2.0.2 - 2026-12-16

### Fixed

- `posts:publish-scheduled` no longer publishes a post trashed after the run listed it: the locked claim skips trashed rows.
- Two concurrent syncs of the same new tag name share one tag instead of creating a suffixed second one.
- The category cycle guard walks the parents under row locks, so two concurrent opposite moves can't both pass.
- Publishing, scheduling or archiving a post whose row was deleted meanwhile moves nothing and fires no event.
- The reports moderation listener re-reads the post under a row lock: a post archived after the event loaded it is no longer revived to draft.

## 2.0.1 - 2026-11-24

### Fixed

- PHP 8.6: category tree walks (`ancestors()`, `descendants()`) no longer call the deprecated `spl_object_hash()` for unsaved categories; they use `spl_object_id()`.

## 2.0.0 - 2026-11-07

### Changed

- **Breaking:** requires Laravel 13; Laravel 12 is no longer supported. Upgrade the application to Laravel 13 before updating.
- Requires the 2.x releases of the Roundly packages it builds on (their Laravel 13 releases).
- Maintenance: tested on PHP 8.4, 8.5 and 8.6; the test suite runs on Pest 5.

## 1.0.1 - 2026-10-11

### Changed

- Maintenance: requires the latest roundly packages — package-toolkit `^1.3.0`, enums `^1.1.0`, approvals `^1.2.3`, likes `^1.1.0`, media-library `^1.1.2`, reports `^1.1.0`, sluggable `^1.1.1`; dev: testing `^1.2.1`.
- Maintenance: `composer.json` `homepage` and `support.docs` now point to the documentation site.
- Documentation: the README hero image uses an absolute URL, so it renders on Packagist and other
  sites.

## 1.0.0 - 2026-10-03

Initial public release.

### Added

- A multilingual blog / posts engine: translatable title, slug, perex, content and SEO fields,
  with a polymorphic author via the `HasPosts` trait (bigint, UUID or ULID keys).
- A `Posts` facade (aliased `Posts`) over an injectable `PostsManager`: `Posts::create()`, a
  `Posts::draft()` builder (`title/slug/perex/content/metaTitle/metaDescription`, `by()`, `tags()`,
  `seo()`, then `save()` / `publish(?$at)` / `schedule($at)`), `publish()`, `schedule()`,
  `archive()`, `unpublish()`, `seo()`, `syncTags()`, `publishDue()`, `findBySlug()`,
  `published()` and `query()` — the last three always on the configured `posts.model`.
- `Posts::fake()`: a recording fake (a `PostsManager` subtype, so injected managers get it too)
  that sees every write — facade, builder, model methods, the moderation listener and the
  command — with `assertCreated/Published/Scheduled/Archived/Unpublished/SeoUpdated/Tagged/
  PublishedDue()` and an `assertNothing*()` twin for each.
- A publishing lifecycle (`PostStatus`: draft, scheduled, published, archived) with
  `publish()`, `schedule()`, `archive()` and `unpublish()` on the model (all routed through the
  manager), query scopes and the `posts:publish-scheduled` command (`Posts::publishDue()`).
- Nested categories and tags with translatable names and slugs, plus `inCategory()` and
  `withTag()` scopes.
- Per-post SEO meta with fallbacks — `setSeo()`, `renderMetaTags()` (title, description,
  canonical, Open Graph, Twitter, robots) and schema.org JSON-LD via `renderJsonLd()`.
- Per-locale slugs built on sluggable-for-laravel: unique per locale, locale-aware route binding,
  optional slug history with 301 redirects, a lock for published URLs and `Post::slugRules()`.
- One action per write — `CreatePostAction`, `PublishPostAction`, `SchedulePostAction`,
  `ArchivePostAction`, `UnpublishPostAction`, `UpdatePostSeoAction`, `SyncPostTagsAction` and
  `PublishDuePostsAction` — and the `PostPublished`, `PostScheduled`, `PostArchived` and
  `PostDrafted` events. A post created published is dated now when no date is given, a post
  created published or scheduled fires its event, a scheduled post needs a date, and the SEO
  DTO's meta title and description are kept on create.
- Featured image, gallery and inline `[media:UUID]` content tokens through media-library-for-laravel.
- Likes and reactions on posts through likes-for-laravel, with popular and trending feed scopes.
- Post reports and moderation through reports-for-laravel, with optional auto-unpublish when a
  report is upheld or a threshold is crossed.
