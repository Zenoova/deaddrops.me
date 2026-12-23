<?php

namespace App\Tests\Functional;

use App\Entity\Deaddrop;
use App\Entity\DeaddropReport;
use App\Entity\User;
use App\Enum\LogType;
use App\Mailer\ModerationMailer;
use App\Repository\LogbookFlagRepository;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mime\Email;

final class ModerationApiTest extends WebTestCase
{
    use FixturesTrait;
    use JsonApiTrait;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testBlockingCutsAllContactAndHidesTheirLogbookEntries(): void
    {
        $this->createUser('alice');
        $bob = $this->createUser('bob');
        $this->createUser('eve');
        $deaddrop = $this->createDeaddrop();
        $this->signLogbook($deaddrop, $bob, 'Left a zine.');

        $bobToken = $this->loginWithToken('bob');
        $this->api('POST', '/api/friend-requests', ['username' => 'alice']);
        $conversation = $this->api('POST', '/api/conversations', ['username' => 'alice']);
        $this->api('POST', '/api/conversations/'.$conversation['id'].'/messages', ['body' => 'Hi!']);
        $aliceToken = $this->loginWithToken('alice');
        $this->api('POST', '/api/friend-requests', ['username' => 'bob']);
        self::assertSame(['bob'], array_column($this->api('GET', '/api/friends'), 'username'));

        $this->api('POST', '/api/users/bob/block');
        self::assertResponseStatusCodeSame(204);

        self::assertSame([], $this->api('GET', '/api/friends'));
        self::assertTrue($this->api('GET', '/api/users/bob')['blocked']);
        self::assertSame(['bob'], array_column($this->api('GET', '/api/blocks'), 'username'));
        self::assertSame([], $this->logbook($deaddrop));
        self::assertSame([], $this->api('GET', '/api/conversations'));

        // Neither of them can reach the other
        $this->api('POST', '/api/conversations/'.$conversation['id'].'/messages', ['body' => 'Still there?'], $bobToken);
        self::assertResponseStatusCodeSame(422);
        $this->api('POST', '/api/friend-requests', ['username' => 'alice'], $bobToken);
        self::assertResponseStatusCodeSame(409);
        $this->api('POST', '/api/conversations', ['username' => 'bob'], $aliceToken);
        self::assertResponseStatusCodeSame(409);

        // Others still read bob's entry
        $this->loginWithToken('eve');
        self::assertSame(['bob'], array_column($this->logbook($deaddrop), 'author'));

        $this->api('DELETE', '/api/users/bob/block', token: $aliceToken);
        self::assertResponseStatusCodeSame(204);
        self::assertSame(['bob'], array_column($this->logbook($deaddrop, $aliceToken), 'author'));
        $this->api('DELETE', '/api/users/bob/block', token: $aliceToken);
        self::assertResponseStatusCodeSame(404);
    }

    public function testNobodyBlocksThemselves(): void
    {
        $this->createUser('alice');
        $this->loginWithToken('alice');

        $this->api('POST', '/api/users/alice/block');
        self::assertResponseStatusCodeSame(422);
        $this->api('POST', '/api/users/nobody/block');
        self::assertResponseStatusCodeSame(404);
    }

    public function testAReportedEntryGoesToTheModeratorsAndDisappearsForTheReporter(): void
    {
        $this->createUser('alice');
        $bob = $this->createUser('bob');
        $this->createUser('eve');
        $deaddrop = $this->createDeaddrop();
        $entry = $this->signLogbook($deaddrop, $bob, 'Buy cheap pills at example.test');

        $this->loginWithToken('alice');
        $this->api('POST', '/api/reports/'.$entry->getId().'/flag', ['reason' => 'spam', 'comment' => 'An ad.']);
        self::assertResponseStatusCodeSame(204);

        $emails = array_values(array_filter(self::getMailerMessages(), static fn ($m) => $m instanceof Email && str_starts_with((string) $m->getSubject(), 'Logbook entry reported')));
        self::assertCount(1, $emails);
        $email = $emails[0];
        self::assertEmailAddressContains($email, 'To', 'legal@deaddrops.me');
        self::assertEmailSubjectContains($email, 'Spam or advertising');
        self::assertEmailHtmlBodyContains($email, 'Buy cheap pills');
        self::assertEmailHtmlBodyContains($email, '/moderation/logbook/'.$entry->getId());

        self::assertSame([], $this->logbook($deaddrop));
        $this->loginWithToken('eve');
        self::assertSame('Buy cheap pills at example.test', $this->logbook($deaddrop)[0]['comment']);

        // Nobody reports their own entry, nor without a reason
        $this->loginWithToken('bob');
        $this->api('POST', '/api/reports/'.$entry->getId().'/flag', ['reason' => 'other']);
        self::assertResponseStatusCodeSame(422);
        $this->api('POST', '/api/reports/'.$entry->getId().'/flag', []);
        self::assertResponseStatusCodeSame(422);
    }

