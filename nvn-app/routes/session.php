<?php

use App\Http\Controllers\Client\DocumentDownloadController;
use App\Http\Controllers\DocumentReplacementController;
use App\Http\Controllers\Session\GuestLinkController;
use App\Http\Controllers\Session\NotarizeController;
use App\Http\Controllers\Session\SessionController;
use Illuminate\Support\Facades\Route;

/*
| Phase 6 — Verification call + notarization.
| Merge into routes/web.php (or require this file).
*/

Route::middleware(['auth', 'verified.otp'])->group(function () {
    // Verification call (client + notary/admin)
    Route::get('/session/{request}/join', [SessionController::class, 'join'])->name('session.join');
    Route::post('/session/{request}/verify', [SessionController::class, 'verifyIdentity'])->name('session.verify');
    // Notary skips the live call — verifies via uploaded ID, goes straight to notarize
    Route::post('/session/{request}/skip-call', [SessionController::class, 'skipCall'])->name('session.skip-call');

    // The guest link into the call: make or replace it, and turn it off.
    Route::post('/session/{request}/guest-link', [GuestLinkController::class, 'store'])
        ->middleware('throttle:10,10')->name('session.guest-link');
    Route::delete('/session/{request}/guest-link', [GuestLinkController::class, 'destroy'])->name('session.guest-link.revoke');

    // Notarization editor (notary/admin side)
    Route::get('/session/{request}/notarize', [NotarizeController::class, 'edit'])->name('session.notarize');
    Route::get('/session/{request}/document', [NotarizeController::class, 'document'])->name('session.document');
    Route::get('/session/{request}/asset/{asset}', [NotarizeController::class, 'asset'])->name('session.asset');
    // The client's own uploaded signature image, which the notary may place on
    // the document — a separate endpoint from the notary's marks above so the
    // two authorization scopes cannot be confused for one another.
    Route::get('/session/{request}/client-signature/{signature}', [NotarizeController::class, 'clientSignature'])->name('session.client-signature');
    Route::post('/session/{request}/placements', [NotarizeController::class, 'savePlacements'])->name('session.placements');
    Route::post('/session/{request}/finalize', [NotarizeController::class, 'finalize'])->name('session.finalize');
    Route::get('/session/{request}/done', [NotarizeController::class, 'done'])->name('session.done');

    // Client download
    Route::get('/client/documents/{request}/download', [DocumentDownloadController::class, 'download'])->name('client.documents.download');

    // Swapping an upload for a corrected one, until it is sealed. One POST for
    // every uploader (client or offsite notary); who may is decided in
    // DocumentReplacementService, not by the route.
    Route::get('/client/request/{request}/documents', [DocumentReplacementController::class, 'index'])->name('client.request.documents');
    Route::post('/documents/{document}/replace', [DocumentReplacementController::class, 'store'])
        ->middleware('throttle:20,10')
        ->name('documents.replace');
});

// The guest link itself. Public: the people it is for have no account. The
// throttle is what stops the token from being guessed — 48 random characters
// would hold anyway, but nobody needs sixty tries a minute to type their name.
Route::middleware('throttle:30,1')->group(function () {
    Route::get('/join/{token}', [GuestLinkController::class, 'show'])->name('session.guest');
    Route::post('/join/{token}', [GuestLinkController::class, 'join'])->name('session.guest.join');
});
