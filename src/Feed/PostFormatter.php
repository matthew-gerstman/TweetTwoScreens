<?php

declare(strict_types=1);

namespace App\Feed;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Maps a FeedQueue row to the one JSON contract every consumer of post data
 * shares — the wall's server-rendered first paint and every polled /feed
 * batch use exactly these keys.
 *
 * This is the fix for the legacy key-mismatch bug (R1 §1): the original app
 * rendered PHP arrays with one set of keys, then re-fetched JSON with
 * different keys, and refreshed rows silently broke. Here one function is
 * the single source of the post shape; both the template payload and the
 * endpoint go through it.
 */
final class PostFormatter
{
    /**
     * @param array<string, mixed> $row a FeedQueue row (joined with authors)
     *
     * @return array{id: int, author: string, avatar: string, body: string, image: string|null, engagement: int, createdAt: string}
     */
    public static function toContract(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'author' => (string) $row['username'],
            'avatar' => (string) ($row['avatar_url'] ?? ''),
            'body' => (string) $row['body'],
            // The key is always present; null means the post has no image,
            // so consumers can never hit an undefined-index path.
            'image' => $row['image_url'] === null ? null : (string) $row['image_url'],
            'engagement' => (int) $row['engagement'],
            'createdAt' => (new DateTimeImmutable((string) $row['created_at'], new DateTimeZone('UTC')))
                ->format(DateTimeInterface::ATOM),
        ];
    }

    /**
     * The operator panel's list-row shape: the same contract as the wall,
     * plus the two moderation-relevant fields. Extending — not replacing —
     * the wall contract keeps one post shape everywhere (R1 §1).
     *
     * @param array<string, mixed> $row a FeedQueue-shaped row that also
     *                                  carries `status`
     *
     * @return array<string, mixed> toContract() plus `status` and `shownAt`
     */
    public static function toMonitorRow(array $row): array
    {
        return [
            ...self::toContract($row),
            'status' => (string) $row['status'],
            'shownAt' => $row['shown_at'] === null
                ? null
                : (new DateTimeImmutable((string) $row['shown_at'], new DateTimeZone('UTC')))
                    ->format(DateTimeInterface::ATOM),
        ];
    }
}
