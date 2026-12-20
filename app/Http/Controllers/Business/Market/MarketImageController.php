<?php

namespace App\Http\Controllers\Business\Market;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\Marketplace\MarketplaceImageService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class MarketImageController extends Controller
{
    public function __construct(private MarketplaceImageService $images) {}

    private function product(Request $request, int $productId): Product
    {
        return $request->user()->products()->whereKey($productId)->firstOrFail();
    }

    public function open(Request $request, int $productId)
    {
        $product = $this->product($request, $productId);
        return response()->json($this->images->snapshot($this->images->open($product), $product));
    }

    public function show(Request $request, int $productId, string $token)
    {
        $product = $this->product($request, $productId);
        return response()->json($this->images->snapshot($this->images->editor($product, $token), $product));
    }

    public function upload(Request $request, int $productId, string $token, string $key)
    {
        abort_unless(Str::isUuid($key), 404);
        $product = $this->product($request, $productId);
        $editor = $this->images->editor($product, $token);
        $data = $request->validate([
            'image' => ['required', 'file', 'image', 'mimes:'.config('marketplace.product.validation.image.mimes'), 'max:'.config('marketplace.product.validation.image.max'), 'dimensions:max_width=8192,max_height=8192'],
            'position' => ['required', 'integer', 'min:0', 'max:2147483647'],
        ]);
        $item = $this->images->upload($editor, $key, $data['image'], $data['position']);
        return response()->json($this->images->describe($item), $item->state === 'processing' ? 202 : 200);
    }

    public function remove(Request $request, int $productId, string $token, string $key)
    {
        abort_unless(Str::isUuid($key) || preg_match('/\Amedia-\d+\z/', $key), 404);
        $product = $this->product($request, $productId);
        $this->images->remove($this->images->editor($product, $token), $key);
        return response()->noContent();
    }
}
