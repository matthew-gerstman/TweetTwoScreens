<?php

declare(strict_types=1);

namespace App\Feed;

/**
 * Ingest gate: decides whether a post may enter the pipeline and with what
 * status, then (for accepted posts) persists it. Replaces the legacy
 * ingest-path behaviors — the whitelist bypass, the profanity check, the
 * lowercase triggers, and the `blacklist_tweets` trigger's "blocking an
 * author removes their existing posts" (which lives in the monitor's block
 * action, not here).
 *
 * Like every service in this app, it performs no network I/O.
 */
final class ContentFilter
{
    /**
     * Leet substitutions normalized before the banned-word check, so a
     * banned `heck` also catches `h3ck` without seeding every variant.
     */
    private const LEET_MAP = [
        '0' => 'o',
        '1' => 'i',
        '3' => 'e',
        '4' => 'a',
        '5' => 's',
        '7' => 't',
        '@' => 'a',
        '$' => 's',
    ];

    public function __construct(
        private readonly \PDO $pdo,
    ) {
    }

    /**
     * Decides the fate of a post without writing anything.
     *
     * Order of rules: a blocked author is rejected even when allowlisted
     * (block wins — removal is the operator's most recent intent); an
     * allowlisted author bypasses the word filter and moderation entirely;
     * banned words reject; the rest pend or auto-approve per the settings
     * row.
     */
    public function decide(string $username, string $body): IngestDecision
    {
        $username = mb_strtolower(trim($username));

        if ($this->isBlocked($username)) {
            return IngestDecision::reject('blocked_author');
        }

        if ($this->isAllowed($username)) {
            return IngestDecision::approve();
        }

        $banned = $this->bannedWordIn($body);
        if ($banned !== null) {
            return IngestDecision::reject('banned_word:' . $banned);
        }

        return $this->autoApproveEnabled()
            ? IngestDecision::approve(autoApproved: true)
            : IngestDecision::pend();
    }

    /**
     * Applies the decision and inserts the post. Returns the new post id,
     * or null when the decision rejected the post (nothing is written).
     */
    public function ingest(
        string $username,
        string $body,
        ?string $imageUrl = null,
        int $engagement = 0,
    ): ?int {
        $decision = $this->decide($username, $body);

        if (!$decision->accepted) {
            return null;
        }

        $this->pdo->beginTransaction();
        try {
            $authorId = $this->ensureAuthor(mb_strtolower(trim($username)));
            $insert = $this->pdo->prepare(
                'INSERT INTO posts (author_id, body, image_url, engagement, status)
                 VALUES (?, ?, ?, ?, ?)'
            );
            $insert->execute([$authorId, $body, $imageUrl, $engagement, $decision->status]);
            $postId = (int) $this->pdo->lastInsertId();
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return $postId;
    }

    /**
     * The banned word found in the body, if any. The body is checked
     * lowercased and again with leet spelling normalized; a banned word
     * matches either way (case-insensitive, substring match — the legacy
     * matcher's semantics).
     */
    private function bannedWordIn(string $body): ?string
    {
        $candidates = [mb_strtolower($body), $this->unleet(mb_strtolower($body))];

        $statement = $this->pdo->prepare('SELECT word FROM banned_words');
        $statement->execute();

        foreach ($statement->fetchAll(\PDO::FETCH_COLUMN) as $word) {
            $word = mb_strtolower((string) $word);
            foreach ($candidates as $candidate) {
                if ($word !== '' && str_contains($candidate, $word)) {
                    return $word;
                }
            }
        }

        return null;
    }

    private function unleet(string $text): string
    {
        return strtr($text, self::LEET_MAP);
    }

    private function isBlocked(string $username): bool
    {
        return $this->usernameExists('blocked_users', $username);
    }

    private function isAllowed(string $username): bool
    {
        return $this->usernameExists('allowed_users', $username);
    }

    private function usernameExists(string $table, string $username): bool
    {
        $statement = $this->pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE username = ?");
        $statement->execute([$username]);

        return (int) $statement->fetchColumn() > 0;
    }

    private function autoApproveEnabled(): bool
    {
        $row = $this->pdo->query('SELECT auto_approve FROM settings LIMIT 1')->fetch(\PDO::FETCH_ASSOC);

        return $row !== false && (int) $row['auto_approve'] === 1;
    }

    private function ensureAuthor(string $username): int
    {
        $statement = $this->pdo->prepare('SELECT id FROM authors WHERE username = ?');
        $statement->execute([$username]);
        $id = $statement->fetchColumn();

        if ($id !== false) {
            return (int) $id;
        }

        $insert = $this->pdo->prepare('INSERT INTO authors (username, avatar_url) VALUES (?, NULL)');
        $insert->execute([$username]);

        return (int) $this->pdo->lastInsertId();
    }
}
