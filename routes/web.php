<?php

use App\Http\Controllers\Admin\AuditLogController as AdminAuditLogController;
use App\Http\Controllers\Admin\CatalogerController as AdminCatalogerController;
use App\Http\Controllers\Admin\CatalogReferenceController as AdminCatalogReferenceController;
use App\Http\Controllers\Admin\PersonReviewController as AdminPersonReviewController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\HomePageController as AdminHomePageController;
use App\Http\Controllers\Admin\LibraryController as AdminLibraryController;
use App\Http\Controllers\Admin\MailTemplateController as AdminMailTemplateController;
use App\Http\Controllers\Admin\PageController as AdminPageController;
use App\Http\Controllers\Admin\PersonController as AdminPersonController;
use App\Http\Controllers\Admin\PostController as AdminPostController;
use App\Http\Controllers\Admin\RoleController as AdminRoleController;
use App\Http\Controllers\Admin\SearchStatsController as AdminSearchStatsController;
use App\Http\Controllers\Admin\SubjectController as AdminSubjectController;
use App\Http\Controllers\Admin\SuggestionController as AdminSuggestionController;
use App\Http\Controllers\Admin\StructureController as AdminStructureController;
use App\Http\Controllers\Admin\SystemController as AdminSystemController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\Auth\GoogleController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\CatalogerController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\LibraryController;
use App\Http\Controllers\ManuscriptController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\PersonController;
use App\Http\Controllers\PostController;
use App\Http\Controllers\InsightsController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\VisitBeaconController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\SubjectController;
use App\Http\Controllers\FeedbackController;
use App\Http\Controllers\MySuggestionsController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ContributionsController;
use App\Http\Controllers\ContributeController;
use App\Http\Controllers\NoteFileController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\SuggestionController;
use App\Http\Controllers\WorkController;
use Illuminate\Support\Facades\Route;

// Home Page
Route::get('/', [HomeController::class, 'index'])->name('home');

// Search Engine
Route::get('/search', [SearchController::class, 'index'])->name('search');
// The bot trap (step 14.789): a link no reader sees and robots.txt forbids; whoever opens it is a crawler that reads no rules
Route::get('/stacks/{shelf}', [\App\Http\Controllers\BotTrapController::class, 'show'])->whereNumber('shelf')->name('bot-trap');
// Desk projects shared by their owners (step 14.575): the public lists, and a project's read-only link
Route::get('/lists', [\App\Http\Controllers\ListsController::class, 'index'])->name('lists.index');
Route::get('/lists/{project}', [\App\Http\Controllers\ListsController::class, 'show'])->whereNumber('project')->name('lists.show');
Route::get('/lists/{project}/bibliography.{format}', [\App\Http\Controllers\ListsController::class, 'bibliography'])->whereNumber('project')->whereIn('format', ['txt', 'bib', 'ris', 'json'])->middleware('throttle:30,1')->name('lists.bibliography');
Route::get('/shared/{token}', [\App\Http\Controllers\ListsController::class, 'shared'])->middleware('throttle:60,1')->name('shared.show');
Route::get('/shared/{token}/bibliography.{format}', [\App\Http\Controllers\ListsController::class, 'sharedBibliography'])->whereIn('format', ['txt', 'bib', 'ris', 'json'])->middleware('throttle:30,1')->name('shared.bibliography');
// Two to five manuscripts side by side (step 14.570)
Route::get('/compare', [\App\Http\Controllers\CompareController::class, 'show'])->middleware('throttle:60,1')->name('compare');
Route::get('/api/search', [SearchController::class, 'api'])->middleware('throttle:120,1')->name('search.api');
// The result opened from a search page, for the admin's search stats (backlog item 83)
// The results as a file (backlog item 83); limited, as a bulk download is the costliest request of the site
Route::get('/search/export', [SearchController::class, 'export'])->middleware('throttle:10,1')->name('search.export');
// A larger file built in the queue for a signed-in user, and its signed, expiring link
Route::post('/search/export/queue', [SearchController::class, 'queueExport'])->middleware(['auth', 'throttle:3,10'])->name('search.export.queue');
Route::get('/search/export/file/{file}', [SearchController::class, 'downloadExport'])->middleware('signed')->name('search.export.file');
// The export of a page's own list: a source's linked list, a cataloger's copies (backlog item 202)
Route::get('/export/list', [\App\Http\Controllers\ListExportController::class, 'export'])->middleware('throttle:10,1')->name('page-list.export');
Route::post('/export/list/queue', [\App\Http\Controllers\ListExportController::class, 'queue'])->middleware(['auth', 'throttle:3,10'])->name('page-list.export.queue');
Route::post('/search/click', [SearchController::class, 'click'])->middleware('throttle:60,1')->name('search.click');
// Visit stats: a counted page's tag, sent back by the browser that ran it (step 14.473). No throttle: its cache
// is the database, and a beacon only appends a line to a file
Route::post('/visits/beacon', VisitBeaconController::class)->name('visits.beacon')
    ->withoutMiddleware([
        \Illuminate\Cookie\Middleware\EncryptCookies::class,
        \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
    ]);
// A page that scrolls sideways on a phone (step 14.881); limited per client in docker/nginx.conf, as the beacon is
Route::post('/visits/overflow', \App\Http\Controllers\OverflowBeaconController::class)->name('visits.overflow')
    ->withoutMiddleware([
        \Illuminate\Cookie\Middleware\EncryptCookies::class,
        \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
    ]);

// Statistical insights: figures built nightly by fahares:build-insights
Route::get('/insights', [InsightsController::class, 'index'])->name('insights');
Route::get('/insights/lookup', [InsightsController::class, 'lookup'])->middleware('throttle:120,1')->name('insights.lookup');
// One table of the page as an Excel or CSV file, under its filters (backlog item 204)
Route::get('/insights/export', [InsightsController::class, 'export'])->middleware('throttle:10,1')->name('insights.export');
// The cities of the map, asked for by its script (step 14.377)
Route::get('/insights/map-data', [InsightsController::class, 'map'])->middleware('throttle:120,1')->name('insights.map');
// The summary of a long list on a record page, asked for when not in the cache (backlog item 106)
Route::get('/list-stats/{param}/{id}', [\App\Http\Controllers\ListStatsController::class, 'show'])
    ->whereIn('param', \App\Support\ListStats::PARAMS)->whereNumber('id')->middleware('throttle:60,1')->name('list-stats');
// The topic pages (backlog item 153); /insights itself is their hub
Route::get('/insights/{topic}', [InsightsController::class, 'index'])
    ->whereIn('topic', array_keys(config('insights.topics')))->name('insights.topic');

// Works
Route::get('/works/{id}', [WorkController::class, 'show'])
    ->where('id', '[0-9]+.*')
    ->name('works.show');

// «منابع و مراجع»: the sources by kind, and one source with its volumes (step 13.79)
Route::get('/sources', [\App\Http\Controllers\SourceController::class, 'index'])->name('sources.index');
Route::get('/sources/{code}', [\App\Http\Controllers\SourceController::class, 'show'])
    ->where('code', '[a-z0-9-]+')
    ->name('sources.show');
// The readers' notes and corrections on one source's text, in the order of its pages (backlog item 205, step 14.758)
Route::get('/sources/{code}/annotations', [\App\Http\Controllers\SourceController::class, 'annotations'])
    ->where('code', '[a-z0-9-]+')
    ->name('sources.annotations');

// The text of a printed page of a source: /sources/monzavi/5/page/3366 (plan docs/plans/source-page-text.md)
Route::get('/sources/{code}/{volume}/page/{page}', [\App\Http\Controllers\SourcePageController::class, 'show'])
    ->where(['code' => '[a-z0-9-]+', 'volume' => '[0-9]+', 'page' => '[0-9]+'])
    ->name('source-pages.show');

// A page of a volume's front matter, by its place before printed page 1: /sources/{code}/1/front/5 (step 14.759)
Route::get('/sources/{code}/{volume}/front/{position}', [\App\Http\Controllers\SourceFrontPageController::class, 'show'])
    ->where(['code' => '[a-z0-9-]+', 'volume' => '[0-9]+', 'position' => '[0-9]+'])
    ->name('source-front-pages.show');

