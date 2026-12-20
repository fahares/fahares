USE fahares_sm0;
DROP PROCEDURE IF EXISTS rebuild_one;
DROP PROCEDURE IF EXISTS rebuild_many;
DELIMITER //
CREATE PROCEDURE rebuild_one(IN m BIGINT UNSIGNED, IN ctype VARCHAR(100))
BEGIN
  DECLARE ent BIGINT UNSIGNED;
  SELECT id INTO ent FROM entities WHERE type='manuscript' AND legacy_id=m;
  DELETE FROM r1; DELETE FROM r1n;
  INSERT INTO r1 SELECT a.id, COALESCE(ve.merged_into, ve.id), LEFT(a.value_norm,190),
      CASE WHEN a.stance='absent' THEN 'absent' WHEN ve.id IS NOT NULL THEN CONCAT('e:', COALESCE(ve.merged_into, ve.id)) ELSE CONCAT('n:', LEFT(a.value_norm,180)) END,
      a.value_text, a.source_entry_id, a.position, a.method, a.kind
    FROM fahares_prod.source_entries e JOIN attestations a ON a.source_entry_id=e.id LEFT JOIN entities ve ON ve.id=a.value_entity_id
    WHERE e.citable_type=ctype AND e.citable_id=m;
  INSERT IGNORE INTO r1 SELECT a.id, COALESCE(ve.merged_into, ve.id), LEFT(a.value_norm,190),
      CASE WHEN a.stance='absent' THEN 'absent' WHEN ve.id IS NOT NULL THEN CONCAT('e:', COALESCE(ve.merged_into, ve.id)) ELSE CONCAT('n:', LEFT(a.value_norm,180)) END,
      a.value_text, a.source_entry_id, a.position, a.method, a.kind
    FROM attestations a LEFT JOIN entities ve ON ve.id=a.value_entity_id WHERE a.subject_entity_id=ent;
  INSERT IGNORE INTO r1n SELECT value_norm, value_key, value_entity FROM r1 WHERE value_entity IS NOT NULL AND value_norm IS NOT NULL;
  UPDATE r1 t JOIN r1n p ON p.value_norm=t.value_norm SET t.value_key=p.value_key, t.value_entity=p.value_entity WHERE t.value_entity IS NULL AND t.value_key LIKE 'n:%';
  -- statements keep their ids: upsert by the natural key, drop the ones that lost every attestation
  INSERT INTO statements (subject_entity_id,property,value_key,value_entity_id,value_text,attestations,sources)
    SELECT ent,'scribe',value_key,MAX(value_entity),MIN(vt),COUNT(*),COUNT(DISTINCT se) FROM r1 GROUP BY value_key
    ON DUPLICATE KEY UPDATE value_entity_id=VALUES(value_entity_id), value_text=VALUES(value_text), attestations=VALUES(attestations), sources=VALUES(sources), status='candidate';
  DELETE s FROM statements s LEFT JOIN r1 ON r1.value_key=s.value_key WHERE s.subject_entity_id=ent AND s.property='scribe' AND r1.attestation_id IS NULL;
  UPDATE attestations a JOIN r1 ON r1.attestation_id=a.id JOIN statements s ON s.subject_entity_id=ent AND s.property='scribe' AND s.value_key=r1.value_key SET a.statement_id=s.id;
  -- judgements that saw one of these attestations
  UPDATE judgements j JOIN (SELECT ja.judgement_id, MIN(a.statement_id) st, COUNT(DISTINCT a.statement_id) n FROM judgement_attestations ja JOIN attestations a ON a.id=ja.attestation_id
        WHERE ja.judgement_id IN (SELECT ja2.judgement_id FROM judgement_attestations ja2 JOIN r1 ON r1.attestation_id=ja2.attestation_id) GROUP BY 1) x ON x.judgement_id=j.id
    SET j.statement_id=IF(x.n=1,x.st,NULL), j.needs_review=IF(x.n=1,0,1), j.review_why=IF(x.n=1,NULL,'split');
  UPDATE judgements j JOIN statements s ON s.id=j.statement_id AND s.subject_entity_id=ent SET j.needs_review=1, j.review_why='new support'
    WHERE j.needs_review=0 AND j.verdict<>'accept' AND EXISTS (SELECT 1 FROM attestations a WHERE a.statement_id=j.statement_id AND a.method='record'
          AND NOT EXISTS (SELECT 1 FROM judgement_attestations ja WHERE ja.judgement_id=j.id AND ja.attestation_id=a.id));
  UPDATE statements s JOIN judgements j ON j.statement_id=s.id AND j.needs_review=0 SET s.status=CASE j.verdict WHEN 'accept' THEN 'accepted' WHEN 'reject' THEN 'rejected' ELSE 'alternative' END WHERE s.subject_entity_id=ent;
  -- the record's row of the projection
  DELETE FROM scribe_view WHERE manuscript_id=m;
  INSERT INTO scribe_view
  SELECT m, MAX(s.value_key='absent' AND eff.pos IS NOT NULL), MAX(CASE WHEN eff.pos=0 THEN pe.legacy_id END), MAX(CASE WHEN eff.pos=0 THEN eff.name END),
         SUM(eff.pos IS NOT NULL AND s.value_key<>'absent'), SUM(eff.pos IS NULL), MAX(eff.basis)
  FROM statements s LEFT JOIN entities pe ON pe.id=s.value_entity_id
  LEFT JOIN (SELECT a.statement_id, MIN(a.position) pos, MIN(a.value_text) name, IF(MAX(a.kind='user'),'judged','source') basis
     FROM attestations a JOIN statements st ON st.id=a.statement_id
     WHERE st.subject_entity_id=ent AND ((st.status='accepted') OR (a.method='record' AND st.status='candidate'
           AND NOT EXISTS (SELECT 1 FROM statements x WHERE x.subject_entity_id=ent AND x.status='accepted')))
     GROUP BY a.statement_id) eff ON eff.statement_id=s.id
  WHERE s.subject_entity_id=ent HAVING COUNT(*)>0;
