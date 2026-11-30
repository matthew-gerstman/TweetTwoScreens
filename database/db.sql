-- TweetTwoScreens — modernized schema (spec art_Niywp1Sb).
-- InnoDB, real foreign keys, no triggers: trigger behaviors from the 2012 dump
-- (score monotonicity, username lowercase, block cascade) live in application
-- services, where they are testable.
--
-- Loaded by the MySQL container at first initialization
-- (compose.yaml mounts this file into /docker-entrypoint-initdb.d).

CREATE TABLE authors (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    username VARCHAR(50) NOT NULL,
    avatar_url VARCHAR(255) NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_authors_username (username)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

CREATE TABLE posts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    author_id BIGINT UNSIGNED NOT NULL,
    body TEXT NOT NULL,
    image_url VARCHAR(255) NULL,
    engagement INT NOT NULL DEFAULT 0,
    status ENUM('pending', 'approved', 'removed') NOT NULL DEFAULT 'pending',
    shown_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_posts_author (author_id),
    KEY idx_posts_status_engagement (status, engagement),
    CONSTRAINT fk_posts_author FOREIGN KEY (author_id) REFERENCES authors (id)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

CREATE TABLE allowed_users (
    username VARCHAR(50) NOT NULL,
    PRIMARY KEY (username)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

CREATE TABLE blocked_users (
    username VARCHAR(50) NOT NULL,
    PRIMARY KEY (username)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

CREATE TABLE banned_words (
    word VARCHAR(100) NOT NULL,
    PRIMARY KEY (word)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

CREATE TABLE keywords (
    phrase VARCHAR(30) NOT NULL,
    PRIMARY KEY (phrase)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

CREATE TABLE settings (
    auto_approve TINYINT(1) NOT NULL DEFAULT 0,
    show_wall TINYINT(1) NOT NULL DEFAULT 1,
    profanity_filter TINYINT(1) NOT NULL DEFAULT 1,
    question TEXT NULL
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

INSERT INTO settings (auto_approve, show_wall, profanity_filter, question)
VALUES (0, 1, 1, 'Question of the moment');
