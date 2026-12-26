<?php

use App\NoticeCenter;
use Illuminate\Support\Facades\Route;

Route::get('/api/notice-center', [NoticeCenter::class, 'index'])->middleware('throttle:120,1');
Route::post('/api/notice-center', [NoticeCenter::class, 'save'])->middleware('throttle:60,1');
