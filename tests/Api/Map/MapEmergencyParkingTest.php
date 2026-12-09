<?php

namespace App\Tests\Api\Map;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Emergency devices can be linked to a parking lot as well as (or instead of) a building, either
 * directly on the device or nested in the parking lot's form. Test rows are ZZ-prefixed and the
 * temp user zz_mapparking_-prefixed; tearDown removes both.
 */
class MapEmergencyParkingTest extends WebTestCase
{
    private const NAME_PREFIX = 'ZZ Map Parking Test';
    private const USERNAME = 'zz_mapparking_admin';

    public function testDeviceLinksToParkingLotAndBuilding(): void
    {
        [$client, $em] = $this->boot();
        $typeId = $this->emergencyTypeId($em);
        $lotId = $this->createLot($client, []);
        $buildingId = $this->createBuilding($client, $em);

        // The lot is listed (id and name only) for the device form.
        $client->request('GET', '/api/mapparkinglots/');
        $this->assertResponseStatusCodeSame(200);
        $lots = json_decode($client->getResponse()->getContent(), true);
        $this->assertSame(['id' => $lotId, 'name' => self::NAME_PREFIX . ' Lot'], current(array_filter($lots, fn (array $l) => $l['id'] === $lotId)));

        // CREATE with both a building and a parking lot.
        $this->json($client, 'POST', '/api/mapitems', $this->deviceBody('Both', $typeId, ['building' => ['id' => $buildingId], 'parkingLot' => ['id' => $lotId]]));
        $this->assertResponseStatusCodeSame(201);
        $device = json_decode($client->getResponse()->getContent(), true);
        $this->assertSame(['id' => $lotId, 'name' => self::NAME_PREFIX . ' Lot'], $device['parkingLot']);
        $this->assertSame($buildingId, $device['building']['id']);

        // The public feed carries the link, and the lot lists the device.
        $client->request('GET', '/api/external/mapitems');
        $feed = json_decode($client->getResponse()->getContent(), true);
        $feedDevice = current(array_filter($feed, fn (array $i) => $i['id'] === $device['id']));
        $this->assertSame($lotId, $feedDevice['parkingLot']['id']);
        $feedLot = current(array_filter($feed, fn (array $i) => $i['id'] === $lotId));
        $this->assertSame([$device['id']], array_column($feedLot['emergencyDevices'], 'id'));
        // A device nested in its lot doesn't repeat the lot (or building) it hangs from, even though the
        // device also appears on its own, earlier in the feed; the top-level entry keeps both links.
        $this->assertArrayNotHasKey('parkingLot', $feedLot['emergencyDevices'][0]);
        $this->assertArrayNotHasKey('building', $feedLot['emergencyDevices'][0]);
        $this->assertArrayHasKey('building', $feedDevice);

        // UPDATE: clear the lot, the building stays.
        $this->json($client, 'PUT', '/api/mapitem', array_merge($device, ['parkingLot' => null]));
        $this->assertResponseStatusCodeSame(201);
        $updated = json_decode($client->getResponse()->getContent(), true);
        $this->assertNull($updated['parkingLot']);
        $this->assertSame($buildingId, $updated['building']['id']);

        // Unknown lot -> 404.
        $this->json($client, 'POST', '/api/mapitems', $this->deviceBody('Bad', $typeId, ['parkingLot' => ['id' => 99999999]]));
        $this->assertResponseStatusCodeSame(404);

        // A device with neither link is fine.
        $this->json($client, 'POST', '/api/mapitems', $this->deviceBody('Free', $typeId, []));
        $this->assertResponseStatusCodeSame(201);
        $this->assertNull(json_decode($client->getResponse()->getContent(), true)['parkingLot']);
    }

