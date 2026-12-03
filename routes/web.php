<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

# No self sign-up: accounts are created by an admin (Users > Create). Public
# registration made an active Field Rep account for anyone who found /register.
Auth::routes(['register' => false]);

# Legal pages — public on purpose. The Play Console fetches the privacy policy
# and account deletion URLs without signing in, so these must stay unauthenticated
# (LegalController declares no auth middleware).
Route::get('/privacy', [App\Http\Controllers\LegalController::class, 'privacy'])->name('legal.privacy');
Route::get('/terms', [App\Http\Controllers\LegalController::class, 'terms'])->name('legal.terms');
Route::get('/account-deletion', [App\Http\Controllers\LegalController::class, 'accountDeletion'])->name('legal.accountDeletion');
Route::post('/account-deletion', [App\Http\Controllers\LegalController::class, 'submitAccountDeletion'])
    ->middleware('throttle:5,60')
    ->name('legal.accountDeletion.submit');

# The outlet map as a bare page, for the phone app's map picker (a WebView).
# Public on purpose: it only draws a map, with the map key that is locked to
# this site; searching goes through the signed-in places routes below.
Route::get('/map-frame', fn () => view('map-frame', ['map' => App\Services\Maps\PlaceSearch::mapConfig()]))->name('map.frame');

# The outlet map picker's search: Amazon Location through the server's key.
Route::middleware(['auth', 'throttle:60,1'])->prefix('places')->group(function () {
    Route::get('/suggest', [App\Http\Controllers\PlaceController::class, 'suggest'])->name('places.suggest');
    Route::get('/place', [App\Http\Controllers\PlaceController::class, 'show'])->name('places.show');
    Route::get('/reverse', [App\Http\Controllers\PlaceController::class, 'reverse'])->name('places.reverse');
});

Route::get('/', [App\Http\Controllers\HomeController::class, 'root']);
Route::get('/index', [App\Http\Controllers\HomeController::class, 'index']);
Route::post('/index/digest', [App\Http\Controllers\HomeController::class, 'regenerateDigest'])
    ->middleware('throttle:6,1')
    ->name('dashboard.digest');

# Quick find in the top bar (SearchController checks who may see what).
Route::get('/search', 'API\V1\SearchController')->middleware('throttle:60,1')->name('search');

# User Group
Route::prefix('users')->group(__DIR__ . '/api/users.php');

# Task Group
Route::prefix('task')->group(__DIR__ . '/api/task.php');

# Lead Group
Route::prefix('lead')->group(__DIR__ . '/api/leads.php');

# IFE Report Group
Route::prefix('ifereport')->group(__DIR__ . '/api/ifereport.php');

# Form Group
Route::prefix('form')->group(__DIR__ . '/api/form.php');

# Product Catalogue Group
Route::prefix('product')->group(__DIR__ . '/api/product.php');

# Drinks (recipes made from catalogue products)
Route::prefix('recipe')->group(__DIR__ . '/api/recipe.php');

# IFE Area Group
Route::prefix('area')->group(__DIR__ . '/api/area.php');

# System health (admins): CloudWatch alarms and metrics, failed jobs, recent
# log errors. Refresh is limited per admin in the controller.
Route::middleware('auth')->prefix('system-health')->group(function () {
    Route::get('/', [App\Http\Controllers\SystemHealthController::class, 'index'])->name('systemHealth.index');
    Route::post('/refresh', [App\Http\Controllers\SystemHealthController::class, 'refresh'])->name('systemHealth.refresh');
    // Demo tools: set off the alerts on purpose (App\Services\Cloud\DemoTools).
    Route::post('/demo/error', [App\Http\Controllers\SystemHealthController::class, 'demoError'])->name('systemHealth.demo.error');
    Route::post('/demo/outage', [App\Http\Controllers\SystemHealthController::class, 'demoOutage'])->name('systemHealth.demo.outage');
    Route::post('/demo/outage/end', [App\Http\Controllers\SystemHealthController::class, 'demoOutageEnd'])->name('systemHealth.demo.outageEnd');
    Route::post('/demo/failing-job', [App\Http\Controllers\SystemHealthController::class, 'demoFailingJob'])->name('systemHealth.demo.failingJob');
});

# The pages used to live under /v1. Old links (bookmarks, emails, a page left
# open during a deploy) go to the same address without it, keeping the method
# and the query string (308 keeps a POST a POST).
Route::any('/v1/{path}', function (\Illuminate\Http\Request $request, string $path) {
    $query = $request->getQueryString();

    return redirect('/' . $path . ($query ? '?' . $query : ''), 308);
})->where('path', '.*');