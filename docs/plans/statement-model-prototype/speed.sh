#!/bin/bash
# read speed on the prototype, each query three times, best time
D=/tmp/claude-1000/s/930558306902/scratchpad
t(){ best=999999; for i in 1 2 3; do s=$(date +%s%N); $D/db.sh "$2" >/dev/null; e=$(( ($(date +%s%N)-s)/1000000 )); [ $e -lt $best ] && best=$e; done; echo "$1: ${best} ms"; }
t "empty query (connection cost)" "SELECT 1"
t "today: copies of a scribe (manuscripts.scribe_id)" "SELECT COUNT(*) FROM manuscripts WHERE scribe_id=(SELECT scribe_id FROM manuscripts WHERE scribe_id IS NOT NULL GROUP BY 1 ORDER BY COUNT(*) DESC LIMIT 1)"
t "view: copies of a scribe, no index" "SELECT COUNT(*) FROM fahares_sm0.scribe_view WHERE scribe_id=427"
t "statements: copies of a scribe, every view counted" "SELECT COUNT(*) FROM fahares_sm0.statements WHERE value_entity_id=(SELECT id FROM fahares_sm0.entities WHERE type='person' AND legacy_id=427)"
t "one record: its statements with attestations and sources" "SELECT s.id,s.status,s.value_text,a.kind,a.method,e.source_id,e.volume_number,e.page_start FROM fahares_sm0.entities ms JOIN fahares_sm0.statements s ON s.subject_entity_id=ms.id JOIN fahares_sm0.attestations a ON a.statement_id=s.id LEFT JOIN source_entries e ON e.id=a.source_entry_id WHERE ms.type='manuscript' AND ms.legacy_id=22129"
t "50 records of a list page: view rows" "SELECT * FROM fahares_sm0.scribe_view WHERE manuscript_id BETWEEN 22100 AND 22150"
t "records with more than one view on the scribe" "SELECT COUNT(*) FROM fahares_sm0.scribe_view WHERE others>0"
