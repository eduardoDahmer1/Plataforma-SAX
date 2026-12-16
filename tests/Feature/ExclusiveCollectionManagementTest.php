<?php

namespace Tests\Feature;

use App\Models\Generalsetting;
use App\Services\OpticalNavigationService;
use App\Services\StorefrontLayoutService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class ExclusiveCollectionManagementTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'cache.default' => 'array']);
        DB::purge('sqlite');
        $this->withoutMiddleware();

        Schema::create('generalsettings', function (Blueprint $table) {
            $table->id();
            $table->string('site_name')->nullable();
            $table->string('storefront_layout')->nullable();
            $table->json('home_sections')->nullable();
            $table->boolean('show_highlight_lancamentos')->default(true);
            $table->boolean('show_highlight_famosos')->default(true);
            $table->boolean('show_highlight_destaque')->default(true);
            $table->timestamps();
        });
        Schema::create('attributes', function (Blueprint $table) {
            $table->id();
            $table->string('banner9')->nullable();
            $table->string('banner9_link')->nullable();
            $table->timestamps();
        });
        Generalsetting::create(['site_name' => 'SAX', 'home_sections' => [
            'exclusive_collection' => ['enabled' => true, 'position' => 4, 'optical_item_keys' => ['category:12']],
            'newsletter' => ['enabled' => false, 'position' => 9],
        ]]);
        DB::table('attributes')->insert(['id' => 1, 'banner9' => 'editorial.webp', 'banner9_link' => '/old']);
    }

    private function payload(): array
    {
        $content = [];
        foreach (['pt', 'es', 'en'] as $language) {
            $content[$language] = [
                'eyebrow' => '', 'title' => "Título {$language}",
                'description' => "Descrição {$language}", 'button_text' => "Comprar {$language}",
            ];
        }

        return ['enabled' => 0, 'content' => $content, 'banner9_link' => '/nova-colecao'];
    }

    public function test_banner_editor_saves_all_languages_without_losing_order_media_or_other_sections(): void
    {
        Cache::put('general_settings', 'stale');
        $this->put(route('admin.banners.exclusive-collection.update'), $this->payload())
            ->assertSessionHasNoErrors()->assertRedirect(route('admin.banners.index').'#card-banner9');

        $sections = Generalsetting::first()->home_sections;
        $this->assertFalse($sections['exclusive_collection']['enabled']);
        $this->assertSame(4, $sections['exclusive_collection']['position']);
        $this->assertSame(['category:12'], $sections['exclusive_collection']['optical_item_keys']);
        $this->assertFalse($sections['newsletter']['enabled']);
        foreach (['pt_BR' => 'pt', 'es' => 'es', 'en' => 'en'] as $locale => $language) {
            $content = Generalsetting::contentForLocale(Generalsetting::first()->resolvedHomeSections()['exclusive_collection'], $locale);
            $this->assertSame("Título {$language}", $content['title']);
            $this->assertSame("Comprar {$language}", $content['button_text']);
            $this->assertSame('', $content['eyebrow']);
        }
        $this->assertDatabaseHas('attributes', ['id' => 1, 'banner9' => 'editorial.webp', 'banner9_link' => '/nova-colecao']);
        $this->assertNull(Cache::get('general_settings'));
    }

    public function test_link_can_be_changed_and_removed_without_resubmitting_the_campaign(): void
    {
        $route = route('admin.banners.exclusive-collection.update');
        $sections = Generalsetting::first()->home_sections;
        Cache::put('global_attributes_db', 'old');

        foreach (['/search?search=golden goose' => '/search?search=golden%20goose',
            'https://example.org/new?x=1&y=2' => 'https://example.org/new?x=1&y=2', '' => ''] as $input => $expected) {
            $this->putJson($route, ['link_only' => true, 'banner9_link' => $input])
                ->assertOk()->assertJsonPath('link', $expected);
            $this->assertDatabaseHas('attributes', ['id' => 1, 'banner9' => 'editorial.webp', 'banner9_link' => $expected]);
        }

        $this->assertNull(Cache::get('global_attributes_db'));
        $this->assertSame($sections, Generalsetting::first()->home_sections);
        $this->putJson($route, ['link_only' => true])->assertJsonValidationErrors('banner9_link');
        $this->putJson($route, ['link_only' => true, 'banner9_link' => '//evil.example'])
            ->assertJsonValidationErrors('banner9_link');
    }

    public function test_invalid_or_incomplete_content_does_not_change_the_saved_configuration(): void
    {
        foreach (['javascript:alert(1)', '//external.example', '/\\external.example'] as $url) {
            $payload = $this->payload();
            $payload['banner9_link'] = $url;
            $this->putJson(route('admin.banners.exclusive-collection.update'), $payload)
                ->assertUnprocessable()->assertJsonValidationErrors('banner9_link');
        }
        $payload = $this->payload();
        unset($payload['content']['es']);
        $this->putJson(route('admin.banners.exclusive-collection.update'), $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('content.es');
        $this->assertDatabaseHas('attributes', ['id' => 1, 'banner9_link' => '/old']);
        $this->assertTrue(Generalsetting::first()->resolvedHomeSections()['exclusive_collection']['enabled']);
    }

    public function test_saving_home_order_preserves_the_new_editorial_content_and_visibility(): void
    {
        $this->put(route('admin.banners.exclusive-collection.update'), $this->payload())->assertSessionHasNoErrors();
        $layouts = Mockery::mock(StorefrontLayoutService::class);
        $layouts->shouldReceive('availableLayouts')->andReturn(['sax' => []]);
        $layouts->shouldReceive('clear')->once();
        $this->app->instance(StorefrontLayoutService::class, $layouts);
        $navigation = Mockery::mock(OpticalNavigationService::class);
        $navigation->shouldReceive('items')->andReturn(collect([['type' => 'category', 'id' => 12]]));
        $this->app->instance(OpticalNavigationService::class, $navigation);

        $sections = collect(Generalsetting::defaultHomeSections())->map(fn ($section, $key) => [
            'key' => $key, 'position' => $section['position'], 'enabled' => true, 'content' => $section['content'],
        ])->all();
        $this->patch(route('admin.sections_home.update'), ['storefront_layout' => 'sax', 'sections' => $sections])
            ->assertSessionHasNoErrors()->assertRedirect();
        $section = Generalsetting::first()->resolvedHomeSections()['exclusive_collection'];
        $this->assertFalse($section['enabled']);
        $this->assertSame('Comprar es', $section['content']['es']['button_text']);
        $this->assertSame('Título es', $section['content']['es']['title']);
    }

    public function test_editorial_renders_one_action_and_hides_empty_optional_fields(): void
    {
        $this->app['events']->forget('composing: *');
        $data = ['sectionContent' => $this->payload()['content']['es'], 'banner9' => 'editorial.webp', 'banner9_link' => '/nova-colecao'];
        $html = view('home-components.exclusive-collection', $data)->render();
        $this->assertSame(1, substr_count($html, 'exclusive-btn--dark'));
        $this->assertSame(2, substr_count($html, 'href="/nova-colecao"'));
        $this->assertStringContainsString('Título es', $html);
        $this->assertStringNotContainsString('exclusive-eyebrow', $html);
        $this->assertStringNotContainsString('exclusive-tags', $html);
        $this->assertStringNotContainsString('exclusive-note', $html);
        $this->assertStringNotContainsString('exclusive-btn--ghost', $html);
        $data['banner9_link'] = '';
        $this->assertStringNotContainsString('exclusive-actions', view('home-components.exclusive-collection', $data)->render());
    }
    public function test_banner_editor_exposes_existing_translated_content_and_all_new_fields(): void
    {
        $this->app['events']->forget('composing: *');
        $section = Generalsetting::first()->resolvedHomeSections()['exclusive_collection'];
        $html = view('admin.partials.exclusive_collection_editor', [
            'exclusiveSection' => $section, 'img' => ['link' => '/old'],
            'errors' => new \Illuminate\Support\ViewErrorBag(),
        ])->render();
        foreach (['pt', 'es', 'en'] as $language) {
            foreach (['eyebrow', 'title', 'description', 'button_text'] as $field) {
                $this->assertStringContainsString("name=\"content[{$language}][{$field}]\"", $html);
            }
        }
        $this->assertStringContainsString('name="enabled"', $html);
        $this->assertStringContainsString('name="banner9_link"', $html);
        $this->assertStringContainsString('Colección exclusiva', $html);
    }

}
