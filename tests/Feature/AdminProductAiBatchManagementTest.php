<?php

namespace Tests\Feature;

use App\Jobs\GenerateProductAiPreparation;
use App\Models\Product;
use App\Models\ProductAiBatch;
use App\Models\ProductAiBatchItem;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Tests\Support\UsesProductAiDatabase;
use Tests\TestCase;

class AdminProductAiBatchManagementTest extends TestCase
{
    use UsesProductAiDatabase;

    public function test_admin_can_delete_one_batch_and_its_items(): void
    {
        $admin = User::factory()->create(['user_type' => User::TYPE_ADMIN_MASTER]);
        $product = Product::create(['sku' => 'DELETE-ONE', 'price' => 10]);
        $batch = ProductAiBatch::create(['name' => 'Lote descartable', 'source_type' => 'paste', 'status' => 'draft']);
        $item = $batch->items()->create(['product_id' => $product->id, 'submitted_sku' => $product->sku, 'status' => 'ready']);

        $this->actingAs($admin)->delete(route('admin.products.ai-batches.destroy', $batch))
            ->assertRedirect(route('admin.products.ai-batches.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('product_ai_batches', ['id' => $batch->id]);
        $this->assertDatabaseMissing('product_ai_batch_items', ['id' => $item->id]);
        $this->assertDatabaseHas('products', ['id' => $product->id]);
    }

    public function test_admin_can_delete_selected_batches_without_touching_others(): void
    {
        $admin = User::factory()->create(['user_type' => User::TYPE_ADMIN_MASTER]);
        $selected = collect([1, 2])->map(fn ($number) => ProductAiBatch::create([
            'name' => 'Eliminar '.$number, 'source_type' => 'paste', 'status' => 'completed',
        ]));
        $kept = ProductAiBatch::create(['name' => 'Conservar', 'source_type' => 'paste', 'status' => 'draft']);

        $this->actingAs($admin)->delete(route('admin.products.ai-batches.bulk-destroy'), [
            'batch_ids' => $selected->pluck('id')->all(),
        ])->assertRedirect(route('admin.products.ai-batches.index'))->assertSessionHas('success');

        $selected->each(fn (ProductAiBatch $batch) => $this->assertDatabaseMissing('product_ai_batches', ['id' => $batch->id]));
        $this->assertDatabaseHas('product_ai_batches', ['id' => $kept->id]);
    }

    public function test_admin_can_review_only_the_selected_batch_items(): void
    {
        config(['services.openai.api_key' => 'test-key']);
        Queue::fake();

        $admin = User::factory()->create(['user_type' => User::TYPE_ADMIN_MASTER]);
        $products = collect(['REVIEW-1', 'REVIEW-2', 'KEEP-3'])
            ->map(fn (string $sku) => Product::create(['sku' => $sku, 'price' => 10]));
        $batch = ProductAiBatch::create([
            'name' => 'Revisión selectiva',
            'source_type' => 'paste',
            'status' => ProductAiBatch::STATUS_COMPLETED,
            'input_count' => 3,
            'eligible_count' => 3,
            'completed_at' => now(),
        ]);
        $items = $products->map(fn (Product $product) => $batch->items()->create([
            'product_id' => $product->id,
            'submitted_sku' => $product->sku,
            'source_skus' => [$product->sku],
            'status' => ProductAiBatchItem::STATUS_COMPLETED,
            'message' => 'Producto preparado.',
            'finished_at' => now(),
        ]));

        $this->actingAs($admin)->post(route('admin.products.ai-batches.items.review', $batch), [
            'item_ids' => $items->take(2)->pluck('id')->all(),
        ])->assertRedirect(route('admin.products.ai-batches.show', $batch))
            ->assertSessionHas('success');

        $items->take(2)->each(function (ProductAiBatchItem $item): void {
            $this->assertDatabaseHas('product_ai_batch_items', [
                'id' => $item->id,
                'status' => ProductAiBatchItem::STATUS_QUEUED,
                'message' => null,
                'finished_at' => null,
            ]);
        });
        $this->assertDatabaseHas('product_ai_batch_items', [
            'id' => $items->last()->id,
            'status' => ProductAiBatchItem::STATUS_COMPLETED,
            'message' => 'Producto preparado.',
        ]);
        $this->assertDatabaseHas('product_ai_batches', [
            'id' => $batch->id,
            'status' => ProductAiBatch::STATUS_QUEUED,
            'completed_at' => null,
        ]);

        Queue::assertPushed(GenerateProductAiPreparation::class, 2);
        $selectedIds = $items->take(2)->pluck('id')->sort()->values()->all();
        $queuedIds = Queue::pushed(GenerateProductAiPreparation::class)
            ->map(fn (GenerateProductAiPreparation $job) => $job->itemId)
            ->sort()->values()->all();
        $this->assertSame($selectedIds, $queuedIds);
    }

    public function test_admin_can_remove_one_or_many_items_without_deleting_catalog_products(): void
    {
        $admin = User::factory()->create(['user_type' => User::TYPE_ADMIN_MASTER]);
        $products = collect(['REMOVE-1', 'REMOVE-2', 'REMOVE-3', 'KEEP-4'])
            ->map(fn (string $sku) => Product::create(['sku' => $sku, 'price' => 10]));
        $batch = ProductAiBatch::create([
            'name' => 'Lote editable',
            'source_type' => 'paste',
            'status' => ProductAiBatch::STATUS_COMPLETED,
            'input_count' => 4,
            'eligible_count' => 4,
        ]);
        $items = $products->map(fn (Product $product) => $batch->items()->create([
            'product_id' => $product->id,
            'submitted_sku' => $product->sku,
            'source_skus' => [$product->sku],
            'status' => ProductAiBatchItem::STATUS_COMPLETED,
        ]));

        $this->actingAs($admin)->delete(route('admin.products.ai-batches.items.destroy', [
            $batch,
            $items->first(),
        ]))->assertRedirect(route('admin.products.ai-batches.show', $batch))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('product_ai_batch_items', ['id' => $items->first()->id]);
        $this->assertDatabaseHas('products', ['id' => $products->first()->id]);
        $this->assertDatabaseHas('product_ai_batches', [
            'id' => $batch->id,
            'input_count' => 3,
            'eligible_count' => 3,
        ]);

        $bulkItems = $items->slice(1, 2);
        $this->delete(route('admin.products.ai-batches.items.bulk-destroy', $batch), [
            'item_ids' => $bulkItems->pluck('id')->all(),
        ])->assertRedirect(route('admin.products.ai-batches.show', $batch))
            ->assertSessionHas('success');

        $bulkItems->each(fn (ProductAiBatchItem $item) => $this->assertDatabaseMissing(
            'product_ai_batch_items',
            ['id' => $item->id],
        ));
        $products->each(fn (Product $product) => $this->assertDatabaseHas('products', ['id' => $product->id]));
        $this->assertDatabaseHas('product_ai_batch_items', ['id' => $items->last()->id]);
        $this->assertDatabaseHas('product_ai_batches', [
            'id' => $batch->id,
            'input_count' => 1,
            'eligible_count' => 1,
        ]);
    }

    public function test_active_items_cannot_be_reviewed_or_deleted_while_the_job_is_running(): void
    {
        config(['services.openai.api_key' => 'test-key']);
        Queue::fake();

        $admin = User::factory()->create(['user_type' => User::TYPE_ADMIN_MASTER]);
        $product = Product::create(['sku' => 'ACTIVE-1', 'price' => 10]);
        $batch = ProductAiBatch::create([
            'name' => 'Lote activo',
            'source_type' => 'paste',
            'status' => ProductAiBatch::STATUS_PROCESSING,
            'input_count' => 1,
            'eligible_count' => 1,
        ]);
        $item = $batch->items()->create([
            'product_id' => $product->id,
            'submitted_sku' => $product->sku,
            'source_skus' => [$product->sku],
            'status' => ProductAiBatchItem::STATUS_PROCESSING,
        ]);

        $this->actingAs($admin)->from(route('admin.products.ai-batches.show', $batch))
            ->post(route('admin.products.ai-batches.items.review', $batch), ['item_ids' => [$item->id]])
            ->assertRedirect(route('admin.products.ai-batches.show', $batch))
            ->assertSessionHasErrors('item_ids');

        $this->from(route('admin.products.ai-batches.show', $batch))
            ->delete(route('admin.products.ai-batches.items.destroy', [$batch, $item]))
            ->assertRedirect(route('admin.products.ai-batches.show', $batch))
            ->assertSessionHasErrors('item_ids');

        $this->from(route('admin.products.ai-batches.show', $batch))
            ->delete(route('admin.products.ai-batches.destroy', $batch))
            ->assertRedirect(route('admin.products.ai-batches.show', $batch))
            ->assertSessionHasErrors('batch');

        $this->assertDatabaseHas('product_ai_batches', ['id' => $batch->id]);
        $this->assertDatabaseHas('product_ai_batch_items', [
            'id' => $item->id,
            'status' => ProductAiBatchItem::STATUS_PROCESSING,
        ]);
        Queue::assertNothingPushed();
    }

    public function test_new_batch_receives_a_product_style_name_and_it_remains_editable(): void
    {
        $admin = User::factory()->create(['user_type' => User::TYPE_ADMIN_MASTER]);
        Product::create(['sku' => 'SHIRT-1', 'name' => 'Camiseta blanca', 'price' => 10, 'status' => 0]);
        Product::create(['sku' => 'SHIRT-2', 'name' => 'Camiseta negra', 'price' => 10, 'status' => 0]);

        $this->actingAs($admin)->post(route('admin.products.ai-batches.preview'), [
            'skus' => "SHIRT-1\nSHIRT-2",
        ])->assertRedirect();

        $batch = ProductAiBatch::latest('id')->firstOrFail();
        $this->assertSame('Camisetas para editar · 2 productos', $batch->name);

        $this->patchJson(route('admin.products.ai-batches.rename', $batch), ['name' => 'Camisetas prioritarias'])
            ->assertOk()->assertJsonPath('display_name', 'Camisetas prioritarias');
    }
}