// The printed entries of a source (al-Dhari'a): /sources/dharia/3/1442, «1345-2» for a number printed twice,
// «1442.1» for the first unnumbered entry after 1442
Route::get('/sources/{code}/{volume}/{key}', [\App\Http\Controllers\SourceItemController::class, 'show'])
    ->where(['code' => '[a-z0-9-]+', 'volume' => '[0-9]+', 'key' => '[0-9p][0-9.\-]*'])
    ->name('source-items.show');

// The citation of a source, one of its pages or one entry, with BibTeX and RIS (step 14.389, backlog item 132)
Route::get('/cite', [\App\Http\Controllers\CiteController::class, 'show'])->name('cite.show');

// The page range of a volume's scanned pages, for the page viewer (backlog item 94)
Route::get('/api/page-images/{code}/{volume}', [\App\Http\Controllers\PageImagesController::class, 'show'])
    ->where(['code' => '[a-z0-9-]+', 'volume' => '[0-9]+'])
    ->name('page-images.show');

// Manuscripts
Route::get('/manuscripts/{id}', [ManuscriptController::class, 'show'])
    ->where('id', '[0-9]+.*')
    ->name('manuscripts.show');

// People & Authorities
Route::get('/people/{id}', [PersonController::class, 'show'])
    ->where('id', '[0-9]+.*')
    ->name('people.show');

// Libraries & Archives
Route::get('/libraries', [LibraryController::class, 'index'])->name('libraries.index');
Route::get('/libraries/{id}', [LibraryController::class, 'show'])
    ->where('id', '[0-9]+.*')
    ->name('libraries.show');

// Subjects & Knowledge Taxonomy
Route::get('/subjects', [SubjectController::class, 'index'])->name('subjects.index');
Route::get('/subjects/{id}', [SubjectController::class, 'show'])
    ->where('id', '[0-9]+.*')
    ->name('subjects.show');

// Catalogers & Bibliographers
Route::get('/catalogers', [CatalogerController::class, 'index'])->name('catalogers.index');
Route::get('/catalogers/{id}', [CatalogerController::class, 'show'])
    ->where('id', '[0-9]+.*')
    ->name('catalogers.show');

// Posts: reports, introductions to manuscripts and other writings published from the admin panel
Route::get('/posts', [PostController::class, 'index'])->name('posts.index');
Route::get('/posts/{id}', [PostController::class, 'show'])
    ->where('id', '[0-9]+.*')
    ->name('posts.show');

// Fixed pages whose text is edited in the admin panel
Route::get('/about', [PageController::class, 'about'])->name('about');
// «سپاس‌گزاری»: the people and institutions the project thanks (step 14.499)
Route::get('/thanks', [PageController::class, 'thanks'])->name('thanks');
// «راهنمای مشارکت»: how to correct, add to and ask about the records, with screenshots (step 14.620)
Route::view('/guide/contribute', 'guide.contribute')->name('guide.contribute');
// «دادۀ باز»: the open-data releases on GitHub and Zenodo, and how to cite them (backlog item 203, step 14.700)
Route::view('/open-data', 'pages.open-data')->name('open-data');
// The «تماس با ما» page and its form (backlog item 173)
Route::get('/contact', [\App\Http\Controllers\ContactController::class, 'show'])->name('contact');
Route::post('/contact', [\App\Http\Controllers\ContactController::class, 'store'])->middleware('throttle:5,60')->name('contact.store');

// Approved corrections, site-wide and per credited researcher (backlog item 63)
Route::get('/contributions', [ContributionsController::class, 'index'])->name('contributions.index');
Route::get('/contributors/{user}', [ContributionsController::class, 'show'])->whereNumber('user')->name('contributors.show');

// «تصحیح جمعی» (backlog item 80): the panel's review queues answered by researchers, one card at a time. The section's
// title lives in config/contributions.php and never in these addresses. Anyone may look; answering needs an account.
Route::get('/contribute', [ContributeController::class, 'index'])->name('contribute.index');
Route::get('/contribute/{queue}', [ContributeController::class, 'next'])->where('queue', '[a-z]+')->name('contribute.next');
Route::get('/contribute/{queue}/{item}', [ContributeController::class, 'show'])->where('queue', '[a-z]+')->whereNumber('item')->name('contribute.show');
Route::post('/contribute/{queue}/{item}/skip', [ContributeController::class, 'skip'])->where('queue', '[a-z]+')->whereNumber('item')
    ->middleware('throttle:120,10')->name('contribute.skip');
Route::middleware('auth')->group(function () {
    // the way in for a guest: sign in, then back to the same card
    Route::get('/contribute/{queue}/{item}/sign-in', [ContributeController::class, 'signIn'])->where('queue', '[a-z]+')->whereNumber('item')->name('contribute.sign-in');
    Route::post('/contribute/{queue}/{item}', [ContributeController::class, 'answer'])->where('queue', '[a-z]+')->whereNumber('item')
        ->middleware('throttle:40,10')->name('contribute.answer');
});

// Field Suggestions (Crowdsourced corrections); signed-in users only (backlog item 76), which covers research notes and links
Route::post('/suggestions', [SuggestionController::class, 'store'])
    ->middleware(['auth', 'throttle:20,60'])
    ->name('suggestions.store');
Route::get('/api/suggestions/people', [SuggestionController::class, 'people'])
    ->middleware('throttle:120,1')
    ->name('suggestions.people');
Route::get('/api/suggestions/lookup', [SuggestionController::class, 'lookup'])
    ->middleware('throttle:120,1')
    ->name('suggestions.lookup');
// The site's subjects, languages or scripts for the form's picker, fetched when it opens (step 14.682)
Route::get('/api/suggestions/vocab/{list}', [SuggestionController::class, 'vocab'])
    ->whereIn('list', array_merge(array_keys(\App\Suggestions\Vocabularies::LISTS), array_keys(\App\Suggestions\Vocabularies::PICKS)))
    ->middleware('throttle:120,1')
    ->name('suggestions.vocab');

// Feedback about the site from any page
// A visitor has seen a public notice or followed its link
Route::post('/announcements/{announcement}/event', [\App\Http\Controllers\AnnouncementEventController::class, 'store'])
    ->whereNumber('announcement')->middleware('throttle:30,1')->name('announcements.event');

Route::post('/feedback', [FeedbackController::class, 'store'])->middleware('throttle:10,60')->name('feedback.store');

// Images of research notes (access checked in the controller)
Route::get('/notes/{suggestion}/files/{index}', [NoteFileController::class, 'show'])->whereNumber('index')->name('notes.file');

