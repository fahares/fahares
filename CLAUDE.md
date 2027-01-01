# Working rules for parallel sessions

Several Claude sessions often work on this repository at once, each in its own worktree. These rules keep their step
numbers and deploys from colliding.

## Persian spelling

- After a word ending in a silent heh, write the ezafe as «ۀ» (U+06C0): «صفحۀ»، «نسخۀ»، «همۀ»، «کتابخانۀ». Never «ه‌ی»
  (heh, ZWNJ, yeh). This holds for the site's templates, interface strings, PHP strings, config and editorial content,
  for the docs you write, for your replies to the user, and for any text you suggest to the user.
- The texts of sources (Fankha's `raw_text`, `source_pages`, page images' text) keep the spelling of the print.
- Code that reads source text or users' queries may still need to match «ه‌ی» as an input form: keep such patterns and
  lists, and add «ۀ» beside them.

## Interface strings (the site in more than one language)

The public site is being made multilingual (backlog item 138, `docs/plans/i18n-arabic.md`); Arabic is off in production
until it is whole.

- Every language is under its prefix, Persian too (`/fa/…`, step 14.719); an address without one is an old address
  that moves to `/fa/…`. Take an address from `route()`, or from `Locales::to('/my/desk/notes')` where a script adds an
  id to it; never write `url('/works/…')` or a bare path in a template, a script or a test's GET.
- In a public template, show numbers with `Num::digits` / `Num::num` and the site's own dates with `@jdate` or
  `LocalDate::format`, not `Fa::` or `Jalali::`: a test fails on those. `Fa` and `Jalali` stay for keys, index fields,
  stored data, commands and the panel.
- In a public template, name a side by the reading direction, not by left and right (step 14.654): `ms-`/`me-`,
  `ps-`/`pe-`, `start-`/`end-`, `text-start`/`text-end`, `border-s`/`border-e`, `rounded-s`/`rounded-e`. On a
  right-to-left page «start» is the right: `ml-2` is `me-2`, `text-left` is `text-end`, `right-0` is `start-0`; on an
  element with its own `dir="ltr"` it is the other way round. `LogicalClassesTest` fails on a physical class and lists
  the few places where one is meant (a thing centred with `left-1/2 -translate-x-1/2`, the password field's eye
  button). The panel is not held to this.
- In a public template (all of them are wrapped, the account and desk pages too, since step 14.614; the panel is
  not), write new interface text as
  `{{ __('متن فارسی') }}`, a sentence with a name or number in it as `__('… :name …', [...])` or
  `trans_choice(':count …', $n, ['count' => Num::num($n)])`, and add its Arabic to `lang/ar.json`.
  `scripts/dev/i18n-keys --missing` lists what has no Arabic yet, and `TranslationsTest` fails on it. The terms are in
  `docs/plans/i18n-glossary.md`. Count sentences go through `trans_choice`: `__()` prints an Arabic value with plural
  forms whole. Where one word of a sentence varies, choose between two whole keys
  (`__($many ? 'جلدهای :numbers' : 'جلد :numbers', …)`), not a key with the word as a placeholder. `scripts/dev/i18n-left <template>` lists the lines of a template that still hold
  bare Persian text.
- The site's name, title and one-sentence introduction are in `App\Support\SiteIdentity` (step 14.874): print
  `SiteIdentity::name()`, `tagline()`, `title()` or `introduction()`, never the wording itself (`SiteIdentityTest`). The
  panel sets them, with the logo, the share image, the site's email and phones («هویت سایت», step 14.879): take those from
  `SiteIdentity::logo($size)`, `shareImage()`, `email()` and `phones()`, not from a file or an address written by hand.
