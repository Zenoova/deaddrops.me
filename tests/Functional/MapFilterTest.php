<?php

namespace App\Tests\Functional;

use App\Billing\BillingProvider;
use App\Billing\SubscriptionStatus;
use App\Entity\Deaddrop;
use App\Entity\DeaddropReport;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\DeaddropStatus;
use App\Enum\LogType;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class MapFilterTest extends WebTestCase
{
    use FixturesTrait;
    use JsonApiTrait;

    private const string PARIS = '/api/markers?bbox=2.2,48.8,2.5,48.9&zoom=16';

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testPremiumChoosesTheStatusesShownOnTheMap(): void
    {
        $this->drops();
        $alice = $this->createUser('alice');
        $this->em()->persist(new Subscription($alice, BillingProvider::Apple, 'sub-1', 'premium_monthly', SubscriptionStatus::Active, new \DateTimeImmutable('+1 month'), true));
        $this->em()->flush();
        $this->loginWithToken('alice');

        self::assertSame(['Dead', 'Old', 'Working'], $this->names($this->api('GET', self::PARIS)));
        self::assertSame(['Dead'], $this->names($this->api('GET', self::PARIS.'&status=dead')));
        self::assertSame(['Old', 'Working'], $this->names($this->api('GET', self::PARIS.'&status=working,unconfirmed')));

        // Zoomed out, the clusters follow the choice (and are cached for each choice)
        $clusters = $this->api('GET', '/api/markers?bbox=-180,-85,180,85&zoom=3&status=dead');
        self::assertSame(1, array_sum(array_column($clusters, 'count')));
        self::assertSame(3, array_sum(array_column($this->api('GET', '/api/markers?bbox=-180,-85,180,85&zoom=3'), 'count')));
    }

    public function testTheListOfTheMapFollowsTheSameChoice(): void
    {
        $this->drops();
        $alice = $this->createUser('alice');
        $this->loginWithToken('alice');
        $list = '/api/deaddrops/in-view?bbox=2.2,48.8,2.5,48.9';

        $this->api('GET', $list.'&status=working');
        self::assertResponseStatusCodeSame(403);

        $this->em()->persist(new Subscription($this->em()->find(User::class, $alice->getId()), BillingProvider::Apple, 'sub-1', 'premium_monthly', SubscriptionStatus::Active, new \DateTimeImmutable('+1 month'), true));
        $this->em()->flush();

        self::assertSame(['Old', 'Working'], array_column($this->api('GET', $list.'&status=working,unconfirmed'), 'name'));
        self::assertCount(3, $this->api('GET', $list));
    }

    public function testTheDropsOfOneSpotAreListedByTheirIds(): void
    {
        [$working, $old] = $this->drops();

        $drops = $this->api('GET', \sprintf('/api/deaddrops/by-ids?ids=%d,%d,999999', $old->getId(), $working->getId()));
        self::assertResponseIsSuccessful();
        self::assertSame(['Old', 'Working'], array_column($drops, 'name'));

        $this->api('GET', '/api/deaddrops/by-ids?ids=1,abc');
        self::assertResponseStatusCodeSame(422);
    }

    public function testChoosingStatusesIsAPremiumFeature(): void
    {
        $this->drops();
        $this->createUser('alice');
        $this->loginWithToken('alice');

        self::assertCount(3, $this->api('GET', self::PARIS));
        // Every status is no choice at all
        self::assertCount(3, $this->api('GET', self::PARIS.'&status=working,unconfirmed,dead'));

        $this->api('GET', self::PARIS.'&status=working');
        self::assertResponseStatusCodeSame(403);
        $this->api('GET', self::PARIS.'&status=nonsense');
        self::assertResponseStatusCodeSame(422);
    }

    public function testMembersSeeWhereTheyStandOnEachDrop(): void
    {
        [$working, $old, $dead] = $this->drops();
        $alice = $this->createUser('alice');
        $this->log($working, $alice, LogType::Found);
        // Looked for in vain, then found: found
        $this->log($old, $alice, LogType::NotFound);
        $this->log($old, $alice, LogType::Found);
        $this->log($dead, $alice, LogType::NotFound);
        // The notes and the entries of others do not count
        $this->log($working, $this->createUser('bob'), LogType::NotFound);

        $this->loginWithToken('alice');
        $progress = $this->progress($this->api('GET', self::PARIS));
        self::assertSame('found', $progress[$working->getId()]);
        self::assertSame('found', $progress[$old->getId()]);
        self::assertSame('not_found', $progress[$dead->getId()]);

        $this->loginWithToken('bob');
        $progress = $this->progress($this->api('GET', self::PARIS));
        self::assertSame('not_found', $progress[$working->getId()]);
        self::assertArrayNotHasKey($old->getId(), $progress);

        // Visitors have no progress
        $this->token = null;
        self::assertSame([], $this->progress($this->api('GET', self::PARIS)));
    }

    /**
     * @param list<array<string, mixed>> $markers
     *
     * @return array<int, string> the progress of the member by drop id, for the drops that have one
     */
    private function progress(array $markers): array
    {
        $progress = [];
        foreach ($markers as $marker) {
            if (isset($marker['progress'])) {
                $progress[$marker['deaddropId']] = $marker['progress'];
            }
        }

        return $progress;
    }

    public function testTheWebsiteMapOffersTheFilterToMembers(): void
    {
        $alice = $this->createUser('alice');
        $this->client->loginUser($alice);

        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-deaddrop-map-premium-value="false"]');
        self::assertSelectorCount(3, '[data-deaddrop-map-target="statusItem"][disabled]');
        self::assertSelectorTextContains('body', 'Choose which drops to show with Premium');
        self::assertSelectorTextContains('body', 'Found by you');

        $this->em()->persist(new Subscription($alice, BillingProvider::Apple, 'sub-1', 'premium_monthly', SubscriptionStatus::Active, new \DateTimeImmutable('+1 month'), true));
        $this->em()->flush();
        $this->client->request('GET', '/');
        self::assertSelectorExists('[data-deaddrop-map-premium-value="true"]');
        self::assertSelectorCount(3, '[data-deaddrop-map-target="statusItem"]:not([disabled])');
        self::assertSelectorTextNotContains('body', 'Choose which drops to show with Premium');
    }

    /**
     * @return array{Deaddrop, Deaddrop, Deaddrop} one working, one unconfirmed ("Old"), one dead
     */
    private function drops(): array
    {
        $working = $this->createDeaddrop(48.8566, 2.3522, 'Working');
        $old = $this->createDeaddrop(48.8606, 2.3376, 'Old')->setStatus(DeaddropStatus::Unconfirmed);
        $dead = $this->createDeaddrop(48.8530, 2.3499, 'Dead')->setStatus(DeaddropStatus::Dead);
        $this->em()->flush();

        return [$working, $old, $dead];
    }

    private function log(Deaddrop $deaddrop, User $author, LogType $type): void
    {
        $this->em()->persist(new DeaddropReport($deaddrop, $type, $author));
        $this->em()->flush();
    }

    /**
     * @param list<array<string, mixed>> $markers
     *
     * @return list<string>
     */
    private function names(array $markers): array
    {
        $names = array_map(fn (array $marker): string => $this->em()->find(Deaddrop::class, $marker['deaddropId'])->getName(), $markers);
        sort($names);

        return $names;
    }
}
