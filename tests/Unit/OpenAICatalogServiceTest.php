<?php

namespace Tests\Unit;

use App\Models\Product;
use App\Services\OpenAICatalogService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OpenAICatalogServiceTest extends TestCase
{
    public function test_it_generates_a_normalized_proposal_and_returns_web_sources(): void
    {
        config()->set('services.openai.api_key', 'test-key');
        config()->set('services.openai.base_url', 'https://api.openai.com/v1');
        config()->set('services.openai.model', 'gpt-5.6-luna');

        Http::fake([
            'api.openai.com/*' => Http::response([
                'status' => 'completed',
                'output' => [[
                    'type' => 'message',
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'editorial_summary' => 'Resumen',
                            'commercial_name' => ['pt_br' => 'marca produto', 'es' => 'ea7 emporio armani conjunto camiseta y short', 'en' => 'Emporio Armani EA7 T-shirt set'],
                            'descriptions' => ['pt_br' => str_repeat('Descrição factual. ', 8), 'es' => str_repeat('Descripción factual. ', 8), 'en' => str_repeat('Factual description. ', 8)],
                            'verified_attributes' => ['brand' => 'Marca'],
                            'suggested_attributes' => [],
                            'seo' => ['title_pt_br' => 'MARCA PRODUTO', 'meta_description_pt_br' => 'Produto', 'search_terms' => ['produto']],
                            'taxonomy_selection' => ['category_id' => 999, 'subcategory_id' => 999, 'childcategory_id' => 999, 'reason' => 'Sem evidência', 'confidence' => 'low'],
                            'taxonomy_suggestions' => [],
                            'additional_taxonomy_selections' => [],
                            'taxonomy_assessment' => [
                                'child_categories_reason' => 'La clasificación disponible es suficiente; no se justifica crear una categoría hija.',
                                'additional_categories_reason' => 'No hay otra ruta pertinente entre las categorías disponibles.',
                                'catalog_opportunities' => ['Una colaboración verificada podría organizarse como colección si se ofrece esa navegación.'],
                            ],
                            'missing_data' => [],
                            'warnings' => [],
                            'confidence' => 'medium',
                            'web_research' => [
                                'status' => 'matched',
                                'findings' => ['Coincidencia encontrada'],
                                'selected_source_urls' => [
                                    'https://brand.example/products/ref-123',
                                    'https://retailer.example/product',
                                    'https://distributor.example/item',
                                ],
                            ],
                        ], JSON_UNESCAPED_UNICODE),
                    ]],
                ], [
                    'type' => 'web_search_call',
                    'action' => ['sources' => [
                        ['title' => 'Fuente comercial', 'url' => 'https://retailer.example/product'],
                        ['title' => 'Fuente oficial', 'url' => 'https://brand.example/products/ref-123'],
                        ['title' => 'Fuente oficial duplicada', 'url' => 'https://brand.example/products/ref-123'],
                        ['title' => 'Distribuidor', 'url' => 'https://distributor.example/item'],
                        ['title' => 'Cuarta fuente', 'url' => 'https://fourth.example/item'],
                        ['title' => 'No válida', 'url' => 'javascript:alert(1)'],
                    ]],
                ]],
                'usage' => ['input_tokens' => 10, 'output_tokens' => 20],
            ]),
        ]);

        $product = Product::make([
            'sku' => 'SKU-1',
            'external_name' => 'Marca Produto REF-123 #U *BL1',
            'name' => 'Produto atual',
            'ref_code' => 'REF-123',
            'category_id' => null,
        ]);
        $product->setRelation('brand', null);
        $product->setRelation('category', null);
        $product->setRelation('subcategory', null);
        $product->setRelation('categoriasFilhas', null);

        $result = $this->serviceWithTaxonomy()->generateProductProposal($product);

        $this->assertSame('EA7 CONJUNTO CAMISETA Y SHORT', $result['proposal']['commercial_name']['es']);
        $this->assertSame('EA7 T-SHIRT SET', $result['proposal']['commercial_name']['en']);
        $this->assertSame('MARCA PRODUTO', $result['proposal']['commercial_name']['pt_br']);
        $this->assertSame(str_repeat('Descripción factual. ', 8), $result['proposal']['descriptions']['es']);
        $this->assertNull($result['proposal']['taxonomy_selection']['category_id']);
        $this->assertNull($result['proposal']['taxonomy_selection']['subcategory_id']);
        $this->assertSame([], $result['proposal']['taxonomy_suggestions']);
        $this->assertSame([], $result['proposal']['additional_taxonomy_selections']);
        $this->assertSame('La clasificación disponible es suficiente; no se justifica crear una categoría hija.', $result['proposal']['taxonomy_assessment']['child_categories_reason']);
        $this->assertSame('No hay otra ruta pertinente entre las categorías disponibles.', $result['proposal']['taxonomy_assessment']['additional_categories_reason']);
        $this->assertCount(1, $result['proposal']['taxonomy_assessment']['catalog_opportunities']);
        $this->assertSame('matched', $result['research']['status']);
        $this->assertSame([
            ['title' => 'Fuente oficial', 'url' => 'https://brand.example/products/ref-123'],
            ['title' => 'Fuente comercial', 'url' => 'https://retailer.example/product'],
            ['title' => 'Distribuidor', 'url' => 'https://distributor.example/item'],
        ], $result['research']['sources']);
        $this->assertCount(4, $result['research']['validation_sources']);
        $this->assertSame('https://fourth.example/item', $result['research']['validation_sources'][3]['url']);
        $this->assertSame(['input_tokens' => 10, 'output_tokens' => 20], $result['usage']);

        Http::assertSent(function ($request) {
            $body = $request->data();

            return $request->url() === 'https://api.openai.com/v1/responses'
                && $request->hasHeader('Authorization', 'Bearer test-key')
                && $body['model'] === 'gpt-5.6-luna'
                && $body['tools'][0]['type'] === 'web_search'
                && $body['tools'][0]['search_context_size'] === 'high'
                && $body['tool_choice'] === 'required'
                && $body['reasoning']['effort'] === 'low'
                && $body['text']['format']['type'] === 'json_schema'
                && $body['text']['format']['schema']['properties']['verified_attributes']['type'] === 'array'
                && in_array('category_id', $body['text']['format']['schema']['properties']['taxonomy_selection']['required'], true)
                && ! isset($body['text']['format']['schema']['properties']['short_description'])
                && $body['store'] === false;
        });

        $recordedRequest = Http::recorded()[0][0];
        $requestBody = $recordedRequest->data();
        $schema = $requestBody['text']['format']['schema'];
        $this->assertContains('taxonomy_assessment', $schema['required']);
        $this->assertArrayHasKey('new_definition', $schema['properties']['catalog_attributes']['items']['properties']);
        foreach (['MARCA + TIPO DE PRODUCTO + MODELO', 'category_id = 149',
            'MARCA + NOMBRE DE FRAGANCIA + CONCENTRACIÓN', 'los SKU, MPN, referencias de fabricante y códigos de catálogo',
            'denominación comercial distintiva', 'protected_ids', 'variant_match'] as $rule) {
            $this->assertStringContainsString($rule, $requestBody['instructions']);
        }
        $this->assertSame(['pt_br', 'es', 'en'], $schema['properties']['commercial_name']['required']);
        $this->assertSame(['pt_br', 'es', 'en'], $schema['properties']['descriptions']['required']);

        $this->assertSame(['child_categories_reason', 'additional_categories_reason', 'catalog_opportunities'], $schema['properties']['taxonomy_assessment']['required']);
        $this->assertStringContainsString('aunque las listas de sugerencias estén vacías', $requestBody['instructions']);

        $knownData = json_decode(str($requestBody['input'])->after("\n")->toString(), true);

        $this->assertStringContainsString('«SHORT» en commercial_name.es', $requestBody['instructions']);
        $this->assertStringContainsString('Nunca uses «pantalón corto» ni «pantalones cortos»', $requestBody['instructions']);
        $this->assertStringContainsString('entre 90 y 130 palabras en dos párrafos bien desarrollados', $requestBody['instructions']);
        $this->assertStringContainsString('tono cercano y seductor', $requestBody['instructions']);
        $this->assertStringContainsString('prefiere un texto más corto antes que repetir ideas', $requestBody['instructions']);
        $this->assertStringContainsString('Conserva números que formen parte del', $requestBody['instructions']);
        $this->assertStringContainsString('otra variante del mismo modelo', $requestBody['instructions']);
        $this->assertStringContainsString('actitud urbana', $requestBody['instructions']);
        $this->assertStringContainsString('texto final que verá el cliente', $requestBody['instructions']);
        $this->assertStringContainsString('para esta referencia', $requestBody['instructions']);
        $this->assertStringContainsString('URLs, enlaces, citas, referencias bibliográficas', $requestBody['instructions']);
        $this->assertStringContainsString('deben devolverse únicamente dentro de web_research', $requestBody['instructions']);
        $this->assertStringContainsString('nunca escribas una frase', $requestBody['instructions']);
        $this->assertStringContainsString('Solo los tres campos commercial_name', $requestBody['instructions']);
        $this->assertStringContainsString('Si solo hay un código técnico, omítelo', $requestBody['instructions']);
        $this->assertStringContainsString('No limites la investigación a tres páginas', $requestBody['instructions']);
        $this->assertStringContainsString('manufacturer_reference_candidates', $requestBody['instructions']);
        $this->assertStringNotContainsString('GTIN exacto', $requestBody['instructions']);
        $this->assertStringNotContainsString('puedes sugerir cómo combinar la pieza', $requestBody['instructions']);
        $this->assertStringContainsString('No sugieras combinaciones con otras prendas', $requestBody['instructions']);
        $this->assertStringContainsString('allowed_categories', $requestBody['instructions']);
        $this->assertSame(['REF-123'], $knownData['manufacturer_reference_candidates']);
        $this->assertSame(10, $knownData['taxonomy']['allowed_categories'][0]['id']);
        $this->assertSame(10, $knownData['taxonomy']['allowed_subcategories'][0]['category_id']);
        $this->assertArrayHasKey('perfumeria', $knownData['attribute_research_checklist']);
        $this->assertStringNotContainsString('No crees atributos ni opciones.', $requestBody['instructions']);
        $this->assertStringContainsString('no limita la investigación', $requestBody['instructions']);
        $this->assertArrayNotHasKey('gtin', $knownData);
        $this->assertArrayNotHasKey('mpn', $knownData);
    }

    public function test_it_continues_with_internal_data_when_web_research_finds_nothing(): void
    {
        config()->set('services.openai.api_key', 'test-key');
        Http::fake(['api.openai.com/*' => Http::response([
            'status' => 'completed',
            'output' => [[
                'type' => 'message',
                'content' => [[
                    'type' => 'output_text',
                    'text' => json_encode([
                        'editorial_summary' => '', 'commercial_name' => ['pt_br' => 'EA7 EMPORIO ARMANI CONJUNTO DE CAMISETA E BERMUDA', 'es' => 'EMPORIO ARMANI CAMISETA', 'en' => 'A'],
                        'descriptions' => ['pt_br' => 'A', 'es' => 'A', 'en' => 'A'],
                        'verified_attributes' => [], 'suggested_attributes' => [], 'seo' => ['title_pt_br' => '', 'meta_description_pt_br' => '', 'search_terms' => []],
                        'taxonomy_selection' => ['category_id' => null, 'subcategory_id' => null, 'childcategory_id' => null, 'reason' => '', 'confidence' => 'low'],
                        'missing_data' => [], 'warnings' => [], 'confidence' => 'low', 'web_research' => ['status' => 'not_found', 'findings' => [], 'selected_source_urls' => []],
                    ], JSON_UNESCAPED_UNICODE),
                ]],
            ]],
        ])]);

        $product = Product::make(['external_name' => 'Produto', 'category_id' => null]);
        $product->setRelation('brand', null)->setRelation('category', null)->setRelation('subcategory', null)->setRelation('categoriasFilhas', null);
        $result = $this->serviceWithTaxonomy()->generateProductProposal($product);

        $this->assertSame('EA7 CONJUNTO DE CAMISETA E BERMUDA', $result['proposal']['commercial_name']['pt_br']);
        $this->assertSame('EMPORIO ARMANI CAMISETA', $result['proposal']['commercial_name']['es']);
        $this->assertSame('not_found', $result['research']['status']);
        $this->assertNotEmpty($result['research']['warning']);
        $this->assertSame([], $result['research']['sources']);
    }

    public function test_optical_names_keep_the_full_brand_and_official_model_in_all_languages(): void
    {
        config()->set('services.openai.api_key', 'test-key');
        $names = array_fill_keys(['pt_br', 'es', 'en'], 'EA7 EMPORIO ARMANI EA1234');
        Http::fake(['api.openai.com/*' => Http::response([
            'status' => 'completed',
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text',
                'text' => json_encode(['commercial_name' => $names, 'descriptions' => array_fill_keys(array_keys($names), 'Texto')]),
            ]]]],
        ])]);
        $product = Product::make(['external_name' => 'EA1234', 'category_id' => 149]);
        $product->setRelation('brand', null)->setRelation('category', null)->setRelation('subcategory', null)->setRelation('categoriasFilhas', null);
        $result = $this->serviceWithTaxonomy()->generateProductProposal($product);
        $this->assertSame($names, $result['proposal']['commercial_name']);
        $instructions = Http::recorded()[0][0]['instructions'];
        $this->assertStringContainsString('mantén MARCA + MODELO', $instructions);
        $this->assertStringContainsString('Una referencia oficial verificada', $instructions);
    }

    public function test_legacy_description_endpoint_reuses_the_unified_generation(): void
    {
        config()->set('services.openai.api_key', 'test-key');
        config()->set('services.openai.base_url', 'https://api.openai.com/v1');
        Http::fake(['api.openai.com/*' => Http::response([
            'status' => 'completed',
            'output' => [[
                'type' => 'message',
                'content' => [[
                    'type' => 'output_text',
                    'text' => json_encode(['commercial_name' => ['pt_br' => 'MARCA REF-123', 'es' => 'MARCA REF-123', 'en' => 'MARCA REF-123'], 'descriptions' => [
                        'pt_br' => 'Descrição factual.',
                        'es' => 'Descripción factual.',
                        'en' => 'Factual description.',
                    ], 'source_urls' => []]),
                ]],
            ]],
        ])]);

        $product = Product::make([
            'external_name' => 'Marca REF-123 *AZUL #58',
            'name' => 'Nome existente',
            'material' => 'Acetato',
        ]);
        $product->setRelation('brand', new \App\Models\Brand(['name' => 'Marca']));
        $product->setRelation('category', new \App\Models\Category(['name' => 'Óculos']));
        $product->setRelation('subcategory', null);
        $product->setRelation('categoriasFilhas', null);

        $result = $this->serviceWithTaxonomy()->generateDescriptionOnly($product);

        $this->assertSame('Descrição factual.', $result['descriptions']['pt_br']);
        $this->assertSame('Nome existente', $product->name);
        Http::assertSentCount(1);
        $request = Http::recorded()[0][0];
        $body = $request->data();
        $knownData = json_decode(str($body['input'])->after("\n")->toString(), true);

        $this->assertSame('https://api.openai.com/v1/responses', $request->url());
        $this->assertSame('required', $body['tool_choice']);
        $this->assertSame('web_search', $body['tools'][0]['type']);
        $this->assertContains('commercial_name', $body['text']['format']['schema']['required']);
        $this->assertContains('catalog_attributes', $body['text']['format']['schema']['required']);
        $this->assertSame(['pt_br', 'es', 'en'], $body['text']['format']['schema']['properties']['descriptions']['required']);
        $this->assertSame('Marca', $knownData['brand']);
        $this->assertSame(['REF-123'], $knownData['manufacturer_reference_candidates']);
        $this->assertArrayHasKey('taxonomy', $knownData);
        $this->assertArrayHasKey('current_description', $knownData);
        $this->assertArrayNotHasKey('size', $knownData);
        $this->assertArrayHasKey('color', $knownData);
    }

    public function test_incomplete_translations_are_rejected_without_mutating_the_product(): void
    {
        config()->set('services.openai.api_key', 'test-key');
        Http::fake(['api.openai.com/*' => Http::response([
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text',
                'text' => json_encode(['commercial_name' => ['pt_br' => 'MARCA', 'es' => 'MARCA', 'en' => 'MARCA'],
                    'descriptions' => ['pt_br' => 'Descrição', 'es' => 'Descripción', 'en' => '']]),
            ]]]],
        ])]);
        $product = Product::make(['name' => 'Original']);
        $product->setRelation('brand', null)->setRelation('category', null)->setRelation('subcategory', null)->setRelation('categoriasFilhas', null);
        try {
            $this->serviceWithTaxonomy()->generateProductProposal($product);
            $this->fail('An incomplete translation must not reach the form.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('tres idiomas', $error->getMessage());
            $this->assertSame('Original', $product->name);
            Http::assertSentCount(1);
        }
    }

    /** @dataProvider incompleteResponseReasons */
    public function test_incomplete_responses_explain_the_reason_and_only_retry_token_exhaustion(string $reason, string $message): void
    {
        config(['services.openai.api_key' => 'test-key', 'services.openai.max_output_tokens' => 12000]);
        Http::preventStrayRequests();
        Http::fake(['api.openai.com/*' => Http::response([
            'status' => 'incomplete', 'incomplete_details' => ['reason' => $reason],
            'max_output_tokens' => 12000, 'usage' => ['output_tokens' => 12000],
        ])]);
        $product = Product::make(['name' => 'Original']);
        $product->setRelation('brand', null)->setRelation('category', null)
            ->setRelation('subcategory', null)->setRelation('categoriasFilhas', null);

        try {
            $this->serviceWithTaxonomy()->generateProductProposal($product);
            $this->fail('An incomplete response must not be applied.');
        } catch (\RuntimeException $error) {
            $this->assertSame($message, $error->getMessage());
            $this->assertSame('Original', $product->name);
        }
        Http::assertSentCount($reason === 'max_output_tokens' ? 3 : 1);
        Http::assertSent(fn ($request) => $request['max_output_tokens'] === 12000);
    }

    public static function incompleteResponseReasons(): array
    {
        return [
            ['max_output_tokens', 'La IA alcanzó el límite de generación antes de completar la propuesta.'],
            ['content_filter', 'La IA no pudo completar la propuesta por un filtro de contenido.'],
            ['unknown', 'La IA devolvió una respuesta incompleta.'],
        ];
    }

    private function serviceWithTaxonomy(): OpenAICatalogService
    {
        $taxonomy = $this->taxonomy();
        $service = \Mockery::mock(OpenAICatalogService::class)->makePartial()->shouldAllowMockingProtectedMethods();
        $service->shouldReceive('loadActiveTaxonomy')->andReturn($taxonomy);

        return $service;
    }

    private function taxonomy(): array
    {
        $category = new \App\Models\Category(['name' => 'Calçados', 'slug' => 'calcados']);
        $category->id = 10;
        $subcategory = new \App\Models\Subcategory(['name' => 'Tênis', 'slug' => 'tenis', 'category_id' => 10]);
        $subcategory->id = 20;
        $childCategory = new \App\Models\CategoriasFilhas([
            'name' => 'Tênis casuais',
            'slug' => 'tenis-casuais',
            'category_id' => 10,
            'subcategory_id' => 20,
        ]);
        $childCategory->id = 30;

        return [
            'categories' => collect([$category]),
            'subcategories' => collect([$subcategory]),
            'child_categories' => collect([$childCategory]),
        ];
    }
}
