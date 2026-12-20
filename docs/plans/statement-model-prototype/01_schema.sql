CREATE DATABASE IF NOT EXISTS fahares_sm0 CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;
DROP TABLE IF EXISTS fahares_sm0.judgement_attestations, fahares_sm0.judgements, fahares_sm0.statements, fahares_sm0.attestations, fahares_sm0.entities, fahares_sm0.ms_entry, fahares_sm0.scribe_view;
CREATE TABLE fahares_sm0.entities (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  type VARCHAR(20) NOT NULL,
  legacy_id BIGINT UNSIGNED NOT NULL,
  merged_into BIGINT UNSIGNED NULL,
  UNIQUE KEY legacy (type, legacy_id), KEY merged (merged_into)
) ENGINE=InnoDB;
CREATE TABLE fahares_sm0.attestations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  kind ENUM('source','reviewer','user','inference') NOT NULL,
  source_entry_id BIGINT UNSIGNED NULL,
  subject_entity_id BIGINT UNSIGNED NULL,
  property VARCHAR(30) NOT NULL,
  stance ENUM('asserts','denies','absent') NOT NULL DEFAULT 'asserts',
  value_entity_id BIGINT UNSIGNED NULL,
  value_text VARCHAR(600) NULL,
  value_norm VARCHAR(600) NULL,
  certainty VARCHAR(10) NULL,
  hedge_raw VARCHAR(60) NULL,
  raw_text TEXT NULL,
  note VARCHAR(500) NULL,
  position SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  method VARCHAR(20) NOT NULL,
  author_id BIGINT UNSIGNED NULL,
  suggestion_id BIGINT UNSIGNED NULL,
  statement_id BIGINT UNSIGNED NULL,
  KEY entry (source_entry_id), KEY subj (subject_entity_id, property), KEY val (value_entity_id), KEY st (statement_id)
) ENGINE=InnoDB;
CREATE TABLE fahares_sm0.statements (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  subject_entity_id BIGINT UNSIGNED NOT NULL,
  property VARCHAR(30) NOT NULL,
  value_key VARCHAR(190) NOT NULL,
  value_entity_id BIGINT UNSIGNED NULL,
  value_text VARCHAR(600) NULL,
  attestations SMALLINT UNSIGNED NOT NULL,
  sources SMALLINT UNSIGNED NOT NULL,
  status VARCHAR(12) NOT NULL DEFAULT 'candidate',
  UNIQUE KEY nat (subject_entity_id, property, value_key), KEY val (value_entity_id)
) ENGINE=InnoDB;
CREATE TABLE fahares_sm0.judgements (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  statement_id BIGINT UNSIGNED NULL,
  verdict VARCHAR(12) NOT NULL,
  user_id BIGINT UNSIGNED NULL,
  decided_at DATETIME NULL,
  suggestion_id BIGINT UNSIGNED NULL,
  needs_review TINYINT NOT NULL DEFAULT 0,
  review_why VARCHAR(40) NULL,
  KEY st (statement_id)
) ENGINE=InnoDB;
CREATE TABLE fahares_sm0.judgement_attestations (
  judgement_id BIGINT UNSIGNED NOT NULL, attestation_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (judgement_id, attestation_id), KEY a (attestation_id)
) ENGINE=InnoDB;
INSERT INTO fahares_sm0.entities (type, legacy_id) SELECT 'manuscript', id FROM manuscripts ORDER BY id;
INSERT INTO fahares_sm0.entities (type, legacy_id) SELECT 'person', id FROM people ORDER BY id;
CREATE TABLE fahares_sm0.ms_entry (manuscript_id BIGINT UNSIGNED PRIMARY KEY, entry_id BIGINT UNSIGNED NOT NULL, KEY e (entry_id)) ENGINE=InnoDB
  SELECT citable_id manuscript_id,
         COALESCE(MIN(CASE WHEN is_primary=1 THEN id END), MIN(CASE WHEN origin='catalogue' THEN id END), MIN(id)) entry_id
  FROM source_entries WHERE citable_type LIKE '%Manuscript' AND status<>'rejected' GROUP BY citable_id;
SELECT (SELECT COUNT(*) FROM fahares_sm0.entities) entities, (SELECT COUNT(*) FROM fahares_sm0.ms_entry) ms_with_entry, (SELECT COUNT(*) FROM manuscripts) ms;
