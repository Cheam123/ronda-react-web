<?php

use Illuminate\Support\Facades\Route;

Route::group(['middleware' => ['auth']], function () {

    Route::get('/', 'API\V1\ProductController@index')->name('product.index');
    Route::get('/create', 'API\V1\ProductController@create')->name('product.create');
    Route::post('/store', 'API\V1\ProductController@store')->name('product.store');
    Route::get('/view/{id}', 'API\V1\ProductController@view')->name('product.view');
    Route::get('/edit/{id}', 'API\V1\ProductController@edit')->name('product.edit');
    Route::post('/activate/{id}', 'API\V1\ProductController@activate')->name('product.activate');
    Route::post('/update/{id}', 'API\V1\ProductController@update')->name('product.update');
    Route::post('/delete', 'API\V1\ProductController@delete')->name('product.delete');

    # Product suggestions: how they are doing, and the settings they use
    Route::get('/suggestions', 'API\V1\ProductSuggestionController@performance')->name('product.suggestions');
    Route::post('/suggestions/check', 'API\V1\ProductSuggestionController@check')->name('product.suggestions.check');
    Route::get('/suggestions/settings', 'API\V1\ProductSuggestionController@settings')->name('product.suggestions.settings');
    Route::post('/suggestions/settings/preview', 'API\V1\ProductSuggestionController@preview')->name('product.suggestions.preview');
    Route::post('/suggestions/settings', 'API\V1\ProductSuggestionController@save')->name('product.suggestions.save');
});
