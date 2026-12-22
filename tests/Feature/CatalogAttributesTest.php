<?php

namespace Tests\Feature;

use App\Jobs\GenerateProductAiPreparation;
use App\Models\CatalogAttribute;
use App\Models\Product;
use App\Models\ProductAiBatch;
use App\Models\ProductAiPreparation;
use App\Models\User;
use App\Services\CatalogAttributeService;
use App\Services\CatalogAttributeSyncService;
use App\Services\OpenAICatalogService;
use App\Services\ProductAiBatchDraftBuilder;
use App\Services\ProductAiProposalApplier;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\Support\UsesProductAiDatabase;
use Tests\TestCase;

class CatalogAttributesTest extends TestCase
{
    use UsesProductAiDatabase { setUp as protected setupAi; }

    protected CatalogAttributeService $catalog;

    protected int $categoryId;

    protected function setUp(): void
    {
        $this->setupAi();
        Schema::table('categories', fn (Blueprint $t) => $t->string('ref_code')->nullable());
        Schema::table('products', function (Blueprint $t) {
            $t->integer('color_parent_id')->nullable();
            $t->string('product_role')->default('P');
            $t->string('color')->nullable();
            $t->string('size')->nullable();
        });
        (require database_path('migrations/2026_04_07_151651_create_languages_table.php'))->up();
        (require database_path('migrations/2026_10_19_120000_create_catalog_product_attributes.php'))->up();
        $this->categoryId = DB::table('categories')->insertGetId(['name' => 'Óptica', 'slug' => 'optico', 'ref_code' => '13']);
        $this->catalog = app(CatalogAttributeService::class);
        config(['catalog-sync.enabled' => false]);
    }

    protected function definition(string $name = 'Material', string $type = 'single', bool $inherit = true): CatalogAttribute
    {
        return $this->catalog->saveDefinition(['data_type' => $type, 'unit' => $type === 'number' ? 'mm' : null, 'is_active' => true, 'inherit_from_parent' => $inherit,
            'translate' => $this->labels($name)]);
    }

    protected function labels(string $name): array
    {
        return ['es' => ['name' => $name], 'pt-br' => ['name' => 'PT '.$name], 'en' => ['name' => 'EN '.$name]];
    }

    protected function product(string $sku, ?int $parent = null): Product
    {
        $id = DB::table('products')->insertGetId(['sku' => $sku, 'category_id' => $this->categoryId, 'parent_id' => $parent, 'price' => 10, 'name' => 'Manual', 'description' => 'Conservar', 'status' => 1]);

        return Product::withoutGlobalScopes()->findOrFail($id);
    }

    protected function assign(Product $p, CatalogAttribute $a, array $row): void
    {
        $this->catalog->saveProduct($p, [['attribute_id' => $a->id, 'mode' => 'value'] + $row], null);
    }

    protected function newAttributeProposal(Product $product, string $type = 'boolean'): array
    {
        return ['proposal'=>['catalog_attributes'=>[[
            'code'=>'resistente_al_agua', 'new_definition'=>['type'=>$type,'unit'=>null,
                'labels'=>['es'=>'Resistente al agua','pt'=>'Resistente à água','en'=>'Water resistant'],
                'options'=>$type === 'single' ? [['code'=>'si','labels'=>['es'=>'Sí','pt'=>'Sim','en'=>'Yes']]] : []],
            'option_codes'=>$type === 'single' ? ['si'] : [], 'boolean_value'=>$type === 'boolean' ? true : null, 'number_value'=>null,
            'confidence'=>'high','source_url'=>'https://example.com/product','evidence'=>'This exact model is water resistant.',
            'product_sku'=>$product->sku,'variant_match'=>true,
        ]]], 'research'=>['status'=>'matched','sources'=>[['url'=>'https://example.com/product']]]];
    }

    public function test_full_batch_can_save_the_same_new_attribute_as_the_editor(): void
    {
        $product = $this->product('BATCH-NEW');
        $result = $this->newAttributeProposal($product, 'single');
        $this->assertSame(1, $this->catalog->prepareForEditor($product, $result)['attribute_review']['accepted']);
        $this->assertSame(1, $this->catalog->applyAi($product, $result, null));
        $attribute = CatalogAttribute::firstOrFail();
        $value = \App\Models\ProductAttributeValue::firstOrFail();
        $this->assertSame('resistente_al_agua', $attribute->code);
        $this->assertSame('ai', $value->source);
        $this->assertSame('https://example.com/product', $value->evidence['url']);
        $this->assertSame('si', $value->options->firstOrFail()->code);
        $this->assertSame(0, $this->catalog->applyAi($product, $result, null));
        $this->assertDatabaseCount('product_attribute_values', 1);
    }

    public function test_full_batch_rejects_unvisited_sources_and_wrong_variants_for_new_attributes(): void
    {
        $product = $this->product('BATCH-INVALID');
        $result = $this->newAttributeProposal($product);
        $result['proposal']['catalog_attributes'][0]['product_sku'] = 'OTHER';
        $this->assertSame(0, $this->catalog->applyAi($product, $result, null));
        $result = $this->newAttributeProposal($product);
        $result['proposal']['catalog_attributes'][0]['source_url'] = 'https://unvisited.example';
        $this->assertSame(0, $this->catalog->applyAi($product, $result, null));
        $this->assertDatabaseCount('catalog_attributes', 0);
    }

    public function test_full_batch_can_regenerate_an_inactive_prepared_product(): void
    {
        config(['services.openai.api_key' => 'test-key']);
        require_once database_path('migrations/2025_07_11_192100_create_product_translations_table.php');
        (new \CreateProductTranslationsTable)->up();
        $product = $this->product('REGENERATE');
        $product->update(['status' => 0]);
        ProductAiPreparation::create(['product_id' => $product->id, 'status' => 'completed']);
        $batch = ProductAiBatch::create(['source_type' => 'paste', 'status' => 'draft']);
        app(ProductAiBatchDraftBuilder::class)->rebuild($batch, collect([$product->sku]), 'skus');
        $item = $batch->items()->firstOrFail();
        $this->assertSame('ready', $item->status);
        $item->update(['status' => 'queued']);
        $result = $this->newAttributeProposal($product);
        $ai = $this->mock(OpenAICatalogService::class);
        $ai->shouldReceive('generateProductProposal')->once()->with(\Mockery::type(Product::class))->andReturn($result);
        $applier = $this->mock(ProductAiProposalApplier::class);
        $applier->shouldReceive('apply')->once()->with(\Mockery::type(Product::class), $result, null, [$product->id]);
        (new GenerateProductAiPreparation($item->id, $product->id))->handle($ai, $applier);
        $this->assertSame('completed', $item->fresh()->status);
    }

