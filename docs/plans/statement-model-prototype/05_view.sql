DROP TABLE IF EXISTS fahares_sm0.scribe_view;
CREATE TABLE fahares_sm0.scribe_view (manuscript_id BIGINT UNSIGNED PRIMARY KEY, is_bika TINYINT, scribe_id BIGINT UNSIGNED NULL, scribe_name VARCHAR(600) NULL, scribes SMALLINT, others SMALLINT, basis VARCHAR(12)) ENGINE=InnoDB
SELECT ms.legacy_id manuscript_id,
       MAX(s.value_key='absent' AND eff.pos IS NOT NULL) is_bika,
       MAX(CASE WHEN eff.pos=0 THEN pe.legacy_id END) scribe_id,
       MAX(CASE WHEN eff.pos=0 THEN eff.name END) scribe_name,
       SUM(eff.pos IS NOT NULL AND s.value_key<>'absent') scribes,
       SUM(eff.pos IS NULL) others,
       MAX(eff.basis) basis
FROM fahares_sm0.statements s
JOIN fahares_sm0.entities ms ON ms.id=s.subject_entity_id
LEFT JOIN fahares_sm0.entities pe ON pe.id=s.value_entity_id
LEFT JOIN (
  -- the effective statements of a record: a judged «accept» first, else what the record's own source says
  SELECT a.statement_id, MIN(a.position) pos, MIN(a.value_text) name, IF(MAX(a.kind='user'),'judged','source') basis
  FROM fahares_sm0.attestations a
  JOIN fahares_sm0.statements st ON st.id=a.statement_id
  WHERE (st.status='accepted')
     OR (a.method='record' AND st.status='candidate'
         AND NOT EXISTS (SELECT 1 FROM fahares_sm0.statements x WHERE x.subject_entity_id=st.subject_entity_id AND x.status='accepted'))
  GROUP BY a.statement_id
) eff ON eff.statement_id=s.id
GROUP BY ms.legacy_id;
SELECT COUNT(*) rows_in_view, SUM(is_bika) bika, SUM(scribe_id IS NOT NULL) linked, SUM(scribe_name IS NOT NULL) named, SUM(scribes>1) multi, SUM(others>0) with_other_views FROM fahares_sm0.scribe_view;
SELECT 'bika differs' what, COUNT(*) n FROM manuscripts m LEFT JOIN fahares_sm0.scribe_view v ON v.manuscript_id=m.id WHERE m.is_bika<>COALESCE(v.is_bika,0)
UNION ALL SELECT 'scribe_id differs', COUNT(*) FROM manuscripts m LEFT JOIN fahares_sm0.scribe_view v ON v.manuscript_id=m.id WHERE NOT (m.scribe_id <=> v.scribe_id)
UNION ALL SELECT 'name present differs', COUNT(*) FROM manuscripts m LEFT JOIN fahares_sm0.scribe_view v ON v.manuscript_id=m.id WHERE (m.scribe_name<>'' AND m.scribe_name IS NOT NULL) <> (v.scribe_name IS NOT NULL)
UNION ALL SELECT 'records without a scribe statement', COUNT(*) FROM manuscripts m LEFT JOIN fahares_sm0.scribe_view v ON v.manuscript_id=m.id WHERE v.manuscript_id IS NULL;
SELECT m.id, m.scribe_id, v.scribe_id vid, LEFT(m.scribe_name,40) n, LEFT(v.scribe_name,40) vn, v.basis, v.scribes FROM manuscripts m LEFT JOIN fahares_sm0.scribe_view v ON v.manuscript_id=m.id WHERE NOT (m.scribe_id <=> v.scribe_id) LIMIT 8;
