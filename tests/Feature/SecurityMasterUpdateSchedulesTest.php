<?php

namespace Tests\Feature;

use App\Models\CallSchedule;
use App\Models\MarketCategory;
use App\Models\PendingSecurityMasterData;
use App\Models\ProductType;
use App\Models\ResetSchedule;
use App\Models\SecurityManagement;
use App\Models\SecurityMasterData;
use App\Services\ExternalUserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * PUT /admin/security-master/{id}: call/reset schedule files are optional. Without a file the
 * existing schedule rows (and their exercised/applied status) survive approval; a new file
 * replaces them.
 */
class SecurityMasterUpdateSchedulesTest extends TestCase
{
    use RefreshDatabase;

    protected SecurityMasterData $security;
    protected int $optionTypeFieldId;

    protected function setUp(): void
    {
        parent::setUp();

        // APP_URL has a sub-folder; route test requests against the app root.
        config(['app.url' => 'http://localhost']);
        url()->forceRootUrl('http://localhost');

        $this->mock(ExternalUserService::class, function ($mock) {
            $mock->shouldReceive('getUserById')->andReturn(null);
            $mock->shouldReceive('getAllUsers')->andReturn(collect());
            $mock->shouldReceive('enrichWithUsers')->andReturnUsing(fn ($items) => $items);
        });

        $category = MarketCategory::create(['name' => 'Bonds', 'code' => 'BONDS', 'is_active' => true]);
        $product = ProductType::create([
            'market_category_id' => $category->id, 'name' => 'Corporate Bond', 'code' => 'CORP', 'is_active' => true,
        ]);

        $this->optionTypeFieldId = SecurityManagement::create([
            'category_id' => $category->id, 'product_id' => $product->id,
            'field_name' => 'Option Type', 'field_type' => 'Text', 'required' => false, 'status' => 1,
        ])->id;

        $this->security = SecurityMasterData::create([
            'category_id' => $category->id, 'product_id' => $product->id,
            'status' => 1, 'approval_status' => 'approved', 'created_by' => 1,
        ]);

        CallSchedule::create([
            'security_master_id' => $this->security->id, 'call_date' => '2026-06-30', 'call_price' => 100,
            'status' => 'exercised', 'exercised_date' => '2026-06-30', 'exercised_price' => 100, 'exercised_amount' => 5,
        ]);
        CallSchedule::create([
            'security_master_id' => $this->security->id, 'call_date' => '2027-06-30', 'call_price' => 100, 'status' => 'scheduled',
        ]);
        ResetSchedule::create([
            'security_master_id' => $this->security->id, 'reset_date' => '2026-03-31', 'new_coupon_rate' => 14,
            'status' => 'applied', 'applied_date' => '2026-03-31', 'applied_rate' => 14,
        ]);
    }

    protected function updateRequest(array $extra = [])
    {
        return $this->withoutMiddleware()->put("/api/v1/admin/security-master/{$this->security->id}", array_merge([
            'updated_by' => 1,
            'authoriser_id' => 2,
            // Callable + Perpetual style option type used to force both uploads
            'fields' => [['field_id' => $this->optionTypeFieldId, 'field_value' => 'Callable Perpetual']],
        ], $extra), ['Accept' => 'application/json']);
    }

    protected function approveLatest()
    {
        $pending = PendingSecurityMasterData::where('request_type', 'update')->latest('id')->firstOrFail();

        // Call the service directly: withoutMiddleware() also disables route model binding,
        // which the approve endpoint relies on.
        return app(\App\Services\SecurityMasterDataService::class)->approveRequest($pending);
    }

    #[Test]
    public function update_without_schedule_files_is_accepted_and_keeps_existing_schedules()
    {
        $this->updateRequest()->assertOk();

        $pending = PendingSecurityMasterData::where('request_type', 'update')->sole();
        $this->assertNull($pending->call_schedule);
        $this->assertNull($pending->reset_schedule);

        $this->approveLatest();

        $calls = CallSchedule::where('security_master_id', $this->security->id)->orderBy('call_date')->get();
        $this->assertCount(2, $calls);
        $this->assertSame('exercised', $calls[0]->status);
        $this->assertEquals(5, $calls[0]->exercised_amount);
        $this->assertSame('scheduled', $calls[1]->status);

        $reset = ResetSchedule::where('security_master_id', $this->security->id)->sole();
        $this->assertSame('applied', $reset->status);
    }

    #[Test]
    public function update_with_a_new_call_schedule_file_replaces_the_call_schedule_only()
    {
        $csv = "Call Date,Call Price,Call Amount\n2028-06-30,101,\n2029-06-30,101,\n";

        $this->updateRequest([
            'call_schedule' => UploadedFile::fake()->createWithContent('calls.csv', $csv),
        ])->assertOk();

        $this->approveLatest();

        $calls = CallSchedule::where('security_master_id', $this->security->id)->orderBy('call_date')->get();
        $this->assertSame(['2028-06-30', '2029-06-30'], $calls->map(fn ($c) => substr((string)$c->call_date, 0, 10))->all());
        $this->assertSame(['scheduled', 'scheduled'], $calls->pluck('status')->all());

        // Reset schedule untouched because no reset file was sent
        $this->assertSame('applied', ResetSchedule::where('security_master_id', $this->security->id)->sole()->status);
    }

    #[Test]
    public function an_uploaded_schedule_must_still_be_a_csv()
    {
        $this->updateRequest([
            'call_schedule' => UploadedFile::fake()->create('calls.pdf', 10, 'application/pdf'),
        ])->assertStatus(422)->assertJsonValidationErrors('call_schedule');
    }
}
