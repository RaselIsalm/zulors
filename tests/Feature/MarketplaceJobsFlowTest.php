<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\Follow;
use App\Models\User;
use App\Models\Category;
use App\Models\Product;
use App\Models\JobListing;
use App\Enums\User\UserRole;
use App\Enums\User\UserStatus;
use App\Enums\User\UserType;
use App\Enums\Category\CategoryType;
use App\Enums\Category\CategoryStatus;
use App\Enums\Product\ProductStatus;
use App\Enums\Product\ProductApproval;
use App\Enums\Job\JobStatus;
use App\Enums\Job\JobApproval;
use Illuminate\Support\Facades\Hash;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Notifications\User\Job\JobApprovedNotification;
use App\Notifications\User\Job\JobRejectedNotification;
use App\Services\Currency\Fiat\FiatCurrencyService;
use App\Services\Filesystem\RoundRobin\RoundRobinService;
use App\Services\Filesystem\Upload\ImageUploadService;
use App\Services\Marketplace\MarketplaceImageService;
use Livewire\Livewire;
use App\Livewire\Business\Market\Upsert as ProductUpsert;
use App\Livewire\Business\Jobs\Upsert as JobUpsert;

class MarketplaceJobsFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_approving_a_job_sends_a_notification_to_the_owner(): void
    {
        Notification::fake();

        $admin = $this->createUser(role: UserRole::ADMIN);
        $owner = $this->createUser(username: 'job-owner', email: 'job-owner@example.com');
        $jobCategory = $this->createCategory(CategoryType::JOB, 'Design jobs');
        $job = $this->createJob($owner, $jobCategory, approval: JobApproval::PENDING);

        $this->actingAs($admin)
            ->withoutMiddleware()
            ->from(route('admin.jobs.show', $job->id))
            ->post(route('admin.jobs.approve', $job->id))
            ->assertRedirect(route('admin.jobs.show', $job->id));

        $this->assertDatabaseHas('job_listings', [
            'id' => $job->id,
            'approval' => JobApproval::APPROVED->value,
        ]);

        Notification::assertSentTo($owner, JobApprovedNotification::class);
    }

    public function test_admin_rejecting_a_job_sends_a_notification_to_the_owner(): void
    {
        Notification::fake();

        $admin = $this->createUser(role: UserRole::ADMIN, username: 'admin-reject', email: 'admin-reject@example.com');
        $owner = $this->createUser(username: 'job-owner-2', email: 'job-owner-2@example.com');
        $jobCategory = $this->createCategory(CategoryType::JOB, 'Remote jobs');
        $job = $this->createJob($owner, $jobCategory, approval: JobApproval::PENDING);

        $this->actingAs($admin)
            ->withoutMiddleware()
            ->from(route('admin.jobs.show', $job->id))
            ->post(route('admin.jobs.reject', $job->id))
            ->assertRedirect(route('admin.jobs.show', $job->id));

        $this->assertDatabaseHas('job_listings', [
            'id' => $job->id,
            'approval' => JobApproval::REJECTED->value,
        ]);

        Notification::assertSentTo($owner, JobRejectedNotification::class);
    }

    public function test_business_user_can_delete_a_job_and_receive_feedback(): void
    {
        $owner = $this->createUser(username: 'business-job-owner', email: 'business-job-owner@example.com');
        $jobCategory = $this->createCategory(CategoryType::JOB, 'Ops jobs');
        $job = $this->createJob($owner, $jobCategory);

        $this->actingAs($owner)
            ->withoutMiddleware()
            ->post(route('business.jobs.destroy', $job->id))
            ->assertRedirect(route('business.jobs.index'));

        $this->assertDatabaseMissing('job_listings', [
            'id' => $job->id,
        ]);
    }

    public function test_business_user_can_delete_a_product_and_receive_feedback(): void
    {
        $owner = $this->createUser(username: 'business-product-owner', email: 'business-product-owner@example.com');
        $productCategory = $this->createCategory(CategoryType::PRODUCT, 'Catalog items');
        $product = $this->createProduct($owner, $productCategory);

        $this->actingAs($owner)
            ->withoutMiddleware()
            ->post(route('business.market.destroy', $product->id))
            ->assertRedirect(route('business.market.index'));

        $this->assertDatabaseMissing('products', [
            'id' => $product->id,
        ]);
    }

    public function test_business_market_create_initializes_a_draft_product_with_currency(): void
    {
        config(['app.default_currency' => 'USD']);

        $owner = $this->createUser(username: 'market-draft-owner', email: 'market-draft-owner@example.com');

        $this->actingAs($owner)
            ->withoutMiddleware()
            ->get(route('business.market.create'))
            ->assertOk();

        $this->assertDatabaseHas('products', [
            'user_id' => $owner->id,
            'status' => ProductStatus::DRAFT->value,
            'currency' => 'BDT',
        ]);
    }

    public function test_marketplace_create_defaults_to_bdt_and_allows_a_different_currency(): void
    {
        $owner = $this->createUser(
            username: 'market-currency-default-owner',
            email: 'market-currency-default-owner@example.com',
            country: 'US',
        );
        $category = $this->createCategory(CategoryType::PRODUCT, 'Currency default items');
        $draft = $this->createProduct($owner, $category);
        $draft->update([
            'status' => ProductStatus::DRAFT,
            'currency' => 'USD',
            'country_code' => 'US',
        ]);

        Livewire::actingAs($owner)
            ->test(ProductUpsert::class, ['productData' => $draft->fresh(), 'upsertType' => 'create'])
            ->assertSet('formData.currency', 'BDT')
            ->set('formData.currency', 'USD')
            ->assertSet('formData.currency', 'USD');
    }

    public function test_business_market_create_cancel_removes_its_draft(): void
    {
        $owner = $this->createUser(username: 'market-cancel-owner', email: 'market-cancel-owner@example.com', country: 'BD');
        $category = $this->createCategory(CategoryType::PRODUCT, 'Cancel test items');
        $draft = $this->createProduct($owner, $category);
        $draft->update(['status' => ProductStatus::DRAFT]);
        session(['market.create_draft_id' => $draft->id]);

        Livewire::actingAs($owner)
            ->test(ProductUpsert::class, ['productData' => $draft, 'upsertType' => 'create'])
            ->call('cancelForm')
            ->assertRedirect(route('business.market.index'));

        $this->assertDatabaseMissing('products', ['id' => $draft->id]);
    }

    public function test_marketplace_cancel_removes_resumed_owned_draft_without_session_marker(): void
    {
        $owner = $this->createUser(username: 'market-resumed-draft', email: 'market-resumed-draft@example.com', country: 'BD');
        $category = $this->createCategory(CategoryType::PRODUCT, 'Resumed draft');
        $draft = $this->createProduct($owner, $category);
        $draft->update(['status' => ProductStatus::DRAFT]);
        $published = $this->createProduct($owner, $category);
        session()->forget('market.create_draft_id');

        Livewire::actingAs($owner)
            ->test(ProductUpsert::class, ['productData' => $draft, 'upsertType' => 'create'])
            ->call('cancelForm')
            ->assertRedirect(route('business.market.index'));

        $this->assertDatabaseMissing('products', ['id' => $draft->id]);
        $this->assertDatabaseHas('products', ['id' => $published->id, 'status' => ProductStatus::ACTIVE->value]);
    }

    public function test_marketplace_cancel_with_image_editor_token_removes_draft_and_cancels_editor(): void
    {
        $owner = $this->createUser(username: 'market-editor-cancel', email: 'market-editor-cancel@example.com', country: 'BD');
        $category = $this->createCategory(CategoryType::PRODUCT, 'Image editor cancel');
        $draft = $this->createProduct($owner, $category);
        $draft->update(['status' => ProductStatus::DRAFT]);
        $editor = app(MarketplaceImageService::class)->open($draft);

        Livewire::actingAs($owner)
            ->test(ProductUpsert::class, ['productData' => $draft, 'upsertType' => 'create'])
            ->call('cancelForm', $editor->token)
            ->assertRedirect(route('business.market.index'));

        $this->assertDatabaseMissing('products', ['id' => $draft->id]);
        $this->assertDatabaseHas('marketplace_image_editors', ['id' => $editor->id, 'state' => 'cancelled']);
    }

    public function test_marketplace_cancel_retries_draft_cleanup_after_editor_already_closed(): void
    {
        $owner = $this->createUser(username: 'market-editor-cancel-retry', email: 'market-editor-cancel-retry@example.com', country: 'BD');
        $category = $this->createCategory(CategoryType::PRODUCT, 'Image editor cancel retry');
        $draft = $this->createProduct($owner, $category);
        $draft->update(['status' => ProductStatus::DRAFT]);
        $editor = app(MarketplaceImageService::class)->open($draft);
        app(MarketplaceImageService::class)->discard($editor);

        Livewire::actingAs($owner)
            ->test(ProductUpsert::class, ['productData' => $draft, 'upsertType' => 'create'])
            ->call('cancelForm', $editor->token)
            ->assertRedirect(route('business.market.index'));

        $this->assertDatabaseMissing('products', ['id' => $draft->id]);
    }

    public function test_marketplace_upload_throttle_is_independent_of_catalog_api_requests(): void
    {
        $user = new User();
        $user->id = random_int(100000000, 999999999);
        $request = \Illuminate\Http\Request::create('/api/marketplace/products', 'POST');
        $request->setUserResolver(fn () => $user);
        $throttle = app(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $next = fn () => response('ok');

        for ($index = 0; $index < 60; $index++) {
            $throttle->handle($request, $next, 180, 1);
        }

        $middleware = \Livewire\Features\SupportFileUploads\FileUploadConfiguration::middleware();
        [$attempts, $minutes, $prefix] = explode(',', substr($middleware, strlen('throttle:')));
        $this->assertSame('60', $attempts);
        $this->assertNotEmpty($prefix);
        for ($index = 0; $index < 60; $index++) {
            $this->assertSame(200, $throttle->handle($request, $next, (int) $attempts, (int) $minutes, $prefix)->getStatusCode());
        }

        $this->expectException(\Illuminate\Http\Exceptions\ThrottleRequestsException::class);
        $throttle->handle($request, $next, (int) $attempts, (int) $minutes, $prefix);
    }

    public function test_marketplace_accepts_more_than_five_product_images(): void
    {
        $owner = $this->createUser(username: 'market-many-images', email: 'market-many-images@example.com', country: 'BD');
        $category = $this->createCategory(CategoryType::PRODUCT, 'Multiple image items');
        $draft = $this->createProduct($owner, $category);
        $draft->update(['status' => ProductStatus::DRAFT]);

        $uploadService = \Mockery::mock(ImageUploadService::class);
        $uploadService->shouldReceive('load')->times(7)->andReturnSelf();
        $uploadService->shouldReceive('setNamespace')->times(7)->andReturnSelf();
        $uploadService->shouldReceive('setStorageDisk')->times(7)->andReturnSelf();
        $uploadService->shouldReceive('watermark')->times(7)->andReturnSelf();
        $uploadService->shouldReceive('crop')->times(7)->andReturnSelf();
        $uploadService->shouldReceive('compress')->times(7)->andReturnSelf();
        $uploadService->shouldReceive('upload')->times(7)->andReturn([
            'image_path' => 'products/test-image.webp',
            'disk' => 'public',
            'image_size' => 10,
        ]);
        $this->instance(ImageUploadService::class, $uploadService);

        $roundRobin = \Mockery::mock(RoundRobinService::class);
        $roundRobin->shouldReceive('getNextDisk')->times(7)->andReturn('public');
        $this->instance(RoundRobinService::class, $roundRobin);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/Z5gAAAAASUVORK5CYII=');
        $files = array_map(fn ($number) => UploadedFile::fake()->createWithContent("item-{$number}.png", $png), range(1, 7));

        $component = Livewire::actingAs($owner)
            ->test(ProductUpsert::class, ['productData' => $draft, 'upsertType' => 'create'])
            ->set('images', $files)
            ->assertHasNoErrors();

        $this->assertSame(7, $draft->media()->count());
        $this->assertCount(7, $component->get('productMedia'));
        $this->assertSame($draft->media()->orderBy('order')->pluck('id')->all(), $component->get('productMedia')->pluck('id')->all());
    }

    public function test_marketplace_product_can_be_published_with_structured_bangladesh_location(): void
    {
        $owner = $this->createUser(username: 'market-location-owner', email: 'market-location-owner@example.com', country: 'BD');
        $category = $this->createCategory(CategoryType::PRODUCT, 'Structured location items');
        $draft = $this->createProduct($owner, $category);
        $draft->update([
            'status' => ProductStatus::DRAFT,
            'approval' => ProductApproval::PENDING,
        ]);
        $draft->media()->create([
            'source_path' => 'products/test.webp',
            'disk' => 'public',
            'type' => \App\Enums\Media\MediaType::IMAGE,
            'status' => \App\Enums\Media\MediaStatus::PROCESSED,
            'extension' => 'webp',
            'mime' => 'image/webp',
            'size' => 10,
            'order' => 0,
            'metadata' => [],
        ]);

        Livewire::actingAs($owner)
            ->test(ProductUpsert::class, ['productData' => $draft, 'upsertType' => 'create'])
            ->set('formData.title', 'Halishahar phone')
            ->set('formData.description', 'A phone listed in Halishahar')
            ->set('formData.country_code', 'BD')
            ->set('formData.division_code', 'BD20')
            ->set('formData.district_code', 'BD2015')
            ->set('formData.upazila_code', null)
            ->set('formData.area', 'Halishahar')
            ->set('formData.currency', 'BDT')
            ->set('formData.price', '10000000')
            ->call('submitForm')
            ->assertRedirect(route('business.market.index'))
            ->assertHasNoErrors();

        $this->assertDatabaseHas('products', [
            'id' => $draft->id,
            'status' => ProductStatus::ACTIVE->value,
            'approval' => ProductApproval::APPROVED->value,
            'price' => '10000000',
            'country_code' => 'BD',
            'division_code' => 'BD20',
            'district_code' => 'BD2015',
            'area' => 'Halishahar',
            'area_normalized' => 'halishahar',
            'currency' => 'BDT',
            'address' => 'Halishahar, Chattogram, Bangladesh',
        ]);
        $this->assertTrue($draft->fresh()->addressIncludesStructuredLocation());

        $details = $this->actingAs($owner)->get(route('business.market.show', $draft->id))->assertOk();
        $this->assertSame(1, substr_count($details->getContent(), 'Halishahar, Chattogram, Bangladesh'));
    }

    public function test_saving_an_existing_marketplace_product_automatically_approves_it(): void
    {
        $owner = $this->createUser(username: 'market-edit-approval-owner', email: 'market-edit-approval-owner@example.com', country: 'BD');
        $category = $this->createCategory(CategoryType::PRODUCT, 'Auto-approved edit items');
        $product = $this->createProduct($owner, $category, ProductApproval::PENDING);
        $product->update([
            'country_code' => 'BD',
            'division_code' => 'BD20',
            'district_code' => 'BD2015',
            'currency' => 'BDT',
        ]);
        $product->media()->create([
            'source_path' => 'products/test.webp',
            'disk' => 'public',
            'type' => \App\Enums\Media\MediaType::IMAGE,
            'status' => \App\Enums\Media\MediaStatus::PROCESSED,
            'extension' => 'webp',
            'mime' => 'image/webp',
            'size' => 10,
            'order' => 0,
            'metadata' => [],
        ]);

        Livewire::actingAs($owner)
            ->test(ProductUpsert::class, ['productData' => $product->fresh(), 'upsertType' => 'edit'])
            ->set('formData.title', 'Updated marketplace product')
            ->call('submitForm')
            ->assertRedirect(route('business.market.index'))
            ->assertHasNoErrors();

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'status' => ProductStatus::ACTIVE->value,
            'approval' => ProductApproval::APPROVED->value,
            'title' => 'Updated marketplace product',
        ]);
    }

    public function test_marketplace_product_can_be_published_with_a_foreign_country_and_city(): void
    {
        $owner = $this->createUser(username: 'market-international-owner', email: 'market-international-owner@example.com', country: 'US');
        $category = $this->createCategory(CategoryType::PRODUCT, 'International location items');
        $draft = $this->createProduct($owner, $category);
        $draft->update(['status' => ProductStatus::DRAFT, 'country_code' => 'US']);
        $draft->media()->create([
            'source_path' => 'products/test.webp',
            'disk' => 'public',
            'type' => \App\Enums\Media\MediaType::IMAGE,
            'status' => \App\Enums\Media\MediaStatus::PROCESSED,
            'extension' => 'webp',
            'mime' => 'image/webp',
            'size' => 10,
            'order' => 0,
            'metadata' => [],
        ]);

        Livewire::actingAs($owner)
            ->test(ProductUpsert::class, ['productData' => $draft, 'upsertType' => 'create'])
            ->set('formData.country_code', 'US')
            ->set('formData.city', 'New York')
            ->set('formData.currency', 'USD')
            ->call('submitForm')
            ->assertRedirect(route('business.market.index'))
            ->assertHasNoErrors();

        $this->assertDatabaseHas('products', [
            'id' => $draft->id,
            'country_code' => 'US',
            'city' => 'New York',
            'division_code' => null,
            'district_code' => null,
            'currency' => 'USD',
            'address' => 'New York, United States',
        ]);
    }

    public function test_marketplace_currency_and_country_selection_stay_synchronized(): void
    {
        $owner = $this->createUser(username: 'market-currency-location', email: 'market-currency-location@example.com', country: 'US');
        $category = $this->createCategory(CategoryType::PRODUCT, 'Currency location items');
        $draft = $this->createProduct($owner, $category);
        $draft->update([
            'status' => ProductStatus::DRAFT,
            'country_code' => 'US',
            'currency' => 'BDT',
            'city' => 'New York',
            'area' => 'Midtown',
            'address' => '123 Example Street',
        ]);

        $component = Livewire::actingAs($owner)
            ->test(ProductUpsert::class, ['productData' => $draft, 'upsertType' => 'create'])
            ->assertSet('formData.country_code', 'BD')
            ->assertSet('formData.city', null)
            ->assertSet('formData.area', '')
            ->assertSet('formData.address', '')
            ->assertSet('shouldDetectLocation', true);

        $component->set('formData.currency', 'INR')
            ->assertSet('formData.country_code', 'IN');

        $component->set('formData.country_code', 'BD')
            ->assertSet('formData.currency', 'BDT');
    }

    public function test_marketplace_address_auto_formats_the_selected_location_fields(): void
    {
        $owner = $this->createUser(username: 'market-address-format', email: 'market-address-format@example.com', country: 'BD');
        $category = $this->createCategory(CategoryType::PRODUCT, 'Formatted address items');
        $draft = $this->createProduct($owner, $category);
        $draft->update(['status' => ProductStatus::DRAFT, 'country_code' => 'BD', 'currency' => 'BDT', 'address' => null]);

        Livewire::actingAs($owner)
            ->test(ProductUpsert::class, ['productData' => $draft, 'upsertType' => 'create'])
            ->set('formData.division_code', 'BD20')
            ->set('formData.district_code', 'BD2015')
            ->set('formData.upazila_code', 'BD20150061')
            ->set('formData.area', 'Halishahar')
            ->set('formData.postal_code', '4209')
            ->assertSet('formData.address', 'Halishahar, Patiya, Chattogram, 4209, Bangladesh')
            ->set('formData.area', 'Agrabad')
            ->assertSet('formData.address', 'Agrabad, Patiya, Chattogram, 4209, Bangladesh');
    }

    public function test_detected_device_location_fills_marketplace_location_fields(): void
    {
        $owner = $this->createUser(username: 'market-auto-location', email: 'market-auto-location@example.com', country: 'US');
        $category = $this->createCategory(CategoryType::PRODUCT, 'Auto location items');
        $draft = $this->createProduct($owner, $category);
        $draft->update(['status' => ProductStatus::DRAFT, 'country_code' => 'US', 'currency' => 'USD', 'address' => null]);

        Livewire::actingAs($owner)
            ->test(ProductUpsert::class, ['productData' => $draft, 'upsertType' => 'create'])
            ->call('applyDetectedLocation', [
                'country_code' => 'BD',
                'principal_subdivision' => 'Chittagong Division',
                'city' => 'Chittagong',
                'locality' => 'Patiya',
                'postcode' => '4370',
                'administrative' => [
                    ['name' => 'Chittagong Division', 'level' => 4],
                    ['name' => 'Chittagong District', 'level' => 6],
                    ['name' => 'Patiya Upazila', 'level' => 8],
                ],
                'informative' => [
                    ['name' => 'Halishahar', 'description' => 'neighbourhood in Chattogram, Bangladesh'],
                ],
            ])
            ->assertSet('formData.country_code', 'BD')
            ->assertSet('formData.currency', 'BDT')
            ->assertSet('formData.division_code', 'BD20')
            ->assertSet('formData.district_code', 'BD2015')
            ->assertSet('formData.upazila_code', 'BD20150061')
            ->assertSet('formData.area', 'Halishahar')
            ->assertSet('formData.city', 'Chittagong')
            ->assertSet('formData.postal_code', '4370')
            ->assertSet('formData.address', 'Halishahar, Patiya, Chattogram, 4370, Bangladesh');
    }

    public function test_business_jobs_create_initializes_a_draft_job_with_currency(): void
    {
        config(['app.default_currency' => 'USD']);

        $owner = $this->createUser(
            username: 'job-draft-owner',
            email: 'job-draft-owner@example.com',
            country: 'US',
        );

        $this->actingAs($owner)
            ->withoutMiddleware()
            ->get(route('business.jobs.create'))
            ->assertOk();

        $this->assertDatabaseHas('job_listings', [
            'user_id' => $owner->id,
            'status' => JobStatus::DRAFT->value,
            'currency' => 'BDT',
        ]);
    }

    public function test_business_job_create_defaults_to_bdt_and_allows_a_different_currency(): void
    {
        $owner = $this->createUser(
            username: 'job-currency-default-owner',
            email: 'job-currency-default-owner@example.com',
            country: 'US',
        );
        $draft = $owner->jobListings()->create(['currency' => 'USD', 'status' => JobStatus::DRAFT]);

        Livewire::actingAs($owner)
            ->test(JobUpsert::class, ['jobData' => $draft->fresh(), 'upsertType' => 'create'])
            ->assertSet('formData.currency', 'BDT')
            ->set('formData.currency', 'USD')
            ->assertSet('formData.currency', 'USD');
    }

    public function test_business_job_draft_without_address_shows_validation_and_stays_draft(): void
    {
        $owner = $this->createUser();
        $category = $this->createCategory(CategoryType::JOB, 'Engineering');
        $draft = $owner->jobListings()->create(['currency' => 'USD', 'status' => JobStatus::DRAFT]);

        Livewire::actingAs($owner)->test(JobUpsert::class, ['jobData' => $draft->fresh(), 'upsertType' => 'create'])
            ->set('formData.title', 'Software engineer')
            ->set('formData.overview', 'Build and maintain our application')
            ->set('formData.description', 'We are looking for a software engineer to join our team.')
            ->set('formData.category_id', $category->id)
            ->set('formData.income', '2500')
            ->set('formData.location', '')
            ->call('submitForm')
            ->assertHasErrors(['formData.location']);

        $this->assertDatabaseHas('job_listings', [
            'id' => $draft->id,
            'status' => JobStatus::DRAFT->value,
            'approval' => JobApproval::PENDING->value,
        ]);
    }

    public function test_business_job_with_address_is_auto_approved_and_visible(): void
    {
        $owner = $this->createUser(username: 'approved-job-owner', email: 'approved-job-owner@example.com');
        $category = $this->createCategory(CategoryType::JOB, 'Engineering');
        $draft = $owner->jobListings()->create(['currency' => 'BDT', 'status' => JobStatus::DRAFT]);
        $createdAt = $draft->fresh()->getRawOriginal('created_at');

        $component = Livewire::actingAs($owner)->test(JobUpsert::class, ['jobData' => $draft->fresh(), 'upsertType' => 'create'])
            ->set('formData.title', 'Software engineer')
            ->set('formData.overview', 'Build and maintain our application')
            ->set('formData.description', 'We are looking for a software engineer to join our team.')
            ->set('formData.income', '2500')
            ->set('formData.location', 'Dhaka, Bangladesh')
            ->call('submitForm')
            ->assertHasErrors(['formData.category_id' => 'required']);

        $component->set('formData.category_id', (string) $category->id)
            ->call('submitForm')
            ->assertHasNoErrors()
            ->assertRedirect(route('business.jobs.index'));

        $this->assertDatabaseHas('job_listings', [
            'id' => $draft->id,
            'status' => JobStatus::ACTIVE->value,
            'approval' => JobApproval::APPROVED->value,
            'location' => 'Dhaka, Bangladesh',
            'is_remote' => false,
            'created_at' => $createdAt,
        ]);

        $viewer = $this->createUser(username: 'approved-job-viewer', email: 'approved-job-viewer@example.com');
        $this->actingAs($viewer)->postJson('/api/jobs/jobs', [])->assertOk()->assertSee('Software engineer');
    }

    public function test_business_job_submission_saves_and_shows_a_provided_address(): void
    {
        $owner = $this->createUser(username: 'job-address-owner', email: 'job-address-owner@example.com');
        $category = $this->createCategory(CategoryType::JOB, 'Office jobs');
        $draft = $owner->jobListings()->create(['currency' => 'BDT', 'status' => JobStatus::DRAFT]);

        Livewire::actingAs($owner)->test(JobUpsert::class, ['jobData' => $draft->fresh(), 'upsertType' => 'create'])
            ->set('formData.title', 'Office coordinator')
            ->set('formData.overview', 'Coordinate the office team')
            ->set('formData.description', 'Support the day to day office operations.')
            ->set('formData.category_id', $category->id)
            ->set('formData.income', '40000')
            ->set('formData.location', 'Dhaka, Bangladesh')
            ->call('submitForm')
            ->assertHasNoErrors()
            ->assertRedirect(route('business.jobs.index'));

        $this->assertDatabaseHas('job_listings', [
            'id' => $draft->id,
            'approval' => JobApproval::APPROVED->value,
            'location' => 'Dhaka, Bangladesh',
            'is_remote' => false,
        ]);

        $this->actingAs($owner)->withoutMiddleware()
            ->get(route('business.jobs.show', $draft->id))
            ->assertOk()
            ->assertSee('Dhaka, Bangladesh');
    }

    public function test_business_new_job_page_handles_legacy_category_localization(): void
    {
        $owner = $this->createUser();
        $category = $this->createCategory(CategoryType::JOB, 'Engineering');
        // Older imported data may contain a JSON string instead of a locale map.
        $category->update(['localization' => 'Engineering']);

        $this->actingAs($owner)->withoutMiddleware()
            ->get(route('business.jobs.create'))->assertOk()->assertSee('Engineering');
    }

    public function test_business_legacy_incomplete_job_does_not_break_the_jobs_list(): void
    {
        $owner = $this->createUser();
        // The old publish endpoint could mark an incomplete draft active.
        $job = $owner->jobListings()->create(['currency' => 'USD', 'status' => JobStatus::ACTIVE]);

        $this->actingAs($owner)->withoutMiddleware()
            ->get(route('business.jobs.index'))->assertOk()->assertSee(__('labels.not_specified'));
        $this->get(route('business.jobs.show', $job->id))->assertOk();
    }

    public function test_business_draft_cannot_be_published_or_archived_without_submitting_form(): void
    {
        $owner = $this->createUser();
        $draft = $owner->jobListings()->create(['currency' => 'USD', 'status' => JobStatus::DRAFT]);

        $this->actingAs($owner)->withoutMiddleware()
            ->post(route('business.jobs.publish', $draft->id))->assertNotFound();
        $this->post(route('business.jobs.unpublish', $draft->id))->assertNotFound();
        $this->assertSame(JobStatus::DRAFT, $draft->fresh()->status);
    }

    public function test_job_form_validates_category_and_income_using_server_data(): void
    {
        $owner = $this->createUser();
        $category = $this->createCategory(CategoryType::JOB, 'Engineering');
        $draft = $owner->jobListings()->create(['currency' => 'USD', 'status' => JobStatus::DRAFT]);
        $component = Livewire::actingAs($owner)->test(JobUpsert::class, [
            'jobData' => $draft->fresh(), 'upsertType' => 'create',
        ]);
        $category->update(['status' => CategoryStatus::INACTIVE]);
        $this->assertNotContains($category->id, array_column(Category::getJobCategories(), 'key'));

        $component->set('formData.title', 'Software engineer')
            ->set('formData.overview', 'Build and maintain applications')
            ->set('formData.description', 'Join our engineering team.')
            ->set('formData.category_id', $category->id)
            ->set('formData.income', '1e309')
            ->call('submitForm')
            ->assertStatus(200)
            ->assertHasErrors(['formData.category_id', 'formData.income']);

        $this->assertSame(JobStatus::DRAFT, $draft->fresh()->status);
    }

    public function test_pending_job_is_only_visible_to_its_owner_or_root(): void
    {
        $owner = $this->createUser();
        $viewer = $this->createUser(username: 'job-viewer', email: 'job-viewer@example.com');
        $category = $this->createCategory(CategoryType::JOB, 'Engineering');
        $job = $this->createJob($owner, $category, approval: JobApproval::PENDING);

        $this->actingAs($viewer)->withoutMiddleware()
            ->getJson('/api/jobs/jobs/'.$job->hash_id)->assertNotFound();
        $this->actingAs($owner)->getJson('/api/jobs/jobs/'.$job->hash_id)->assertOk();
    }

    public function test_bangladesh_business_user_gets_bdt_as_default_market_currency(): void
    {
        config(['app.default_currency' => 'USD']);

        $owner = $this->createUser(
            username: 'bd-market-owner',
            email: 'bd-market-owner@example.com',
            country: 'BD'
        );
        $owner->businessAccount()->create([
            'name' => $owner->name,
            'billing_address' => [],
        ]);

        $this->actingAs($owner)
            ->withoutMiddleware()
            ->get(route('business.market.create'))
            ->assertOk();

        $this->assertDatabaseHas('products', [
            'user_id' => $owner->id,
            'status' => ProductStatus::DRAFT->value,
            'currency' => 'BDT',
        ]);
    }

    public function test_bangladesh_business_user_gets_bdt_as_default_job_currency(): void
    {
        config(['app.default_currency' => 'USD']);

        $owner = $this->createUser(
            username: 'bd-job-owner',
            email: 'bd-job-owner@example.com',
            country: 'BD'
        );

        $this->actingAs($owner)
            ->withoutMiddleware()
            ->get(route('business.jobs.create'))
            ->assertOk();

        $this->assertDatabaseHas('job_listings', [
            'user_id' => $owner->id,
            'status' => JobStatus::DRAFT->value,
            'currency' => 'BDT',
        ]);
    }

    public function test_supported_currency_options_include_codes_and_symbols(): void
    {
        $currencyOptions = app(FiatCurrencyService::class)->getPairedCurrencies();

        $this->assertTrue($currencyOptions->contains(fn ($currency) => $currency['key'] === 'BDT'));
        $this->assertTrue($currencyOptions->contains(fn ($currency) => $currency['value'] === 'BDT - Bangladeshi taka (৳)'));
    }

    public function test_admin_can_sync_an_exact_test_follower_count_for_a_user(): void
    {
        $admin = $this->createUser(role: UserRole::ADMIN, username: 'followers-admin', email: 'followers-admin@example.com');
        $target = $this->createUser(username: 'followers-target', email: 'followers-target@example.com');

        foreach (range(1, 4) as $number) {
            $this->createUser(
                username: "followers-test-{$number}",
                email: "followers-test-{$number}@gmail.test",
            );
        }

        $this->createUser(
            username: 'followers-test-blocked',
            email: 'followers-test-blocked@gmail.test',
            status: UserStatus::BLOCKED,
        );

        $this->actingAs($admin)
            ->withoutMiddleware()
            ->from(route('admin.users.show', $target->id))
            ->post(route('admin.users.test-followers.sync', $target->id), [
                'test_followers' => 3,
            ])
            ->assertRedirect(route('admin.users.show', $target->id));

        $this->assertSame(3, (int) $target->fresh()->followers_count);
        $this->assertSame(
            3,
            Follow::query()
                ->where('following_id', $target->id)
                ->count(),
        );
        $this->assertSame(
            3,
            Follow::query()
                ->where('following_id', $target->id)
                ->whereIn('follower_id', User::query()->where('email', 'like', '%.test')->pluck('id'))
                ->count(),
        );
    }

    private function createUser(
        UserRole $role = UserRole::USER,
        string $username = 'test-user',
        string $email = 'test-user@example.com',
        UserType $type = UserType::AUTHOR,
        UserStatus $status = UserStatus::ACTIVE,
        ?string $country = null
    ): User {
        return User::query()->create([
            'first_name' => 'Test',
            'last_name' => 'User',
            'username' => $username,
            'caption' => '@' . $username,
            'email' => $email,
            'phone' => '',
            'website' => '',
            'bio' => '',
            'country' => $country,
            'city' => null,
            'birth_day' => null,
            'birth_month' => null,
            'birth_year' => null,
            'age' => null,
            'gender' => 'male',
            'last_active' => now()->timestamp,
            'language' => 'en',
            'avatar' => null,
            'cover' => null,
            'verified' => false,
            'tips' => [],
            'email_verified_at' => now(),
            'password' => Hash::make('password'),
            'role' => $role,
            'theme' => 'light',
            'publications_count' => 0,
            'followers_count' => 0,
            'following_count' => 0,
            'status' => $status,
            'type' => $type,
        ]);
    }

    private function createCategory(CategoryType $type, string $name): Category
    {
        return Category::query()->create([
            'localization' => ['en' => $name],
            'parent_id' => null,
            'categorizable_type' => $type,
            'depth' => 1,
            'status' => CategoryStatus::ACTIVE,
        ]);
    }

    private function createProduct(User $owner, Category $category, ProductApproval $approval = ProductApproval::APPROVED): Product
    {
        return Product::query()->create([
            'user_id' => $owner->id,
            'title' => 'Test product',
            'category_id' => $category->id,
            'description' => 'Product description',
            'stock_quantity' => 10,
            'status' => ProductStatus::ACTIVE,
            'price' => 111,
            'discount' => 0,
            'address' => 'Test address',
            'views_count' => 0,
            'contacts_count' => 0,
            'bookmarks_count' => 0,
            'last_contacted_at' => now(),
            'currency' => 'USD',
            'approval' => $approval,
            'type' => 'physical',
            'condition' => 'new',
        ]);
    }

    private function createJob(User $owner, Category $category, JobApproval $approval = JobApproval::APPROVED): JobListing
    {
        return JobListing::query()->create([
            'user_id' => $owner->id,
            'category_id' => $category->id,
            'title' => 'Test job',
            'description' => 'Job description',
            'overview' => 'Job overview',
            'status' => JobStatus::ACTIVE,
            'views_count' => 0,
            'applications_count' => 0,
            'bookmarks_count' => 0,
            'income' => 121,
            'is_start_income' => true,
            'currency' => 'USD',
            'approval' => $approval,
            'location' => 'Test location',
            'is_remote' => false,
            'is_urgent' => false,
            'type' => 'vacancy',
            'last_contacted_at' => now(),
        ]);
    }
}
