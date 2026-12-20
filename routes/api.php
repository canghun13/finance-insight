<?php

use App\Http\Controllers\CompanySearchController;
use Illuminate\Support\Facades\Route;

Route::get('/companies/search', CompanySearchController::class)->middleware('throttle:60,1');
