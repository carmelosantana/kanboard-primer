<?php

namespace Kanboard\Plugin\Primer\Schema;

const VERSION = 1;

function version_1($pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS primer_docs (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        project_id INT NULL,
        title VARCHAR(255) NOT NULL,
        description TEXT NOT NULL,
        kind VARCHAR(16) NOT NULL,
        owner_id INT NULL,
        tier VARCHAR(16) NOT NULL,
        replaces_id INT NULL,
        valid_from BIGINT NOT NULL,
        valid_until BIGINT NULL,
        invalidated_by INT NULL,
        invalidated_reason TEXT NULL,
        current_revision INT NOT NULL,
        position INT NOT NULL DEFAULT 0,
        creator_id INT NOT NULL,
        created_at BIGINT NOT NULL,
        updated_at BIGINT NOT NULL,
        is_removed TINYINT NOT NULL DEFAULT 0,
        removed_at BIGINT NULL,
        INDEX primer_docs_project_idx (project_id),
        FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');

    $pdo->exec('CREATE TABLE IF NOT EXISTS primer_revisions (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        doc_id INT NOT NULL,
        number INT NOT NULL,
        body MEDIUMTEXT NOT NULL,
        hash CHAR(64) NOT NULL,
        creator_id INT NOT NULL,
        created_at BIGINT NOT NULL,
        UNIQUE INDEX primer_revisions_doc_number_idx (doc_id, number),
        FULLTEXT INDEX primer_revisions_body_idx (body),
        FOREIGN KEY (doc_id) REFERENCES primer_docs(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');

    $pdo->exec('CREATE TABLE IF NOT EXISTS primer_attachments (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        doc_id INT NOT NULL,
        scope_type VARCHAR(16) NOT NULL,
        scope_id VARCHAR(255) NULL,
        created_by INT NOT NULL,
        created_at BIGINT NOT NULL,
        removed_at BIGINT NULL,
        INDEX primer_attachments_doc_idx (doc_id),
        INDEX primer_attachments_scope_idx (scope_type, scope_id),
        FOREIGN KEY (doc_id) REFERENCES primer_docs(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');
}
