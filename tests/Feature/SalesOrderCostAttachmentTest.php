<?php

namespace Tests\Feature;

use App\Models\SalesOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SalesOrderCostAttachmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_cost_attachments_can_be_added_and_replaced_without_writing_an_attachment_column(): void
    {
        Storage::fake('public');
        $user = User::factory()->create();
        $salesOrder = SalesOrder::create([
            'id' => 'SO.TEST.COST.001',
            'date' => now()->toDateString(),
            'sales_id' => $user->id,
        ]);
        Storage::disk('public')->put('fixtures/bukti.png', base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/a5sAAAAASUVORK5CYII='
        ));
        $image = new UploadedFile(Storage::disk('public')->path('fixtures/bukti.png'), 'bukti.png', 'image/png', null, true);

        $this->actingAs($user)->post(route('sales-orders.costs.store', $salesOrder), [
            'description' => 'Biaya pemasangan',
            'amount' => 100000,
            'attachment' => $image,
        ])->assertSessionHas('message');

        $cost = $salesOrder->costs()->firstOrFail();
        Storage::disk('public')->assertExists($cost->attachment_path);

        $oldPath = $cost->attachment_path;
        $excel = new UploadedFile(
            base_path('public/templates/SO_Analysis_Template.xlsx'),
            'rekap.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            null,
            true
        );

        $this->actingAs($user)->post(route('sales-orders.costs.update', [$salesOrder, $cost]), [
            'description' => 'Biaya pemasangan revisi',
            'amount' => 125000,
            'attachment' => $excel,
        ])->assertSessionHas('message');

        $cost->refresh();
        $this->assertNotSame($oldPath, $cost->attachment_path);
        Storage::disk('public')->assertMissing($oldPath);
        Storage::disk('public')->assertExists($cost->attachment_path);
        $this->assertSame(125000.0, (float) $cost->amount);
    }
}
