
TRUNCATE fahares_sm0.attestations;
-- 1. the record's own scribes (manuscript_people), attributed to the entry the record was built from
INSERT INTO fahares_sm0.attestations (kind,source_entry_id,subject_entity_id,property,value_entity_id,value_text,certainty,hedge_raw,note,position,method)
SELECT 'source', me.entry_id, IF(me.entry_id IS NULL, ms.id, NULL), 'scribe', pe.id, COALESCE(NULLIF(mp.name,''), IF(mp.position=0, NULLIF(m0.scribe_name,''), NULL), p.name), mp.certainty, mp.hedge_raw, mp.note, mp.position, 'record'
FROM manuscript_people mp
JOIN manuscripts m0 ON m0.id=mp.manuscript_id
JOIN fahares_sm0.entities ms ON ms.type='manuscript' AND ms.legacy_id=mp.manuscript_id
LEFT JOIN fahares_sm0.ms_entry me ON me.manuscript_id=mp.manuscript_id
LEFT JOIN people p ON p.id=mp.person_id
LEFT JOIN fahares_sm0.entities pe ON pe.type='person' AND pe.legacy_id=mp.person_id
WHERE mp.role='scribe';
-- 1b. a scribe name on the record with no people row
INSERT INTO fahares_sm0.attestations (kind,source_entry_id,subject_entity_id,property,value_entity_id,value_text,method)
SELECT 'source', me.entry_id, IF(me.entry_id IS NULL, ms.id, NULL), 'scribe', pe.id, m.scribe_name, 'record'
FROM manuscripts m
JOIN fahares_sm0.entities ms ON ms.type='manuscript' AND ms.legacy_id=m.id
LEFT JOIN fahares_sm0.ms_entry me ON me.manuscript_id=m.id
LEFT JOIN fahares_sm0.entities pe ON pe.type='person' AND pe.legacy_id=m.scribe_id
WHERE m.scribe_name<>'' AND NOT EXISTS (SELECT 1 FROM manuscript_people mp WHERE mp.manuscript_id=m.id AND mp.role='scribe');
-- 2. «بی‌کا»: the source says there is no scribe
INSERT INTO fahares_sm0.attestations (kind,source_entry_id,subject_entity_id,property,stance,method)
SELECT 'source', me.entry_id, IF(me.entry_id IS NULL, ms.id, NULL), 'scribe', 'absent', 'record'
FROM manuscripts m JOIN fahares_sm0.entities ms ON ms.type='manuscript' AND ms.legacy_id=m.id
LEFT JOIN fahares_sm0.ms_entry me ON me.manuscript_id=m.id WHERE m.is_bika=1;
UPDATE fahares_sm0.attestations SET value_norm=TRIM(REGEXP_REPLACE(REGEXP_REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(value_text,'ي','ی'),'ى','ی'),'ك','ک'),'ة','ه'),'ۀ','ه'),'أ','ا'),'إ','ا'),'آ','ا'),'ؤ','و'),'ئ','ی'),'[\\x{064B}-\\x{0652}\\x{0640}\\x{200C}\\x{200F}]',''),'[[:space:]]+',' ')) WHERE value_text IS NOT NULL;
-- 3. a first-hand entry that agreed with the record's scribe
INSERT INTO fahares_sm0.attestations (kind,source_entry_id,property,stance,value_entity_id,value_text,value_norm,position,method)
SELECT 'source', e.id, 'scribe', a.stance, a.value_entity_id, a.value_text, a.value_norm, a.position, 'confirmed'
FROM source_entries e
JOIN fahares_sm0.ms_entry me ON me.manuscript_id=e.citable_id AND me.entry_id<>e.id
JOIN fahares_sm0.attestations a ON a.source_entry_id=me.entry_id AND a.method='record'
WHERE e.citable_type LIKE '%Manuscript' AND e.confirmed_fields LIKE '%scribe_name%';
-- 4. a first-hand entry that said something else
INSERT INTO fahares_sm0.attestations (kind,source_entry_id,property,value_text,value_norm,raw_text,method)
SELECT 'source', c.source_entry_id, 'scribe', c.value_text, TRIM(REGEXP_REPLACE(REGEXP_REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(c.value_text,'ي','ی'),'ى','ی'),'ك','ک'),'ة','ه'),'ۀ','ه'),'أ','ا'),'إ','ا'),'آ','ا'),'ؤ','و'),'ئ','ی'),'[\\x{064B}-\\x{0652}\\x{0640}\\x{200C}\\x{200F}]',''),'[[:space:]]+',' ')), c.raw_text, 'claim'
FROM claims c WHERE c.field='scribe_name' AND c.source_entry_id IS NOT NULL;
-- 5. users' suggestions
INSERT INTO fahares_sm0.attestations (kind,subject_entity_id,property,value_text,value_norm,raw_text,method,author_id,suggestion_id)
SELECT 'user', ms.id, 'scribe', COALESCE(NULLIF(s.applied_value,''), s.suggested_value), TRIM(REGEXP_REPLACE(REGEXP_REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(NULLIF(s.applied_value,''), s.suggested_value),'ي','ی'),'ى','ی'),'ك','ک'),'ة','ه'),'ۀ','ه'),'أ','ا'),'إ','ا'),'آ','ا'),'ؤ','و'),'ئ','ی'),'[\\x{064B}-\\x{0652}\\x{0640}\\x{200C}\\x{200F}]',''),'[[:space:]]+',' ')), s.rationale_citation, 'suggestion', s.user_id, s.id
FROM field_suggestions s JOIN fahares_sm0.entities ms ON ms.type='manuscript' AND ms.legacy_id=s.suggestable_id
WHERE s.field_name='scribe_name' AND s.kind='field' AND s.suggestable_type LIKE '%Manuscript' AND s.status IN ('approved','rejected');
-- a user's name that is the record's linked scribe takes that person
UPDATE fahares_sm0.attestations u JOIN fahares_sm0.entities ms ON ms.id=u.subject_entity_id JOIN fahares_sm0.ms_entry me ON me.manuscript_id=ms.legacy_id
  JOIN fahares_sm0.attestations r ON r.source_entry_id=me.entry_id AND r.method='record' AND r.value_norm=u.value_norm AND r.value_entity_id IS NOT NULL
  SET u.value_entity_id=r.value_entity_id WHERE u.kind='user';
SELECT kind,method,stance,COUNT(*) n, SUM(value_entity_id IS NOT NULL) linked, SUM(source_entry_id IS NULL AND kind='source') no_entry FROM fahares_sm0.attestations GROUP BY 1,2,3;
