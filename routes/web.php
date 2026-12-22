<?php

use Goldnead\StatamicStorefront\Http\Controllers\FeedController;
use Illuminate\Support\Facades\Route;

Route::get('/shop-feed.xml', FeedController::class);
