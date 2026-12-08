<?php

use Illuminate\Support\Facades\Route;

// The bot lives in Telegram; the only page a visitor can use here is the web panel's login.
Route::redirect('/', '/admin');

// Public, static API documentation (the reseller API). No tenant data on it.
Route::view('/docs/api', 'docs.api')->name('docs.api');
