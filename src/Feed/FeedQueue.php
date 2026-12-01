<?php

declare(strict_types=1);

namespace App\Feed;

/**
 * Serves the wall's batches of approved posts — the port of the legacy
 * `get_pending_tweets` queue semantics (R1 §1):
 *
 *  - only `approved` posts are ever served; `removed` posts are excluded
 *    from both the fresh and the recycle path (a removed post can never
 *    reappear through recycling);
 *  - batches come ordered by the synthetic priority score (the stored
 *    `engagement` column, maintained by PriorityScorer), highest first;
 *  - a served post is stamped `shown_at` so it shows once;
 *  - when no fresh (unshown) approved posts remain, the queue recycles
 *    already-shown posts — least recently shown first — instead of
 *    starving. This was the legacy fallback that kept the event wall
 *    alive when fresh content dried up, preserved here as a first-class
 *    rule.
 */
final class FeedQueue
{
    public function __construct(
        private readonly \PDO $pdo,
    ) {
    }

    /**
     * Takes the next batch of up to $count posts.
     *
     * @return list<array<string, mixed>> post rows joined with author username
     */
    public function take(int $count): array
    {
        if (!$this->wallVisible()) {
            // The show-wall toggle is off: the operator has gated the feed.
            return [];
        }

        $posts = $this->select(
            where: "p.shown_at IS NULL",
            orderBy: 'p.engagement DESC, p.id ASC',
            limit: $count,
        );

        if ($posts === []) {
            // Fresh queue is empty — recycle shown posts instead of starving.
            $posts = $this->select(
                where: "p.shown_at IS NOT NULL",
                orderBy: 'p.shown_at ASC, p.engagement DESC, p.id ASC',
                limit: $count,
            );
        }

        if ($posts !== []) {
            $this->markShown(array_map(
                static fn (array $post): int => (int) $post['id'],
                $posts,
            ));
        }

        return $posts;
    }

    private function wallVisible(): bool
    {
        $row = $this->pdo->query('SELECT show_wall FROM settings LIMIT 1')->fetch(\PDO::FETCH_ASSOC);

        return $row !== false && (int) $row['show_wall'] === 1;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function select(string $where, string $orderBy, int $limit): array
    {
        $statement = $this->pdo->prepare(
            "SELECT p.id, p.body, p.image_url, p.engagement, p.status,
                    p.shown_at, p.created_at, a.username, a.avatar_url
             FROM posts p
             JOIN authors a ON a.id = p.author_id
             WHERE p.status = 'approved' AND {$where}
             ORDER BY {$orderBy}
             LIMIT :limit"
        );
        $statement->bindValue('limit', $limit, \PDO::PARAM_INT);
        $statement->execute();

        return $statement->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * @param list<int> $postIds
     */
    private function markShown(array $postIds): void
    {
        $placeholders = implode(', ', array_fill(0, count($postIds), '?'));
        $statement = $this->pdo->prepare(
            "UPDATE posts SET shown_at = CURRENT_TIMESTAMP
             WHERE id IN ({$placeholders})"
        );
        $statement->execute($postIds);
    }
}
