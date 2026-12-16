<?php

namespace Tests\Unit;

use App\Support\CountrySupport;
use App\Support\CountryCallingCodes;
use PHPUnit\Framework\TestCase;

class CountrySupportTest extends TestCase
{
    public function test_it_resolves_worldwide_calling_codes(): void
    {
        $this->assertSame('55', CountryCallingCodes::for('BR'));
        $this->assertSame('595', CountryCallingCodes::for('py'));
        $this->assertSame('54', CountryCallingCodes::for('AR'));
        $this->assertSame('1', CountryCallingCodes::for('US'));
        $this->assertSame('81', CountryCallingCodes::for('JP'));
        $this->assertSame('', CountryCallingCodes::for('invalid'));
    }

    public function test_preserves_legacy_brazil_and_paraguay_values(): void
    {
        $this->assertSame('brasil', CountrySupport::normalizeForStorage('BR'));
        $this->assertSame('paraguai', CountrySupport::normalizeForStorage('Paraguay'));
        $this->assertSame('BR', CountrySupport::iso2('brasil'));
        $this->assertSame('PY', CountrySupport::iso2('paraguai'));
    }

    public function test_worldwide_iso_countries_are_routed_to_dhl(): void
    {
        $this->assertSame('US', CountrySupport::normalizeForStorage('us'));
        $this->assertSame('DE', CountrySupport::normalizeForStorage('DE'));
        $this->assertTrue(CountrySupport::usesDhl('US'));
        $this->assertSame('dhl', CountrySupport::shippingProvider('DE'));
    }

    public function test_brazil_uses_dhl_and_paraguay_keeps_local_shipping(): void
    {
        $this->assertTrue(CountrySupport::usesDhl('brasil'));
        $this->assertSame('dhl', CountrySupport::shippingProvider('BR'));
        $this->assertFalse(CountrySupport::usesDhl('paraguai'));
        $this->assertSame('local_py', CountrySupport::shippingProvider('PY'));
    }

    public function test_non_country_icu_regions_are_rejected(): void
    {
        $this->assertFalse(CountrySupport::isSupported('EU'));
        $this->assertFalse(CountrySupport::isSupported('ZZ'));
        $this->assertSame('', CountrySupport::normalizeForStorage('invalido'));
    }
    public function test_country_names_follow_the_requested_language(): void
    {
        foreach (['es' => 'Paraguay', 'pt_BR' => 'Paraguai', 'en' => 'Paraguay'] as $locale => $name) {
            foreach (['paraguai', 'Paraguay', 'py', 'PRY', ' PARAGUAI '] as $legacy) {
                $this->assertSame($name, CountrySupport::name($legacy, $locale));
            }
        }
        $this->assertSame('Alemania', CountrySupport::name('DE', 'es'));
        $this->assertSame('Alemanha', CountrySupport::name('DE', 'pt_BR'));
        $this->assertSame('Germany', CountrySupport::name('DE', 'en'));
        $this->assertSame('', CountrySupport::name(null, 'es'));
    }

    public function test_legacy_localized_names_resolve_without_rewriting_country_identifiers(): void
    {
        foreach (['alemania', 'Alemanha', ' Germany '] as $legacy) {
            $this->assertSame('DE', CountrySupport::normalizeForStorage($legacy));
            $this->assertSame('Germany', CountrySupport::name($legacy, 'en'));
        }
        $this->assertSame('US', CountrySupport::normalizeForStorage('Estados Unidos'));
        $this->assertSame('brasil', CountrySupport::normalizeForStorage('Brazil'));
    }

    public function test_all_country_options_have_localized_names_and_stable_values(): void
    {
        $values = [];
        foreach (['es', 'pt_BR', 'en'] as $locale) {
            $countries = CountrySupport::countries($locale);
            $this->assertCount(249, $countries);
            foreach ($countries as $country) {
                $this->assertNotEmpty($country['name']);
                $this->assertSame($country['iso2'], CountrySupport::iso2($country['value']));
                $this->assertSame($country['name'], CountrySupport::name($country['value'], $locale));
                $values[$locale][$country['iso2']] = $country['value'];
            }
            ksort($values[$locale]);
        }
        $this->assertSame($values['es'], $values['pt_BR']);
        $this->assertSame($values['es'], $values['en']);
    }
}