END//
CREATE PROCEDURE rebuild_many(IN n INT, IN step INT)
BEGIN
  DECLARE i INT DEFAULT 0; DECLARE m BIGINT UNSIGNED; DECLARE ctype VARCHAR(100); DECLARE t0 DATETIME(6);
  CREATE TEMPORARY TABLE IF NOT EXISTS r1 (attestation_id BIGINT UNSIGNED PRIMARY KEY, value_entity BIGINT UNSIGNED NULL, value_norm VARCHAR(190) NULL, value_key VARCHAR(190), vt VARCHAR(600) NULL, se BIGINT UNSIGNED NULL, position SMALLINT, method VARCHAR(20), kind VARCHAR(12), KEY k (value_key)) ENGINE=MEMORY;
  CREATE TEMPORARY TABLE IF NOT EXISTS r1n (value_norm VARCHAR(190) PRIMARY KEY, value_key VARCHAR(190), value_entity BIGINT UNSIGNED) ENGINE=MEMORY;
  SELECT citable_type INTO ctype FROM fahares_prod.source_entries WHERE citable_type LIKE '%Manuscript' LIMIT 1;
  CREATE TEMPORARY TABLE ids (n INT AUTO_INCREMENT PRIMARY KEY, m BIGINT UNSIGNED);
  INSERT INTO ids (m) SELECT DISTINCT e.legacy_id FROM judgements j JOIN judgement_attestations ja ON ja.judgement_id=j.id JOIN attestations a ON a.id=ja.attestation_id JOIN entities e ON e.id=a.subject_entity_id;
  SELECT COUNT(*) judged_records FROM ids;
  INSERT INTO ids (m) SELECT manuscript_id FROM scribe_view WHERE manuscript_id % step = 0 ORDER BY manuscript_id LIMIT n;
  SET t0=NOW(6);
  WHILE i < (SELECT MAX(n) FROM ids) DO SET i=i+1; SELECT ids.m INTO m FROM ids WHERE ids.n=i; CALL rebuild_one(m, ctype); END WHILE;
  SELECT i records, ROUND(TIMESTAMPDIFF(MICROSECOND,t0,NOW(6))/1000) total_ms, ROUND(TIMESTAMPDIFF(MICROSECOND,t0,NOW(6))/1000/i,2) ms_each;
END//
DELIMITER ;
CALL rebuild_many(2000, 150);
SELECT COUNT(*), SUM(CRC32(CONCAT_WS('|',manuscript_id,is_bika,COALESCE(scribe_id,0),COALESCE(scribe_name,''),scribes,others))) FROM fahares_sm0.scribe_view;
SELECT status,COUNT(*) FROM statements GROUP BY 1; SELECT needs_review,COUNT(*) FROM judgements GROUP BY 1;
