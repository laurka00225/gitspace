<?php

use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\InboundController;
use App\Http\Controllers\Api\KbController;
use App\Http\Controllers\Api\LookupController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\OnCallController;
use App\Http\Controllers\Api\ProblemController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\TicketController;
use App\Http\Controllers\Api\WorkspaceController;
use App\Support\Roles as R;
use Illuminate\Support\Facades\Route;

// Authentification (ENF-01)
Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');

// Intégrations entrantes : messagerie (EF-02) et supervision (EF-07), protégées par jeton
Route::prefix('inbound')->middleware('throttle:120,1')->group(function () {
    Route::post('email', [InboundController::class, 'email']);
    Route::post('monitoring', [InboundController::class, 'monitoring']);
});

Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::get('auth/me', [AuthController::class, 'me']);
    Route::post('auth/logout', [AuthController::class, 'logout']);
    Route::put('auth/profile', [AuthController::class, 'profile']);

    Route::get('lookups', [LookupController::class, 'index']);
    Route::get('users/search', [LookupController::class, 'users']);
    Route::get('portal', [LookupController::class, 'portal']);

    // Tickets
    Route::get('tickets', [TicketController::class, 'index']);
    Route::get('tickets/export', [TicketController::class, 'export']);
    Route::get('tickets/similar', [TicketController::class, 'similar']);
    Route::get('tickets/priority', [TicketController::class, 'priority']);
    Route::post('tickets', [TicketController::class, 'store']);
    Route::get('tickets/{ticket}', [TicketController::class, 'show']);
    Route::post('tickets/{ticket}/actions/{action}', [TicketController::class, 'action']);
    Route::post('tickets/{ticket}/attachments', [TicketController::class, 'upload']);
    Route::get('attachments/{attachment}', [TicketController::class, 'download']);
    Route::post('tickets/{ticket}/survey', [TicketController::class, 'survey']);
    Route::get('approvals', [TicketController::class, 'approvals']);
    Route::post('tickets-bulk', [TicketController::class, 'bulk']);
    Route::post('tickets/{ticket}/presence', [TicketController::class, 'presence']);

    // Outils de travail (v2)
    Route::get('search', [WorkspaceController::class, 'search']);
    Route::get('tags', [WorkspaceController::class, 'tags']);
    Route::get('canned', [WorkspaceController::class, 'canned']);
    Route::post('canned', [WorkspaceController::class, 'storeCanned']);
    Route::put('canned/{canned}', [WorkspaceController::class, 'updateCanned']);
    Route::delete('canned/{canned}', [WorkspaceController::class, 'destroyCanned']);
    Route::post('canned/{canned}/use', [WorkspaceController::class, 'useCanned']);
    Route::post('devices', [WorkspaceController::class, 'registerDevice']);
    Route::post('devices/remove', [WorkspaceController::class, 'unregisterDevice']);

    // Notifications internes (EF-112)
    Route::get('notifications', [NotificationController::class, 'index']);
    Route::post('notifications/read', [NotificationController::class, 'read']);

    // Base de connaissances (EF-100 à EF-103)
    Route::get('kb', [KbController::class, 'index']);
    Route::get('kb/{article}', [KbController::class, 'show']);
    Route::middleware('role:'.implode(',', [R::N1, R::N2, R::N3, R::RESPONSABLE, R::ASTREINTE]))->group(function () {
        Route::post('kb', [KbController::class, 'store']);
        Route::put('kb/{article}', [KbController::class, 'update']);
        Route::post('kb/{article}/publish', [KbController::class, 'publish']);
        Route::post('kb/{article}/link/{ticket}', [KbController::class, 'link']);
    });

    // Problèmes et rapports d'incident (EF-80 à EF-83)
    Route::middleware('role:'.implode(',', [R::N1, R::N2, R::N3, R::RESPONSABLE, R::RSSI, R::ASTREINTE, R::DSI]))->group(function () {
        Route::get('problems', [ProblemController::class, 'index']);
        Route::get('problems/{problem}', [ProblemController::class, 'show']);
        Route::get('reports', [ReportController::class, 'index']);
        Route::get('reports/{report}', [ReportController::class, 'show']);
        Route::get('reports/{report}/pdf', [ReportController::class, 'pdf']);
    });
    Route::middleware('role:'.implode(',', [R::N2, R::N3, R::RESPONSABLE, R::RSSI, R::ASTREINTE]))->group(function () {
        Route::post('problems', [ProblemController::class, 'store']);
        Route::put('problems/{problem}', [ProblemController::class, 'update']);
        Route::post('problems/{problem}/tickets', [ProblemController::class, 'link']);
        Route::put('reports/{report}', [ReportController::class, 'update']);
    });
    Route::post('reports/{report}/validate', [ReportController::class, 'validateReport'])->middleware('role:'.R::RESPONSABLE);

    // Astreinte (EF-95)
    Route::get('on-call', [OnCallController::class, 'index']);
    Route::middleware('role:'.R::RESPONSABLE.','.R::ADMIN)->group(function () {
        Route::post('on-call', [OnCallController::class, 'store']);
        Route::put('on-call/{shift}', [OnCallController::class, 'update']);
        Route::delete('on-call/{shift}', [OnCallController::class, 'destroy']);
    });

    // Tableaux de bord et indicateurs (EF-120 à EF-126)
    Route::get('dashboard', [DashboardController::class, 'operational']);
    Route::middleware('role:'.implode(',', [R::RESPONSABLE, R::DSI, R::ADMIN, R::RSSI, R::N1, R::N2]))->group(function () {
        Route::get('kpi/monthly', [DashboardController::class, 'monthly']);
        Route::get('kpi/monthly/export', [DashboardController::class, 'monthlyExport']);
        Route::get('kpi/quarterly', [DashboardController::class, 'quarterly']);
    });

    // Paramétrage (EF-130 à EF-133) — administrateur ; le Responsable Système a un accès partiel (SLA, astreinte, bandeau)
    Route::prefix('admin')->group(function () {
        Route::middleware('role:'.R::ADMIN.','.R::RESPONSABLE)->group(function () {
            Route::get('settings', [AdminController::class, 'settings']);
            Route::put('sla', [AdminController::class, 'updateSla']);
            Route::get('resource/announcements', [AdminController::class, 'list'])->defaults('resource', 'announcements');
            Route::post('resource/announcements', [AdminController::class, 'store'])->defaults('resource', 'announcements');
            Route::put('resource/announcements/{id}', [AdminController::class, 'update'])->defaults('resource', 'announcements');
            Route::delete('resource/announcements/{id}', [AdminController::class, 'destroy'])->defaults('resource', 'announcements');
        });
        Route::middleware('role:'.R::ADMIN)->group(function () {
            Route::put('settings', [AdminController::class, 'updateSettings']);
            Route::put('matrix', [AdminController::class, 'updateMatrix']);
            Route::get('users', [AdminController::class, 'users']);
            Route::post('users', [AdminController::class, 'storeUser']);
            Route::put('users/{user}', [AdminController::class, 'updateUser']);
            Route::post('users/sync-ad', [AdminController::class, 'syncAd']);
            Route::get('audit', [AdminController::class, 'audit']);
            Route::get('outgoing', [AdminController::class, 'outgoing']);
            Route::get('resource/{resource}', [AdminController::class, 'list']);
            Route::post('resource/{resource}', [AdminController::class, 'store']);
            Route::put('resource/{resource}/{id}', [AdminController::class, 'update']);
            Route::delete('resource/{resource}/{id}', [AdminController::class, 'destroy']);
        });
    });
});
