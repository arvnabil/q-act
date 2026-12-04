<?php

namespace Tests\Feature;

use App\Models\ChangeRequest;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\SalesOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class QuotationChangeRequestTest extends TestCase
{
    use RefreshDatabase;

    private function setupDocuments(): array
    {
        $sales = User::factory()->create(['role' => 'Sales']);
        $manager = User::factory()->create(['role' => 'Manager']);
        $permission = Permission::firstOrCreate(['name' => 'manager_view', 'guard_name' => 'web']);
        $role = Role::firstOrCreate(['name' => 'Manager', 'guard_name' => 'web']);
        $role->givePermissionTo($permission);
        foreach (['sales_orders_view', 'sales_orders_view_all', 'sales_orders_edit'] as $permissionName) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $permissionName, 'guard_name' => 'web']));
        }
        $manager->assignRole($role);

        $quotation = Quotation::create([
            'id' => 'QTEST.1026.001', 'status' => 'approved', 'date' => now(), 'expired' => now()->addDays(30),
            'sales_id' => $sales->id, 'created_by' => $sales->id, 'calc_tax' => true, 'show_tax' => true,
            'ppn_rate' => .11, 'subtotal' => 100000, 'tax_amount' => 11000, 'grand_total' => 111000,
        ]);
        QuotationItem::create(['quotation_id' => $quotation->id, 'name' => 'Produk Test', 'qty' => 1, 'price' => 100000, 'hpp' => 50000, 'sort_order' => 0]);
        $so = SalesOrder::create([
            'id' => 'SO.QTEST.1026.001', 'quotation_id' => $quotation->id, 'sales_id' => $sales->id,
            'date' => now(), 'status' => 'Dibuat Sales', 'grand_total' => 111000,
        ]);

        return [$sales, $manager, $quotation, $so];
    }

    public function test_manager_can_approve_cancellation_and_sales_can_create_new_offer(): void
    {
        [$sales, $manager, $quotation, $so] = $this->setupDocuments();

        $this->actingAs($sales)->post(route('quotations.change-requests.store', $quotation), [
            'type' => 'cancellation', 'reason' => 'Customer membatalkan PO dan meminta penawaran baru.',
        ])->assertSessionHas('message');

        $request = ChangeRequest::firstOrFail();
        $this->actingAs($manager)->post(route('change-requests.approve', $request))->assertSessionHas('message');

        $this->assertDatabaseHas('quotations', ['id' => $quotation->id, 'status' => 'cancelled']);
        $this->assertDatabaseHas('sales_orders', ['id' => $so->id, 'status' => 'Cancelled']);

        $this->actingAs($sales)->post(route('quotations.new-from-cancelled', $quotation))->assertRedirect();
        $new = Quotation::where('parent_quotation_id', $quotation->id)->firstOrFail();
        $this->assertSame('revision_draft', $new->status);
        $this->assertDatabaseHas('quotation_items', ['quotation_id' => $new->id, 'name' => 'Produk Test']);
    }

    public function test_manager_approval_of_revision_creates_a_new_draft_and_supersedes_old_documents(): void
    {
        [$sales, $manager, $quotation, $so] = $this->setupDocuments();

        $this->actingAs($sales)->post(route('quotations.change-requests.store', $quotation), [
            'type' => 'revision', 'reason' => 'Customer mengurangi satu item dari PO.',
        ]);
        $request = ChangeRequest::firstOrFail();
        $this->actingAs($manager)->post(route('change-requests.approve', $request))->assertSessionHas('message');

        $this->assertDatabaseHas('quotations', ['id' => $quotation->id, 'status' => 'superseded']);
        $this->assertDatabaseHas('sales_orders', ['id' => $so->id, 'status' => 'Revised']);
        $new = Quotation::where('parent_quotation_id', $quotation->id)->firstOrFail();
        $this->assertSame('revision_draft', $new->status);
        $this->assertSame($new->id, $request->fresh()->resulting_quotation_id);
    }

    public function test_old_sales_order_can_copy_cogs_to_its_revision_without_changing_history(): void
    {
        [$sales, $manager, $quotation, $oldSo] = $this->setupDocuments();
        Storage::fake('public');
        Queue::fake();
        Storage::disk('public')->put('so-costs/original/invoice.pdf', 'invoice');

        $oldCost = $oldSo->costs()->create([
            'category_name' => 'Transport & Accommodation',
            'description' => 'Pengiriman perangkat',
            'cost_date' => '2026-11-01',
            'amount' => 125000,
            'attachment_path' => 'so-costs/original/invoice.pdf',
        ]);
        $oldSo->costs()->create([
            'category_name' => 'Administration',
            'description' => 'Dokumen administrasi',
            'amount' => 10000,
        ]);

        $this->actingAs($sales)->post(route('quotations.change-requests.store', $quotation), [
            'type' => 'revision', 'reason' => 'Customer meminta revisi PO.',
        ]);
        $this->actingAs($manager)->post(route('change-requests.approve', ChangeRequest::firstOrFail()));

        $revision = Quotation::where('parent_quotation_id', $quotation->id)->firstOrFail();
        $revision->update(['po_document_path' => 'po-documents/revised.pdf']);
        $this->actingAs($sales)->post(route('quotations.bulk-purchase-orders.store', $revision), [
            'entries' => [[
                'quotation_id' => $revision->id,
                'status' => 'Diterima',
                'po_number' => 'PO-REV-001',
                'po_date' => '2026-11-02',
            ]],
        ])->assertSessionHas('message');

        $newSo = SalesOrder::where('quotation_id', $revision->id)->firstOrFail();
        $this->assertSame($oldSo->id, $newSo->parent_sales_order_id);
        $this->assertSame(0, $newSo->costs()->count());
        $this->actingAs($manager)->get(route('sales-orders.show', $oldSo))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('so.revision_cost_targets.0.id', $newSo->id)
                ->etc());

        $this->actingAs($manager)->post(route('sales-orders.costs.copy-revision', $newSo))
            ->assertSessionHas('message');
        $this->assertSame(
            ['Dokumen administrasi', 'Pengiriman perangkat'],
            $newSo->costs()->pluck('description')->sort()->values()->all()
        );
        $copiedCost = $newSo->costs()->where('description', 'Pengiriman perangkat')->firstOrFail();
        $this->assertNotEquals($oldCost->id, $copiedCost->id);
        $this->assertSame($oldCost->category_name, $copiedCost->category_name);
        $this->assertSame($oldCost->cost_date?->toDateString(), $copiedCost->cost_date?->toDateString());
        $this->assertSame($oldCost->attachment_path, $copiedCost->attachment_path);
        $this->assertSame(135000.0, (float) $newSo->fresh()->total_cost);
        $this->assertSame(2, $oldSo->costs()->count());
        $this->assertDatabaseHas('activity_logs', [
            'entity_id' => $newSo->id,
            'action' => 'SALES_ORDER_COSTS_COPIED',
        ]);
        Storage::disk('public')->assertExists('so-costs/original/invoice.pdf');

        $this->actingAs($manager)->delete(route('sales-orders.costs.destroy', [$oldSo, $oldCost]))
            ->assertSessionHas('message');
        Storage::disk('public')->assertExists('so-costs/original/invoice.pdf');
    }

    public function test_existing_revised_order_can_copy_missing_cogs_once(): void
    {
        [$sales, $manager, $quotation, $oldSo] = $this->setupDocuments();

        $oldSo->costs()->create(['description' => 'Biaya lama', 'amount' => 50000]);
        $this->actingAs($sales)->post(route('quotations.change-requests.store', $quotation), [
            'type' => 'revision', 'reason' => 'Customer meminta revisi PO.',
        ]);
        $this->actingAs($manager)->post(route('change-requests.approve', ChangeRequest::firstOrFail()));
        $revision = Quotation::where('parent_quotation_id', $quotation->id)->firstOrFail();

        $newSo = SalesOrder::create([
            'id' => 'SO.'.$revision->id,
            'quotation_id' => $revision->id,
            'parent_sales_order_id' => $oldSo->id,
            'date' => now(),
            'status' => 'Dibuat Sales',
            'sales_id' => $sales->id,
        ]);

        $this->actingAs($manager)->post(route('sales-orders.costs.copy-revision', $newSo))
            ->assertSessionHas('message');
        $this->actingAs($manager)->post(route('sales-orders.costs.copy-revision', $newSo))
            ->assertSessionHas('error');

        $this->assertSame(1, $newSo->costs()->count());
        $this->assertSame(50000.0, (float) $newSo->fresh()->total_cost);
        $this->assertSame(1, $oldSo->costs()->count());
    }
}
