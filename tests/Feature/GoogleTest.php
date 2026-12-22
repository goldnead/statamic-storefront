<?php

namespace Goldnead\StatamicStorefront\Tests\Feature;

use Goldnead\StatamicPayments\Support\Catalogue;
use Goldnead\StatamicProducts\Models\Product;
use Goldnead\StatamicStorefront\Google\ProductPages;
use Goldnead\StatamicStorefront\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Statamic\Events\EntryBlueprintFound;
use Statamic\Facades\Antlers;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;

class GoogleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadMigrationsFrom(__DIR__.'/../../vendor/goldnead/statamic-products/database/migrations');
        config(['storefront.catalogue.collection' => 'goods', 'storefront.feed.enabled' => true, 'storefront.shop_name' => 'A & B']);
        Collection::make('goods')->routes('/shop/{slug}')->save();
    }

    protected function tearDown(): void
    {
        Catalogue::forgetResolvers();
        parent::tearDown();
    }

    private function product(string $handle, bool $published = true, array $images = ['a.jpg'], string $type = 'physical'): Product
    {
        Entry::make()->collection('goods')->slug($handle)->published($published)->data([
            'product' => $handle, 'images' => $images, 'description' => '<b>Öl &amp; Tee</b> '.str_repeat('ü', 5100),
        ])->save();

        return Product::create(compact('handle', 'type') + ['name' => 'A & </script>', 'amount_cent' => 1990, 'digital' => $type === 'download', 'stock' => 0]);
    }

    private function structured(string $handle, string $params = ''): array
    {
        $script = (string) Antlers::parse('{{ shop:structured_data handle="'.$handle.'" '.$params.' }}', trusted: true);
        $this->assertSame(1, substr_count($script, '</script>'));
        $this->assertStringStartsWith('<script type="application/ld+json">', $script);

        return json_decode(strip_tags($script), true, flags: JSON_THROW_ON_ERROR);
    }

    public function test_product_escaping_stock_shipping_and_preorder(): void
    {
        $this->product('cd');
        $data = $this->structured('cd');
        $this->assertSame('Product', $data['@type']);
        $this->assertSame('A & </script>', $data['name']);
        $this->assertSame(5000, mb_strlen($data['description']));
        $this->assertStringStartsWith('Öl & Tee ', $data['description']);
        $this->assertSame(url('/shop/cd'), $data['offers']['url']);
        $this->assertSame('19.90', $data['offers']['price']);
        $this->assertSame('https://schema.org/OutOfStock', $data['offers']['availability']);
        $this->assertSame('4.90', $data['offers']['shippingDetails']['shippingRate']['value']);
        config(['storefront.shipping.zones.de' => []]);
        $offer = $this->structured('cd', 'preorder="true"')['offers'];
        $this->assertSame('https://schema.org/PreOrder', $offer['availability']);
        $this->assertArrayNotHasKey('shippingDetails', $offer);
    }

    public function test_download_only_in_json(): void
    {
        $this->product('pdf', type: 'download');
        $offer = $this->structured('pdf')['offers'];
        $this->assertSame('https://schema.org/InStock', $offer['availability']);
        $this->assertArrayNotHasKey('shippingDetails', $offer);
        $this->get('/shop-feed.xml')->assertOk()->assertDontSee('<item>', false);
    }

    public function test_variants_xml_cache_and_query_count(): void
    {
        foreach (['shirt', 'hat'] as $handle) {
            $product = $this->product($handle, images: array_map(fn ($i) => "$i.jpg", range(1, 15)));
            foreach (['S', 'M'] as $i => $size) {
                $product->variants()->create(['sku' => $handle.$size, 'options' => ['Größe' => $size, 'Color' => 'Blue'], 'stock' => $i, 'amount_cent' => $i ? 5000 : 1990]);
            }
        }
        $group = $this->structured('shirt');
        $this->assertSame('ProductGroup', $group['@type']);
        $this->assertEqualsCanonicalizing(['https://schema.org/size', 'https://schema.org/color'], $group['variesBy']);
        $this->assertSame('shirtS', $group['hasVariant'][0]['sku']);
        $this->assertSame('0.00', $group['hasVariant'][1]['offers']['shippingDetails']['shippingRate']['value']);
        $entries = Entry::query();
        Entry::partialMock();
        Entry::shouldReceive('query')->once()->andReturn($entries);
        DB::enableQueryLog();
        $xml = simplexml_load_string($this->get('/shop-feed.xml')->assertOk()->getContent());
        $this->assertSame('2.0', (string) $xml['version']);
        $this->assertCount(4, $xml->channel->item);
        $g = $xml->channel->item[0]->children('http://base.google.com/ns/1.0');
        $this->assertSame('A & B', (string) $g->brand);
        $this->assertSame('19.90 EUR', (string) $g->price);
        $this->assertSame('out_of_stock', (string) $g->availability);
        $this->assertSame('shirt', (string) $g->item_group_id);
        $this->assertSame('shirtS', (string) $g->id);
        $this->assertSame('A & </script> (Blue, S)', (string) $g->title);
        $this->assertSame('no', (string) $g->identifier_exists);
        $this->assertSame('new', (string) $g->condition);
        $this->assertSame('S', (string) $g->size);
        $this->assertSame('Blue', (string) $g->color);
        $this->assertSame('DE', (string) $g->shipping->country);
        $this->assertCount(10, $g->additional_image_link);
        $this->get('/shop-feed.xml')->assertOk();
        foreach (['products', 'product_variants'] as $table) {
            $this->assertCount(1, collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'from "'.$table.'"')));
        }
    }

    public function test_drafts_and_missing_images_are_reported(): void
    {
        $this->product('draft', false);
        $this->product('empty', images: []);
        $this->get('/shop-feed.xml')->assertOk()->assertDontSee('<item>', false);
        $this->assertSame('', (string) Antlers::parse('{{ shop:structured_data handle="draft" }}', trusted: true));
        $this->artisan('storefront:feed-check')->expectsOutputToContain('draft  '.__('storefront::feed.page'))->expectsOutputToContain('empty  '.__('storefront::feed.image'))->assertFailed();
    }

    public function test_disabled_or_unconfigured_feed_returns_404(): void
    {
        config(['storefront.feed.enabled' => false]);
        $this->get('/shop-feed.xml')->assertNotFound();
        config(['storefront.feed.enabled' => true, 'storefront.catalogue.collection' => null]);
        $this->get('/shop-feed.xml')->assertNotFound();
    }

    public function test_brand_reader_isolates_cached_feeds(): void
    {
        $manager = new class
        {
            public ?int $id = 1;

            public function multiBrandEnabled(): bool
            {
                return true;
            }

            public function hasCurrent(): bool
            {
                return $this->id !== null;
            }

            public function currentId(): ?int
            {
                return $this->id;
            }
        };
        app()->instance('brand-context', $manager);
        $this->product('alpha');
        $manager->id = 2;
        $this->product('beta');
        $this->get('/shop-feed.xml')->assertOk()->assertSee('beta')->assertDontSee('alpha');
        $manager->id = 1;
        $this->get('/shop-feed.xml')->assertOk()->assertSee('alpha')->assertDontSee('beta');
        $manager->id = null;
        $this->artisan('storefront:feed-check')->expectsOutputToContain(__('storefront::feed.brand'))->assertFailed();
        $this->get('/shop-feed.xml')->assertOk()->assertDontSee('<item>', false);
    }

    public function test_site_and_asset_urls(): void
    {
        config(['statamic.editions.pro' => true, 'statamic.system.multisite' => true, 'filesystems.disks.photos' => [
            'driver' => 'local', 'root' => storage_path('app/public'), 'url' => 'https://img.example.org',
        ]]);
        Site::setSites(['default' => ['url' => '/', 'locale' => 'en_US'], 'de' => ['url' => '/de/', 'locale' => 'de_DE']]);
        Site::setCurrent('default');
        AssetContainer::make('covers')->disk('photos')->save();
        Collection::findByHandle('goods')->sites(['default', 'de'])->save();
        Event::listen(EntryBlueprintFound::class, function ($event) {
            $event->blueprint->ensureField('images', ['type' => 'assets', 'container' => 'covers']);
        });
        $this->product('cd', images: ['music.jpg']);
        $this->get('/shop-feed.xml')->assertOk()->assertSee('https://img.example.org/music.jpg');
        Site::setCurrent('de');
        $this->get('/shop-feed.xml')->assertOk()->assertDontSee('<item>', false);
    }

    public function test_feed_sanitizes_xml_and_invalid_utf8(): void
    {
        config(['storefront.shop_name' => "A\x01B\xffC\u{ffff}🌿"]);
        $this->product('cd')->update(['name' => "X\x00Y\x0bZ"]);
        $xml = simplexml_load_string($this->get('/shop-feed.xml')->assertOk()->getContent());
        $this->assertSame('AB'.mb_scrub("\xff", 'UTF-8').'C🌿', (string) $xml->channel->title);
        $g = $xml->channel->item->children('http://base.google.com/ns/1.0');
        $this->assertSame('XYZ', (string) $g->title);
        $this->assertSame('AB'.mb_scrub("\xff", 'UTF-8').'C🌿', (string) $g->brand);
    }

    public function test_variant_links_and_selection(): void
    {
        $product = $this->product('tee');
        foreach (['small', 'large'] as $i => $sku) {
            $product->variants()->create(['sku' => $sku, 'options' => ['size' => $sku], 'stock' => $i]);
        }
        $form = function ($sku) {
            request()->merge(['variant' => $sku]);

            return (string) Antlers::parse('{{ shop:add_form handle="tee" }}', trusted: true);
        };
        $this->assertStringContainsString('value="large" selected', $form('large'));
        $this->assertStringNotContainsString('selected', $form('small'));
        $this->assertStringNotContainsString('selected', $form('other'));
        $this->assertSame(url('/shop/tee').'?variant=large', $this->structured('tee')['hasVariant'][1]['offers']['url']);
        $this->get('/shop-feed.xml')->assertOk()->assertSee('/shop/tee?variant=small');
        $this->assertSame('https://shop.test/p?a=b&variant=a%2Bb#top', ProductPages::variantUrl('https://shop.test/p?a=b#top', 'a+b'));
    }

    public function test_feed_check_checks_disk_and_container_only_in_command(): void
    {
        $disk = Storage::fake('public', ['url' => 'https://img.test']);
        AssetContainer::make('covers')->disk('public')->save();
        $this->product('disc', images: ['a.jpg', 'b.jpg']);
        $this->product('book', images: ['covers::cover.jpg']);
        $disk->put('a.jpg', 'a');
        $this->get('/shop-feed.xml')->assertOk()->assertSee('b.jpg')->assertSee('cover.jpg');
        $this->artisan('storefront:feed-check')->expectsOutputToContain('disc  '.__('storefront::feed.file'))
            ->expectsOutputToContain('book  '.__('storefront::feed.file'))->assertFailed();
        $disk->put('b.jpg', 'b');
        $disk->put('cover.jpg', 'c');
        $this->artisan('storefront:feed-check')->assertSuccessful();
    }
}
