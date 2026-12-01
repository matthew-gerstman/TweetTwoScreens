<?php

declare(strict_types=1);

namespace App\Moderation;

use App\Feed\PostFormatter;

/**
 * The operator panel's actions against the database (deliverable 5).
 *
 * Every legacy monitor behavior lands here as application logic, where it is
 * testable (R1 §3):
 *  - one explicit `status` column replaces the legacy four booleans;
 *  - removal is always soft — no code path in this class issues a DELETE
 *    against `posts`;
 *  - blocking an author also removes their existing posts — the in-app
 *    replacement for the legacy `blacklist_tweets` trigger;
 *  - allowing an author auto-approves their future posts (ContentFilter
 *    reads `allowed_users`) and any rescore of their posts carries the
 *    ×1000 boost (PriorityScorer reads `allowed_users`).
 *
 * Like every service in this app, it performs no network I/O.
 */
final class Moderator
{
    /** Cap for the board lists — an operator panel never needs more at once. */
    private const BOARD_LIMIT = 200;

    public function __construct(
        private readonly \PDO $pdo,
    ) {
    }

    /**
     * Everything the panel renders in one payload — the single source the
     * client fetches and re-renders from (one contract, one renderer).
     *
     * @return array{
     *     pending: list<array<string, mixed>>,
     *     approved: list<array<string, mixed>>,
     *     settings: array{autoApprove: bool, showWall: bool, question: string|null},
     *     keywords: list<string>,
     *     bannedWords: list<string>,
     *     allowedUsers: list<string>,
     *     blockedUsers: list<string>,
     * }
     */
    public function board(): array
    {
        return [
            'pending' => $this->posts('pending'),
            'approved' => $this->posts('approved'),
            'settings' => $this->settings(),
            'keywords' => $this->column('keywords', 'phrase'),
            'bannedWords' => $this->column('banned_words', 'word'),
            'allowedUsers' => $this->column('allowed_users', 'username'),
            'blockedUsers' => $this->column('blocked_users', 'username'),
        ];
    }

    /**
     * Approves a pending post. Returns false when the post does not exist
     * or is not pending (the caller answers 404 / 409).
     */
    public function approve(int $postId): bool
    {
        $post = $this->findPost($postId);

        if ($post === null || $post['status'] !== 'pending') {
            return false;
        }

        return $this->setStatus($postId, 'approved');
    }

    /**
     * Pushes an approved post onto the wall queue: in the status model a
     * post is eligible while it is `approved` and not yet shown, so
     * eligibility is stamped by clearing `shown_at` — an already-shown post
     * re-enters the top of the fresh queue (highest engagement first).
     *
     * Returns false when the post does not exist or is not approved.
     */
    public function push(int $postId): bool
    {
        $post = $this->findPost($postId);

        if ($post === null || $post['status'] !== 'approved') {
            return false;
        }

        $statement = $this->pdo->prepare('UPDATE posts SET shown_at = NULL WHERE id = ?');
        $statement->execute([$postId]);

        return true;
    }

    /**
     * Soft-removes a post — the post row stays (nothing is ever
     * hard-deleted) but can never reach the wall again, not even through
     * recycling. Idempotent: removing a removed post is a no-op success.
     */
    public function remove(int $postId): bool
    {
        $post = $this->findPost($postId);

        if ($post === null) {
            return false;
        }

        return $post['status'] === 'removed' || $this->setStatus($postId, 'removed');
    }

    /**
     * Adds an author to the allowlist (lowercased — the legacy lowercase
     * trigger, folded into application logic). Idempotent: a duplicate
     * insert changes nothing. Future posts by this author skip moderation
     * and rank with the ×1000 boost.
     *
     * Returns whether a row was added.
     */
    public function allowAuthor(string $username): bool
    {
        return $this->insertUsername('allowed_users', $username);
    }

