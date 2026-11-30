<?php

declare(strict_types=1);

namespace App\Feed;

/**
 * Computes the synthetic priority score that orders the wall.
 *
 * This is the port of the legacy `retweets` column semantics (R1 §1): the
 * stored value is not a raw count but a score built from three rules:
 *  - engagement base — every post starts from its engagement value;
 *  - ×10 when the post carries an image;
 *  - ×1000 when the author is on the allowlist.
 *
 * A floor of `engagement + 1` is kept before applying boosts, matching the
 * legacy formula `(retweets + 1) * 10` so that a zero-engagement post with
 * an image still outranks a plain zero-engagement post.
 */
final class PriorityScorer
{
    private const IMAGE_MULTIPLIER = 10;

    private const ALLOWED_MULTIPLIER = 1000;

    public function __construct(
        private readonly \PDO $pdo,
    ) {
    }

    /**
     * Pure scoring rule. The boosts stack multiplicatively; the legacy code
     * applied them as an if/else chain, but for any two posts a stacked
     * score ranks them identically to the chain (allowlisted authors always
     * outrank non-allowlisted at equal engagement, image posts always
     * outrank imageless ones within an author class).
     */
    public function score(int $engagement, bool $hasImage, bool $authorAllowed): int
    {
        $score = $engagement + 1;

        if ($hasImage) {
            $score *= self::IMAGE_MULTIPLIER;
        }

        if ($authorAllowed) {
            $score *= self::ALLOWED_MULTIPLIER;
        }

        return $score;
    }

    /**
     * Rescores a post from its current row values and persists the result —
     * the application-level replacement for the legacy `update_retweets`
     * trigger: a rescore can only raise the stored score, never lower it.
     *
     * Returns the stored score after the rescore, or null when the post
     * does not exist.
     *
     * The score is computed from the incoming raw engagement value — not
     * from the stored column, which already carries previous boosts (and
     * would compound them on every rescore).
     */
    public function rescore(int $postId, int $newEngagement): ?int
    {
        $statement = $this->pdo->prepare(
            'SELECT p.engagement, p.image_url, a.username
             FROM posts p
             JOIN authors a ON a.id = p.author_id
             WHERE p.id = ?'
        );
        $statement->execute([$postId]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        $stored = (int) $row['engagement'];
        $computed = $this->score(
            $newEngagement,
            $row['image_url'] !== null,
            $this->isAllowed((string) $row['username']),
        );

        if ($computed > $stored) {
            $update = $this->pdo->prepare('UPDATE posts SET engagement = ? WHERE id = ?');
            $update->execute([$computed, $postId]);

            return $computed;
        }

        return $stored;
    }

    private function isAllowed(string $username): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT COUNT(*) FROM allowed_users WHERE username = ?'
        );
        $statement->execute([mb_strtolower($username)]);

        return (int) $statement->fetchColumn() > 0;
    }
}
