<?php

use App\Enums\Users\UserPermission;
use App\Http\Controllers\Dashboard\DashboardController;
use App\Http\Controllers\Dashboard\TodayActivityController;
use App\Http\Controllers\Docs\DocsController;
use App\Http\Controllers\Repositories\RepositoryIndexController;
use App\Http\Controllers\Repositories\RepositoryShowController;
use App\Http\Controllers\Repositories\RepositorySyncPullRequestsController;
use App\Http\Controllers\Repositories\RepositorySyncReviewsController;
use App\Http\Controllers\Seo\LlmsTxtController;
use App\Http\Controllers\Seo\RobotsController;
use App\Http\Controllers\Seo\SitemapController;
use App\Http\Controllers\Webhooks\GIT\GitHubWebhookController;
use App\Http\Controllers\Welcome\WelcomeController;
use App\Http\Middleware\EnsurePublicPagesAreEnabled;
use App\Http\Middleware\GIT\VerifyGitHubWebhookSignature;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web routes
|--------------------------------------------------------------------------
|
| Feature areas live in their own route files (see the requires at the bottom).
| Only the landing page, the user guide, the dashboard, repository browsing and
| the inbound webhook are declared here.
|
*/

Route::get('/', WelcomeController::class)->name('home');

/*
| User guide
|
| Public and unauthenticated: the landing page links straight to it, and an
| operator reading the installation page has no account yet. The files are the
| pre-built HTML in `docs/` - see DocsController for why they are streamed rather
| than copied into the web root. An instance running with HOMEPAGE_LOGIN on has no
| public face at all, so the guide is withdrawn along with the landing page.
*/
Route::middleware(EnsurePublicPagesAreEnabled::class)->group(function (): void {
    Route::redirect('docs', 'docs/guide/index.html')->name('docs');
    Route::get('docs/{path}', DocsController::class)
        ->where('path', '.*')
        ->name('docs.file');
});

/*
| Crawler files
|
| robots.txt answers on every instance - a private one has to be able to say so -
| which is why it is a route rather than a file in public/. The sitemap and
| llms.txt describe the public pages, so they are withdrawn alongside them when
| HOMEPAGE_LOGIN is on.
*/
Route::get('robots.txt', RobotsController::class)->name('robots');

Route::middleware(EnsurePublicPagesAreEnabled::class)->group(function (): void {
    Route::get('sitemap.xml', SitemapController::class)->name('sitemap');
    Route::get('llms.txt', LlmsTxtController::class)->name('llms');
});

Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::get('dashboard', DashboardController::class)->name('dashboard');

    // Outside /reports, which needs every repository: this page narrows to the
    // viewer's grants, like the dashboard panel that links to it.
    Route::get('today', TodayActivityController::class)
        ->middleware('permission:'.UserPermission::ViewReports->value)
        ->name('today');

    // Deliberately gated on findings.view rather than reports.view: a Contributor
    // scoped to a few repositories must still be able to browse them. Which
    // repositories they actually see is decided by RepositoryScope and the policy.
    Route::middleware('permission:'.UserPermission::ViewFindings->value)->group(function (): void {
        Route::get('repositories', RepositoryIndexController::class)->name('repositories.index');
        Route::get('repositories/{gitRepository}', RepositoryShowController::class)->name('repositories.show');
    });

    // Dispatches AI review jobs - costs provider credit, so it is both permissioned
    // and rate limited per user.
    Route::post('repositories/{gitRepository}/sync-reviews', RepositorySyncReviewsController::class)
        ->middleware(['permission:'.UserPermission::TriggerReviews->value, 'throttle:6,1'])
        ->name('repositories.sync-reviews');

    // Fans out to the provider API across every visible repository and can queue
    // reviews for what it finds, so it carries the same gate and a tighter limit.
    Route::post('repositories/sync-pull-requests', RepositorySyncPullRequestsController::class)
        ->middleware(['permission:'.UserPermission::TriggerReviews->value, 'throttle:3,1'])
        ->name('repositories.sync-pull-requests');
});

/*
| Inbound provider webhooks
|
| Unauthenticated by design and CSRF-exempt (see bootstrap/app.php); the request is
| authenticated inside the controller by verifying the provider's HMAC signature.
| The throttle is deliberately generous - GitHub bursts on large pushes - but caps
| the damage an unauthenticated flood can do.
*/
Route::post('webhooks/github', GitHubWebhookController::class)
    ->middleware([VerifyGitHubWebhookSignature::class, 'throttle:webhooks'])
    ->name('webhooks.github');

require __DIR__.'/settings.php';
require __DIR__.'/admin.php';
require __DIR__.'/findings.php';
require __DIR__.'/security.php';
require __DIR__.'/tasks.php';
require __DIR__.'/reports.php';
require __DIR__.'/assistant.php';