// A signed-in user's own suggestions
Route::middleware('auth')->group(function () {
    Route::get('/my/suggestions', [MySuggestionsController::class, 'index'])->name('my.suggestions');
    // The user's «میز کار»: their bookmarks (step 14.551, backlog item 101)
    Route::get('/my/desk', [\App\Http\Controllers\DeskController::class, 'index'])->name('desk');
    Route::get('/my/desk/export.csv', [\App\Http\Controllers\DeskController::class, 'export'])->middleware('throttle:10,1')->name('desk.export');
    Route::get('/my/desk/add', [\App\Http\Controllers\DeskController::class, 'add'])->name('desk.add');
    Route::post('/my/desk/event', [\App\Http\Controllers\DeskController::class, 'event'])->middleware('throttle:60,1')->name('desk.event');
    Route::post('/my/desk/bookmarks', [\App\Http\Controllers\DeskController::class, 'store'])->middleware('throttle:120,1')->name('desk.bookmarks.store');
    Route::get('/my/desk/bookmarks/volume/{volume}', [\App\Http\Controllers\DeskController::class, 'volumePages'])->whereNumber('volume')->name('desk.bookmarks.volume');
    Route::patch('/my/desk/bookmarks/{bookmark}', [\App\Http\Controllers\DeskController::class, 'update'])->middleware('throttle:120,1')->name('desk.bookmarks.update');
    Route::delete('/my/desk/bookmarks/{bookmark}', [\App\Http\Controllers\DeskController::class, 'destroy'])->middleware('throttle:120,1')->name('desk.bookmarks.destroy');
    // the desk's notes and recent views (step 14.561)
    // the desk's reading queue (step 14.570)
    Route::post('/my/desk/reading', [\App\Http\Controllers\ReadingController::class, 'toggle'])->middleware('throttle:120,1')->name('desk.reading.toggle');
    Route::post('/my/desk/reading/following', [\App\Http\Controllers\ReadingController::class, 'following'])->middleware('throttle:30,1')->name('desk.reading.following');
    Route::post('/my/desk/reading/order', [\App\Http\Controllers\ReadingController::class, 'order'])->middleware('throttle:60,1')->name('desk.reading.order');
    Route::delete('/my/desk/reading/read', [\App\Http\Controllers\ReadingController::class, 'clearRead'])->name('desk.reading.clear');
    Route::post('/my/desk/reading/{item}/read', [\App\Http\Controllers\ReadingController::class, 'read'])->middleware('throttle:120,1')->name('desk.reading.read');
    Route::post('/my/desk/reading/{item}/unread', [\App\Http\Controllers\ReadingController::class, 'unreadItem'])->middleware('throttle:60,1')->name('desk.reading.unread');
    Route::delete('/my/desk/reading/{item}', [\App\Http\Controllers\ReadingController::class, 'destroy'])->middleware('throttle:120,1')->name('desk.reading.destroy');
    // the desk's saved searches and followed records (step 14.569)
    Route::post('/my/desk/searches', [\App\Http\Controllers\FollowsController::class, 'storeSearch'])->middleware('throttle:30,1')->name('desk.searches.store');
    Route::patch('/my/desk/searches/{search}', [\App\Http\Controllers\FollowsController::class, 'updateSearch'])->middleware('throttle:60,1')->name('desk.searches.update');
    Route::post('/my/desk/searches/{search}/seen', [\App\Http\Controllers\FollowsController::class, 'seenSearch'])->middleware('throttle:60,1')->name('desk.searches.seen');
    Route::delete('/my/desk/searches/{search}', [\App\Http\Controllers\FollowsController::class, 'destroySearch'])->middleware('throttle:60,1')->name('desk.searches.destroy');
    Route::post('/my/desk/follows', [\App\Http\Controllers\FollowsController::class, 'toggle'])->middleware('throttle:120,1')->name('desk.follows.toggle');
    Route::post('/my/desk/follows/{follow}/seen', [\App\Http\Controllers\FollowsController::class, 'seenFollow'])->middleware('throttle:60,1')->name('desk.follows.seen');
    Route::delete('/my/desk/follows/{follow}', [\App\Http\Controllers\FollowsController::class, 'destroyFollow'])->middleware('throttle:60,1')->name('desk.follows.destroy');
    // the desk's projects (step 14.564)
    Route::get('/my/desk/projects/choices', [\App\Http\Controllers\ProjectsController::class, 'choices'])->middleware('throttle:120,1')->name('desk.projects.choices');
    Route::post('/my/desk/projects', [\App\Http\Controllers\ProjectsController::class, 'store'])->middleware('throttle:30,1')->name('desk.projects.store');
    Route::get('/my/desk/projects/{project}', [\App\Http\Controllers\ProjectsController::class, 'show'])->name('desk.projects.show');
    Route::patch('/my/desk/projects/{project}', [\App\Http\Controllers\ProjectsController::class, 'update'])->middleware('throttle:60,1')->name('desk.projects.update');
    Route::delete('/my/desk/projects/{project}', [\App\Http\Controllers\ProjectsController::class, 'destroy'])->middleware('throttle:30,1')->name('desk.projects.destroy');
    Route::post('/my/desk/projects/{project}/items', [\App\Http\Controllers\ProjectsController::class, 'addItem'])->middleware('throttle:120,1')->name('desk.projects.add');
    Route::delete('/my/desk/projects/{project}/items', [\App\Http\Controllers\ProjectsController::class, 'removeItem'])->middleware('throttle:120,1')->name('desk.projects.remove');
    Route::patch('/my/desk/projects/{project}/share', [\App\Http\Controllers\ProjectsController::class, 'share'])->middleware('throttle:30,1')->name('desk.projects.share');
    Route::post('/my/desk/projects/{project}/order', [\App\Http\Controllers\ProjectsController::class, 'order'])->middleware('throttle:60,1')->name('desk.projects.order');
    Route::get('/my/desk/projects/{project}/bibliography.{format}', [\App\Http\Controllers\ProjectsController::class, 'bibliography'])->whereIn('format', ['txt', 'bib', 'ris', 'json'])->middleware('throttle:20,1')->name('desk.projects.bibliography');
    Route::delete('/my/desk/recent', [\App\Http\Controllers\DeskController::class, 'clearRecent'])->name('desk.recent.clear');
    Route::get('/my/desk/notes/for', [\App\Http\Controllers\NotesController::class, 'forRecord'])->middleware('throttle:120,1')->name('desk.notes.for');
    Route::get('/my/desk/notes/picker', [\App\Http\Controllers\NotesController::class, 'picker'])->middleware('throttle:120,1')->name('desk.notes.picker');
    Route::get('/my/desk/notes/export.txt', [\App\Http\Controllers\NotesController::class, 'export'])->middleware('throttle:10,1')->name('desk.notes.export');
    Route::post('/my/desk/notes', [\App\Http\Controllers\NotesController::class, 'store'])->middleware('throttle:60,1')->name('desk.notes.store');
    Route::patch('/my/desk/notes/{note}', [\App\Http\Controllers\NotesController::class, 'update'])->middleware('throttle:120,1')->name('desk.notes.update');
    Route::delete('/my/desk/notes/{note}', [\App\Http\Controllers\NotesController::class, 'destroy'])->middleware('throttle:60,1')->name('desk.notes.destroy');
    Route::patch('/my/desk/notes/{note}/public', [\App\Http\Controllers\NotesController::class, 'publicity'])->middleware('throttle:30,1')->name('desk.notes.public');
    Route::post('/my/desk/notes/{note}/links', [\App\Http\Controllers\NotesController::class, 'link'])->middleware('throttle:60,1')->name('desk.notes.link');
    // a reader's links from pieces of a source's text to records (step 14.591, backlog item 119)
    Route::get('/my/text-links/volumes', [\App\Http\Controllers\TextLinksController::class, 'volumes'])->middleware('throttle:120,1')->name('text-links.volumes');
    Route::post('/my/text-links', [\App\Http\Controllers\TextLinksController::class, 'store'])->middleware('throttle:30,1')->name('text-links.store');
    Route::delete('/my/text-links/{link}', [\App\Http\Controllers\TextLinksController::class, 'destroy'])->middleware('throttle:60,1')->name('text-links.destroy');
    // a reader's correction of a source's text (step 14.598, backlog item 131)
    Route::post('/my/text-corrections', [\App\Http\Controllers\TextCorrectionsController::class, 'store'])->middleware('throttle:30,1')->name('text-corrections.store');
    Route::delete('/my/text-corrections/{correction}', [\App\Http\Controllers\TextCorrectionsController::class, 'destroy'])->middleware('throttle:60,1')->name('text-corrections.destroy');
    Route::patch('/my/desk/notes/{note}/links/{link}/anchor', [\App\Http\Controllers\NotesController::class, 'reanchor'])->middleware('throttle:60,1')->name('desk.notes.reanchor');
    Route::delete('/my/desk/notes/{note}/links/{link}', [\App\Http\Controllers\NotesController::class, 'unlink'])->middleware('throttle:60,1')->name('desk.notes.unlink');
    Route::get('/settings/profile', [ProfileController::class, 'show'])->name('profile');
    Route::post('/settings/profile', [ProfileController::class, 'update'])->middleware('throttle:20,60')->name('profile.update');
    Route::post('/settings/search-history', [ProfileController::class, 'searchHistory'])->name('profile.search-history');
    Route::post('/settings/profile/keep-name', [ProfileController::class, 'keepName'])->name('profile.keep-name');
    Route::get('/account/complete', [ProfileController::class, 'complete'])->name('account.complete');
    Route::post('/account/complete', [ProfileController::class, 'saveComplete'])->name('account.complete.save');
    Route::post('/settings/profile/avatar', [ProfileController::class, 'updateAvatar'])->middleware('throttle:20,60')->name('profile.avatar');
    Route::delete('/settings/profile/avatar', [ProfileController::class, 'destroyAvatar'])->name('profile.avatar.destroy');
    Route::post('/my/suggestions/{suggestion}/credit', [MySuggestionsController::class, 'credit'])->name('my.suggestions.credit');
    // The submitter edits a suggestion until it is approved, or takes it back while it waits (backlog item 33)
    Route::post('/my/suggestions/{suggestion}/edit', [MySuggestionsController::class, 'update'])->middleware('throttle:30,60')->name('my.suggestions.update');
    Route::post('/my/suggestions/{suggestion}/retract', [MySuggestionsController::class, 'retract'])->name('my.suggestions.retract');
    // Letters with the site's staff (backlog item 91)
    Route::get('/my/messages', [\App\Http\Controllers\MessagesController::class, 'index'])->name('my.messages');
    Route::get('/my/messages/{thread}', [\App\Http\Controllers\MessagesController::class, 'show'])->name('my.messages.show');
    Route::get('/messages/attachments/{attachment}', [\App\Http\Controllers\MessageAttachmentController::class, 'show'])->name('messages.attachment');
    Route::post('/my/messages/{thread}', [\App\Http\Controllers\MessagesController::class, 'reply'])->middleware('throttle:20,60')->name('my.messages.reply');
    Route::post('/my/messages/{thread}/report', [\App\Http\Controllers\MessagesController::class, 'report'])->middleware('throttle:10,60')->name('my.messages.report');
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('/settings/notifications', [NotificationController::class, 'settings'])->name('notifications.settings');
    Route::post('/settings/notifications', [NotificationController::class, 'saveSettings'])->name('notifications.settings.save');
    Route::post('/push-subscriptions', [\App\Http\Controllers\PushSubscriptionController::class, 'store'])->middleware('throttle:20,1')->name('push.subscribe');
    Route::post('/settings/telegram', [\App\Http\Controllers\TelegramLinkController::class, 'link'])->name('telegram.link');
    Route::delete('/settings/telegram', [\App\Http\Controllers\TelegramLinkController::class, 'unlink'])->name('telegram.unlink');
    Route::post('/push-subscriptions/test', [\App\Http\Controllers\PushSubscriptionController::class, 'test'])->middleware('throttle:5,1')->name('push.test');
    Route::delete('/push-subscriptions', [\App\Http\Controllers\PushSubscriptionController::class, 'destroy'])->middleware('throttle:20,1')->name('push.unsubscribe');
});
Route::get('/notifications/unsubscribe/{user}/{type}/{channel}', [NotificationController::class, 'unsubscribe'])
    ->middleware('signed')
    ->name('notifications.unsubscribe');

