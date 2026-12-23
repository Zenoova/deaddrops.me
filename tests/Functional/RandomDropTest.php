<?php

namespace App\Tests\Functional;

use App\Enum\DeaddropStatus;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class RandomDropTest extends WebTestCase
{
    use FixturesTrait;
    use JsonApiTrait;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testThereIsNothingToPickWithoutDrops(): void
    {
        $this->api('GET', '/api/deaddrops/random');

        self::assertResponseStatusCodeSame(404);
    }

    public function testItPicksFreeDropsThatAreNotDead(): void
    {
        $working = $this->createDeaddrop(48.8566, 2.3522, 'Working');
        $old = $this->createDeaddrop(48.8606, 2.3376, 'Old')->setStatus(DeaddropStatus::Unconfirmed);
        $dead = $this->createDeaddrop(48.8530, 2.3499, 'Dead')->setStatus(DeaddropStatus::Dead);
        $paid = $this->createDeaddrop(48.8700, 2.3600, 'Paid')->setTokenPrice(40);
        $this->em()->flush();

        $seen = [];
        for ($i = 0; $i < 30; ++$i) {
            $drop = $this->api('GET', '/api/deaddrops/random');
            self::assertResponseIsSuccessful();
            $seen[$drop['id']] = $drop;
            self::assertFalse($drop['precise']);
        }

        self::assertEqualsCanonicalizing([$working->getId(), $old->getId()], array_keys($seen));
        self::assertNotContains($dead->getId(), array_keys($seen));
        self::assertNotContains($paid->getId(), array_keys($seen));
        // Visitors get a rounded position
        self::assertNotSame(48.8566, $seen[$working->getId()]['latitude']);

        $this->createUser('alice');
        $this->loginWithToken('alice');
        $member = $this->api('GET', '/api/deaddrops/random');
        self::assertTrue($member['precise']);
        self::assertContains($member['latitude'], [48.8566, 48.8606]);
        self::assertContains($member['name'], ['Working', 'Old']);
    }

    public function testTheMapHasAButtonForIt(): void
    {
        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('main[data-deaddrop-map-random-url-value="/api/deaddrops/random"]');
        self::assertSelectorExists('button[data-action~="deaddrop-map#random"][aria-label="Open a random drop"]');
        // The icon buttons are square: a reinstalled UI recipe once dropped that size from the button
        self::assertSelectorExists('button[aria-label="Open a random drop"].size-9');
    }
}
