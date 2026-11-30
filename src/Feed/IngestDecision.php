<?php

declare(strict_types=1);

namespace App\Feed;

/**
 * The ingest-time moderation decision for one post (spec art_Niywp1Sb).
 *
 * Ports the legacy trigger/flag behaviors into application logic:
 *  - a blocked author is rejected outright;
 *  - an allowlisted author bypasses moderation entirely (auto-approve);
 *  - a post containing a banned word — case-insensitively, including
 *    leetspellings such as `h3ck` — is rejected;
 *  - anything else lands as `pending` (or `approved` when the settings
 *    row's auto-approve toggle is on);
 *  - usernames are stored lowercase, replacing the legacy lowercase
 *    triggers on `users`/`blacklist`/`whitelist`.
 */
final class IngestDecision
{
    /**
     * @param 'approved'|'pending'|null $status null when rejected
     */
    public function __construct(
        public readonly bool $accepted,
        public readonly ?string $status,
        public readonly ?string $reason,
    ) {
    }

    public static function approve(bool $autoApproved = false): self
    {
        return new self(true, 'approved', $autoApproved ? 'auto_approve' : 'allowlisted');
    }

    public static function pend(): self
    {
        return new self(true, 'pending', null);
    }

    public static function reject(string $reason): self
    {
        return new self(false, null, $reason);
    }
}