// Short Permalinks (Permanent 301 Redirects)
Route::get('/w/{id}', function ($id) {
    // Merged records fall through to the show page, which follows their 301 redirect
    $work = \App\Models\Work::find((int) $id);
    return redirect()->route('works.show', $work ?? (int) $id, 301);
})->where('id', '[0-9]+')->name('works.permalink');

Route::get('/m/{id}', function ($id) {
    // Merged records fall through to the show page, which follows their 301 redirect
    $manuscript = \App\Models\Manuscript::find((int) $id);
    return redirect()->route('manuscripts.show', $manuscript ?? (int) $id, 301);
})->where('id', '[0-9]+')->name('manuscripts.permalink');

Route::get('/p/{id}', function ($id) {
    // Merged records fall through to the show page, which follows their 301 redirect
    $person = \App\Models\Person::find((int) $id);
    return redirect()->route('people.show', $person ?? (int) $id, 301);
})->where('id', '[0-9]+')->name('people.permalink');

Route::get('/l/{id}', function ($id) {
    // Merged records fall through to the show page, which follows their 301 redirect
    $library = \App\Models\Library::find((int) $id);
    return redirect()->route('libraries.show', $library ?? (int) $id, 301);
})->where('id', '[0-9]+')->name('libraries.permalink');

Route::get('/s/{id}', function ($id) {
    // Merged records fall through to the show page, which follows their 301 redirect
    $subject = \App\Models\Subject::find((int) $id);
    return redirect()->route('subjects.show', $subject ?? (int) $id, 301);
})->where('id', '[0-9]+')->name('subjects.permalink');

// The web app manifest with the logo set in the panel (step 14.879); with the default logo pages link public/manifest.json
Route::get('/site.webmanifest', function () {
    $manifest = json_decode(file_get_contents(public_path('manifest.json')), true);
    $manifest['icons'] = array_map(fn ($size) => ['src' => \App\Support\SiteIdentity::logo($size), 'sizes' => "{$size}x{$size}", 'type' => 'image/png'], [192, 512]);

    return response()->json($manifest, 200, ['Content-Type' => 'application/manifest+json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
})->name('manifest');

// Dynamic Multi-part Sitemaps (Sitemap Index & Chunks)
Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('sitemap.index');
Route::get('/sitemap-{type}-{page}.xml', [SitemapController::class, 'chunk'])
    ->where([
        'type' => 'static|works|manuscripts|people|libraries|catalogers|entries',
        'page' => '[1-9][0-9]*',
    ])
    ->name('sitemap.chunk');
// The sitemaps of another public language (step 14.641): /sitemap-ar-works-1.xml
Route::get('/sitemap-{locale}-{type}-{page}.xml', [SitemapController::class, 'localeChunk'])
    ->where(['locale' => '[a-z]{2}', 'type' => 'static|works', 'page' => '[1-9][0-9]*'])
    ->name('sitemap.locale-chunk');

// ==========================================
// Authentication Routes (Researchers & Admins)
// ==========================================
Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->name('login.post');
    Route::get('/register', [RegisterController::class, 'showRegistrationForm'])->name('register');
    Route::post('/register', [RegisterController::class, 'register'])->name('register.post');
});
Route::post('/logout', [LoginController::class, 'logout'])->middleware('auth')->name('logout');

// Forgotten password
Route::middleware('guest')->group(function () {
    Route::get('/forgot-password', [PasswordResetController::class, 'request'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'email'])->middleware('throttle:5,10')->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'reset'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'update'])->middleware('throttle:10,10')->name('password.update');
});

// Sign in with Google
Route::get('/auth/google', [GoogleController::class, 'redirect'])->name('auth.google');
Route::get('/auth/google/callback', [GoogleController::class, 'callback'])->name('auth.google.callback');

// Email verification (not required to suggest; it publishes the name beside suggestions and claims earlier guest suggestions)
Route::middleware('auth')->group(function () {
    Route::get('/email/verify', [EmailVerificationController::class, 'notice'])->name('verification.notice');
    Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])->middleware(['signed', 'throttle:6,1'])->name('verification.verify');
    Route::post('/email/verification-notification', [EmailVerificationController::class, 'send'])->middleware('throttle:3,10')->name('verification.send');
});

