import subprocess,sys,time
D='/tmp/claude-1000/s/930558306902/scratchpad'
def q(sql):
    r=subprocess.run([D+'/db.sh',sql],capture_output=True,text=True)
    if r.returncode or 'ERROR' in r.stderr: print('ERR',r.stderr[:400]); sys.exit(1)
    return [l.split('\t') for l in r.stdout.strip().split('\n')[1:]] if r.stdout.strip() else []
def rebuild():
    t=time.time(); q(open(D+'/sm0/04_rebuild.sql',encoding='utf-8').read()); q(open(D+'/sm0/05_view.sql',encoding='utf-8').read().split('SELECT COUNT(*) rows_in_view')[0]); return round(time.time()-t)
def state(): return q("SELECT COUNT(*), SUM(CRC32(CONCAT_WS('|',manuscript_id,is_bika,COALESCE(scribe_id,0),COALESCE(scribe_name,''),scribes,others))) FROM fahares_sm0.scribe_view")[0]
def J(where="needs_review=1"): return q(f"SELECT j.id,j.verdict,j.statement_id,j.needs_review,COALESCE(j.review_why,'-'),COALESCE(s.status,'-'),COALESCE(s.value_key,'-') FROM fahares_sm0.judgements j LEFT JOIN fahares_sm0.statements s ON s.id=j.statement_id WHERE {where}")
def V(ms): return q(f"SELECT manuscript_id,COALESCE(scribe_id,'-'),COALESCE(scribe_name,'-'),scribes,others FROM fahares_sm0.scribe_view WHERE manuscript_id IN ({ms})")
S='fahares_sm0'
print('rebuild',rebuild(),'s'); base=state(); print('baseline',base,'review:',J())
# --- A: a bare name with an «alternative» verdict is identified as a person other than the record's scribe
a=q(f"SELECT u.id,j.id,ms.legacy_id,j.statement_id FROM {S}.attestations u JOIN {S}.judgements j ON j.suggestion_id=u.suggestion_id AND j.verdict='alternative' AND j.needs_review=0 JOIN {S}.entities ms ON ms.id=u.subject_entity_id JOIN manuscripts m ON m.id=ms.legacy_id WHERE u.value_entity_id IS NULL AND m.scribe_id IS NOT NULL ORDER BY u.id LIMIT 2")
(uA,jA,mA,sA),(uB,jB,mB,sB)=a
other=q(f"SELECT id FROM {S}.entities WHERE type='person' ORDER BY id DESC LIMIT 1")[0][0]
print('A before',J(f"j.id={jA}"),V(mA))
q(f"UPDATE {S}.attestations SET value_entity_id={other} WHERE id={uA}"); rebuild()
print('A after ',J(f"j.id={jA}"),V(mA))
# --- B: the other one is identified as the record's own scribe
own=q(f"SELECT e.id FROM manuscripts m JOIN {S}.entities e ON e.type='person' AND e.legacy_id=m.scribe_id WHERE m.id={mB}")[0][0]
print('B before',J(f"j.id={jB}"),V(mB))
q(f"UPDATE {S}.attestations SET value_entity_id={own} WHERE id={uB}"); rebuild()
print('B after ',J(f"j.id={jB}"),V(mB))
q(f"UPDATE {S}.attestations SET value_entity_id=NULL WHERE id IN ({uA},{uB})")
# --- C: two records merged; one has «reject» on a name, the other gets a made-up «accept» on the same name
c=q(f"SELECT u.id,j.id,u.subject_entity_id,ms.legacy_id,u.value_text FROM {S}.attestations u JOIN {S}.judgements j ON j.suggestion_id=u.suggestion_id AND j.verdict='reject' JOIN {S}.entities ms ON ms.id=u.subject_entity_id LIMIT 1")[0]
uC,jC,eC,mC,name=c
m2=q(f"SELECT m.id,e.id FROM manuscripts m JOIN {S}.entities e ON e.type='manuscript' AND e.legacy_id=m.id WHERE m.scribe_id IS NOT NULL AND m.id<>{mC} AND m.id NOT IN (SELECT suggestable_id FROM field_suggestions WHERE field_name='scribe_name') ORDER BY m.id LIMIT 1")[0]
q(f"INSERT INTO {S}.attestations (id,kind,subject_entity_id,property,value_text,value_norm,method) SELECT 9000001,'user',{m2[1]},'scribe',value_text,value_norm,'test' FROM {S}.attestations WHERE id={uC}; INSERT INTO {S}.judgements (id,verdict) VALUES (9000001,'accept'); INSERT INTO {S}.judgement_attestations VALUES (9000001,9000001)")
rebuild(); print('C before',J(f"j.id IN ({jC},9000001)"),V(f"{mC},{m2[0]}"))
q(f"UPDATE {S}.entities SET merged_into={eC} WHERE id={m2[1]}"); rebuild()
print('C merged',J(f"j.id IN ({jC},9000001)"),V(f"{mC},{m2[0]}"))
q(f"UPDATE {S}.entities SET merged_into=NULL WHERE id={m2[1]}"); rebuild()
print('C undone',J(f"j.id IN ({jC},9000001)"),V(f"{mC},{m2[0]}"))
q(f"DELETE FROM {S}.attestations WHERE id=9000001; DELETE FROM {S}.judgements WHERE id=9000001; DELETE FROM {S}.judgement_attestations WHERE judgement_id=9000001")
# --- D: an «accept» that rested on two entries; one entry is then moved to another record
d=q(f"SELECT c.id,r.id,c.source_entry_id,ms.legacy_id FROM {S}.attestations c JOIN {S}.attestations r ON r.statement_id=c.statement_id AND r.method='record' JOIN {S}.statements st ON st.id=c.statement_id JOIN {S}.entities ms ON ms.id=st.subject_entity_id WHERE c.method='confirmed' AND c.stance='asserts' AND st.status='candidate' ORDER BY c.id LIMIT 1")[0]
cD,rD,eD,mD=d
m3=q(f"SELECT id FROM manuscripts WHERE id NOT IN ({mD},{mC},{m2[0]}) AND scribe_id IS NULL AND is_bika=0 ORDER BY id LIMIT 1")[0][0]
q(f"INSERT INTO {S}.judgements (id,verdict) VALUES (9000002,'accept'); INSERT INTO {S}.judgement_attestations VALUES (9000002,{cD}),(9000002,{rD})")
rebuild(); print('D before',J("j.id=9000002"),V(f"{mD},{m3}"))
q(f"INSERT INTO {S}.entry_moves VALUES ({eD},{m3})"); rebuild()
print('D split ',J("j.id=9000002"),V(f"{mD},{m3}"))
q(f"TRUNCATE {S}.entry_moves; DELETE FROM {S}.judgements WHERE id=9000002; DELETE FROM {S}.judgement_attestations WHERE judgement_id=9000002")
print('rebuild',rebuild(),'s'); end=state(); print('end',end,'same as baseline:',end==base)