    public function testEnoughReportsHideTheEntryUntilAModeratorDecides(): void
    {
        $bob = $this->createUser('bob');
        $deaddrop = $this->createDeaddrop();
        $entry = $this->signLogbook($deaddrop, $bob, 'Something hateful.');
        foreach (['alice', 'eve', 'carol'] as $name) {
            $this->createUser($name);
            $this->loginWithToken($name);
            $this->api('POST', '/api/reports/'.$entry->getId().'/flag', ['reason' => 'offensive']);
            self::assertResponseStatusCodeSame(204);
        }

        $this->createUser('dave');
        $this->loginWithToken('dave');
        $seen = $this->logbook($deaddrop);
        self::assertSame('bob', $seen[0]['author']);
        self::assertNull($seen[0]['comment'] ?? null);

        // The signed link of the email is the only way in
        $this->client->request('GET', '/moderation/logbook/'.$entry->getId());
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', static::getContainer()->get(ModerationMailer::class)->reviewUrl((int) $entry->getId()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Something hateful.');
        self::assertSelectorTextContains('body', '3 reports');
        // A whole page, with the scripts of the image viewer, and no analytics on a signed address
        self::assertSelectorExists('script[type="importmap"]');
        self::assertSelectorExists('dialog[data-controller~="lightbox"]');
        self::assertSelectorNotExists('[data-controller~="analytics-consent"]');

        $this->client->submitForm('Remove comment and picture');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'The comment and the picture were removed');

        $this->em()->clear();
        $entry = $this->em()->find(DeaddropReport::class, $entry->getId());
        self::assertNotNull($entry);
        self::assertNull($entry->getOriginalComment());
        self::assertFalse($entry->isHidden());
        self::assertSame(LogType::Found, $entry->getType());
        self::assertSame(0, static::getContainer()->get(LogbookFlagRepository::class)->countFor($entry));
    }

    public function testAModeratorCanKeepAnEntry(): void
    {
        $bob = $this->createUser('bob');
        $deaddrop = $this->createDeaddrop();
        $entry = $this->signLogbook($deaddrop, $bob, 'A fine note.');
        foreach (['alice', 'eve', 'carol'] as $name) {
            $this->createUser($name);
            $this->loginWithToken($name);
            $this->api('POST', '/api/reports/'.$entry->getId().'/flag', ['reason' => 'other']);
        }

        $this->client->request('GET', static::getContainer()->get(ModerationMailer::class)->reviewUrl((int) $entry->getId()));
        $this->client->submitForm('Keep it');
        self::assertSelectorTextContains('body', 'visible again');

        $this->createUser('dave');
        $this->loginWithToken('dave');
        self::assertSame('A fine note.', $this->logbook($deaddrop)[0]['comment']);
    }

    private function signLogbook(Deaddrop $deaddrop, User $author, string $comment): DeaddropReport
    {
        $entry = new DeaddropReport($deaddrop, LogType::Found, $author, $comment);
        $this->em()->persist($entry);
        $this->em()->flush();

        return $entry;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function logbook(Deaddrop $deaddrop, ?string $token = null): array
    {
        $entries = $this->api('GET', '/api/deaddrops/'.$deaddrop->getId().'/reports', token: $token);
        self::assertResponseIsSuccessful();

        return $entries;
    }
}
