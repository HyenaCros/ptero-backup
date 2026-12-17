<?php

use Illuminate\Support\Facades\Route;
use ServerArchives\Controller;

Route::get('/archives', [Controller::class, 'index']);
Route::post('/archives', [Controller::class, 'create']);
Route::patch('/archives/{id}', [Controller::class, 'edit'])->whereUuid('id');
Route::delete('/archives/{id}', [Controller::class, 'destroy'])->whereUuid('id');
Route::post('/archives/{id}/restore', [Controller::class, 'restore'])->whereUuid('id');
Route::post('/archives/{id}/retry', [Controller::class, 'retry'])->whereUuid('id');
Route::post('/archive-delete', [Controller::class, 'archiveDelete']);
Route::post('/policies', [Controller::class, 'policy']);
Route::post('/import', [Controller::class, 'upload']);
Route::post('/archives/{id}/retire', [Controller::class, 'retire'])->whereUuid('id');
Route::get('/storage', [Controller::class, 'storage']);
Route::post('/storage', [Controller::class, 'storage']);