// ==========================================
// Editorial & Admin Command Center Routes
// ==========================================
Route::middleware(['auth', 'admin'])->prefix('admin')->name('admin.')->group(function () {
    // Every section needs its permission of the access matrix (App\Auth\Permissions, backlog item 65);
    // 'admin' only lets in users who hold panel.access
    Route::get('/', [AdminDashboardController::class, 'index'])->name('dashboard');

    // Suggestions Desk; approving or reopening a relational suggestion also needs the permission of its tool (see SuggestionController)
    Route::middleware('can:suggestions.review')->group(function () {
        Route::get('/suggestions', [AdminSuggestionController::class, 'index'])->name('suggestions.index');
        Route::get('/suggestions/{suggestion}', [AdminSuggestionController::class, 'show'])->name('suggestions.show');
        Route::post('/suggestions/{suggestion}/approve', [AdminSuggestionController::class, 'approve'])->name('suggestions.approve');
        Route::post('/suggestions/{suggestion}/reject', [AdminSuggestionController::class, 'reject'])->name('suggestions.reject');
        Route::post('/suggestions/{suggestion}/reopen', [AdminSuggestionController::class, 'reopen'])->name('suggestions.reopen');
        Route::post('/suggestions/{suggestion}/credit', [AdminSuggestionController::class, 'credit'])->name('suggestions.credit');
        Route::post('/suggestions/{suggestion}/note', [AdminSuggestionController::class, 'saveNote'])->name('suggestions.note');
        Route::post('/suggestions/{suggestion}/reviewer-note', [AdminSuggestionController::class, 'saveReviewerNote'])->name('suggestions.reviewer-note');
        Route::post('/suggestions/{suggestion}/close-converted', [AdminSuggestionController::class, 'closeConverted'])->name('suggestions.close-converted');
        Route::post('/suggestions/{suggestion}/discard-derived', [AdminSuggestionController::class, 'discardDerived'])->name('suggestions.discard-derived');

        // Claims of the libraries' printed catalogues against the records (backlog item 147, step 14.255)
        Route::get('/claims', [\App\Http\Controllers\Admin\ClaimController::class, 'index'])->name('claims.index');
        Route::post('/claims/{claim}/suggest', [\App\Http\Controllers\Admin\ClaimController::class, 'suggest'])->name('claims.suggest');
        Route::post('/claims/{claim}/reject', [\App\Http\Controllers\Admin\ClaimController::class, 'reject'])->name('claims.reject');
        Route::post('/claims/{claim}/reopen', [\App\Http\Controllers\Admin\ClaimController::class, 'reopen'])->name('claims.reopen');
        Route::post('/suggestions/{suggestion}/withdraw', [AdminSuggestionController::class, 'withdrawNote'])->name('suggestions.withdraw');
        Route::post('/suggestions/{suggestion}/convert', [AdminSuggestionController::class, 'convert'])->name('suggestions.convert');
        Route::get('/suggestions/{suggestion}/convert-fields', [AdminSuggestionController::class, 'convertFields'])->name('suggestions.convert-fields');
        Route::post('/suggestions/{suggestion}/resolve', [AdminSuggestionController::class, 'resolveFeedback'])->name('suggestions.resolve');
        Route::post('/suggestions/{suggestion}/ask', [AdminSuggestionController::class, 'ask'])->middleware('throttle:30,60')->name('suggestions.ask');
    });
    Route::post('/suggestions/direct-edit', [AdminSuggestionController::class, 'directEdit'])->middleware('can:suggestions.direct_edit')->name('suggestions.direct-edit');
    // the permission each kind of edit needs is checked there (step 14.459)
    Route::post('/suggestions/direct-edit/{log}/undo', [AdminSuggestionController::class, 'undoDirectEdit'])->whereNumber('log')->name('suggestions.direct-edit.undo');
    // the edit mode's columns outside the registry: a cataloger, a subject, a source entry's text (backlog item 67, step 14.459)
    Route::post('/inline-edit', [\App\Http\Controllers\Admin\InlineEditController::class, 'update'])->name('inline.update');
    Route::post('/inline-edit/logo', [\App\Http\Controllers\Admin\InlineEditController::class, 'logo'])->name('inline.logo');
    // ...or filed as an adopted reading with its source; that adopts, so it needs the review permission too (backlog item 67)
    Route::post('/suggestions/direct-reading', [AdminSuggestionController::class, 'directReading'])->middleware(['can:suggestions.direct_edit', 'can:suggestions.review'])->name('suggestions.direct-reading');

    // A copy's record made from the panel: a treatise the catalogues do not list (backlog item 149)
    // A treatise placed in another «مجموعه» by hand (backlog item 163, step 14.330)
    Route::post('/manuscripts/{manuscript}/collection', [\App\Http\Controllers\Admin\ManuscriptController::class, 'moveCollection'])
        ->whereNumber('manuscript')->middleware('can:suggestions.direct_edit')->name('manuscripts.collection');
    Route::middleware('can:manuscripts.create')->controller(\App\Http\Controllers\Admin\ManuscriptController::class)->group(function () {
        Route::get('/manuscripts/create', 'create')->name('manuscripts.create');
        Route::post('/manuscripts', 'store')->name('manuscripts.store');
    });
    // The works and copies of the site, listed for the panel; the review queues on one page (step 14.397)
    Route::get('/works', [\App\Http\Controllers\Admin\WorkController::class, 'index'])->name('works.index');
    Route::get('/manuscripts', [\App\Http\Controllers\Admin\ManuscriptController::class, 'index'])->name('manuscripts.index');
    Route::get('/review-queues', [AdminDashboardController::class, 'queues'])->name('review-queues');
    // A work without a copy, made from the panel (backlog item 161, step 14.381)
    // Turkish records of «حافظۀ ملی» whose work, library or shelfmark a reviewer settles (step 14.973, backlog item 167)
    Route::middleware('can:manuscripts.create')->controller(\App\Http\Controllers\Admin\NlaiCopyReviewController::class)->group(function () {
        Route::get('/nlai-copies', 'index')->name('nlai-copies.index');
        Route::post('/nlai-copies/{review}/decide', 'decide')->name('nlai-copies.decide');
        Route::post('/nlai-copies/{review}/status', 'status')->name('nlai-copies.status');
    });
    Route::middleware('can:manuscripts.create')->controller(\App\Http\Controllers\Admin\WorkController::class)->group(function () {
        Route::get('/works/create', 'create')->name('works.create');
        Route::post('/works', 'store')->name('works.store');
    });

    // Structural tools run directly, with a preview and confirmation, through the same code as an approved suggestion (backlog item 45)
    Route::middleware('can:structure.direct')->group(function () {
        Route::get('/structure', [AdminStructureController::class, 'index'])->name('structure.index');
        Route::get('/structure/{type}/{id}', [AdminStructureController::class, 'show'])->whereIn('type', \App\Suggestions\SuggestionRegistry::STRUCTURE_TYPES)->whereNumber('id')->name('structure.show');
        Route::post('/structure/{type}/{id}', [AdminStructureController::class, 'apply'])->whereIn('type', \App\Suggestions\SuggestionRegistry::STRUCTURE_TYPES)->whereNumber('id')->name('structure.apply');
    });

    // Taxonomy & Knowledge Tree
    Route::match(['get', 'post'], '/subjects/merge', [AdminSubjectController::class, 'merge'])->middleware('can:subjects.merge')->name('subjects.merge');
    Route::middleware('can:subjects.edit')->group(function () {
        Route::get('/subjects/tree', [AdminSubjectController::class, 'tree'])->name('subjects.tree');
        Route::post('/subjects/recount', [AdminSubjectController::class, 'recount'])->name('subjects.recount');
        Route::resource('subjects', AdminSubjectController::class);
    });

    // Authorities / People Deduplication & Management
    Route::middleware('can:people.merge')->group(function () {
        Route::get('/people/search', [AdminPersonController::class, 'search'])->name('people.search');
        Route::match(['get', 'post'], '/people/merge', [AdminPersonController::class, 'merge'])->name('people.merge');
    });
    Route::resource('people', AdminPersonController::class)->only(['index', 'create', 'store', 'edit', 'update'])->middleware('can:people.edit');
    // The periods of a person's life, entered on the person's page (backlog item 139, step 14.218)
    Route::middleware('can:people.edit')->group(function () {
        Route::post('/people/{person}/periods', [\App\Http\Controllers\Admin\PersonPeriodController::class, 'store'])->name('people.periods.store');
        Route::put('/people/{person}/periods/{period}', [\App\Http\Controllers\Admin\PersonPeriodController::class, 'update'])->name('people.periods.update');
        Route::delete('/people/{person}/periods/{period}', [\App\Http\Controllers\Admin\PersonPeriodController::class, 'destroy'])->name('people.periods.destroy');
        // Proposals read from the biographies in the sources (step 14.220)
        Route::post('/people/{person}/periods/{period}/reject', [\App\Http\Controllers\Admin\PersonPeriodController::class, 'reject'])->name('people.periods.reject');
        Route::get('/period-proposals', [\App\Http\Controllers\Admin\PersonPeriodController::class, 'proposals'])->name('people.periods.proposals');
    });

    // Person review queues: namesakes to merge, records holding several people to split (backlog item 78); each action checks its own permission
    Route::get('/person-reviews', [AdminPersonReviewController::class, 'index'])->name('person-reviews.index');
    Route::post('/person-reviews/{review}/merge', [AdminPersonReviewController::class, 'merge'])->name('person-reviews.merge');
    Route::post('/person-reviews/{review}/split', [AdminPersonReviewController::class, 'split'])->name('person-reviews.split');
    Route::post('/person-reviews/{review}/unmerge', [AdminPersonReviewController::class, 'unmerge'])->name('person-reviews.unmerge');
    Route::post('/person-reviews/{review}/status', [AdminPersonReviewController::class, 'status'])->name('person-reviews.status');

    // Documented dates that cannot both be right, found nightly by fahares:estimate-dates (step 14.167)
    Route::middleware('can:suggestions.review')->group(function () {
        // Copies in «شکسته» dated before 1001 AH, to compare with their Fankha page (step 14.477, backlog item 54)
        Route::get('/copy-reviews', [\App\Http\Controllers\Admin\CopyReviewController::class, 'index'])->name('copy-reviews.index');
        Route::post('/copy-reviews/{review}/fix', [\App\Http\Controllers\Admin\CopyReviewController::class, 'fix'])->name('copy-reviews.fix');
        Route::post('/copy-reviews/{review}/status', [\App\Http\Controllers\Admin\CopyReviewController::class, 'status'])->name('copy-reviews.status');
        // What the check of Fankha's text against its PDF left for the page image: words, names, shelfmarks (step 14.487, backlog item 124)
        Route::get('/fankha-ocr', [\App\Http\Controllers\Admin\FankhaOcrReviewController::class, 'index'])->name('fankha-ocr.index');
        Route::post('/fankha-ocr/{review}/fix', [\App\Http\Controllers\Admin\FankhaOcrReviewController::class, 'fix'])->name('fankha-ocr.fix');
        Route::post('/fankha-ocr/{review}/status', [\App\Http\Controllers\Admin\FankhaOcrReviewController::class, 'status'])->name('fankha-ocr.status');
        // Fankha shelfmarks the printed catalogue gives another way (step 14.554, backlog item 64)
        Route::get('/printed-shelfmarks', [\App\Http\Controllers\Admin\PrintedShelfmarkReviewController::class, 'index'])->name('printed-shelfmarks.index');
        Route::post('/printed-shelfmarks/{review}/fix', [\App\Http\Controllers\Admin\PrintedShelfmarkReviewController::class, 'fix'])->name('printed-shelfmarks.fix');
        Route::post('/printed-shelfmarks/{review}/status', [\App\Http\Controllers\Admin\PrintedShelfmarkReviewController::class, 'status'])->name('printed-shelfmarks.status');
        Route::get('/date-conflicts', [\App\Http\Controllers\Admin\DateConflictController::class, 'index'])->name('date-conflicts.index');
        Route::post('/date-conflicts/{conflict}/dismiss', [\App\Http\Controllers\Admin\DateConflictController::class, 'dismiss'])->name('date-conflicts.dismiss');
        Route::post('/date-conflicts/{conflict}/reopen', [\App\Http\Controllers\Admin\DateConflictController::class, 'reopen'])->name('date-conflicts.reopen');
        // What the statements of the scribe leave for a reviewer (backlog item 206, step 14.853)
        Route::get('/statement-review', [\App\Http\Controllers\Admin\StatementReviewController::class, 'index'])->name('statement-review.index');
        Route::post('/statement-review/{item}/judge', [\App\Http\Controllers\Admin\StatementReviewController::class, 'judge'])->whereNumber('item')->name('statement-review.judge');
        Route::post('/statement-review/{item}/close', [\App\Http\Controllers\Admin\StatementReviewController::class, 'close'])->whereNumber('item')->name('statement-review.close');
        Route::post('/statement-review/{item}/reopen', [\App\Http\Controllers\Admin\StatementReviewController::class, 'reopen'])->whereNumber('item')->name('statement-review.reopen');
    });
    // readers' public notes on the sources' text (step 14.582, backlog item 118)
    Route::middleware('can:notes.review')->group(function () {
        Route::get('/notes', [\App\Http\Controllers\Admin\NoteReviewController::class, 'index'])->name('notes.index');
        Route::post('/notes/{note}/review', [\App\Http\Controllers\Admin\NoteReviewController::class, 'review'])->name('notes.review');
        Route::get('/text-links', [\App\Http\Controllers\Admin\TextLinkReviewController::class, 'index'])->name('text-links.index');
        Route::post('/text-links/{link}/review', [\App\Http\Controllers\Admin\TextLinkReviewController::class, 'review'])->name('text-links.review');
        Route::post('/notes/{note}/suggest', [\App\Http\Controllers\Admin\NoteReviewController::class, 'suggest'])->name('notes.suggest');
        Route::post('/notes/{note}/triage', [\App\Http\Controllers\Admin\NoteReviewController::class, 'triage'])->name('notes.triage');
    });
    // readers' corrections of the sources' text (step 14.598, backlog item 131)
    Route::middleware('can:source_entries.edit')->group(function () {
        Route::get('/text-corrections', [\App\Http\Controllers\Admin\TextCorrectionReviewController::class, 'index'])->name('text-corrections.index');
        Route::post('/text-corrections/{correction}/review', [\App\Http\Controllers\Admin\TextCorrectionReviewController::class, 'review'])->name('text-corrections.review');
        Route::post('/text-corrections/{correction}/revert', [\App\Http\Controllers\Admin\TextCorrectionReviewController::class, 'revert'])->name('text-corrections.revert');
    });

    // A work's author named only by the catalogue, and the one person it may be (step 14.17)
    Route::middleware('can:structure.link')->group(function () {
        Route::get('/author-links', [\App\Http\Controllers\Admin\AuthorLinkController::class, 'index'])->name('author-links.index');
        Route::post('/author-links/{review}/link', [\App\Http\Controllers\Admin\AuthorLinkController::class, 'link'])->name('author-links.link');
        Route::post('/author-links/{review}/reject', [\App\Http\Controllers\Admin\AuthorLinkController::class, 'reject'])->name('author-links.reject');
        // A name the catalogue gives as a work's author with no person of the site (step 14.477, backlog item 179)
        Route::get('/author-names', [\App\Http\Controllers\Admin\AuthorNameController::class, 'index'])->name('author-names.index');
        Route::post('/author-names/{review}/link', [\App\Http\Controllers\Admin\AuthorNameController::class, 'link'])->name('author-names.link');
        Route::post('/author-names/{review}/create', [\App\Http\Controllers\Admin\AuthorNameController::class, 'create'])->name('author-names.create');
        Route::post('/author-names/{review}/status', [\App\Http\Controllers\Admin\AuthorNameController::class, 'status'])->name('author-names.status');
        // A dedicatee or commissioner of the «اهدا / به درخواست» field with no person of the site (step 14.492, backlog item 35)
        Route::get('/dedication-names', [\App\Http\Controllers\Admin\DedicationNameController::class, 'index'])->name('dedication-names.index');
        Route::post('/dedication-names/{review}/link', [\App\Http\Controllers\Admin\DedicationNameController::class, 'link'])->name('dedication-names.link');
        Route::post('/dedication-names/{review}/create', [\App\Http\Controllers\Admin\DedicationNameController::class, 'create'])->name('dedication-names.create');
        Route::post('/dedication-names/{review}/status', [\App\Http\Controllers\Admin\DedicationNameController::class, 'status'])->name('dedication-names.status');

        // An entry of a work's related works, and the work of the site it may name (backlog item 6, step 14.274)
        Route::get('/work-entry-links', [\App\Http\Controllers\Admin\WorkEntryLinkController::class, 'index'])->name('work-entry-links.index');
        Route::post('/work-entry-links/{link}/link', [\App\Http\Controllers\Admin\WorkEntryLinkController::class, 'link'])->name('work-entry-links.link');
        Route::post('/work-entry-links/{link}/reject', [\App\Http\Controllers\Admin\WorkEntryLinkController::class, 'reject'])->name('work-entry-links.reject');
        Route::post('/work-entry-links/{link}/reopen', [\App\Http\Controllers\Admin\WorkEntryLinkController::class, 'reopen'])->name('work-entry-links.reopen');
        // A work's relation with a work that has no record, taken off from the work's page (step 14.280)
        Route::delete('/work-text-relations/{relation}', [\App\Http\Controllers\Admin\WorkTextRelationController::class, 'destroy'])->name('work-text-relations.destroy');
    });

    // Catalogue references matched by machine (backlog item 51)
    Route::middleware('can:catalog_refs.review')->group(function () {
        Route::get('/catalog-references', [AdminCatalogReferenceController::class, 'index'])->name('catalog-references.index');
        Route::post('/catalog-references/bulk-verify', [AdminCatalogReferenceController::class, 'bulkVerify'])->name('catalog-references.bulk-verify');
        Route::post('/catalog-references/bulk/{batch}/revert', [AdminCatalogReferenceController::class, 'revertBulk'])->name('catalog-references.bulk-revert');
        Route::post('/catalog-references/{reference}/verify', [AdminCatalogReferenceController::class, 'verify'])->name('catalog-references.verify');
        Route::post('/catalog-references/{reference}/reject', [AdminCatalogReferenceController::class, 'reject'])->name('catalog-references.reject');
        Route::post('/catalog-references/{reference}/reopen', [AdminCatalogReferenceController::class, 'reopen'])->name('catalog-references.reopen');

        // Lives in the books of lives tied to people by machine (step 14.230): verified and rejected by the routes above
        Route::get('/person-lives', [\App\Http\Controllers\Admin\PersonLifeController::class, 'index'])->name('person-lives.index');

        // Works tied by machine to a printed entry of a bibliography (step 13.72): verify, reject or move to another entry
        Route::get('/source-links', [\App\Http\Controllers\Admin\SourceLinkController::class, 'index'])->name('source-links.index');
        Route::post('/source-links/bulk-verify', [\App\Http\Controllers\Admin\SourceLinkController::class, 'bulkVerify'])->name('source-links.bulk-verify');
        Route::post('/source-links/bulk/{batch}/revert', [\App\Http\Controllers\Admin\SourceLinkController::class, 'revertBulk'])->name('source-links.bulk-revert');
        Route::get('/source-links/{entry}', [\App\Http\Controllers\Admin\SourceLinkController::class, 'show'])->name('source-links.show');
        Route::post('/source-links/{entry}/review', [\App\Http\Controllers\Admin\SourceLinkController::class, 'review'])->name('source-links.review');
        Route::post('/source-links/{entry}/move', [\App\Http\Controllers\Admin\SourceLinkController::class, 'move'])->name('source-links.move');
    });
    Route::middleware('can:source_entries.edit')->group(function () {
        Route::get('/source-entries/{entry}/text', [\App\Http\Controllers\Admin\SourceEntryController::class, 'text'])->name('source-entries.text');
        Route::post('/source-entries/{entry}/text', [\App\Http\Controllers\Admin\SourceEntryController::class, 'update'])->name('source-entries.update');
    });

    // Catalogers & Bibliographers
    Route::resource('catalogers', AdminCatalogerController::class)->only(['index', 'create', 'store', 'edit', 'update'])->middleware('can:catalogers.edit');

    // Home page content: texts, banner slides, featured images, home catalogers; and the emails' shared frame
    Route::middleware('can:home.manage')->group(function () {
        Route::get('/site-identity', [\App\Http\Controllers\Admin\SiteIdentityController::class, 'index'])->name('identity.index');
        Route::put('/site-identity', [\App\Http\Controllers\Admin\SiteIdentityController::class, 'update'])->name('identity.update');
        Route::get('/mail-template', [AdminMailTemplateController::class, 'index'])->name('mail.index');
        Route::put('/mail-template', [AdminMailTemplateController::class, 'update'])->name('mail.update');
        Route::get('/mail-template/preview', [AdminMailTemplateController::class, 'preview'])->name('mail.preview');
        Route::get('/mail-template/emails', [AdminMailTemplateController::class, 'emails'])->name('mail.emails.index');
        Route::prefix('/mail-template/emails/{email}')->where(['email' => '[a-z_.]+'])->name('mail.emails.')->group(function () {
            Route::get('/', [AdminMailTemplateController::class, 'email'])->name('show');
            Route::put('/', [AdminMailTemplateController::class, 'updateEmail'])->name('update');
            Route::match(['get', 'put'], '/preview', [AdminMailTemplateController::class, 'previewEmail'])->name('preview');
            Route::post('/test', [AdminMailTemplateController::class, 'testEmail'])->middleware('throttle:10,10')->name('test');
        });
        Route::get('/home-page', [AdminHomePageController::class, 'index'])->name('home.index');
        Route::put('/home-page/settings', [AdminHomePageController::class, 'updateSettings'])->name('home.settings');
        Route::post('/home-page/items', [AdminHomePageController::class, 'storeItem'])->name('home.items.store');
        Route::put('/home-page/items/{item}', [AdminHomePageController::class, 'updateItem'])->name('home.items.update');
        Route::delete('/home-page/items/{item}', [AdminHomePageController::class, 'destroyItem'])->name('home.items.destroy');
        Route::post('/home-page/items/{item}/move', [AdminHomePageController::class, 'moveItem'])->name('home.items.move');
        Route::post('/home-page/catalogers', [AdminHomePageController::class, 'addCataloger'])->name('home.catalogers.add');
        Route::delete('/home-page/catalogers/{cataloger}', [AdminHomePageController::class, 'removeCataloger'])->name('home.catalogers.remove');
        Route::post('/home-page/catalogers/{cataloger}/move', [AdminHomePageController::class, 'moveCataloger'])->name('home.catalogers.move');
    });

    // Posts
    Route::middleware('can:posts.manage')->group(function () {
        Route::post('/posts/{post}/images', [AdminPostController::class, 'storeImage'])->name('posts.images.store');
        Route::delete('/posts/{post}/images', [AdminPostController::class, 'destroyImage'])->name('posts.images.destroy');
        Route::resource('posts', AdminPostController::class)->except(['show']);
    });

    // Fixed pages, such as «درباره ما»
    Route::middleware('can:announcements.manage')->group(function () {
        Route::put('/announcements-telegram', [\App\Http\Controllers\Admin\AnnouncementController::class, 'telegramSettings'])->name('announcements.telegram.settings');
        Route::post('/announcements/{announcement}/telegram', [\App\Http\Controllers\Admin\AnnouncementController::class, 'telegram'])->name('announcements.telegram');
        Route::resource('announcements', \App\Http\Controllers\Admin\AnnouncementController::class)->except(['show']);
    });

    Route::middleware('can:pages.manage')->group(function () {
        Route::get('/pages/{page}/edit', [AdminPageController::class, 'edit'])->name('pages.edit');
        Route::put('/pages/{page}', [AdminPageController::class, 'update'])->name('pages.update');
        // the «سپاس‌گزاری» page's list (step 14.499)
        Route::post('/acknowledgments/{acknowledgment}/move', [\App\Http\Controllers\Admin\AcknowledgmentController::class, 'move'])->name('acknowledgments.move');
        Route::resource('acknowledgments', \App\Http\Controllers\Admin\AcknowledgmentController::class)->only(['index', 'store', 'update', 'destroy']);
    });

    // The sources registry: sources, their volumes' library and people, and the parts of a volume (step 14.50, backlog items 70 and 111)
    Route::middleware('can:sources.merge')->group(function () {
        Route::get('/sources/merge', [\App\Http\Controllers\Admin\SourceMergeController::class, 'show'])->name('sources.merge');
        Route::post('/sources/merge', [\App\Http\Controllers\Admin\SourceMergeController::class, 'store'])->name('sources.merge.store');
        Route::post('/sources/merges/{log}/undo', [\App\Http\Controllers\Admin\SourceMergeController::class, 'undo'])->name('sources.merge.undo');
    });
    // A new source, and how each source is cited in the others (step 14.57)
    Route::middleware('can:sources.patterns')->prefix('sources')->name('sources.')->group(function () {
        Route::get('/new', [\App\Http\Controllers\Admin\SourceController::class, 'create'])->name('create');
        Route::post('/', [\App\Http\Controllers\Admin\SourceController::class, 'store'])->name('store');
        Route::controller(\App\Http\Controllers\Admin\CitationFormController::class)->name('citations.')->group(function () {
            Route::get('/{source}/citations/new', 'create')->whereNumber('source')->name('create');
            Route::post('/{source}/citations', 'store')->whereNumber('source')->name('store');
            Route::get('/{source}/citations/{form}', 'edit')->whereNumber(['source', 'form'])->name('edit');
            Route::put('/{source}/citations/{form}', 'update')->whereNumber(['source', 'form'])->name('update');
            Route::delete('/{source}/citations/{form}', 'destroy')->whereNumber(['source', 'form'])->name('destroy');
            Route::post('/citation-changes/{log}/undo', 'undo')->whereNumber('log')->name('undo');
        });
    });
    Route::middleware('can:sources.edit')->prefix('sources')->name('sources.')->controller(\App\Http\Controllers\Admin\SourceController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/{source}', 'show')->whereNumber('source')->name('show');
        Route::put('/{source}', 'update')->whereNumber('source')->name('update');
        Route::get('/{source}/volumes/{volume}', 'volume')->whereNumber(['source', 'volume'])->name('volume');
        Route::put('/{source}/volumes/{volume}', 'updateVolume')->whereNumber(['source', 'volume'])->name('volume.update');
        Route::post('/{source}/volumes/{volume}/parts', 'storePart')->whereNumber(['source', 'volume'])->name('parts.store');
        Route::put('/{source}/volumes/{volume}/parts/{part}', 'updatePart')->whereNumber(['source', 'volume', 'part'])->name('parts.update');
        Route::delete('/{source}/volumes/{volume}/parts/{part}', 'destroyPart')->whereNumber(['source', 'volume', 'part'])->name('parts.destroy');
    });

    // Libraries & Archives
    Route::resource('libraries', AdminLibraryController::class)->only(['index', 'edit', 'update'])->middleware('can:libraries.edit');

    // The vocabulary's names in the site's other languages (step 14.632)
    Route::middleware('can:translations.edit')->controller(\App\Http\Controllers\Admin\TranslationController::class)->group(function () {
        Route::get('/translations', 'index')->name('translations.index');
        Route::put('/translations', 'update')->name('translations.update');
    });

    // Audit Trail & Activity Logs
    Route::get('/audit-logs', [AdminAuditLogController::class, 'index'])->middleware('can:audit.view')->name('audit-logs.index');
    // Each user's decisions and changes in a period (step 14.611)
    Route::get('/activity', [\App\Http\Controllers\Admin\ActivityController::class, 'index'])->middleware('can:audit.view')->name('activity.index');
    Route::post('/audit-logs/{log}/rollback', [AdminAuditLogController::class, 'rollback'])->middleware('can:audit.rollback')->name('audit-logs.rollback');

    // What people search for (backlog item 83)
    Route::get('/search-stats', [AdminSearchStatsController::class, 'index'])->middleware('can:search.stats')->name('search-stats.index');
    // Which pages and records people open (backlog item 103)
    Route::get('/visit-stats', [\App\Http\Controllers\Admin\VisitStatsController::class, 'index'])->middleware('can:visits.stats')->name('visit-stats.index');
    Route::get('/visit-stats/export', [\App\Http\Controllers\Admin\VisitStatsController::class, 'export'])->middleware(['can:visits.stats', 'throttle:10,1'])->name('visit-stats.export');
    // Members and the site's health (step 14.535): counts only, under the visit stats' permission
    Route::get('/member-stats', [\App\Http\Controllers\Admin\MemberStatsController::class, 'index'])->middleware('can:visits.stats')->name('member-stats.index');
    // The elements that made a page scroll sideways on a phone (step 14.881)
    Route::get('/page-overflows', [\App\Http\Controllers\Admin\PageOverflowController::class, 'index'])->middleware('can:visits.stats')->name('page-overflows.index');
    Route::post('/page-overflows/{overflow}/mend', [\App\Http\Controllers\Admin\PageOverflowController::class, 'mend'])->whereNumber('overflow')->middleware('can:visits.stats')->name('page-overflows.mend');
    Route::get('/desk-stats', [\App\Http\Controllers\Admin\DeskStatsController::class, 'index'])->middleware('can:visits.stats')->name('desk-stats.index');

    // System Operations & Cache Management
    Route::middleware('can:system.manage')->group(function () {
        Route::get('/system', [AdminSystemController::class, 'index'])->name('system.index');
        Route::post('/system/clear-cache', [AdminSystemController::class, 'clearCache'])->name('system.clear-cache');
        Route::post('/system/reindex', [AdminSystemController::class, 'reindex'])->name('system.reindex');
    });

    // User & Roles Management
    Route::resource('users', AdminUserController::class)->only(['index', 'edit', 'update', 'destroy'])->middleware('can:users.manage');
    Route::put('users/{user}/permissions', [AdminUserController::class, 'permissions'])->name('users.permissions')->middleware('can:roles.manage');
    Route::post('users/{user}/avatar', [AdminUserController::class, 'avatar'])->name('users.avatar')->middleware('can:users.manage');
    Route::delete('users/{user}/avatar', [AdminUserController::class, 'destroyAvatar'])->name('users.avatar.destroy')->middleware('can:users.manage');

    // Direct messages to users and their templates (backlog item 91)
    Route::middleware('can:users.message')->prefix('messages')->name('messages.')->controller(\App\Http\Controllers\Admin\MessageController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('/new', 'create')->name('create');
        Route::post('/', 'store')->middleware('throttle:30,60')->name('store');
        Route::get('/templates', 'templates')->name('templates');
        Route::put('/templates/{template}', 'updateTemplate')->name('templates.update');
        Route::get('/{thread}', 'show')->whereNumber('thread')->name('show');
        Route::post('/{thread}', 'reply')->whereNumber('thread')->name('reply');
        Route::post('/{thread}/toggle', 'toggle')->whereNumber('thread')->name('toggle');
    });
    // A letter that came twice is removed (backlog item 115); the controller checks the thread's own permission
    Route::delete('/letters/{message}', [\App\Http\Controllers\Admin\MessageController::class, 'destroyMessage'])->whereNumber('message')->name('letters.destroy');

    // The access matrix
    Route::middleware('can:roles.manage')->group(function () {
        Route::get('/roles', [AdminRoleController::class, 'index'])->name('roles.index');
        Route::put('/roles', [AdminRoleController::class, 'update'])->name('roles.update');
        Route::post('/roles/reset', [AdminRoleController::class, 'reset'])->name('roles.reset');
    });
});

// Telegram posts here when a user follows the link of the settings page (backlog item 25); checked by its secret header
// Resend posts each email received at the reply domain here (backlog item 91); checked by its signature
Route::post('/messages/inbound', [\App\Http\Controllers\InboundEmailController::class, 'store'])->middleware('throttle:120,1')->name('messages.inbound');
Route::post('/telegram/webhook', [\App\Http\Controllers\TelegramLinkController::class, 'webhook'])->middleware('throttle:60,1')->name('telegram.webhook');
