CREATE TABLE IF NOT EXISTS "#__articlenotice_sent" (
    "article_id" INTEGER NOT NULL,
    "user_id" INTEGER NOT NULL,
    "sent_at" TIMESTAMP WITHOUT TIME ZONE NOT NULL,
    PRIMARY KEY ("article_id", "user_id")
);
CREATE INDEX IF NOT EXISTS "idx_articlenotice_sent_user_id"
    ON "#__articlenotice_sent" ("user_id");

-- Exclude every article that already exists at installation time.
CREATE TABLE IF NOT EXISTS "#__articlenotice_legacy_articles" (
    "article_id" INTEGER PRIMARY KEY,
    "marked_at" TIMESTAMP WITHOUT TIME ZONE NOT NULL
);

INSERT INTO "#__articlenotice_legacy_articles" ("article_id", "marked_at")
SELECT "id", (CURRENT_TIMESTAMP AT TIME ZONE 'UTC')
FROM "#__content"
ON CONFLICT ("article_id") DO NOTHING;
