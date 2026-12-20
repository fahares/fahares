
TRUNCATE fahares_sm0.judgements; TRUNCATE fahares_sm0.judgement_attestations;
-- an adopted suggestion rewrote the record: give the source back what it had said
UPDATE fahares_sm0.attestations r
  JOIN fahares_sm0.ms_entry me ON me.entry_id=r.source_entry_id
  JOIN field_suggestions s ON s.suggestable_id=me.manuscript_id AND s.field_name='scribe_name' AND s.kind='field' AND s.standing='adopted' AND s.status='approved'
  SET r.value_text=NULLIF(s.current_value,''), r.value_norm=TRIM(REGEXP_REPLACE(REGEXP_REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(NULLIF(s.current_value,''),'ي','ی'),'ى','ی'),'ك','ک'),'ة','ه'),'ۀ','ه'),'أ','ا'),'إ','ا'),'آ','ا'),'ؤ','و'),'ئ','ی'),'[\\x{064B}-\\x{0652}\\x{0640}\\x{200C}\\x{200F}]',''),'[[:space:]]+',' ')), r.value_entity_id=NULL, r.method='record-before'
  WHERE r.method='record' AND r.stance='asserts' AND r.position=0;
DELETE FROM fahares_sm0.attestations WHERE method='record-before' AND value_text IS NULL;
INSERT INTO fahares_sm0.judgements (verdict,user_id,decided_at,suggestion_id)
SELECT CASE WHEN s.status='rejected' THEN 'reject' WHEN s.standing='alternative' THEN 'alternative' ELSE 'accept' END, s.reviewed_by, s.reviewed_at, s.id
FROM field_suggestions s JOIN fahares_sm0.attestations a ON a.suggestion_id=s.id;
INSERT INTO fahares_sm0.judgement_attestations SELECT j.id, a.id FROM fahares_sm0.judgements j JOIN fahares_sm0.attestations a ON a.suggestion_id=j.suggestion_id;
SELECT verdict,COUNT(*) FROM fahares_sm0.judgements GROUP BY 1; SELECT method,COUNT(*) FROM fahares_sm0.attestations WHERE method LIKE 'record-%' GROUP BY 1;