    public function testNestedDevicesOnParkingLot(): void
    {
        [$client, $em] = $this->boot();
        $typeId = $this->emergencyTypeId($em);

        // CREATE a lot with two nested devices.
        $lotId = $this->createLot($client, [
            ['name' => self::NAME_PREFIX . ' Phone A', 'type' => ['id' => $typeId]],
            ['name' => self::NAME_PREFIX . ' Phone B', 'type' => ['id' => $typeId]],
        ]);
        $lot = $this->getItem($client, $lotId);
        $this->assertCount(2, $lot['emergencyDevices']);
        $this->assertArrayNotHasKey('parkingLot', $lot['emergencyDevices'][0]);
        [$a, $b] = $lot['emergencyDevices'];

        // Give B a building too, then UPDATE the lot to drop B and rename A.
        $buildingId = $this->createBuilding($client, $em);
        $this->json($client, 'PUT', '/api/mapitem', array_merge($this->getItem($client, $b['id']), ['building' => ['id' => $buildingId]]));
        $this->assertResponseStatusCodeSame(201);

        $lot = $this->getItem($client, $lotId);
        $a['name'] = self::NAME_PREFIX . ' Phone A renamed';
        $lot['emergencyDevices'] = [$a];
        $this->json($client, 'PUT', '/api/mapitem', $lot);
        $this->assertResponseStatusCodeSame(201);

        $lot = $this->getItem($client, $lotId);
        $this->assertSame([$a['id']], array_column($lot['emergencyDevices'], 'id'));
        $this->assertSame(self::NAME_PREFIX . ' Phone A renamed', $lot['emergencyDevices'][0]['name']);

        // B was unlinked from the lot, NOT deleted, and keeps its building.
        $b = $this->getItem($client, $b['id']);
        $this->assertNull($b['parkingLot']);
        $this->assertSame($buildingId, $b['building']['id']);

        // Another lot can't take a device that belongs to this one.
        $otherLotId = $this->createLot($client, [], ' Other Lot');
        $other = $this->getItem($client, $otherLotId);
        $other['emergencyDevices'] = [$lot['emergencyDevices'][0]];
        $this->json($client, 'PUT', '/api/mapitem', $other);
        $this->assertResponseStatusCodeSame(422);

        // Deleting the lot leaves its devices in place.
        $client->request('DELETE', '/api/mapitems/' . $lotId);
        $this->assertResponseIsSuccessful();
        $this->assertNull($this->getItem($client, $a['id'])['parkingLot']);
    }

    private function boot(): array
    {
        $client = static::createClient();
        $em = static::getContainer()->get('doctrine')->getManager();
        $user = new User();
        $user->setUsername(self::USERNAME);
        $user->setEmail(self::USERNAME . '@test.local');
        $user->setPassword('not-used-by-loginUser');
        $user->setEnabled(1);
        $user->setRoles(['ROLE_GLOBAL_ADMIN']);
        $em->persist($user);
        $em->flush();
        $client->loginUser($user);
        return [$client, $em];
    }

    private function emergencyTypeId(EntityManagerInterface $em): int
    {
        return (int) $em->getConnection()->fetchOne('SELECT MIN(id) FROM map_emergency_type');
    }

    private function common(string $name): array
    {
        return [
            'name' => $name,
            'description' => 'Test',
            'alias' => '',
            'admissionsTour' => 0,
            'latitudeIllustration' => 0,
            'longitudeIllustration' => 0,
            'latitudeSatellite' => 0,
            'longitudeSatellite' => 0,
        ];
    }

    private function deviceBody(string $suffix, int $typeId, array $extra): array
    {
        return array_merge($this->common(self::NAME_PREFIX . ' Device ' . $suffix), [
            'itemType' => 'emergency device',
            'type' => ['id' => $typeId],
        ], $extra);
    }

    private function createLot(KernelBrowser $client, array $devices, string $suffix = ' Lot'): int
    {
        $this->json($client, 'POST', '/api/mapitems', array_merge($this->common(self::NAME_PREFIX . $suffix), [
            'itemType' => 'parking',
            'hours' => '',
            'spaces' => 10,
            'hasHandicapSpaces' => false,
            'parkingTypes' => [],
            'emergencyDevices' => $devices,
        ]));
        $this->assertSame(201, $client->getResponse()->getStatusCode(), substr($client->getResponse()->getContent(), 0, 500));
        return (int) json_decode($client->getResponse()->getContent(), true)['id'];
    }

    private function createBuilding(KernelBrowser $client, EntityManagerInterface $em): int
    {
        $this->json($client, 'POST', '/api/mapitems', array_merge($this->common(self::NAME_PREFIX . ' Building'), [
            'itemType' => 'building',
            'hours' => '',
            'address' => '1 Test St',
            'buildingType' => ['id' => (int) $em->getConnection()->fetchOne('SELECT MIN(id) FROM map_building_type')],
            'bathrooms' => [], 'diningOptions' => [], 'emergencyDevices' => [], 'exhibits' => [], 'services' => [], 'dispensers' => [],
        ]));
        $this->assertSame(201, $client->getResponse()->getStatusCode(), substr($client->getResponse()->getContent(), 0, 500));
        return (int) json_decode($client->getResponse()->getContent(), true)['id'];
    }

    private function getItem(KernelBrowser $client, int $id): array
    {
        $client->request('GET', '/api/mapitems/' . $id);
        $this->assertResponseStatusCodeSame(200);
        return json_decode($client->getResponse()->getContent(), true);
    }

    private function json(KernelBrowser $client, string $method, string $url, array $data): void
    {
        $client->request($method, $url, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($data));
    }

    protected function tearDown(): void
    {
        if (static::$booted) {
            $conn = static::getContainer()->get('doctrine')->getManager()->getConnection();
            $conn->executeStatement('DELETE FROM map_item WHERE name LIKE ?', [self::NAME_PREFIX . '%']);
            $conn->executeStatement('DELETE FROM `user` WHERE username = ?', [self::USERNAME]);
        }
        parent::tearDown();
    }
}
