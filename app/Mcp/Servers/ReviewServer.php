<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\CommitReviewAction;
use App\Mcp\Tools\FindRecords;
use App\Mcp\Tools\ListOpenSuggestions;
use App\Mcp\Tools\ListSources;
use App\Mcp\Tools\ReadSourcePages;
use App\Mcp\Tools\RehearseReviewAction;
use App\Mcp\Tools\SearchSourceText;
use App\Mcp\Tools\ShowRecord;
use App\Mcp\Tools\ShowSourcePageImage;
use App\Mcp\Tools\ShowSuggestion;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

/**
 * The reviewers' desk for an assistant (step 14.892): what `suggestions:review` does on the command line, over MCP.
 * Reading is free; a change is rehearsed first and written only with the code the rehearsal gave.
 */
#[Name('Fahares review desk')]
#[Version('1.0.0')]
#[Instructions(<<<'TEXT'
Fahares (fahares.net) is a union catalogue of Islamic manuscripts. Researchers send correction suggestions; this server lets a reviewer read and decide them. Everything is in Persian: write notes to submitters in Persian, and after a word ending in silent heh write the ezafe as «ۀ».

Workflow: list-open-suggestions, then show-suggestion (and show-record / find-records to check the data). To change anything call rehearse-review-action: it runs the panel's own action inside a transaction that is rolled back and returns what would change plus a code. Show that result to the reviewer, and only after the reviewer agrees call commit-review-action with the code. Never commit without the reviewer's explicit yes for that rehearsal.

Actions and their input fields (the panel form's names). Pass `revision` from show-suggestion with every action on a suggestion, so an edit by the submitter in the meantime is noticed. `public_note` is read by the submitter (address them: «با سپاس از شما»); `admin_notes` only by reviewers.
- approve (field suggestion): applied_value (required, the value to store, may differ from the suggested one), pair_value (transliteration of a title), person_action (link|create|clear|text|unlink) with person_id, public_note, admin_notes.
- approve (relation suggestion): for a duplicate merge `keep` (target|source), `keep_place` (true when the two records are one copy catalogued under two libraries, the one it left and the one it is in now: the removed record's library and shelfmark stay on the kept one as a former location; needs the suggestion's own record to be the one removed) with `place_note` (a short Persian note shown beside it), and `fields` {"target": {"<field key>": "<option>"}} with the keys and options listed in show-suggestion's merge_fields; for a person's role `role`, `role_link` (target|manual|name), `role_person_id`, `role_name`; for a relation between two works `role` (e.g. part, translation, commentary; a leading ~ reverses the direction, so check `changes` in the rehearsal: work_id is the derived work, related_work_id the work it is made on); `alias` for another name of a person.
- reject: public_note, admin_notes.
- ask (a question to a signed-in submitter; the suggestion stays open): body.
- note (approve a research note such as a printed edition): note {the note's fields, as in payload}, public_note.
- resolve (close site feedback or a contact message as handled; public_note is sent to the sender): public_note, admin_notes.
- convert (make another suggestion out of this one, e.g. a relation out of free text): kind, target_type, target_ref, field_name, suggested_value, relation_target, role, close_original.
- create-work (no suggestion id; a work the site lacks, e.g. one a copy must be moved to; first make sure with find-records that it is not there): title (required), author_id (a person's id), alternative_titles (one to a line), composition_date_raw, subject_summary, language_summary, incipit_text, explicit_text, description. The new work's id is in `changes` (Work #id). If works of the same title exist the run is refused and names them; pass confirm_duplicate: true only when the work is really another one. A suggestion to move a copy there (move_to_work) is then converted or raised with relation_target set to the new work.
- raise (no suggestion id: a new suggestion for what you found yourself while checking the data, with nothing to convert; it joins the queue and is decided by its own approve): the same fields as convert, with target_ref required (a record's id or link), rationale_citation for the evidence, and credit_name for whose finding it is (default «فهارس»). Use it instead of converting an unrelated suggestion. discard-derived takes back one you raised.
- close-converted, discard-derived, reopen, reviewer-note.
- direct-edit (no suggestion; corrects one field of a record): type (work|manuscript|person…), id, field_name, suggested_value, pair_value, person_id.
- merge-people (no suggestion): source_id (removed), target_id (kept), compared "<source>-<target>", fields {"name": "alias", …}.

Sources: any printed page of any source the site holds can be read, cited or not: list-sources gives each source's code and, with a code, its volumes and which pages have text and images; read-source-pages gives the transcribed text, show-source-page-image the scan, search-source-text the pages of a source holding a phrase. A record's `citations` (show-record, show-suggestion) name the source, volume and pages where it is described; a work whose address ends in -v5-204 is Fankha volume 5 page 204. The transcriptions are mostly OCR: before accepting or rejecting a reading that turns on a letter or a number, look at the scan.

A change is undone from the panel's audit log, not from here.
TEXT)]
class ReviewServer extends Server
{
    protected array $tools = [
        ListOpenSuggestions::class,
        ShowSuggestion::class,
        ShowRecord::class,
        FindRecords::class,
        ListSources::class,
        ReadSourcePages::class,
        ShowSourcePageImage::class,
        SearchSourceText::class,
        RehearseReviewAction::class,
        CommitReviewAction::class,
    ];
}
