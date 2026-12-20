<?php
/*
|--------------------------------------------------------------------------
| Zulors - The Zulors Web Application.
|--------------------------------------------------------------------------
| Author: Mansur Terla. Full-Stack Web Developer, UI/UX Designer.
| Website: www.terla.me
| E-mail: mansurtl.contact@gmail.com
| Instagram: @mansur_terla
| Telegram: @mansurtl_contact
|--------------------------------------------------------------------------
| Copyright (c)  Zulors. All rights reserved.
|--------------------------------------------------------------------------
*/

namespace App\Actions\Product;

use App\Models\Product;
use App\Models\MarketplaceImageEditor;
use App\Services\Marketplace\MarketplaceImageService;
use Illuminate\Support\Facades\DB;
use App\Actions\Media\DeleteMediaAction;

class DeleteProductAction
{
	private Product $productData;

	public function __construct(Product $productData) {
		$this->productData = $productData;
	}

	public function execute() {
        DB::transaction(function () {
            $product = Product::query()->lockForUpdate()->find($this->productData->id);
            if (! $product) {
                return;
            }
            MarketplaceImageEditor::query()->where('product_id', $product->id)->where('state', 'open')
                ->eachById(fn ($editor) => app(MarketplaceImageService::class)->discard($editor));
            $product->media()->each(function ($mediaItem) {
                (new DeleteMediaAction($mediaItem))->execute();
            });
            $product->delete();
        });
	}
}