- One sentence is one key, even with a link, a tag or a live value in the middle: pass that piece as a placeholder and
  print the sentence raw, with every value escaped by hand:
  `{!! __('نام شما پس از :link منتشر می‌شود.', ['link' => '<a href="' . e($url) . '">' . e($text) . '</a>']) !!}`;
  an Alpine value goes in as its element (`'<strong x-text="n"></strong>'`), and a sentence built in JavaScript as
  `'{{ __('«:label» ذخیره شد.') }}'.replace(':label', label)`. Never cut a sentence into keys around the tag («نام شما
  پس از» + link + «منتشر می‌شود»): another language cannot reorder the pieces. Do not write `@endphp` right before
  `{!!`: Blade leaves both uncompiled.
- Interface text built in PHP for a public page goes through `__()` / `trans_choice()` where it is built. A label
  kept in a class constant or a `config/` array stays Persian there and is translated where it is printed
  (`__(self::LABELS[$key])`, `{{ __($label) }}`), never before it is compared, stored, indexed or cached. Put a comment
  with `@i18n` right above that constant or array entry, so its strings count as keys (`// @i18n label, note` takes only
  the values of those array keys, for an array that also holds data). Still Persian in PHP: the sentences of
  `Contributions`, `app/Review` and `SuggestionRegistry`, the panel, commands, notifications and exports.
- In a script (`resources/js`), interface text is `t('متن فارسی')` and a number `num(n)`, both from `./i18n`; a value
  goes in by name, `t('صفحۀ :page از :last', { page, last })`. The key is a plain single-quoted string right inside
  `t(`. In a template's inline script the digits' locale is `'{{ \App\Support\JsStrings::locale() }}'`, not `'fa-IR'`.
- The vocabulary is data that is shown in the page's language (step 14.632): the name of a subject, language, script
  or library prints as `$model->tr('name')` (`HasTranslations`; a library's `display_name` and `short_name` already do,
  `raw_display_name` is the Persian one for what is stored, exported or compared), and a city, country, dynasty or a
  script list kept as a string as `Vocab::term($word)` / `Vocab::terms($list)`. The Arabic drafts are in
  `lang/ar/vocab.php` by the Persian word; a name written in the panel (`admin/translations`) stands above them. Only
  what is shown changes: addresses, filter values, index fields and stored text keep the Persian word.
- A person's name is data that is shown in Arabic spelling on an Arabic page (step 14.642): print it as
  `$person->tr('name')` and one of the other names as `$person->trAlias($alias)`; `$work->author_label` and
  `$manuscript->scribe_label` already do for a linked person. The Arabic name is in `people.name_ar`, with its source
  in `name_ar_source` (`rule`, `model`, `manual`), and the Arabic of the other names in `aliases_ar`. A name written in
  the panel's person form is `manual`, and no draft replaces it (`people:arabic-names`). Only what is shown changes:
  addresses, comparisons, index fields, exports and stored text keep `name`, and the Persian name is never rewritten.
  It is a change of spelling, not a translation (`docs/plans/i18n-glossary.md`).
- A cataloguer's name is shown the same way (step 14.696): `$cataloger->tr('name')`, from `catalogers.name_ar` (with
  `name_ar_source`; one written in the panel's cataloguer form is `manual`). The address, index fields and exports keep
  `name`; a list built from cached rows holding the Persian name uses `Cataloger::arabicNames($ids)`.
