
-- rebuild: statements are computed from attestations, identity links and merges
DROP TABLE IF EXISTS fahares_sm0.res;
CREATE TABLE fahares_sm0.res (attestation_id BIGINT UNSIGNED PRIMARY KEY, subject BIGINT UNSIGNED, value_entity BIGINT UNSIGNED NULL, value_norm VARCHAR(600) NULL, value_key VARCHAR(190), KEY s (subject, value_key), KEY sn (subject, value_norm(100))) ENGINE=InnoDB
SELECT a.id attestation_id,
       COALESCE(sm2.id, sm.id, su.merged_into, a.subject_entity_id) subject,
       COALESCE(ve.merged_into, ve.id) value_entity, a.value_norm,
       CASE WHEN a.stance='absent' THEN 'absent' WHEN ve.id IS NOT NULL THEN CONCAT('e:', COALESCE(ve.merged_into, ve.id)) ELSE CONCAT('n:', LEFT(a.value_norm,180)) END value_key
FROM fahares_sm0.attestations a
LEFT JOIN source_entries e ON e.id=a.source_entry_id
LEFT JOIN fahares_sm0.entry_moves mv ON mv.entry_id=a.source_entry_id
LEFT JOIN fahares_sm0.entities sm ON sm.type='manuscript' AND sm.legacy_id=COALESCE(mv.manuscript_id, e.citable_id)
LEFT JOIN fahares_sm0.entities sm2 ON sm2.id=sm.merged_into
LEFT JOIN fahares_sm0.entities su ON su.id=a.subject_entity_id
LEFT JOIN fahares_sm0.entities ve ON ve.id=a.value_entity_id;
-- comparison rule of «کاتب»: a bare name and a linked person with that name are one value
DROP TABLE IF EXISTS fahares_sm0.res_named;
CREATE TABLE fahares_sm0.res_named (subject BIGINT UNSIGNED, value_norm VARCHAR(190), value_key VARCHAR(190), value_entity BIGINT UNSIGNED, PRIMARY KEY (subject, value_norm)) ENGINE=InnoDB
  SELECT subject, LEFT(value_norm,190) value_norm, MIN(value_key) value_key, MIN(value_entity) value_entity FROM fahares_sm0.res WHERE value_entity IS NOT NULL AND value_norm IS NOT NULL GROUP BY 1,2;
UPDATE fahares_sm0.res t JOIN fahares_sm0.res_named p ON p.subject=t.subject AND p.value_norm=LEFT(t.value_norm,190)
  SET t.value_key=p.value_key, t.value_entity=p.value_entity WHERE t.value_entity IS NULL AND t.value_key LIKE 'n:%';
DROP TABLE IF EXISTS fahares_sm0.statements_new;
CREATE TABLE fahares_sm0.statements_new LIKE fahares_sm0.statements;
INSERT INTO fahares_sm0.statements_new (subject_entity_id,property,value_key,value_entity_id,value_text,attestations,sources)
SELECT r.subject,'scribe',r.value_key,MAX(r.value_entity),MIN(a.value_text),COUNT(*),COUNT(DISTINCT a.source_entry_id)
FROM fahares_sm0.res r JOIN fahares_sm0.attestations a ON a.id=r.attestation_id GROUP BY r.subject, r.value_key;
RENAME TABLE fahares_sm0.statements TO fahares_sm0.statements_old, fahares_sm0.statements_new TO fahares_sm0.statements; DROP TABLE fahares_sm0.statements_old;
UPDATE fahares_sm0.attestations a JOIN fahares_sm0.res r ON r.attestation_id=a.id JOIN fahares_sm0.statements s ON s.subject_entity_id=r.subject AND s.property='scribe' AND s.value_key=r.value_key SET a.statement_id=s.id;
-- judgements follow the attestations the reviewer saw
UPDATE fahares_sm0.judgements j SET j.statement_id=NULL, j.needs_review=0, j.review_why=NULL;
UPDATE fahares_sm0.judgements j JOIN (SELECT ja.judgement_id, MIN(a.statement_id) st, COUNT(DISTINCT a.statement_id) n FROM fahares_sm0.judgement_attestations ja JOIN fahares_sm0.attestations a ON a.id=ja.attestation_id GROUP BY 1) x ON x.judgement_id=j.id
  SET j.statement_id=IF(x.n=1,x.st,NULL), j.needs_review=IF(x.n=1,0,1), j.review_why=IF(x.n=1,NULL,'split');
UPDATE fahares_sm0.judgements j JOIN (SELECT statement_id FROM fahares_sm0.judgements WHERE statement_id IS NOT NULL GROUP BY 1 HAVING COUNT(DISTINCT verdict)>1) x ON x.statement_id=j.statement_id
  SET j.needs_review=1, j.review_why='conflicting verdicts';
-- a statement that gained a source's attestation the reviewer never saw: a verdict against it is not carried over silently
UPDATE fahares_sm0.judgements j SET j.needs_review=1, j.review_why='new support'
  WHERE j.needs_review=0 AND j.verdict<>'accept' AND EXISTS (SELECT 1 FROM fahares_sm0.attestations a WHERE a.statement_id=j.statement_id AND a.method='record'
        AND NOT EXISTS (SELECT 1 FROM fahares_sm0.judgement_attestations ja WHERE ja.judgement_id=j.id AND ja.attestation_id=a.id));
UPDATE fahares_sm0.statements s JOIN fahares_sm0.judgements j ON j.statement_id=s.id AND j.needs_review=0 SET s.status=CASE j.verdict WHEN 'accept' THEN 'accepted' WHEN 'reject' THEN 'rejected' ELSE 'alternative' END;
SELECT COUNT(*) statements, SUM(attestations>1) multi_attested, SUM(sources>1) multi_source FROM fahares_sm0.statements;
SELECT status,COUNT(*) FROM fahares_sm0.statements GROUP BY 1; SELECT needs_review,review_why,COUNT(*) FROM fahares_sm0.judgements GROUP BY 1,2;
