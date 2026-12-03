<?php

namespace App\Tests\Api\Programs;

use App\Tests\Factory\UserFactory;
use App\Tests\Support\ProgramFixtures;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Saving a program's website when program_websites holds a leftover row: one with the program's name but no
 * program_id, which the program form shows as the program's website. Test rows are ZZ-prefixed; each test is
 * rolled back (dama/doctrine-test-bundle).
 */
class ProgramWebsiteTest extends WebTestCase
{
    use ProgramFixtures {
        programPayload as private fixturePayload;
    }

    private const NAME_PREFIX = 'ZZ Program Website Test';
    private const NAME = self::NAME_PREFIX . ' Minor';
    private const LEFTOVER_URL = '/zz/leftover/index.php';
    private const NEW_URL = '/zz/new/index.php';

    public function testNewProgramWithoutWebsiteDoesNotInheritLeftover(): void
    {
        $client = $this->logIn();
        $this->insertWebsite(self::NAME, null, self::LEFTOVER_URL);

        $program = $this->save($client, 'POST', $this->programPayload());

        $this->assertNull($program['url']);
        $this->assertSame([], $this->websites());
    }

    public function testNewProgramWithWebsiteReplacesLeftover(): void
    {
        $client = $this->logIn();
        $this->insertWebsite(self::NAME, null, self::LEFTOVER_URL);

        $program = $this->save($client, 'POST', ['url' => self::NEW_URL] + $this->programPayload());

        $this->assertSame(self::NEW_URL, $program['url']);
        $this->assertSame([[(int) $program['id'], self::NEW_URL]], $this->websites());
    }

    public function testClearingLeftoverWebsiteRemovesIt(): void
    {
        $client = $this->logIn();
        $id = (int) $this->save($client, 'POST', $this->programPayload())['id'];
        $this->insertWebsite(self::NAME, null, self::LEFTOVER_URL);
        $this->assertSame(self::LEFTOVER_URL, $this->fetch($client, $id)['url'], 'The form shows the leftover.');

        $program = $this->save($client, 'PUT', ['id' => $id, 'url' => ''] + $this->programPayload());

        $this->assertNull($program['url']);
        $this->assertSame([], $this->websites());
    }

    public function testChangingLeftoverWebsiteReplacesIt(): void
    {
        $client = $this->logIn();
        $id = (int) $this->save($client, 'POST', $this->programPayload())['id'];
        $this->insertWebsite(self::NAME, null, self::LEFTOVER_URL);

        $program = $this->save($client, 'PUT', ['id' => $id, 'url' => self::NEW_URL] + $this->programPayload());

        $this->assertSame(self::NEW_URL, $program['url']);
        $this->assertSame([[$id, self::NEW_URL]], $this->websites());
    }

    /**
     * Before leftovers were handled, typing a new link added a second row beside the leftover.
     */
    #[DataProvider('savedUrls')]
    public function testSavingRemovesLeftoverBesideLinkedWebsite(string $url, ?string $expectedUrl): void
    {
        $client = $this->logIn();
        $id = (int) $this->save($client, 'POST', ['url' => '/zz/linked/index.php'] + $this->programPayload())['id'];
        $this->insertWebsite(self::NAME, null, self::LEFTOVER_URL);

        $program = $this->save($client, 'PUT', ['id' => $id, 'url' => $url] + $this->programPayload());

        $this->assertSame($expectedUrl, $program['url']);
        $this->assertSame($expectedUrl === null ? [] : [[$id, $expectedUrl]], $this->websites());
    }

    public static function savedUrls(): array
    {
        return [
            'cleared' => ['', null],
            'changed' => [self::NEW_URL, self::NEW_URL],
        ];
    }

    public function testClearingLeavesOtherWebsitesAlone(): void
    {
        $client = $this->logIn();
        $id = (int) $this->save($client, 'POST', $this->programPayload())['id'];
        // Programs can share a name, so a same-named row linked to another program isn't a leftover.
        $sameNameId = (int) $this->save($client, 'POST', ['url' => '/zz/same-name/index.php'] + $this->programPayload())['id'];
        $this->insertWebsite(self::NAME_PREFIX . ' Other', null, '/zz/other/index.php');

        $this->save($client, 'PUT', ['id' => $id, 'url' => ''] + $this->programPayload());

        $this->assertSame([[$sameNameId, '/zz/same-name/index.php'], [null, '/zz/other/index.php']], $this->websites());
    }

    private function logIn(): KernelBrowser
    {
        $client = static::createClient();

        return $client->loginUser(UserFactory::withRoles(['ROLE_GLOBAL_ADMIN']));
    }

    private function programPayload(): array
    {
        return ['program' => self::NAME, 'full_name' => self::NAME] + $this->fixturePayload($this->em());
    }

    /**
     * POST/PUT that must succeed; returns the program as the form gets it.
     */
    private function save(KernelBrowser $client, string $method, array $data): array
    {
        $client->request($method, '/api/programs/', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($data));
        $body = $client->getResponse()->getContent();
        $this->assertSame(201, $client->getResponse()->getStatusCode(), substr($body, 0, 500));
        return json_decode($body, true);
    }

    private function fetch(KernelBrowser $client, int $id): array
    {
        $client->request('GET', '/api/programs/' . $id);
        $this->assertSame(200, $client->getResponse()->getStatusCode());
        return json_decode($client->getResponse()->getContent(), true);
    }

    private function insertWebsite(string $program, ?int $programId, string $url): void
    {
        $this->connection()->insert('program_websites', ['program' => $program, 'program_id' => $programId, 'url' => $url]);
    }

    /**
     * The test's program_websites rows as [program_id, url] pairs.
     */
    private function websites(): array
    {
        return array_map(
            fn (array $row) => [$row['program_id'] === null ? null : (int) $row['program_id'], $row['url']],
            $this->connection()->fetchAllAssociative(
                'SELECT program_id, url FROM program_websites WHERE program LIKE ? ORDER BY id',
                [self::NAME_PREFIX . '%']
            )
        );
    }

    private function connection(): Connection
    {
        return $this->em()->getConnection();
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
