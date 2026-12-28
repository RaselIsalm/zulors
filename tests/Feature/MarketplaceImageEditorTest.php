<?php

namespace Tests\Feature;

use App\Enums\Product\ProductStatus;
use App\Models\Product;
use App\Services\Filesystem\RoundRobin\RoundRobinService;
use App\Services\Marketplace\MarketplaceImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\AdBuilderFixtures;
use Tests\TestCase;

class MarketplaceImageEditorTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        Queue::fake();
        Storage::fake('public');
        config(['brand.images_watermark_enabled' => false]);
        $this->mock(RoundRobinService::class)->shouldReceive('getNextDisk')->andReturn('public');
        $owner = AdBuilderFixtures::createUser('market-images-'.Str::random(8));
        $product = Product::create(['user_id' => $owner->id, 'status' => ProductStatus::DRAFT, 'currency' => 'BDT']);
        return [$owner, $product, app(MarketplaceImageService::class)];
    }

    public function test_uploads_are_independent_idempotent_and_saved_in_selected_order(): void
    {
        [$owner, $product, $service] = $this->fixture();
        $editor = $service->open($product);
        $first = Str::uuid()->toString();
        $second = Str::uuid()->toString();
        // Simulate the second image finishing first.
        $secondItem = $service->upload($editor, $second, UploadedFile::fake()->image('second.png', 320, 240), 1);
        $firstItem = $service->upload($editor, $first, UploadedFile::fake()->image('first.jpg', 320, 240), 0);
        $retry = $service->upload($editor, $first, UploadedFile::fake()->image('first.jpg'), 0);
        $this->assertSame($firstItem->id, $retry->id);
        $this->assertSame($firstItem->asset, $retry->asset);
        $this->assertSame(0, $product->media()->count());
        $this->assertSame([$first, $second], array_column($service->snapshot($service->open($product), $product)['items'], 'key'));
        Storage::disk('public')->assertExists($firstItem->asset['source_path']);
        $service->commit($product, $editor->token, [$second, $first], ['status' => ProductStatus::ACTIVE], true);
        $this->assertSame([$secondItem->asset['source_path'], $firstItem->asset['source_path']], $product->media()->orderBy('order')->pluck('source_path')->all());
        $this->assertSame(ProductStatus::ACTIVE, $product->fresh()->status);
    }

    public function test_removed_image_cannot_be_reattached_and_edit_cancel_preserves_original(): void
    {
        [, $product, $service] = $this->fixture();
        $product->update(['status' => ProductStatus::ACTIVE]);
        $original = $product->media()->create(['source_path' => 'products/original.webp', 'disk' => 'public', 'type' => 'image', 'status' => 'processed', 'order' => 0]);
        $editor = $service->open($product);
        $service->remove($editor, 'media-'.$original->id);
        $key = Str::uuid()->toString();
        $service->remove($editor, $key);
        $late = $service->upload($editor, $key, UploadedFile::fake()->image('late.png'), 0);
        $this->assertSame('removed', $late->state);
        $new = $service->upload($editor, Str::uuid()->toString(), UploadedFile::fake()->image('new.png'), 1);
        $service->discard($editor);
        $this->assertSame([$original->id], $product->media()->pluck('id')->all());
        $this->assertSame('removed', $new->fresh()->state);
        $this->assertSame('cancelled', $editor->fresh()->state);
    }

    public function test_save_rejects_unacknowledged_or_outdated_gallery(): void
    {
        [, $product, $service] = $this->fixture();
        $editor = $service->open($product);
        $key = Str::uuid()->toString();
        $other = Str::uuid()->toString();
        $service->upload($editor, $key, UploadedFile::fake()->image('a.png'), 0);
        $service->upload($editor, $other, UploadedFile::fake()->image('b.png'), 1);
        $this->expectException(ValidationException::class);
        $service->commit($product, $editor->token, [$key], ['status' => ProductStatus::ACTIVE], true);
    }

    public function test_edit_commit_removes_only_selected_original_and_keeps_cover_order(): void
    {
        [, $product, $service] = $this->fixture();
        $product->update(['status' => ProductStatus::ACTIVE]);
        $original = $product->media()->create(['source_path' => 'products/old.webp', 'disk' => 'public', 'type' => 'image', 'status' => 'processed', 'order' => 0]);
        $kept = $product->media()->create(['source_path' => 'products/kept.webp', 'disk' => 'public', 'type' => 'image', 'status' => 'processed', 'order' => 1]);
        $editor = $service->open($product);
        $service->remove($editor, 'media-'.$original->id);
        $key = Str::uuid()->toString();
        $new = $service->upload($editor, $key, UploadedFile::fake()->image('new.png'), 2);
        $this->assertSame(2, $product->media()->count());
        $service->commit($product, $editor->token, [$key, 'media-'.$kept->id], [], false);
        $this->assertDatabaseMissing('media', ['id' => $original->id]);
        $this->assertSame([$new->asset['source_path'], $kept->source_path], $product->media()->orderBy('order')->pluck('source_path')->all());
        $this->assertSame('saved', $editor->fresh()->state);
    }

    public function test_image_endpoint_rejects_another_sellers_product(): void
    {
        [$owner, $product] = $this->fixture();
        $other = AdBuilderFixtures::createUser('market-other-'.Str::random(8));
        $this->actingAs($other)->postJson(route('business.market.images.open', $product->id))->assertNotFound();
        $this->actingAs($owner)->postJson(route('business.market.images.open', $product->id))->assertOk()->assertJsonPath('state', 'open');
    }
}
