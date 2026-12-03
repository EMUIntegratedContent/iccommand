<?php

namespace App\Tests\Api\Programs;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Saving a program's website when program_websites holds a leftover row: one with the program's name but no
 * program_id, which the program form shows as the program's website. Test rows are ZZ-prefixed and temp users
 * zz_progsite_-prefixed; tearDown removes both.
 */
class ProgramWebsiteTest extends WebTestCase
{
    private const NAME_PREFIX = 'ZZ Program Website Test';
    private const NAME = self::NAME_PREFIX . ' Minor';
    private const USERNAME_PREFIX = 'zz_progsite_';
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
     *
     * @dataProvider savedUrls
     */
    public function testSavingRemovesLeftoverBesideLinkedWebsite(string $url, ?string $expectedUrl): void
    {
        $client = $this->logIn();
        $id = (int) $this->save($client, 'POST', ['url' => '/zz/linked/index.php'] + $this->programPayload())['id'];
        $this->insertWebsite(self::NAME, null, self::LEFTOVER_URL);

        $program = $this->save($client, 'PUT', ['id' => $id, 'url' => $url] + $this->programPayload());

        $this->assertSame($expectedUrl, $program['url']);
        $this->assertSame($expectedUrl === null ? [] : [[$id, $expectedUrl]], $this->websites());
    }

    public function savedUrls(): array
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
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine')->getManager();

        $user = new User();
        $user->setUsername(self::USERNAME_PREFIX . 'admin');
        $user->setEmail(self::USERNAME_PREFIX . 'admin@test.local');
        $user->setPassword('not-used-by-loginUser');
        $user->setEnabled(1);
        $user->setRoles(['ROLE_GLOBAL_ADMIN']);
        $em->persist($user);
        $em->flush();

        return $client->loginUser($user);
    }

    private function programPayload(): array
    {
        $conn = $this->connection();

        return [
            'catalog' => 'undergraduate',
            'program' => self::NAME,
            'full_name' => self::NAME,
            'degree_id' => (int) $conn->fetchOne('SELECT MIN(degree_id) FROM program_programs'),
            'type_id' => (int) $conn->fetchOne('SELECT MIN(type_id) FROM program_programs'),
            'is_active' => true,
            'delivery_ids' => [(int) $conn->fetchOne('SELECT MIN(delivery_id) FROM program_delivery')],
            'college_ids' => [],
            'department_ids' => [],
            'keyword_ids' => [],
        ];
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
        return static::getContainer()->get('doctrine')->getManager()->getConnection();
    }

    protected function tearDown(): void
    {
        if (static::$booted) {
            $conn = $this->connection();
            $like = self::NAME_PREFIX . '%';

            $conn->executeStatement('DELETE FROM program_websites WHERE program LIKE ?', [$like]);
            $programs = 'SELECT id FROM program_programs WHERE program LIKE ?';
            foreach (['program_delivery', 'program_college_link', 'program_inter_dept', 'program_keyword_links', 'program_websites'] as $table) {
                $conn->executeStatement("DELETE FROM $table WHERE program_id IN ($programs)", [$like]);
            }
            $conn->executeStatement('DELETE FROM program_programs WHERE program LIKE ?', [$like]);
            $conn->executeStatement('DELETE FROM `user` WHERE username LIKE ?', [self::USERNAME_PREFIX . '%']);
        }
        parent::tearDown();
    }
}
