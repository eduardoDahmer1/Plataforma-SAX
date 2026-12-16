<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductTranslation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProductStorefrontNameTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        Schema::create('product_translations', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('product_id');
            $table->string('locale');
            $table->string('name')->nullable();
        });
    }

    private function product(array $translations = []): Product
    {
        $product = new Product(['name' => 'VINHO ANGÉLICA ZAPATA', 'external_name' => 'ANGELICA ZAPATA VINO']);
        $product->id = 123;
        $product->setRelation('translations', collect($translations)->map(
            fn ($name, $locale) => new ProductTranslation(['locale' => $locale, 'name' => $name])
        )->values());

        return $product;
    }

    public function test_spanish_name_is_used_even_when_it_matches_the_supplier_name(): void
    {
        app()->setLocale('es');
        $this->assertSame('ANGELICA ZAPATA VINO', $this->product(['es' => 'ANGELICA ZAPATA VINO'])->storefrontName());
        $this->assertSame('Vino Angélica Zapata', $this->product(['es' => 'Vino Angélica Zapata'])->storefrontName());
    }

    public function test_missing_or_blank_spanish_keeps_the_existing_commercial_fallback(): void
    {
        $this->assertSame('VINHO ANGÉLICA ZAPATA', $this->product()->storefrontName('es'));
        $this->assertSame('VINHO ANGÉLICA ZAPATA', $this->product(['es' => '  '])->storefrontName('es'));
    }

    public function test_portuguese_and_english_keep_their_existing_behavior(): void
    {
        $product = $this->product(['es' => 'ANGELICA ZAPATA VINO', 'en' => 'Angélica Zapata wine']);
        $this->assertSame('VINHO ANGÉLICA ZAPATA', $product->storefrontName('pt_BR'));
        $this->assertSame('Angélica Zapata wine', $product->storefrontName('en'));
        $this->assertSame('VINHO ANGÉLICA ZAPATA', $this->product(['en' => 'ANGELICA ZAPATA VINO'])->storefrontName('en'));
    }

    public function test_spanish_is_loaded_when_a_cached_product_only_has_another_locale(): void
    {
        DB::table('product_translations')->insert(['product_id' => 123, 'locale' => 'es', 'name' => 'ANGELICA ZAPATA VINO']);
        $this->assertSame('ANGELICA ZAPATA VINO', $this->product(['en' => 'Angélica Zapata wine'])->storefrontName('es'));
    }
}
