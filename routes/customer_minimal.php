<?php

use Illuminate\Support\Facades\Route;

Route::prefix('customer')->group(function () {
    Route::view('login', 'elegant.customer.login');
    Route::view('register', 'elegant.customer.register');
    Route::view('forgot-password', 'elegant.customer.forgot-password');
    Route::view('reset-password', 'elegant.customer.reset-password');

    Route::view('legal-pages', 'elegant.customer.legal-pages.index')->name('index');
    Route::view('cookie-policy', 'elegant.customer.legal-pages.cookie-policy')->name('cookiePolicy');
    Route::view('disclaimer', 'elegant.customer.legal-pages.disclaimer')->name('disclaimer');
    Route::view('privacy-policy', 'elegant.customer.legal-pages.privacy-policy')->name('privacyPolicy');
    Route::view('refund-and-cancellation-policy', 'elegant.customer.legal-pages.refund-and-cancellation-policy')->name('refundAndCancellationPolicy');
    Route::view('terms-and-condition', 'elegant.customer.legal-pages.terms-and-condition')->name('termsAndCondition');



    Route::view('verify-email', 'elegant.customer.verify-email')
        ->name('verifyemail');

    // Route::get('product-categories', [\App\Http\Controllers\Api\V1\Customer\ProductCategoryController::class, 'index']);

    Route::view('pharmacies', 'minimal.customer.pharmacies.index');
    Route::view('pharmacies/join', 'elegant.customer.pharmacies.join');
    Route::view('products', 'elegant.customer.products.index');
    Route::view('products/{id}', 'elegant.customer.products.show');
    Route::view('cart', 'elegant.customer.cart.index');
    Route::view('checkout', 'elegant.customer.checkout.index');
    Route::view('orders', 'elegant.customer.orders.index');
    Route::view('extra', 'elegant.customer.extra')->name('extra');
    Route::view('support', 'elegant.customer.support')->name('support');
    Route::view('orders/{id}', 'elegant.customer.orders.show');
    // Route::view('prescriptions/upload', 'minimal.customer.prescriptions.upload');
    Route::view('notifications', 'elegant.customer.notifications.index');
    Route::view('profile', 'elegant.customer.profile')->name('profile');
    Route::get('payment-callback', function () {
        return view('elegant.customer.payment-callback');
    });
});