- A long text of a cataloguer may have a translation written by a language model (step 14.664,
  `docs/plans/i18n-machine-translation.md`): a row of `machine_translations` for one wording of the text
  (`source_hash`), shown by `MachineTranslations::of($record, $field, $language)` in place of the text where the
  language has `machine_translation` on, with the text itself closed below it. The text is never changed, and a row
  with the origin `edited` is never replaced by a run (`mt:export`, `scripts/dev/mt-translate`, `mt:import`).
  A manuscript's note texts (`residual_notes`, `editorial_notes`) repeat on many copies, so their translations are
  kept by the text in `machine_text_translations` and found with `MachineTranslations::texts()` (step 14.666).
  The typed notes (`manuscript_notes.text`) are in the nightly `mt:translate` too, each sent with its type as `kind`
  (step 14.757): what the cataloguer reports is translated, what was copied from the manuscript itself (a seal's
  legend, an owner's or endowment note, a colophon, a verse) stays letter for letter, with or without quotation marks.
- A work's title is shown on an Arabic page with Arabic letters (step 14.738): print it as `$work->shown_title`
  (`shown_clean_title`), which turns the «ک» and «ی» of an Arabic title into «ك» and «ي» (`App\Support\ArabicSpelling`)
  and leaves a Persian title, and the title of a work said to be in another language, as it is. Addresses, comparisons, index fields, exports and stored text keep
  `primary_title`.
- A source's title is never replaced by a translation (step 14.740): print it as `$source->shown_title` (its own
  letters; Arabic letters for a source written in Arabic) and, where the title is a heading, its translation under it
  with `<x-source.translation :source="$source" />`. A compact place prints `$source->shown_name` (the short name in
  the page's language). The Arabic drafts are in `lang/ar/sources.php` by the source's code; one written in the panel
  stands above them. Citations to copy, exports, addresses and comparisons keep `title` and `short_name`.
- What else a source's page says of the book is shown in the page's language (step 14.778): `$source->shown('compiler')`
  (also `publisher`, `edition_label`, `description`), `$volume->shown_title`, `$volume->shown_edition_label`,
  `$part->shown_title` and `SourceTerms::year($year)`. The
  Arabic drafts are in `lang/ar/source-terms.php` by the Persian value; a volume's title is read by rule
  (`App\Support\SourceTerms::volumeTitle`: the book's title, then «المجلد …»), and one the rule cannot read stays whole.
  Citations to copy, exports and the suggestion forms keep the stored value.
- The short fields of a copy are shown in the page's language by a glossary (step 14.883): `CopyTerms::shown($value,
  'binding')` (also `paper`, `script_style`, `dimensions`, `extent`, `lines`), `$manuscript->shown_copy_date`,
  `CopyTerms::place($copyPlace)` and `CopyTerms::folio($leaf)` for a leaf with its side. The Arabic drafts are in
  `lang/ar/copy-terms.php` by field and Persian word (a whole value or a run of two or three words may be an entry, read before its words;
  step 14.922); a phrase with a word that is not there stays as it was written. A reviewer's corrections in the review
  workbook are brought in with `scripts/dev/arabic-review-import`.
  Stored values, index fields, exports and the suggestion forms keep the cataloguer's words.
- Other data (titles, a name with no person record, a cataloguer's text, source text) is never wrapped or translated. A cataloguer's text or a source's text
  says its language on a page of another one: `<div class="…"@datalang($sources->language())>` on the element that holds
  it, and `:lang` on its `<x-ui.section>` for the note beside the heading (`App\Support\DataLang`). The language is the
  source's (`sources.language`, set in the panel's source form), never a guess from the text.

## Jalali dates

- Take every Jalali date you write (step headings and run records in `docs/PROCESS_DOCUMENTATION.md` and
  `docs/TECHNICAL_APPENDIX.md`, `docs/BACKLOG.md`, replies to the user) only from `scripts/dev/today`, which prints
  today's date in Tehran time (e.g. «۶ آذر ۱۴۰۵»); `scripts/dev/today 2026-11-22` converts another day. Never convert the
  Gregorian date yourself: sessions wrote dates a day ahead many times.
- A step done before midnight keeps that day's date, even if its doc is written after it.

## Step numbers («گام»)

- Take a step number only from `scripts/dev/reserve-step "short title" <session-name>`. It prints the next free number
  (e.g. `13.127`) from a shared registry outside git (`~/.fahares/steps.tsv`) under a lock.
- Reserve before the first commit or doc that names the step. Never infer the next number from `docs/` or `git log`:
  another session's branch may already hold it.
- One reservation per step. If the work is dropped, leave the number unused; never reuse it.
- `scripts/dev/reserve-step --list` shows the recent reservations and their sessions.
- Steps are grouped in phases («فاز»). A new phase opens when the main subject of the work changes or a phase passes
  about 50 steps: the task-management session proposes it, and with the user's OK it adds the phase heading and
  chronology row and writes the new phase number to `~/.fahares/phase`, which `reserve-step` reads. Phase 14 opened on
  11 Aban 1405; phase 13 ends at 13.173 (13.174 and 13.175 were renumbered 14.2 and 14.3 and stay unused).

## Backlog item numbers

- Take the number of a new `docs/BACKLOG.md` item («### N. …») only from `scripts/dev/reserve-backlog "short title"
  <session-name>`. It prints the next free number from a shared registry outside git (`~/.fahares/backlog.tsv`) under a
  lock, one above both the registry and origin/main's backlog.
- Reserve before writing the item, and use that number in the item, in step entries and in code comments. Never take
  the next number from `docs/BACKLOG.md` itself: another session's branch may already hold it.
- A reserved number that is not used stays as a gap; never reuse it. `scripts/dev/reserve-backlog --list` shows the
  recent reservations.

## Push and deploy

A push to `main` deploys to production (Coolify) and runs the migrations, so pushes are batched.

- A working session does not push to `main`. It commits on its own branch, merges `origin/main` into it, runs the full
  suite with `scripts/dev/test-suite`, and reports the branch and its last commit as ready for release.
- The ready report goes into the shared release queue: `scripts/dev/release-queue add <branch> <session-name> "what it
  is; the data command needed after the deploy, or none"`. Sessions run under more than one Claude account, and a
  session cannot message the other account's sessions, so the queue (`~/.fahares/release-queue.tsv`, outside git) is
  the one place every releasing session sees. A message to the task-management session may still be sent as well.
- Work in your own worktree (`.claude/worktrees/…`), never by switching branches in the main checkout: the releasing
  session merges there, and a switched checkout puts its commits on the wrong branch.
- Run the suite only through `scripts/dev/test-suite [artisan test options]`, never `docker exec … php artisan test`
  directly: every checkout tests against the same `fahares_test` database, and two runs at once deadlock on its
  migrations. The script waits for a lock shared by all sessions (and for any phpunit started without it);
  `--status` shows who holds it. A session that tests against its own database may keep doing so.
- A run without `--filter` goes in parallel (ParaTest, 2 processes, each on its own `fahares_test_test_N`, all under
  the same lock); `--serial` runs it in one process, `--processes=N` or `FAHARES_TEST_PROCESSES` changes N. A filtered
  run stays serial. A test may not share a fixed file or directory with a test of another class: give it a unique
  name (`uniqid()`), since classes of one run go to different processes.
- Run the full suite with `scripts/dev/test-suite --remote` (step 14.928): GitHub's runners test the committed code in
  about two minutes, sessions run side by side and the laptop stays free. The commit goes to a short-lived `ci/…`
  branch of the public repository, so commit no secret and nothing that may not be seen yet. Exit 0 is a pass (recorded
  for `--tested`), 1 a failure with its output, 3 means GitHub gave no result: then run it here without the option. A
  filtered run (`--filter`) stays here.
- A full run (no options) that passes with the code committed records the commit's code tree (every file but `docs/`
  and the top-level `*.md`) in `~/.fahares/tested.tsv`. `scripts/dev/test-suite --tested` exits 0 when the current
  commit's code is there, so the releasing session runs the suite only when a batch's code is new: several branches
  together, `main` moved on since a session's run, or a commit after it. So commit before your last full run.
