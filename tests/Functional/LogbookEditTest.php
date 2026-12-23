<?php

namespace App\Tests\Functional;

use App\Entity\Deaddrop;
use App\Enum\DeaddropStatus;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class LogbookEditTest extends WebTestCase
{
    use FixturesTrait;
    use JsonApiTrait;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
    }

    public function testTheAuthorChangesTheirEntryAndTheStatusFollows(): void
    {
        $this->createUser('alice');
        $deaddrop = $this->createDeaddrop();
        $this->loginWithToken('alice');

        $entry = $this->api('POST', '/api/deaddrops/'.$deaddrop->getId().'/reports', ['type' => 'dead', 'comment' => 'Gone.']);
        self::assertSame(DeaddropStatus::Dead, $this->dropStatus($deaddrop));

        $changed = $this->api('POST', '/api/reports/'.$entry['id'], ['type' => 'found', 'comment' => 'Still there!']);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['found', 'Still there!'], [$changed['type'], $changed['comment']]);
        self::assertSame(DeaddropStatus::Working, $this->dropStatus($deaddrop));
    }

    public function testAPhotoIsAddedKeptAndRemovedAfterwards(): void
    {
        $this->createUser('alice');
        $deaddrop = $this->createDeaddrop();
        $this->loginWithToken('alice');
        $entry = $this->api('POST', '/api/deaddrops/'.$deaddrop->getId().'/reports', ['type' => 'note', 'comment' => 'Hello']);

        $image = tempnam(sys_get_temp_dir(), 'photo');
        imagepng(imagecreatetruecolor(20, 20), $image);
        $this->client->request('POST', '/api/reports/'.$entry['id'], ['type' => 'note', 'comment' => 'With a photo'], ['photo' => new UploadedFile($image, 'photo.png', 'image/png', test: true)], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token, 'CONTENT_TYPE' => 'multipart/form-data', 'HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(200);
        $photo = json_decode((string) $this->client->getResponse()->getContent(), true)['photo'];
        self::assertNotNull($photo);

        self::assertSame($photo, $this->api('POST', '/api/reports/'.$entry['id'], ['type' => 'note', 'comment' => 'Edited again'])['photo']);
        self::assertNull($this->api('POST', '/api/reports/'.$entry['id'], ['type' => 'note', 'comment' => 'No photo', 'removePhoto' => '1'])['photo'] ?? null);
    }

    public function testDeletingAnEntryGivesTheStatusBack(): void
    {
        $this->createUser('alice');
        $deaddrop = $this->createDeaddrop();
        $this->loginWithToken('alice');
        $url = '/api/deaddrops/'.$deaddrop->getId().'/reports';
        $this->api('POST', $url, ['type' => 'not_found']);
        $dead = $this->api('POST', $url, ['type' => 'dead']);

        $this->api('DELETE', '/api/reports/'.$dead['id']);
        self::assertResponseStatusCodeSame(204);

        self::assertSame(['not_found'], array_column($this->api('GET', $url), 'type'));
        self::assertSame(DeaddropStatus::Unconfirmed, $this->dropStatus($deaddrop));
    }

    public function testTheEntriesOfOthersCannotBeTouched(): void
    {
        $this->createUser('alice');
        $this->createUser('bob');
        $deaddrop = $this->createDeaddrop();
        $this->loginWithToken('alice');
        $entry = $this->api('POST', '/api/deaddrops/'.$deaddrop->getId().'/reports', ['type' => 'found']);
        $this->loginWithToken('bob');

        $this->api('POST', '/api/reports/'.$entry['id'], ['type' => 'dead']);
        self::assertResponseStatusCodeSame(404);
        $this->api('DELETE', '/api/reports/'.$entry['id']);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(DeaddropStatus::Working, $this->dropStatus($deaddrop));
    }

    private function dropStatus(Deaddrop $deaddrop): DeaddropStatus
    {
        return $this->em()->find(Deaddrop::class, $deaddrop->getId())?->getStatus() ?? throw new \LogicException('The drop is gone.');
    }
}
