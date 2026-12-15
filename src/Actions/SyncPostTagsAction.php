<?php

declare(strict_types=1);

namespace RoundlyConsulting\Posts\Actions;

use Illuminate\Database\Eloquent\Builder;
use RoundlyConsulting\Posts\Models\Post;
use RoundlyConsulting\Posts\Models\Tag;

final readonly class SyncPostTagsAction
{
    /**
     * Sync the post's tags. A `Tag` is used as is; a string is matched against the tag names in
     * the current locale and created when no tag has that name. Tags not listed are detached.
     *
     * @param  iterable<int, string|Tag>  $tags
     */
    public function execute(Post $post, iterable $tags): Post
    {
        $locale = app()->getLocale();
        $ids = [];

        foreach ($tags as $tag) {
            if ($tag instanceof Tag) {
                $ids[] = $tag->getKey();

                continue;
            }

            $ids[] = $this->named($locale, $tag)?->getKey() ?? $this->create($locale, $tag)->getKey();
        }

        $post->tags()->sync($ids);

        return $post;
    }

    private function named(string $locale, string $name, bool $locking = false): ?Tag
    {
        $query = Tag::query()
            ->where(function (Builder $query) use ($locale, $name): void {
                $query->getQuery()->where("name->{$locale}", $name);
            })
            ->orderBy((new Tag)->getKeyName());

        return ($locking ? $query->lockForUpdate() : $query)->first();
    }

    /**
     * Creates the tag. A concurrent sync of the same new name may have won the slug race, so this
     * insert took the next suffix: the oldest tag with the name is kept and the newer one removed,
     * so both syncs share one tag.
     */
    private function create(string $locale, string $name): Tag
    {
        $created = Tag::create(['name' => [$locale => $name]]);
        $oldest = $this->named($locale, $name, locking: true);

        if ($oldest instanceof Tag && ! $oldest->is($created)) {
            $created->forceDelete();

            return $oldest;
        }

        return $created;
    }
}
