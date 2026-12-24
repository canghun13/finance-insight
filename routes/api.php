<?php

use App\Http\Controllers\CompanySearchController;
use App\Http\Controllers\CompanyDirectoryController;
use App\Http\Controllers\FinancialScreenerController;
use App\Http\Controllers\CompanyDetailController;
use App\Http\Controllers\DisclosureController;
use App\Http\Controllers\QuarterlyTrendsController;
use App\Http\Controllers\ComparisonCompaniesController;
use App\Http\Controllers\QuarterlyScreenerController;
use Illuminate\Support\Facades\Route;
use App\Http\Middleware\RequireVerifiedEmail;

Route::middleware(['web', \App\Http\Middleware\VerifySessionPassword::class, RequireVerifiedEmail::class])->group(function () {
Route::get('/companies/search', CompanySearchController::class)->middleware('throttle:60,1');
Route::get('/companies/compare-selection', ComparisonCompaniesController::class)->middleware('throttle:60,1');
Route::get('/companies', CompanyDirectoryController::class)->middleware('throttle:company-directory');
Route::get('/financial-screener', FinancialScreenerController::class)->middleware('throttle:financial-screener');
Route::get('/financial-screener/export', [FinancialScreenerController::class, 'export'])->middleware('throttle:financial-screener');
Route::get('/quarterly-screener', [QuarterlyScreenerController::class, 'index'])->middleware('throttle:financial-screener');
Route::get('/quarterly-screener/export', [QuarterlyScreenerController::class, 'export'])->middleware('throttle:financial-screener');
Route::get('/disclosures', DisclosureController::class)->middleware('throttle:30,1');
Route::get('/companies/{corp_code}', [CompanyDetailController::class, 'show'])->middleware('throttle:30,1');
Route::get('/companies/{corp_code}/financial-statements', [CompanyDetailController::class, 'statements'])->middleware('throttle:30,1');
Route::get('/companies/{corp_code}/financial-trends', [CompanyDetailController::class, 'trends'])->middleware('throttle:30,1');
Route::get('/companies/{corp_code}/quarterly-trends', QuarterlyTrendsController::class)->middleware('throttle:30,1');
});
