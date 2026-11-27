<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\BlockController;
use App\Http\Controllers\RoomController;
use App\Http\Controllers\StudentController;
use App\Http\Controllers\BedController;
use App\Http\Controllers\BallotSessionController;
use App\Http\Controllers\StudentBallotController;
use App\Models\HostelDetail;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login']);

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);

    Route::middleware('admin')->group(function () {
        Route::get('/hostels', fn() => HostelDetail::with('blocks.rooms.beds')->get());
        Route::get('/stats/rooms', [DashboardController::class, 'roomStats']);
        Route::get('/rooms', [RoomController::class, 'index']);
        Route::get('/blocks', [BlockController::class, 'index']);
        Route::get('/blocks/numbers', [BlockController::class, 'numbers']);
        Route::get('/blocks/{number}', [BlockController::class, 'show'])->whereNumber('number');
        Route::get('/blocks/{number}/floors', [BlockController::class, 'floors'])->whereNumber('number');
        Route::get('/rooms/{roomId}', [RoomController::class, 'show'])->where('roomId', 'R[0-9]+');
        Route::get('/students/search', [StudentController::class, 'search'])->middleware('throttle:120,1');
        Route::post('/beds/{bedId}/assign', [BedController::class, 'assign'])
            ->where('bedId', 'R[0-9]+-[0-9]+')
            ->middleware('throttle:30,1');
        Route::patch('/rooms/{roomId}/restriction', [RoomController::class, 'setRestricted'])
            ->where('roomId', 'R[0-9]+')
            ->middleware('throttle:30,1');
        Route::get('/ballot/sessions/current', [BallotSessionController::class, 'current']);
        Route::post('/ballot/sessions', [BallotSessionController::class, 'store'])->middleware('throttle:30,1');
        Route::patch('/ballot/sessions/{id}', [BallotSessionController::class, 'update'])->whereNumber('id')->middleware('throttle:30,1');
        Route::post('/ballot/sessions/{id}/end', [BallotSessionController::class, 'end'])->whereNumber('id')->middleware('throttle:30,1');
    });

    Route::middleware('student')->group(function () {
        Route::get('/ballot/current', [StudentBallotController::class, 'show']);
        Route::post('/ballot/application', [StudentBallotController::class, 'apply'])->middleware('throttle:20,1');
        Route::delete('/ballot/application', [StudentBallotController::class, 'withdraw'])->middleware('throttle:20,1');
    });
});
