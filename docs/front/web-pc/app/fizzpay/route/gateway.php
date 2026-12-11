<?php

declare(strict_types=1);

use think\facade\Route;

Route::get('v1/platform-keys','api/dispatch')->completeMatch();
Route::post('v1/payment_orders','api/dispatch')->completeMatch();
Route::post('v1/payment_intents','api/dispatch')->completeMatch();
Route::get('v1/payment_intents/:trade','api/dispatch')->pattern(['trade'=>'(?:FPIN-PI-|PI-)[A-F0-9]{18}'])->completeMatch();
Route::rule('v1/payment_intents/:trade/refunds','api/dispatch','GET|POST')->pattern(['trade'=>'(?:FPIN-PI-|PI-)[A-F0-9]{18}'])->completeMatch();
Route::post('v1/checkout/sessions','api/dispatch')->completeMatch();
Route::post('v1/statements','api/dispatch')->completeMatch();
Route::get('v1/statements/:currency','api/dispatch')->pattern(['currency'=>'[A-Z]{3}'])->completeMatch();
Route::get('v1/statements/version/:id/csv','api/dispatch')->completeMatch();
Route::get('v1/statements/version/:id','api/dispatch')->completeMatch();
