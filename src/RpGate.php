<?php

namespace ErnestDefoe\Roleplay;

use Flarum\Discussion\Discussion;
use Flarum\Settings\SettingsRepositoryInterface;

/**
 * Where is role-play allowed? Admins can restrict the character picker, the deck
 * and combat encounters to discussions carrying one of a chosen set of tags
 * (by slug). An empty setting means role-play works in every discussion.
 */
class RpGate
{
    /** @return string[] configured role-play tag slugs (empty = everywhere) */
    public static function tagSlugs(): array
    {
        $raw = (string) resolve(SettingsRepositoryInterface::class)->get('ernestdefoe-roleplay.tags');

        return array_values(array_filter(array_map('trim', explode(',', $raw))));
    }

    public static function isRpDiscussion(Discussion $discussion): bool
    {
        $slugs = self::tagSlugs();
        if ($slugs === []) {
            return true;
        }

        // Usually already loaded with the discussion: no query at all then.
        if ($discussion->relationLoaded('tags')) {
            return $discussion->getRelation('tags')->whereIn('slug', $slugs)->isNotEmpty();
        }

        // flarum/tags is optional: without it, configured tags match nothing.
        if (! class_exists(\Flarum\Tags\Tag::class)) {
            return false;
        }

        try {
            // The relation flarum/tags adds to Discussion, spelled out: it is
            // registered at runtime, so nothing else can type-check the call.
            return $discussion->belongsToMany(\Flarum\Tags\Tag::class, 'discussion_tag')->whereIn('slug', $slugs)->exists();
        } catch (\Throwable) {
            // Tags installed but its table unreadable (mid-migration): nothing qualifies.
            return false;
        }
    }
}
