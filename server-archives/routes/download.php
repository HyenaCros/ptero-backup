<?php

use Illuminate\Support\Facades\Route;
use ServerArchives\PortableArchive;

Route::get('/download/{id}', [PortableArchive::class, 'download'])->whereUuid('id')->name('download');
