<?php

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AnalyticsConsentTest extends WebTestCase
{
    public function testGoogleAnalyticsWaitsForConsent(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/privacy');

        self::assertResponseIsSuccessful();
        // The banner holds the measurement ID, and the script is only added by the browser after "Accept"
        self::assertSelectorExists('#analytics-consent[data-controller="analytics-consent"][data-analytics-consent-measurement-id-value="G-TEST123456"]');
        self::assertSelectorExists('#analytics-consent [data-action~="analytics-consent#decline"]');
        self::assertSelectorExists('#analytics-consent [data-action~="analytics-consent#accept"]');
        self::assertStringNotContainsString('googletagmanager.com', (string) $client->getResponse()->getContent());
        // The choice can be changed from the footer
        self::assertCount(1, $crawler->filter('footer [data-analytics-consent-open]'));
        self::assertSelectorTextContains('main', 'Google Analytics sets its own cookies');
    }
}