- The task-management session releases: it first reads `scripts/dev/release-queue --list`, merges the ready branches
  into `main`, runs the full suite once on the merged result (unless `--tested` finds that code already tested), and
  pushes once, when the user asks for a release. After the push it marks each one
  `scripts/dev/release-queue done <branch> <release-commit>` (or `drop <branch> "why"`).
  A batch that changes only styles, templates, interface strings, images or docs (`resources/css/`,
  `resources/views/`, `lang/*.json`, `public/images/`, `docs/`, `scripts/dev/`, top-level `*.md`) is released without
  the suite (the user's decision, 24 Azar 1405), and a working session need not run it for such a change either; PHP,
  JavaScript, migrations, routes and config still need it.
  Only one session releases at a time: if a task-management session of another account is active, agree with the user
  which one releases.
- When a session needs its code on production soon (for example to run a data command), it says so in its
  ready report, so a release can be made then.
- A docs-only commit, such as the record of a production run, waits for the next release. A push of only `docs/`, root `*.md` or `scripts/dev/` builds and deploys nothing (`.github/workflows/image.yml`), so such a push is harmless but still waits for the release.
- Production data commands still need the user's own approval in the session that runs them, a backup first,
  and one command at a time across sessions.
- Run every command that writes production data through `scripts/dev/prod-run <session-name> -- '<command>'`, never
  plain `ssh fahares-app`. It holds a lock shared by all sessions on this machine and refuses (exit 75) while another run
  holds it, an artisan run is still going in production, or a MariaDB transaction or statement has been open over five
  minutes (`PROD_RUN_DB_AGE`). `--wait` queues instead of refusing; `--status` shows the holder, the production artisan
  runs, the long transactions and statements, and the last runs (`~/.fahares/prod-runs.log`). Read-only checks may use
  plain ssh.
- A batch command never changes what a reviewer decided (an approved suggestion, a direct edit; step 14.679). A
  command that writes `manuscripts`, `works` or `people` reads `ProtectedColumns` and leaves those columns alone;
  `RecordMerger`, `PersonMerger` and `ContributorRelations::set` refuse on their own (`ReviewedLock`) unless a user is
  signed in or the command carries out the user's own decision inside `ReviewedLock::asReviewer()`.
  `ReviewedColumnsGuardTest` fails on a new command that does neither. After a run that may write data (artisan, or
  a script, php, python or database client, step 14.968) `prod-run` runs `fahares:reviewed-drift` (read-only); a value it lists is
  put back only with the user's approval.
- Run heavy read-only queries (statistics, counts over big joins) on the local copy `fahares_prod`, refreshed from the
  latest daily backup with `scripts/dev/refresh-prod-copy`. One that must run on production runs outside a transaction
  and without a temporary table. Stopping its ssh or tinker does not stop the statement in MariaDB, which keeps its row
  locks: check `scripts/dev/prod-run --status` afterwards. Killing another session's thread needs the user's OK.
- Take the full database backup before a run only with `scripts/dev/prod-backup <session-name> <label>`, in the
  background, never with a `mariadb-dump` of your own: two dumps at once, beside a data run, fill the
  host's CPU (step 14.949). It waits for the
  lock of `prod-run`, dumps at low priority into the host's `~/backups`, and gives a backup of the last half hour again
  when no run and no deploy has come since. Start the run only after its last line «BACKUP-OK <path>», and soon after:
  another session's run in between is not in the backup.
- A backup taken before a production run must leave the container at once: copy it to
  `../fahares-sources/backups/step13/` on this machine before reporting the run. `storage/app` and `/tmp` in the app
  container are wiped by the next deploy, which may start the moment your run frees the lock.
- Before a release push, the task-management session checks `scripts/dev/prod-run --status`: a deploy replaces the app
  container and would cut off a running command, and its migrations would wait behind a long open transaction.

## Merging the step logs

`docs/PROCESS_DOCUMENTATION.md` and `docs/TECHNICAL_APPENDIX.md` merge with `merge=union` (`.gitattributes`): both
sides' new steps are kept without a conflict. Union cannot tell an edit from an addition, so after a merge check that
an earlier line edited on both sides was not kept twice, and that steps stay in number order.