    public function test_attribute_research_can_discover_a_verified_attribute_with_an_empty_dictionary(): void
    {
        config(['services.openai.api_key' => 'test-key', 'services.openai.catalog_search_context_size' => 'high', 'services.openai.catalog_reasoning_effort' => 'medium']);
        $product = $this->product('DISCOVER');
        $proposal = $this->newAttributeProposal($product);
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/*' => Http::response([
            'status' => 'completed', 'output' => [
                ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($proposal['proposal'])]]],
                ['type' => 'web_search_call', 'action' => ['sources' => $proposal['research']['sources']]],
            ],
        ])]);
        $result = app(OpenAICatalogService::class)->generateAttributesOnly($product);
        $this->assertSame(1, $this->catalog->prepareForEditor($product, $result)['attribute_review']['accepted']);
        $this->assertDatabaseCount('catalog_attributes', 0);
        Http::assertSent(function ($request) {
            $input = json_decode($request['input'], true);
            $this->assertSame([], $input['attributes']['missing_attribute_ids']);
            $this->assertSame('Conservar', $input['current_description']);
            $this->assertArrayHasKey('perfumeria', $input['attribute_research_checklist']);
            $this->assertSame('Óptica', $input['category']);
            $this->assertSame('high', $request['tools'][0]['search_context_size']);
            $this->assertSame('medium', $request['reasoning']['effort']);
            $this->assertStringNotContainsString('No crees atributos ni opciones.', $request['instructions']);
            $this->assertStringNotContainsString('Completa únicamente los missing_attribute_ids', $request['instructions']);
            $this->assertStringContainsString('ni impide proponer atributos nuevos', $request['instructions']);
            return true;
        });
        Http::assertSentCount(1);
    }

    public function test_pending_definition_is_only_created_on_product_save_with_evidence(): void
    {
        $product = $this->product('NEW');
        $result = $this->catalog->prepareForEditor($product, $this->newAttributeProposal($product, 'single'));
        $item = $result['attribute_review']['items'][0];
        $this->assertSame('accepted', $item['status']);
        $this->assertTrue($item['dictionary_item']['pending']);
        $this->assertSame(0, CatalogAttribute::count());
        $this->assertCount(1, $this->catalog->editorDictionary($product, [$item['value']]));
        $this->catalog->saveProduct($product, [$item['value']], null);
        $attribute = CatalogAttribute::firstOrFail();
        $this->assertSame('resistente_al_agua', $attribute->code);
        $this->assertSame('Water resistant', $attribute->language->en);
        $this->assertSame('si', $attribute->options()->firstOrFail()->code);
        $value = \App\Models\ProductAttributeValue::firstOrFail();
        $this->assertSame('ai', $value->source);
        $this->assertSame('https://example.com/product', $value->evidence['url']);
        $this->assertCount(1, $value->options);
    }

    public function test_pending_definition_allows_manual_value_edit_and_rejects_wrong_product(): void
    {
        $product = $this->product('NEW');
        $other = $this->product('OTHER');
        $row = $this->catalog->prepareForEditor($product, $this->newAttributeProposal($product))['attribute_review']['items'][0]['value'];
        try {
            $this->catalog->saveProduct($other, [$row], null);
            $this->fail('Accepted another product proposal');
        } catch (ValidationException) {
            $this->assertSame(0, CatalogAttribute::count());
        }
        $row['boolean'] = false;
        unset($row['ai_proposal']);
        $this->catalog->saveProduct($product, [$row], null);
        $value = \App\Models\ProductAttributeValue::firstOrFail();
        $this->assertFalse($value->boolean_value);
        $this->assertSame('manual', $value->source);
    }

    public function test_pending_definition_rolls_back_with_invalid_values_and_requires_web_evidence(): void
    {
        $product = $this->product('NEW');
        $proposal = $this->newAttributeProposal($product);
        $row = $this->catalog->prepareForEditor($product, $proposal)['attribute_review']['items'][0]['value'];
        $row['boolean'] = 'invalid';
        unset($row['ai_proposal']);
        try {
            $this->catalog->saveProduct($product, [$row], null);
            $this->fail('Accepted invalid value');
        } catch (ValidationException) {
            $this->assertSame(0, CatalogAttribute::count());
        }
        $proposal['proposal']['catalog_attributes'][0]['source_url'] = 'https://unvisited.example';
        $this->assertSame(0, $this->catalog->prepareForEditor($product, $proposal)['attribute_review']['accepted']);
        $this->assertSame(0, $this->catalog->reviewAi($product, $this->newAttributeProposal($product))['accepted']);
    }

    public function test_pending_definition_endpoint_works_with_an_empty_dictionary(): void
    {
        $product = $this->product('NEW');
        $editor = User::factory()->create(['user_type'=>User::TYPE_ADMIN_EDITOR]);
        $ai = \Mockery::mock(OpenAICatalogService::class);
        $ai->shouldReceive('generateAttributesOnly')->once()->with(\Mockery::type(Product::class))->andReturn($this->newAttributeProposal($product));
        $this->app->instance(OpenAICatalogService::class, $ai);
        $this->actingAs($editor)->postJson(route('admin.products.catalog-attributes.complete', $product))
            ->assertOk()->assertJsonPath('attribute_review.accepted', 1)->assertJsonPath('attribute_review.items.0.dictionary_item.pending', true);
        $this->assertSame(0, CatalogAttribute::count());
    }

    public function test_pending_definition_false_value_keeps_ai_origin_and_invalid_tokens_cannot_create(): void
    {
        $product = $this->product('NEW');
        $proposal = $this->newAttributeProposal($product);
        $proposal['proposal']['catalog_attributes'][0]['boolean_value'] = false;
        $row = $this->catalog->prepareForEditor($product, $proposal)['attribute_review']['items'][0]['value'];
        $invalid = $row;
        $invalid['pending_definition'] = 'tampered';
        try {
            $this->catalog->saveProduct($product, [$invalid], null);
            $this->fail('Accepted invalid token');
        } catch (ValidationException) {
            $this->assertSame(0, CatalogAttribute::count());
        }
        $row['boolean'] = '0';
        $this->catalog->saveProduct($product, [$row], null);
        $value = \App\Models\ProductAttributeValue::firstOrFail();
        $this->assertFalse($value->boolean_value);
        $this->assertSame('ai', $value->source);
    }

    public function test_pending_definition_is_rejected_after_expiry_and_on_duplicate_label(): void
    {
        $product = $this->product('NEW');
        $proposal = $this->newAttributeProposal($product);
        $row = $this->catalog->prepareForEditor($product, $proposal)['attribute_review']['items'][0]['value'];
        $this->travel(25)->hours();
        try {
            $this->catalog->saveProduct($product, [$row], null);
            $this->fail('Accepted expired proposal');
        } catch (ValidationException) {
            $this->assertSame(0, CatalogAttribute::count());
        } finally {
            $this->travelBack();
        }
        $this->definition('Resistente al agua', 'boolean', false);
        $proposal['proposal']['catalog_attributes'][0]['code'] = 'otro_atributo';
        $proposal['proposal']['catalog_attributes'][0]['new_definition']['labels']['es'] = 'Otro atributo';
        // Same English label must also be caught across differently named Spanish definitions.
        $attribute = CatalogAttribute::firstOrFail();
        $attribute->language->update(['en'=>'Water resistant']);
        $this->assertSame(0, $this->catalog->prepareForEditor($product, $proposal)['attribute_review']['accepted']);
    }

    public function test_dictionary_http_crud_translations_options_and_duplicate_validation(): void
    {
        $editor = User::factory()->create(['user_type' => User::TYPE_ADMIN_EDITOR]);
        $payload = ['data_type' => 'multiple', 'is_active' => true, 'inherit_from_parent' => false, 'translate' => $this->labels('Color de lente')];
        $response = $this->actingAs($editor)->postJson(route('admin.catalog-attributes.store'), $payload)->assertOk();
        $id = $response->json('item.id');
        $this->assertDatabaseHas('languages', ['key' => 'catalog_attr_color_de_lente', 'es' => 'Color de lente', 'en' => 'EN Color de lente']);
        $this->postJson(route('admin.catalog-attributes.store'), $payload)->assertUnprocessable()->assertJsonValidationErrors('code');
        $option = $this->postJson(route('admin.catalog-attributes.options.store', $id), ['is_active' => true, 'translate' => $this->labels('Gris')])->assertOk();
        $this->assertNotEmpty($option->json('option_id'));
        $this->putJson(route('admin.catalog-attributes.options.update',[$id,$option->json('option_id')]),['is_active'=>true,'translate'=>$this->labels('Gris actualizado')])->assertOk();
        $this->getJson(route('admin.catalog-attributes.index'))->assertOk()->assertJsonPath('items.0.options.0.code', 'gris');
        $this->putJson(route('admin.catalog-attributes.update', $id), array_replace($payload, ['is_active' => false]))->assertOk();
        $this->assertFalse(CatalogAttribute::find($id)->is_active);
    }

    public function test_parent_inheritance_override_reset_block_and_color_isolation(): void
    {
        $a = $this->definition('Polarizado', 'boolean');
        $parent = $this->product('P');
        $child = $this->product('F', $parent->id);
        $color = $this->product('C');
        DB::table('products')->where('id', $color->id)->update(['color_parent_id' => $parent->id]);
        $this->assign($parent, $a, ['boolean' => true]);
        $this->assertTrue($this->catalog->effective($child)[$a->id]['inherited']);
        $this->assertSame([], $this->catalog->effective($color->fresh()));
        $this->assign($child, $a, ['boolean' => false]);
        $this->assertFalse($this->catalog->effective($child)[$a->id]['boolean']);
        $this->catalog->saveProduct($child, [['attribute_id' => $a->id, 'mode' => 'inherit']], null);
        $this->assertTrue($this->catalog->effective($child)[$a->id]['boolean']);
        $this->catalog->saveProduct($child, [['attribute_id' => $a->id, 'mode' => 'block']], null);
        $this->assertSame('block', $this->catalog->effective($child)[$a->id]['mode']);
        $this->assertSame([], $this->catalog->missing($child));
    }

    public function test_numeric_attributes_do_not_inherit_and_any_dictionary_attribute_can_be_added(): void
    {
        $a = $this->definition('Puente', 'number', false);
        $p = $this->product('P');
        $f = $this->product('F', $p->id);
        $this->assign($p, $a, ['number' => '18.5']);
        $this->assertSame([], $this->catalog->effective($f));
        $this->assign($f, $a, ['number' => '19']);
        $this->assertSame('19.000000', $this->catalog->effective($f)[$a->id]['number']);
    }

    public function test_options_are_normalized_and_foreign_options_are_rejected_atomically(): void
    {
        $a = $this->definition('Forma');
        $b = $this->definition('Material');
        $p = $this->product('P');
        $o = $this->catalog->saveOption($a, ['translate' => $this->labels('Oval'), 'is_active' => true]);
        $this->assign($p, $a, ['options' => [$o->id]]);
        try {
            $this->assign($p, $b, ['options' => [$o->id]]);
            $this->fail('Foreign option accepted');
        } catch (ValidationException) {
        }
        $this->assertDatabaseCount('product_attribute_values', 1);
        $this->assertDatabaseHas('product_attribute_value_options', ['option_id' => $o->id]);
    }

    public function test_manual_translation_keys_and_used_types_are_protected(): void
    {
        $a = $this->definition('Material');
        try {
            $a->language->update(['key' => 'changed']);
            $this->fail('Key changed');
        } catch (ValidationException) {
        }
        try {
            $a->language->delete();
            $this->fail('Translation deleted');
        } catch (ValidationException) {
        }
        $this->assertDatabaseHas('languages', ['key' => 'catalog_attr_material']);
    }

    public function test_ai_only_accepts_exact_sku_supported_values_and_never_replaces_manual_values(): void
    {
        $a = $this->definition('Polarizado', 'boolean', false);
        $p = $this->product('SKU');
        $result = $this->proposal($a, $p);
        $invalid = $result;
        $invalid['proposal']['catalog_attributes'][0]['variant_match'] = false;
        $this->catalog->applyAi($p, $invalid, null);
        $this->assertDatabaseCount('product_attribute_values', 0);
        $invalid = $result;
        $invalid['proposal']['catalog_attributes'][0]['source_url'] = 'https://unvisited.example';
        $this->catalog->applyAi($p, $invalid, null);
        $this->assertDatabaseCount('product_attribute_values', 0);
        $this->catalog->applyAi($p, $result, null);
        $this->assertDatabaseHas('product_attribute_values', ['source' => 'ai', 'boolean_value' => 1]);
        $this->assign($p, $a, ['boolean' => false]);
        $this->catalog->applyAi($p, $result, null);
        $this->assertFalse($this->catalog->effective($p)[$a->id]['boolean']);
        $this->catalog->saveProduct($p, [['attribute_id' => $a->id, 'mode' => 'inherit']], null);
        $this->assertContains($a->id, $this->catalog->aiContext($p)['protected_ids']);
        $this->assertSame(0, $this->catalog->applyAi($p, $result, null));
    }

    protected function proposal(CatalogAttribute $a, Product $p): array
    {
        return ['research' => ['status' => 'matched', 'sources' => [['url' => 'https://manufacturer.example/model']]], 'proposal' => ['catalog_attributes' => [
            ['code' => $a->code, 'option_codes' => [], 'boolean_value' => true, 'number_value' => null, 'confidence' => 'high', 'source_url' => 'https://manufacturer.example/model', 'evidence' => 'Exact SKU confirmed polarized', 'product_sku' => $p->sku, 'variant_match' => true],
        ]]];
    }

    public function test_attributes_only_batch_includes_prepared_active_skus_even_with_existing_values(): void
    {
        $a = $this->definition('Polarizado', 'boolean', false);
        $p = $this->product('PREPARED');
        ProductAiPreparation::create(['product_id' => $p->id, 'status' => 'completed']);
        $batch = ProductAiBatch::create(['source_type' => 'paste', 'status' => 'draft', 'attributes_only' => true]);
        app(ProductAiBatchDraftBuilder::class)->rebuild($batch, collect([$p->sku]), 'skus');
        $this->assertSame('ready', $batch->items()->first()->status);
        $this->assign($p, $a, ['boolean' => false]);
        app(ProductAiBatchDraftBuilder::class)->rebuild($batch, collect([$p->sku]), 'skus');
        $this->assertSame('ready', $batch->items()->first()->status);
    }

    public function test_attributes_only_batch_discovers_and_saves_new_definitions_with_an_empty_dictionary(): void
    {
        config(['services.openai.api_key' => 'test-key']);
        $product = $this->product('EMPTY-DICTIONARY');
        ProductAiPreparation::create(['product_id' => $product->id, 'status' => 'completed']);
        $this->assertSame([], $this->catalog->missing($product));
        $batch = ProductAiBatch::create(['source_type' => 'paste', 'status' => 'draft', 'attributes_only' => true]);
        app(ProductAiBatchDraftBuilder::class)->rebuild($batch, collect([$product->sku]), 'skus');
        $item = $batch->items()->firstOrFail();
        $this->assertSame('ready', $item->status);
        $item->update(['status' => 'queued']);
        $ai = $this->mock(OpenAICatalogService::class);
        $ai->shouldReceive('generateAttributesOnly')->once()->with(\Mockery::type(Product::class))
            ->andReturn($this->newAttributeProposal($product));
        $ai->shouldNotReceive('generateProductProposal');
        (new GenerateProductAiPreparation($item->id, $product->id))->handle($ai, app(ProductAiProposalApplier::class));
        $this->assertSame('completed', $item->fresh()->status);
        $this->assertDatabaseHas('catalog_attributes', ['code' => 'resistente_al_agua']);
        $this->assertDatabaseHas('product_attribute_values', ['product_id' => $product->id, 'source' => 'ai']);
        $this->assertDatabaseHas('products', ['id' => $product->id, 'name' => 'Manual', 'description' => 'Conservar', 'status' => 1]);
        $this->assertDatabaseHas('product_ai_preparations', ['product_id' => $product->id, 'status' => 'completed']);
    }

    public function test_attributes_only_worker_preserves_content_and_preparation(): void
    {
        config(['services.openai.api_key' => 'test-key']);
        $a = $this->definition('Polarizado', 'boolean', false);
        $p = $this->product('PREPARED');
        $subcategoryId = DB::table('subcategories')->insertGetId(['name' => 'Gafas de sol', 'slug' => 'gafas-de-sol', 'category_id' => $this->categoryId]);
        DB::table('products')->where('id', $p->id)->update(['subcategory_id' => $subcategoryId]);
        ProductAiPreparation::create(['product_id' => $p->id, 'status' => 'completed']);
        $batch = ProductAiBatch::create(['source_type' => 'paste', 'status' => 'queued', 'attributes_only' => true]);
        $item = $batch->items()->create(['product_id' => $p->id, 'status' => 'queued', 'target_product_ids' => [$p->id]]);
        $ai = $this->mock(OpenAICatalogService::class);
        $ai->shouldReceive('generateAttributesOnly')->once()->andReturn($this->proposal($a, $p));
        $ai->shouldNotReceive('generateProductProposal');
        (new GenerateProductAiPreparation($item->id, $p->id))->handle($ai, app(ProductAiProposalApplier::class));
        $this->assertDatabaseHas('products', ['id' => $p->id, 'name' => 'Manual', 'description' => 'Conservar', 'status' => 1]);
        $this->assertDatabaseHas('product_ai_preparations', ['product_id' => $p->id, 'status' => 'completed']);
        $this->assertDatabaseHas('product_attribute_values', ['product_id' => $p->id, 'source' => 'ai']);
    }

    public function test_translation_uses_existing_ai_settings_without_web_research(): void
    {
        config(['services.openai.api_key' => 'test-key', 'services.openai.base_url' => 'https://api.openai.com/v1']);
        Http::fake(['api.openai.com/*' => Http::response(['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode(['es' => 'Material', 'pt' => 'Material', 'en' => 'Material'])]]]]])]);
        $this->assertSame('Material', app(OpenAICatalogService::class)->translateCatalogLabel('Material', 'Montura')['en']);
        Http::assertSent(fn ($request) => ! isset($request['tools']) && $request['text']['format']['strict'] === true);
    }

    public function test_replication_maps_translation_attribute_option_and_product_ids_and_reset(): void
    {
        config(['database.connections.attribute_peer' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
        $peer = DB::connection('attribute_peer');
        foreach (DB::select("SELECT sql FROM sqlite_master WHERE type='table' AND name IN ('languages','categories','products','catalog_attributes','catalog_attribute_options','product_attribute_values','product_attribute_value_options') ORDER BY name") as $table) {
            $peer->statement($table->sql);
        }
        foreach (DB::select("SELECT sql FROM sqlite_master WHERE type='index' AND sql IS NOT NULL AND tbl_name IN ('languages','catalog_attributes','catalog_attribute_options','product_attribute_values','product_attribute_value_options')") as $index) {
            $peer->statement($index->sql);
        }
        $peer->table('languages')->insert(['id' => 40, 'key' => 'unrelated', 'pt' => 'Outro', 'es' => 'Otro', 'en' => 'Other']);
        $peer->table('catalog_attributes')->insert(['id' => 90, 'code' => 'unrelated', 'language_id' => 40, 'data_type' => 'boolean', 'revision' => 'other']);
        $peer->table('catalog_attribute_options')->insert(['id' => 80, 'attribute_id' => 90, 'code' => 'other', 'language_id' => 40, 'revision' => 'other']);
        $peer->table('categories')->insert(['id' => 777, 'name' => 'Óptica', 'slug' => 'optico', 'ref_code' => '13']);
        $a = $this->definition('Forma');
        $o = $this->catalog->saveOption($a, ['translate' => $this->labels('Oval'), 'is_active' => true]);
        $p = $this->product('SYNC');
        $peer->table('products')->insert(['id' => 888, 'sku' => $p->sku]);
        $this->assign($p, $a, ['options' => [$o->id]]);
        $sync = app(CatalogAttributeSyncService::class);
        $sync->dictionary($peer);
        $sync->product($peer, $p->id);
        $target = $peer->table('catalog_attributes')->where('code', $a->code)->first();
        $this->assertNotSame($a->id, $target->id);
        $this->assertNotSame($a->language_id, $target->language_id);
        $value = $peer->table('product_attribute_values')->where('product_id', 888)->first();
        $this->assertSame($target->id, $value->attribute_id);
        $this->assertNotSame($o->id, $peer->table('product_attribute_value_options')->where('value_id', $value->id)->value('option_id'));
        $this->assertSame('manual', $value->source);
        $this->catalog->saveProduct($p, [['attribute_id' => $a->id, 'mode' => 'inherit']], null);
        $sync->product($peer, $p->id);
        $this->assertSame('inherit', $peer->table('product_attribute_values')->where('product_id', 888)->value('mode'));
        $this->assertSame(0, $peer->table('product_attribute_value_options')->count());
        $peer->table('product_attribute_values')->where('product_id', 888)->update(['mode' => 'block', 'source' => 'manual', 'updated_at' => '2099-01-01 00:00:00.000000']);
        $sync->product($peer, $p->id);
        $this->assertSame('block', $peer->table('product_attribute_values')->where('product_id', 888)->value('mode'));
        // Manual decisions take precedence even when the automatic peer clock is ahead.
        $peer->table('product_attribute_values')->where('product_id', 888)->update(['source' => 'ai']);
        $sync->product($peer, $p->id);
        $this->assertSame('inherit', $peer->table('product_attribute_values')->where('product_id', 888)->value('mode'));
        $this->assertSame('manual', $peer->table('product_attribute_values')->where('product_id', 888)->value('source'));
    }

    public function test_full_preparation_saves_sku_measurements_only_on_the_representative(): void
    {
        Schema::table('products', function (Blueprint $t) {
            $t->integer('updated_by')->nullable();
        });
        require_once database_path('migrations/2025_07_11_192100_create_product_translations_table.php');
        (new \CreateProductTranslationsTable)->up();
        $a = $this->definition('Puente', 'number', false);
        $p = $this->product('ROOT');
        $child = $this->product('CHILD', $p->id);
        $result = $this->proposal($a, $p);
        $result['proposal']['catalog_attributes'][0]['boolean_value'] = null;
        $result['proposal']['catalog_attributes'][0]['number_value'] = '18';
        $result['proposal']['commercial_name'] = ['pt_br' => 'Produto', 'es' => 'Producto', 'en' => 'Product'];
        $result['proposal']['descriptions'] = ['pt_br' => 'Descrição', 'es' => 'Descripción', 'en' => 'Description'];
        app(ProductAiProposalApplier::class)->apply($p, $result, null, [$p->id, $child->id]);
        $this->assertDatabaseCount('product_attribute_values', 1);
        $this->assertSame('18.000000', $this->catalog->effective($p)[$a->id]['number']);
        $this->assertSame([], $this->catalog->effective($child));

        // Full batch application persists new definitions as well as existing ones.
        $newResult = $this->newAttributeProposal($p);
        $newResult['proposal'] += collect($result['proposal'])->only(['commercial_name', 'descriptions'])->all();
        app(ProductAiProposalApplier::class)->apply($p, $newResult, null, [$p->id, $child->id]);
        $this->assertDatabaseCount('product_attribute_values', 2);
        $this->assertDatabaseHas('catalog_attributes', ['code' => 'resistente_al_agua']);
        $this->assertSame('https://example.com/product', $p->fresh()->aiPreparation->sources[0]['url']);
        $this->assertSame([], $this->catalog->effective($child));
    }

    public function test_attributes_only_endpoint_and_normal_product_save_preserve_ai_evidence(): void
    {
        $attribute = $this->definition('Polarizado', 'boolean', false);
        $product = $this->product('EXACT');
        $result = $this->proposal($attribute, $product);
        $row = $result['proposal']['catalog_attributes'][0];
        $row['source_url'] = 'https://manufacturer.example/fourth';
        config(['services.openai.api_key' => 'test-key']);
        Http::fake(['api.openai.com/*' => Http::response([
            'status' => 'completed', 'output' => [
                ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode(['catalog_attributes' => [$row]])]]],
                ['type' => 'web_search_call', 'action' => ['sources' => [
                    ['url' => 'https://first.example'], ['url' => 'https://second.example'], ['url' => 'https://third.example'], ['url' => $row['source_url']],
                ]]],
            ],
        ])]);
        $editor = User::factory()->create(['user_type' => User::TYPE_ADMIN_EDITOR]);
        $response = $this->actingAs($editor)->postJson(route('admin.products.catalog-attributes.complete', $product), [
            'catalog_context' => ['size' => 'L', 'color' => '#aabbcc'],
        ])->assertOk();
        $response->assertJsonCount(3, 'research.sources')->assertJsonPath('attribute_review.accepted', 1);
        $this->assertArrayNotHasKey('validation_sources', $response->json('research'));
        $this->assertDatabaseCount('product_attribute_values', 0);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => data_get(json_decode($request['input'], true), 'size') === 'L'
            && data_get(json_decode($request['input'], true), 'color') === '#AABBCC');

        Schema::table('products', function (Blueprint $table) {
            foreach (['slug', 'highlights', 'stores', 'shipping_country_of_origin', 'shipping_hs_code'] as $column) $table->text($column)->nullable();
            $table->boolean('shipping_is_dangerous_goods')->default(false);
            $table->integer('updated_by')->nullable();
        });
        Schema::create('product_additional_categories', function (Blueprint $table) {
            $table->id(); $table->integer('product_id');
        });
        $feed = \Mockery::mock(\App\Services\ProductFeedRefreshService::class);
        $feed->shouldReceive('markDirty')->zeroOrMoreTimes();
        $this->app->instance(\App\Services\ProductFeedRefreshService::class, $feed);
        $this->putJson(route('admin.products.update', $product), [
            'sku' => $product->sku, 'price' => 10, 'stock' => 5, 'size' => 'L', 'colors_values' => ['#AABBCC'],
            'catalog_values' => [$response->json('attribute_review.items.0.value')],
        ])->assertOk();
        $this->assertDatabaseHas('product_attribute_values', ['product_id' => $product->id, 'source' => 'ai', 'boolean_value' => true]);
        $value = \App\Models\ProductAttributeValue::where('product_id', $product->id)->firstOrFail();
        $this->assertSame($row['source_url'], $value->evidence['url']);
    }

    public function test_editor_accepts_fourth_consulted_source_and_preserves_signed_ai_provenance(): void
    {
        $attribute = $this->definition('Polarizado', 'boolean', false);
        $product = $this->product('EXACT');
        $result = $this->proposal($attribute, $product);
        $result['research']['validation_sources'] = $result['research']['sources'];
        $result['research']['sources'] = [['url' => 'https://visible.example']];
        $response = $this->catalog->prepareForEditor($product, $result);
        $this->assertSame(1, $response['attribute_review']['accepted']);
        $this->assertArrayNotHasKey('validation_sources', $response['research']);
        $row = $response['attribute_review']['items'][0]['value'];
        $this->assertNotEmpty($row['ai_proposal']);
        $this->catalog->saveProduct($product, [$row], null);
        $this->assertDatabaseHas('product_attribute_values', ['product_id' => $product->id, 'source' => 'ai', 'boolean_value' => true]);
        $value = \App\Models\ProductAttributeValue::where('product_id', $product->id)->firstOrFail();
        $this->assertSame('https://manufacturer.example/model', $value->evidence['url']);
        $this->assertSame('Exact SKU confirmed polarized', $value->evidence['text']);
    }

    public function test_editor_proposals_reject_tampering_expiry_variant_changes_and_manual_overwrites(): void
    {
        $attribute = $this->definition('Polarizado', 'boolean', false);
        $product = $this->product('EXACT');
        $row = $this->catalog->prepareForEditor($product, $this->proposal($attribute, $product))['attribute_review']['items'][0]['value'];
        $variants = [array_replace($row, ['boolean' => false]), array_replace($row, ['ai_proposal' => 'forged'])];
        foreach ($variants as $invalid) {
            try {
                $this->catalog->saveProduct($product, [$invalid], null);
                $this->fail('Invalid provenance accepted');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('catalog_values', $e->errors());
            }
        }
        $this->travel(25)->hours();
        try {
            $this->catalog->saveProduct($product, [$row], null);
            $this->fail('Expired proposal accepted');
        } catch (ValidationException) {
            $this->assertDatabaseCount('product_attribute_values', 0);
        }
        $this->travelBack();
        $other = $this->product('OTHER');
        try {
            $this->catalog->saveProduct($other, [$row], null);
            $this->fail('Other SKU accepted');
        } catch (ValidationException) {
            $this->assertDatabaseCount('product_attribute_values', 0);
        }
        DB::table('products')->where('id', $product->id)->update(['size' => 'L']);
        try {
            $this->catalog->saveProduct($product->fresh(), [$row], null);
            $this->fail('Changed variant accepted');
        } catch (ValidationException) {
            $this->assertDatabaseCount('product_attribute_values', 0);
        }
        DB::table('products')->where('id', $product->id)->update(['size' => null]);
        $this->assign($product, $attribute, ['boolean' => false]);
        try {
            $this->catalog->saveProduct($product, [$row], null);
            $this->fail('Manual overwrite accepted');
        } catch (ValidationException) {
            $this->assertDatabaseHas('product_attribute_values', ['source' => 'manual', 'boolean_value' => false]);
        }
    }

    public function test_review_explains_rejections_and_retains_protections(): void
    {
        $attribute = $this->definition('Polarizado', 'boolean', false);
        $product = $this->product('EXACT');
        $result = $this->proposal($attribute, $product);
        $valid = $result['proposal']['catalog_attributes'][0];
        $result['proposal']['catalog_attributes'] = [
            array_replace($valid, ['confidence' => 'medium']),
            array_replace($valid, ['evidence' => '']),
            array_replace($valid, ['variant_match' => false]),
            array_replace($valid, ['source_url' => 'https://unvisited.example']),
            array_replace($valid, ['option_codes' => ['invented']]),
            array_replace($valid, ['boolean_value' => 'invalid']),
            $valid, $valid,
        ];
        $review = $this->catalog->reviewAi($product, $result);
        $this->assertSame(8, $review['suggested']);
        $this->assertSame(1, $review['accepted']);
        $this->assertSame(7, $review['rejected']);
        foreach ($review['items'] as $item) {
            if ($item['status'] === 'rejected') $this->assertNotEmpty($item['reason']);
        }
        $this->assertDatabaseCount('product_attribute_values', 0);
        $this->assertSame(1, $this->catalog->applyAi($product, $result, null));
        $this->assertSame(1, $this->catalog->reviewAi($product, $result)['accepted']);
        $this->assertSame(0, $this->catalog->applyAi($product, $result, null), 'Batch must never replace an existing AI value automatically.');
    }

    public function test_editor_proposes_new_options_without_creating_a_second_attribute(): void
    {
        $attribute = $this->definition('Material');
        $product = $this->product('NEW-OPTION');
        $result = $this->newAttributeProposal($product, 'single');
        $candidate = &$result['proposal']['catalog_attributes'][0];
        $candidate['code'] = $attribute->code;
        $candidate['new_definition']['labels'] = ['es' => 'Material', 'pt' => 'Material', 'en' => 'Material'];
        $candidate['new_definition']['options'] = [['code' => 'COTTON', 'labels' => ['es' => 'Algodón', 'pt' => 'Algodão', 'en' => 'Cotton']]];
        $candidate['option_codes'] = ['COTTON'];
        $review = $this->catalog->prepareForEditor($product, $result)['attribute_review'];
        $this->assertSame(1, $review['accepted']);
        $this->assertSame($attribute->id, $review['items'][0]['value']['attribute_id']);
        $this->assertTrue($review['items'][0]['dictionary_item']['pending_options']);
        $this->assertDatabaseCount('catalog_attribute_options', 0);
        $row = $review['items'][0]['value'];
        $this->assertSame('algodon', $review['items'][0]['dictionary_item']['options'][0]['code']);
        $this->catalog->saveProduct($product, [$row], null);
        $this->assertDatabaseCount('catalog_attributes', 1);
        $this->assertDatabaseHas('catalog_attribute_options', ['attribute_id' => $attribute->id, 'code' => 'algodon']);
        $this->assertDatabaseHas('product_attribute_values', ['product_id' => $product->id, 'source' => 'ai']);
    }

    public function test_failed_pending_option_save_rolls_back_the_new_option(): void
    {
        $attribute = $this->definition('Material');
        $product = $this->product('OPTION-ROLLBACK');
        $result = $this->newAttributeProposal($product, 'single');
        $result['proposal']['catalog_attributes'][0]['code'] = $attribute->code;
        $row = $this->catalog->prepareForEditor($product, $result)['attribute_review']['items'][0]['value'];
        $row['options'] = [999999];
        $report = $this->catalog->saveEditorProduct($product, [$row], null);
        $this->assertCount(1, $report['errors']);
        $this->assertDatabaseCount('catalog_attribute_options', 0);
        $this->assertDatabaseCount('product_attribute_values', 0);
    }

    public function test_ai_replacement_requires_explicit_editor_save_and_detects_concurrent_edits(): void
    {
        $attribute = $this->definition('Polarizado', 'boolean', false);
        $product = $this->product('REVIEW');
        $result = $this->proposal($attribute, $product);
        $this->assertSame(1, $this->catalog->applyAi($product, $result, null));
        $result['proposal']['catalog_attributes'][0]['boolean_value'] = false;
        $review = $this->catalog->prepareForEditor($product, $result)['attribute_review'];
        $this->assertTrue($review['items'][0]['replacement']);
        $this->assertSame(0, $this->catalog->applyAi($product, $result, null));
        $this->assertTrue($this->catalog->effective($product)[$attribute->id]['boolean']);
        $row = $review['items'][0]['value'];
        $this->catalog->saveProduct($product, [$row], null);
        $this->assertFalse($this->catalog->effective($product)[$attribute->id]['boolean']);
        $report = $this->catalog->saveEditorProduct($product, [$row], null);
        $this->assertSame(0, $report['saved']);
        $this->assertStringContainsString('cambió desde la investigación', $report['errors'][0]);
    }

    public function test_editor_keeps_valid_assignments_and_reports_each_failed_draft(): void
    {
        $attribute = $this->definition('Polarizado', 'boolean', false);
        $numeric = $this->definition('Puente', 'number', false);
        $product = $this->product('PARTIAL');
        $row = $this->catalog->prepareForEditor($product, $this->proposal($attribute, $product))['attribute_review']['items'][0]['value'];
        $this->travel(25)->hours();
        $report = $this->catalog->saveEditorProduct($product, [$row, ['attribute_id' => $numeric->id, 'mode' => 'value', 'number' => '18']], null);
        $this->assertSame(1, $report['saved']);
        $this->assertCount(1, $report['rows']);
        $this->assertStringContainsString('Polarizado', $report['errors'][0]);
        $this->assertStringContainsString('24 horas', $report['errors'][0]);
        $this->assertDatabaseHas('product_attribute_values', ['attribute_id' => $numeric->id, 'number_value' => 18]);
        $this->assertDatabaseMissing('product_attribute_values', ['attribute_id' => $attribute->id]);
        $this->travelBack();
    }

    public function test_source_matching_ignores_tracking_but_preserves_product_query_parameters(): void
    {
        $attribute = $this->definition('Polarizado', 'boolean', false);
        $product = $this->product('SOURCE');
        $result = $this->proposal($attribute, $product);
        $result['proposal']['catalog_attributes'][0]['source_url'] .= '/?utm_source=search#details';
        $this->assertSame(1, $this->catalog->prepareForEditor($product, $result)['attribute_review']['accepted']);
        $result['proposal']['catalog_attributes'][0]['source_url'] = 'https://manufacturer.example/model?variant=other';
        $this->assertSame(0, $this->catalog->prepareForEditor($product, $result)['attribute_review']['accepted']);
    }

    public function test_product_update_skips_invalid_ai_rows_and_preserves_manual_drafts(): void
    {
        Schema::table('products', function (Blueprint $table) {
            foreach (['slug', 'highlights', 'stores', 'shipping_country_of_origin', 'shipping_hs_code'] as $column) $table->text($column)->nullable();
            $table->boolean('shipping_is_dangerous_goods')->default(false);
            $table->integer('updated_by')->nullable();
        });
        Schema::create('product_additional_categories', function (Blueprint $table) { $table->id(); $table->integer('product_id'); });
        $feed = \Mockery::mock(\App\Services\ProductFeedRefreshService::class);
        $feed->shouldReceive('markDirty')->zeroOrMoreTimes();
        $this->app->instance(\App\Services\ProductFeedRefreshService::class, $feed);
        $attribute = $this->definition('Polarizado', 'boolean', false);
        $product = $this->product('HTTP-PARTIAL');
        $row = $this->catalog->prepareForEditor($product, $this->proposal($attribute, $product))['attribute_review']['items'][0]['value'];
        $row['ai_proposal'] = 'invalid';
        $editor = User::factory()->create(['user_type' => User::TYPE_ADMIN_EDITOR]);
        $response = $this->actingAs($editor)->putJson(route('admin.products.update', $product), [
            'sku' => $product->sku, 'price' => 32, 'stock' => 7, 'catalog_values' => [$row],
        ])->assertOk()->assertJsonPath('success', true)->assertJsonCount(1, 'attribute_errors');
        $this->assertSame(route('admin.products.index'), $response->json('redirect'));
        $this->assertDatabaseHas('products', ['id' => $product->id, 'price' => 32, 'stock' => 7]);
        $this->assertDatabaseCount('product_attribute_values', 0);
        $response->assertSessionMissing('catalog_attribute_drafts')->assertSessionMissing('catalog_attribute_errors');

        $returnTo = route('admin.products.index', ['page' => 3]);
        $row = $this->catalog->prepareForEditor($product->fresh(), $this->proposal($attribute, $product))['attribute_review']['items'][0]['value'];
        $this->put(route('admin.products.update', $product), [
            'sku' => $product->sku, 'price' => 32, 'stock' => 7, 'size' => 'L', 'return_to' => $returnTo, 'catalog_values' => [$row],
        ])->assertRedirect($returnTo)->assertSessionMissing('catalog_attribute_errors');
        $this->assertDatabaseCount('product_attribute_values', 0);

        $this->put(route('admin.products.update', $product), [
            'sku' => $product->sku, 'price' => 32, 'stock' => 7,
            'catalog_values' => [['attribute_id' => $attribute->id, 'mode' => 'value', 'boolean' => 'invalid']],
        ])->assertSessionHas('catalog_attribute_drafts');
    }

    public function test_pending_option_proposal_cannot_replace_a_new_manual_decision(): void
    {
        $attribute = $this->definition('Material');
        $original = $this->catalog->saveOption($attribute, ['is_active' => true, 'translate' => $this->labels('Algodón')]);
        $product = $this->product('CONCURRENT-OPTION');
        $result = $this->newAttributeProposal($product, 'single');
        $result['proposal']['catalog_attributes'][0]['code'] = $attribute->code;
        $row = $this->catalog->prepareForEditor($product, $result)['attribute_review']['items'][0]['value'];
        $this->assign($product, $attribute, ['options' => [$original->id]]);
        $report = $this->catalog->saveEditorProduct($product, [$row], null);
        $this->assertSame(0, $report['saved']);
        $this->assertStringContainsString('cambió desde la investigación', $report['errors'][0]);
        $this->assertDatabaseCount('catalog_attribute_options', 1);
        $this->assertSame([$original->id], $this->catalog->effective($product)[$attribute->id]['options']);
        $this->assertDatabaseHas('product_attribute_values', ['product_id' => $product->id, 'source' => 'manual']);
    }

    public function test_expired_pending_definitions_remain_visible_for_discard_or_regeneration(): void
    {
        $product = $this->product('EXPIRED-DRAFT');
        $row = $this->catalog->prepareForEditor($product, $this->newAttributeProposal($product))['attribute_review']['items'][0]['value'];
        $this->travel(25)->hours();
        $this->assertTrue($this->catalog->editorDictionary($product, [$row])->contains('id', $row['attribute_id']));
        $report = $this->catalog->saveEditorProduct($product, [$row], null);
        $this->assertSame(0, $report['saved']);
        $this->assertCount(1, $report['errors']);
        $this->assertDatabaseCount('catalog_attributes', 0);
        $this->travelBack();
    }

    public function test_mismatched_ai_signature_cannot_silently_create_a_manual_definition(): void
    {
        $product = $this->product('FORGED-PROVENANCE');
        $row = $this->catalog->prepareForEditor($product, $this->newAttributeProposal($product))['attribute_review']['items'][0]['value'];
        $row['ai_proposal'] = 'forged';
        $report = $this->catalog->saveEditorProduct($product, [$row], null);
        $this->assertSame(0, $report['saved']);
        $this->assertDatabaseCount('catalog_attributes', 0);
        $this->assertDatabaseCount('product_attribute_values', 0);
    }

    public function test_ai_reuses_material_and_keeps_component_materials_distinct(): void
    {
        $product = $this->product('COMPACT');
        $material = $this->definition('Material', 'single');
        $proposal = $this->newAttributeProposal($product, 'single');
        $row = &$proposal['proposal']['catalog_attributes'][0];
        $row['code'] = 'material_principal';
        $row['new_definition']['labels'] = ['es'=>'Material principal','pt'=>'Material principal','en'=>'Main material'];
        $row['new_definition']['options'] = [['code'=>'lino','labels'=>['es'=>'Lino','pt'=>'Linho','en'=>'Linen']]];
        $row['option_codes'] = ['lino'];
        $item = $this->catalog->prepareForEditor($product, $proposal)['attribute_review']['items'][0];
        $this->assertSame($material->id, $item['value']['attribute_id']);
        $this->catalog->saveProduct($product, [$item['value']], null);
        $this->assertDatabaseCount('catalog_attributes', 1);
        $row['code'] = 'material_del_forro';
        $row['new_definition']['labels'] = ['es'=>'Material del forro','pt'=>'Material do forro','en'=>'Lining material'];
        $item = $this->catalog->prepareForEditor($product, $proposal)['attribute_review']['items'][0];
        $this->assertLessThan(0, $item['value']['attribute_id']);
    }

    public function test_review_section_renders_with_pending_errors_and_preserved_drafts(): void
    {
        $product = $this->product('RENDER');
        session()->flash('catalog_attribute_errors', ['Material: revisá la opción.']);
        session()->flash('catalog_attribute_drafts', []);
        $section = view('admin.catalog-attributes.product', ['item' => $product, 'errors' => new \Illuminate\Support\ViewErrorBag])->render();
        $this->assertStringContainsString('data-attribute-review', $section);
        $this->assertStringContainsString('El producto se guardó', $section);
        $this->assertStringContainsString('Material: revisá la opción.', $section);
        if ($path = getenv('SAX_ATTRIBUTE_REMAKE_HTML')) {
            $modal = view('admin.catalog-attributes.modal')->render();
            file_put_contents($path, '<!doctype html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="/bootstrap.min.css"><link rel="stylesheet" href="/css/admin.css"></head><body class="sax-admin-body"><main class="container p-3"><form id="productEditForm">'.$section.'</form></main>'.$modal.'<script src="/bootstrap.bundle.min.js"></script><script src="/js/catalog-attributes-admin.js"></script></body></html>');
        }
    }

    public function test_all_categories_are_enabled_and_seed_is_additive(): void
    {
        $category = DB::table('categories')->insertGetId(['name' => 'Ropa', 'slug' => 'ropa', 'ref_code' => '3']);
        $p = $this->product('OTHER');
        $p->category_id = $category;
        $this->assertTrue($this->catalog->enabledFor($p));
        $this->artisan('catalog:seed-optical-attributes')->assertSuccessful();
        $this->assertDatabaseCount('catalog_attributes', 15);
        $this->artisan('catalog:seed-optical-attributes')->assertSuccessful();
        $this->assertDatabaseCount('catalog_attributes', 15);
        $this->assertDatabaseCount('product_attribute_values', 0);
    }
}
