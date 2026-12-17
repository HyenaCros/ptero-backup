<?php

use Illuminate\Support\Facades\Route;
use ServerArchives\Controller;

Route::get('/archives', [Controller::class, 'history']);
Route::post('/archives', [Controller::class, 'capture']);
