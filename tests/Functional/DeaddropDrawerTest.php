<?php

namespace App\Tests\Functional;

use App\Entity\Deaddrop;
use App\Entity\DeaddropImage;
use App\Entity\DeaddropReport;
use App\Enum\ImageKind;
use App\Enum\LogType;
use App\Enum\DeaddropSource;
use App\Enum\DeaddropStatus;
use App\Repository\DeaddropRepository;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class DeaddropDrawerTest extends WebTestCase
{
    use FixturesTrait;

    private const array FRAME = ['HTTP_TURBO_FRAME' => 'drawer'];

    public function testTheHomePageIsTheMap(): void
    {
        $client = static::createClient();
        $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('main[data-controller="deaddrop-map"] [data-controller~="symfony--ux-leaflet-map--map"]');
        self::assertSelectorExists('[data-controller="drawer"] dialog[data-side="left"] turbo-frame#drawer');
    }

    public function testADropLinkOpensTheMapWithTheDrawer(): void
    {
        $client = static::createClient();
        $deaddrop = $this->createDeaddrop();

        $client->request('GET', '/d/'.$deaddrop->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorExists(\sprintf('main[data-deaddrop-map-open-url-value="/d/%d"]', $deaddrop->getId()));
        self::assertSelectorTextContains('title', 'Pont Neuf');
    }

    public function testThePicturesOpenInThePhotoViewer(): void
    {
        $client = static::createClient();
        $deaddrop = $this->createDeaddrop();
        $deaddrop->addImage(new DeaddropImage(ImageKind::Overview, str_repeat('a', 32).'.webp'));
        $deaddrop->addImage(new DeaddropImage(ImageKind::Closeup, str_repeat('b', 32).'.webp'));
        $visitor = $this->createUser('alice');
        $entry = new DeaddropReport($deaddrop, LogType::Found, $visitor, 'There it is.');
        $entry->setPhoto(str_repeat('c', 32).'.webp');
        $this->em()->persist($entry);
        $this->em()->flush();
        $client->loginUser($visitor);

        $client->request('GET', '/d/'.$deaddrop->getId(), server: self::FRAME);

        self::assertResponseIsSuccessful();
        // The pictures of the drop form one gallery, the photo of the logbook another one, and none opens a new tab
        self::assertSelectorCount(2, 'div[data-lightbox-group] a[data-lightbox][href]');
        self::assertSelectorCount(1, 'ol[data-lightbox-group] a[data-lightbox][href$="'.str_repeat('c', 32).'.webp"]');
        self::assertSelectorNotExists('a[data-lightbox][target]');
    }

    public function testTheDropIdIsInsideTheFrame(): void
    {
        // Turbo keeps the attributes of <turbo-frame id="drawer"> when another drop is loaded in it:
        // anything specific to a drop must be in its content, or the map keeps seeing the first drop.
        $client = static::createClient();
        $deaddrop = $this->createDeaddrop();

        foreach ([[], self::FRAME] as $server) {
            $crawler = $client->request('GET', '/d/'.$deaddrop->getId(), server: $server);
            $frame = $crawler->filter('turbo-frame#drawer');

            self::assertSame(['id', 'data-deaddrop-map-target', 'class'], array_values(array_map(static fn (\DOMAttr $a): string => $a->name, iterator_to_array($frame->getNode(0)->attributes))));
            self::assertSame((string) $deaddrop->getId(), $frame->filter('[data-deaddrop-panel]')->attr('data-deaddrop-panel'));
            self::assertStringStartsWith('Pont Neuf — USB dead drop in France', (string) $frame->filter('[data-deaddrop-title]')->attr('data-deaddrop-title'));
        }
    }

    public function testAnonymousVisitorsSeePublicInformationOnly(): void
    {
        $client = static::createClient();
        $deaddrop = $this->createDeaddrop();

        $client->request('GET', '/d/'.$deaddrop->getId(), server: self::FRAME);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('turbo-frame#drawer h1', 'Pont Neuf');
        self::assertSelectorTextContains('turbo-frame#drawer', 'Approximate area');
        self::assertSelectorTextContains('turbo-frame#drawer', 'Create an account');
        self::assertSelectorTextNotContains('turbo-frame#drawer', 'Secret street');
        self::assertSelectorTextNotContains('turbo-frame#drawer', 'Third stone');
    }

    public function testMembersSeeEverythingAndCanSignTheLogbook(): void
    {
        $client = static::createClient();
        $deaddrop = $this->createDeaddrop();
        $client->loginUser($this->createUser());

        $crawler = $client->request('GET', '/d/'.$deaddrop->getId(), server: self::FRAME);
        self::assertSelectorTextContains('turbo-frame#drawer', 'Secret street 1, Paris');
        self::assertSelectorTextContains('turbo-frame#drawer', 'Third stone from the left.');
        self::assertSelectorTextContains('turbo-frame#drawer', 'Nobody signed the logbook yet');

        // The "Log" button replaces the content of the drawer with the form
        $crawler = $client->click($crawler->selectLink('Log')->link(), serverParameters: self::FRAME);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('turbo-frame#drawer h1', 'Sign the logbook');
        self::assertSelectorExists('turbo-frame#drawer [data-deaddrop-panel="'.$deaddrop->getId().'"]');
        self::assertInputValueSame('report[visitedOn]', new \DateTimeImmutable('today')->format('Y-m-d'));

        $picture = tempnam(sys_get_temp_dir(), 'log').'.png';
        imagepng(imagecreatetruecolor(40, 30), $picture);
        $form = $crawler->selectButton('Post')->form([
            'report[type]' => 'dead',
            'report[comment]' => 'Gone.',
        ]);
        $form['report[photo]']->upload($picture);
        $client->submit($form, serverParameters: self::FRAME);
        self::assertResponseRedirects('/d/'.$deaddrop->getId(), 303);

        $this->em()->clear();
        self::assertSame(DeaddropStatus::Dead, $this->em()->find(Deaddrop::class, $deaddrop->getId())?->getStatus());

        $crawler = $client->request('GET', '/d/'.$deaddrop->getId(), server: self::FRAME);
        self::assertSelectorTextContains('turbo-frame#drawer ol', '@alice');
        self::assertSelectorTextContains('turbo-frame#drawer ol', "it's dead");
        self::assertSelectorTextContains('turbo-frame#drawer ol', 'Gone.');

        $photo = (string) $crawler->filter('turbo-frame#drawer ol img')->attr('src');
        $client->request('GET', $photo);
        self::assertResponseHeaderSame('Content-Type', 'image/webp');
    }

    public function testAnOlderVisitDoesNotOverrideANewerStatus(): void
    {
        $client = static::createClient();
        $deaddrop = $this->createDeaddrop();
        $client->loginUser($this->createUser());

        $this->signLogbook($client, $deaddrop, ['report[type]' => 'dead']);
        $this->signLogbook($client, $deaddrop, ['report[type]' => 'found', 'report[visitedOn]' => '2024-05-01']);

        $this->em()->clear();
        self::assertSame(DeaddropStatus::Dead, $this->em()->find(Deaddrop::class, $deaddrop->getId())?->getStatus());

        // Entries are sorted by the day of the visit
        $client->request('GET', '/d/'.$deaddrop->getId(), server: self::FRAME);
        self::assertSelectorTextContains('turbo-frame#drawer ol li:last-child', 'May 1, 2024');
    }

    public function testANoteKeepsTheStatusAndFindsAreCounted(): void
    {
        $client = static::createClient();
        $deaddrop = $this->createDeaddrop();
        $client->loginUser($this->createUser());

        $this->signLogbook($client, $deaddrop, ['report[type]' => 'found']);
        $this->signLogbook($client, $deaddrop, ['report[type]' => 'note', 'report[comment]' => 'Took the hint file, left a poem.']);

        $this->em()->clear();
        self::assertSame(DeaddropStatus::Working, $this->em()->find(Deaddrop::class, $deaddrop->getId())?->getStatus());

        $client->request('GET', '/d/'.$deaddrop->getId(), server: self::FRAME);
        self::assertSelectorTextContains('#logbook-title', '2 entries');
        self::assertSelectorTextContains('#logbook-title', 'found 1 time');
        self::assertSelectorTextContains('turbo-frame#drawer ol li:first-child', 'Took the hint file, left a poem.');
    }

    public function testLogEntriesAreValidated(): void
    {
        $client = static::createClient();
        $deaddrop = $this->createDeaddrop();
        $client->loginUser($this->createUser());

        $crawler = $client->request('GET', '/d/'.$deaddrop->getId().'/log', server: self::FRAME);
        $client->submit($crawler->selectButton('Post')->form([
            'report[type]' => 'note',
            'report[comment]' => '   ',
            'report[visitedOn]' => new \DateTimeImmutable('+2 days')->format('Y-m-d'),
        ]), serverParameters: self::FRAME);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('turbo-frame#drawer', 'Write a message for your note.');
        self::assertSelectorTextContains('turbo-frame#drawer', 'The visit cannot be in the future.');
    }

    public function testTheLogFormOpensOnTheMapAndIsForMembers(): void
    {
        $client = static::createClient();
        $deaddrop = $this->createDeaddrop();

        $client->request('GET', '/d/'.$deaddrop->getId().'/log');
        self::assertResponseRedirects('/d/'.$deaddrop->getId(), 303);

        $client->loginUser($this->createUser());
        $client->request('GET', '/d/'.$deaddrop->getId().'/log');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-controller="deaddrop-map"]');
        self::assertSelectorTextContains('turbo-frame#drawer h1', 'Sign the logbook');
        self::assertSelectorExists('meta[name="robots"][content*="noindex"]');
    }

    /**
     * @param array<string, string> $values
     */
    private function signLogbook(KernelBrowser $client, Deaddrop $deaddrop, array $values): void
    {
        $crawler = $client->request('GET', '/d/'.$deaddrop->getId().'/log', server: self::FRAME);
        $client->submit($crawler->selectButton('Post')->form($values), serverParameters: self::FRAME);
        self::assertResponseRedirects('/d/'.$deaddrop->getId(), 303);
    }

    public function testAnonymousVisitorsAreInvitedToLogInToAddADrop(): void
    {
        $client = static::createClient();
        $client->request('GET', '/new', server: self::FRAME);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('turbo-frame#drawer', 'Log in to add a drop');
        self::assertSelectorNotExists('form');
    }

    public function testMembersCanAddADropWithAPicture(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());

        $crawler = $client->request('GET', '/new', server: self::FRAME);
        self::assertSelectorExists('input[data-pick="latitude"]');

        $picture = tempnam(sys_get_temp_dir(), 'drop').'.png';
        imagepng(imagecreatetruecolor(40, 30), $picture);

        $form = $crawler->selectButton('Add the drop')->form([
            'deaddrop[name]' => 'Library wall',
            'deaddrop[type]' => 'usb',
            'deaddrop[sizeMb]' => '32',
            'deaddrop[latitude]' => '43.6',
            'deaddrop[longitude]' => '1.44',
            'deaddrop[countryCode]' => 'FR',
            'deaddrop[about]' => 'Left of the door.',
        ]);
        $form['deaddrop[picture_overview]']->upload($picture);
        $client->submit($form, serverParameters: self::FRAME);

        self::assertResponseStatusCodeSame(303);
        $deaddrop = static::getContainer()->get(DeaddropRepository::class)->findOneBy(['name' => 'Library wall']);
        self::assertNotNull($deaddrop);
        self::assertSame(DeaddropSource::Local, $deaddrop->getSource());
        self::assertSame(32768, $deaddrop->getSizeMb());
        self::assertSame('alice', $deaddrop->getAuthor()?->getUsername());
        self::assertCount(1, $deaddrop->getImages());
        self::assertResponseRedirects('/d/'.$deaddrop->getId());

        $filename = $deaddrop->getImages()->first()->getFilename();
        $client->request('GET', '/deaddrops/images/'.$filename);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/webp');

        $client->request('GET', '/logout');
        $client->request('GET', '/deaddrops/images/'.$filename);
        self::assertResponseRedirects('/login');
    }

    public function testAddingADropRequiresAPosition(): void
    {
        $client = static::createClient();
        $client->loginUser($this->createUser());

        $crawler = $client->request('GET', '/new', server: self::FRAME);
        $client->submit($crawler->selectButton('Add the drop')->form(['deaddrop[name]' => 'Nowhere']), serverParameters: self::FRAME);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('turbo-frame#drawer', 'Pick the position of the drop on the map.');
    }
}