    /**
     * Adds an author to the blocklist and removes their existing posts —
     * the legacy `blacklist_tweets` trigger, now an application-level
     * cascade inside one transaction. Removal is soft, as everywhere.
     *
     * Returns [added, removedPosts].
     *
     * @return array{added: bool, removedPosts: int}
     */
    public function blockAuthor(string $username): array
    {
        $username = mb_strtolower(trim($username));

        $this->pdo->beginTransaction();
        try {
            $added = $this->insertUsername('blocked_users', $username);

            $cascade = $this->pdo->prepare(
                "UPDATE posts p
                 JOIN authors a ON a.id = p.author_id
                 SET p.status = 'removed'
                 WHERE a.username = ? AND p.status != 'removed'"
            );
            $cascade->execute([$username]);
            $removedPosts = $cascade->rowCount();

            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return ['added' => $added, 'removedPosts' => $removedPosts];
    }

    public function addKeyword(string $phrase): bool
    {
        return $this->insertUnique('keywords', 'phrase', trim($phrase));
    }

    public function removeKeyword(string $phrase): bool
    {
        return $this->deleteUnique('keywords', 'phrase', trim($phrase));
    }

    public function addBannedWord(string $word): bool
    {
        return $this->insertUnique('banned_words', 'word', trim($word));
    }

    public function removeBannedWord(string $word): bool
    {
        return $this->deleteUnique('banned_words', 'word', trim($word));
    }

    /**
     * Removes an author from the allowlist. Future posts moderate normally
     * again; existing posts keep their scores (the score is monotonic by
     * design — rescores never lower it).
     */
    public function disallowAuthor(string $username): bool
    {
        return $this->deleteUnique('allowed_users', 'username', mb_strtolower(trim($username)));
    }

    /**
     * Removes an author from the blocklist. Their removed posts stay
     * removed — a lift is not an un-delete; re-approving remains an
     * explicit operator action on each post.
     */
    public function unblockAuthor(string $username): bool
    {
        return $this->deleteUnique('blocked_users', 'username', mb_strtolower(trim($username)));
    }

    public function setQuestion(string $question): void
    {
        $statement = $this->pdo->prepare('UPDATE settings SET question = ?');
        $statement->execute([trim($question)]);
    }

    /**
     * Persists the panel toggles. Null leaves a toggle untouched, so one
     * checkbox flip never rewrites its sibling.
     *
     * @param bool|null $autoApprove new posts skip pending when true
     * @param bool|null $showWall    the wall's feed gate — false empties it
     */
    public function setToggles(?bool $autoApprove, ?bool $showWall): void
    {
        if ($autoApprove === null && $showWall === null) {
            return;
        }

        // PDO would bind a bool as '' (invalid for a tinyint column) — read
        // the current row and update in integers only.
        $statement = $this->pdo->query('SELECT auto_approve, show_wall FROM settings LIMIT 1');
        $current = $statement->fetch(\PDO::FETCH_ASSOC) ?: ['auto_approve' => 0, 'show_wall' => 1];

        $update = $this->pdo->prepare(
            'UPDATE settings SET auto_approve = ?, show_wall = ?'
        );
        $update->execute([
            $autoApprove === null ? (int) $current['auto_approve'] : (int) $autoApprove,
            $showWall === null ? (int) $current['show_wall'] : (int) $showWall,
        ]);
    }

    // -- internals ----------------------------------------------------------

    /**
     * @return list<array<string, mixed>> board rows in the monitor contract
     */
    private function posts(string $status): array
    {
        $statement = $this->pdo->prepare(
            "SELECT p.id, p.body, p.image_url, p.engagement, p.status,
                    p.shown_at, p.created_at, a.username, a.avatar_url
             FROM posts p
             JOIN authors a ON a.id = p.author_id
             WHERE p.status = ?
             ORDER BY p.engagement DESC, p.id ASC
             LIMIT " . self::BOARD_LIMIT
        );
        $statement->execute([$status]);

        return array_map(
            PostFormatter::toMonitorRow(...),
            $statement->fetchAll(\PDO::FETCH_ASSOC),
        );
    }

    /**
     * @return array{autoApprove: bool, showWall: bool, question: string|null}
     */
    private function settings(): array
    {
        $row = $this->pdo->query('SELECT auto_approve, show_wall, question FROM settings LIMIT 1')
            ->fetch(\PDO::FETCH_ASSOC);

        if ($row === false) {
            // The single settings row ships in db.sql; an empty table is a
            // broken install, but the panel must still render.
            return ['autoApprove' => false, 'showWall' => true, 'question' => null];
        }

        return [
            'autoApprove' => (int) $row['auto_approve'] === 1,
            'showWall' => (int) $row['show_wall'] === 1,
            'question' => $row['question'],
        ];
    }

    /**
     * @return list<string>
     */
    private function column(string $table, string $column): array
    {
        $rows = $this->pdo->query(
            "SELECT {$column} FROM {$table} ORDER BY {$column} ASC"
        )->fetchAll(\PDO::FETCH_COLUMN);

        return array_map(strval(...), $rows);
    }

    /**
     * @return array{id: int, status: string}|null
     */
    private function findPost(int $postId): ?array
    {
        $statement = $this->pdo->prepare('SELECT id, status FROM posts WHERE id = ?');
        $statement->execute([$postId]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : ['id' => (int) $row['id'], 'status' => (string) $row['status']];
    }

    private function setStatus(int $postId, string $status): bool
    {
        $statement = $this->pdo->prepare('UPDATE posts SET status = ? WHERE id = ?');
        $statement->execute([$status, $postId]);

        return $statement->rowCount() > 0;
    }

    private function insertUsername(string $table, string $username): bool
    {
        $statement = $this->pdo->prepare("INSERT IGNORE INTO {$table} (username) VALUES (?)");
        $statement->execute([mb_strtolower(trim($username))]);

        return $statement->rowCount() > 0;
    }

    private function insertUnique(string $table, string $column, string $value): bool
    {
        if ($value === '') {
            return false;
        }

        $statement = $this->pdo->prepare("INSERT IGNORE INTO {$table} ({$column}) VALUES (?)");
        $statement->execute([$value]);

        return $statement->rowCount() > 0;
    }

    private function deleteUnique(string $table, string $column, string $value): bool
    {
        if ($value === '') {
            return false;
        }

        $statement = $this->pdo->prepare("DELETE FROM {$table} WHERE {$column} = ?");
        $statement->execute([$value]);

        return $statement->rowCount() > 0;
    }
}
