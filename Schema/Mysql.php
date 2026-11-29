<?php

namespace Kanboard\Plugin\Primer\Schema;

const VERSION = 2;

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

function version_2($pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS primer_deliveries (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        project_id INT NOT NULL,
        swimlane_id INT NULL,
        task_id INT NULL,
        user_id INT NOT NULL,
        as_of BIGINT NULL,
        budget INT NOT NULL,
        tokens_estimate INT NOT NULL,
        markdown_hash CHAR(64) NOT NULL,
        markdown_bytes INT NOT NULL,
        outcome VARCHAR(16) NOT NULL,
        overflow_needed INT NULL,
        overflow_usable INT NULL,
        count INT NOT NULL DEFAULT 1,
        duration_ms INT NOT NULL,
        first_seen BIGINT NOT NULL,
        last_seen BIGINT NOT NULL,
        INDEX primer_deliveries_project_seen_idx (project_id, last_seen),
        INDEX primer_deliveries_task_seen_idx (task_id, last_seen),
        INDEX primer_deliveries_user_project_seen_idx (user_id, project_id, last_seen),
        INDEX primer_deliveries_seen_idx (last_seen),
        FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');

    $pdo->exec('CREATE TABLE IF NOT EXISTS primer_delivery_items (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        delivery_id INT NOT NULL,
        position INT NOT NULL,
        kind VARCHAR(16) NOT NULL,
        doc_id INT NULL,
        revision INT NULL,
        provider_id VARCHAR(64) NULL,
        section_hash CHAR(64) NULL,
        tier VARCHAR(16) NOT NULL,
        layer VARCHAR(16) NOT NULL,
        included TINYINT NOT NULL,
        INDEX primer_delivery_items_delivery_idx (delivery_id),
        FOREIGN KEY (delivery_id) REFERENCES primer_deliveries(id) ON DELETE CASCADE
    ) ENGINE=InnoDB CHARSET=utf8mb4');
}
