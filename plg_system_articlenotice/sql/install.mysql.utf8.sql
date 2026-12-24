CREATE TABLE IF NOT EXISTS `#__articlenotice_sent` (
    `article_id` INT UNSIGNED NOT NULL,
    `user_id` INT UNSIGNED NOT NULL,
    `sent_at` DATETIME NOT NULL,
    PRIMARY KEY (`article_id`, `user_id`),
    KEY `idx_user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

-- Exclude every article that already exists at installation time.
CREATE TABLE IF NOT EXISTS `#__articlenotice_legacy_articles` (
    `article_id` INT UNSIGNED NOT NULL,
    `marked_at` DATETIME NOT NULL,
    PRIMARY KEY (`article_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `#__articlenotice_legacy_articles` (`article_id`, `marked_at`)
SELECT `id`, UTC_TIMESTAMP()
FROM `#__content`;
