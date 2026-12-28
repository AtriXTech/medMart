<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Customer;

use App\Http\Controllers\Controller;
use App\Http\Resources\Customer\ProductCategoryResource;
use App\Models\ProductCategory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ProductCategoryController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $pharmacy = $request->user()->activePharmacy();

        $categories = ProductCategory::query()
            ->withCount([
                'products' => fn ($query) => $query->where('pharmacy_id', $pharmacy->id),
            ])
            ->having('products_count', '>', 0)
            ->orderBy('name')
            ->get();

        return ProductCategoryResource::collection($categories);
    }
}