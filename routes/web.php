<?php

use App\Http\Controllers\Web\ApprovalPageController;
use App\Http\Controllers\Web\ClassificationPageController;
use App\Http\Controllers\Web\CounterpartyPageController;
use App\Http\Controllers\Web\DepartmentPageController;
use App\Http\Controllers\Web\DocumentPageController;
use App\Http\Controllers\Web\DocumentTypePageController;
use App\Http\Controllers\Web\InboxPageController;
use App\Http\Controllers\Web\IndexingPageController;
use App\Http\Controllers\Web\PageController;
use App\Http\Controllers\Web\SearchPageController;
use App\Http\Controllers\Web\SettingsPageController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard');
Route::get('/login', [PageController::class, 'login'])->middleware(['first-setup', 'guest'])->name('login');
Route::get('/setup', [PageController::class, 'setup'])->middleware('first-setup')->name('setup');
Route::get('/logout', [PageController::class, 'logout'])->name('logout');
Route::get('/inbox/import/microsoft', [InboxPageController::class, 'microsoft'])->name('inbox.import.microsoft');
Route::get('/dashboard', [PageController::class, 'dashboard'])->middleware(['auth', 'account'])->name('dashboard');

Route::get('/password', [PageController::class, 'password'])->middleware(['auth', 'account'])->name('password.edit');

Route::middleware(['auth', 'account'])->group(function () {
    Route::get('/search', [SearchPageController::class, 'index'])->name('search.index');
    Route::get('/approvals', [ApprovalPageController::class, 'index'])->name('approvals.index');
    Route::get('/inbox', [InboxPageController::class, 'index'])->middleware('inbox')->name('inbox.index');
    Route::get('/inbox/{itemId}', [InboxPageController::class, 'show'])->whereNumber('itemId')->middleware('inbox')->name('inbox.show');
    Route::get('/documents', [DocumentPageController::class, 'index'])->name('documents.index');
    Route::get('/documents/create', [DocumentPageController::class, 'create'])->name('documents.create');
    Route::get('/documents/{documentId}', [DocumentPageController::class, 'show'])->whereNumber('documentId')->name('documents.show');
    Route::get('/documents/{documentId}/edit', [DocumentPageController::class, 'edit'])->whereNumber('documentId')->name('documents.edit');
    Route::get('/counterparties', [CounterpartyPageController::class, 'index'])->name('counterparties.index');
    Route::get('/counterparties/{counterpartyId}', [CounterpartyPageController::class, 'show'])->whereNumber('counterpartyId')->name('counterparties.show');
});

Route::middleware(['auth', 'account', 'admin'])->group(function () {
    Route::get('/users', [PageController::class, 'users'])->name('users.index');
    Route::get('/roles', [PageController::class, 'roles'])->name('roles.index');
    Route::get('/audit', [PageController::class, 'audit'])->name('audit.index');
    Route::get('/modules', [PageController::class, 'modules'])->name('modules.index');
    Route::get('/reports', [PageController::class, 'reports'])->name('reports.index');
    Route::get('/system', [PageController::class, 'systemStatus'])->name('system.index');
    Route::get('/document-types', [DocumentTypePageController::class, 'index'])->name('document-types.index');
    Route::get('/document-types/create', [DocumentTypePageController::class, 'create'])->name('document-types.create');
    Route::get('/document-types/{documentType}/edit', [DocumentTypePageController::class, 'edit'])->whereNumber('documentType')->name('document-types.edit');
    Route::get('/departments', [DepartmentPageController::class, 'index'])->name('departments.index');
    Route::get('/indexing', [IndexingPageController::class, 'index'])->name('indexing.index');
    Route::get('/inbox/import', [InboxPageController::class, 'import'])->name('inbox.import');
    Route::get('/classification-rules', [ClassificationPageController::class, 'index'])->name('classification.index');
    Route::get('/settings', [SettingsPageController::class, 'index'])->name('settings.index');
});
