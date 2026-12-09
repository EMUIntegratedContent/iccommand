<?php

namespace App\Tests\Api\Map;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Emergency devices can be linked to a parking lot as well as (or instead of) a building. The link
 * is made from the device; the parking lot form only lists its devices and can unlink them. Test
 * rows are ZZ-prefixed and the temp user zz_mapparking_-prefixed; tearDown removes both.
 */
class MapEmergencyParkingTest extends WebTestCase
{
    private const NAME_PREFIX = 'ZZ Map Parking Test';
    private const USERNAME = 'zz_mapparking_admin';

    public function testDeviceLinksToParkingLotAndBuilding(): void
    {
        [$client, $em] = $this->boot();
        $typeId = $this->emergencyTypeId($em);
        $lotId = $this->createLot($client);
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

    public function testUnlinkDevicesFromParkingLotForm(): void
    {
        [$client, $em] = $this->boot();
        $typeId = $this->emergencyTypeId($em);
        $lotId = $this->createLot($client);
        $buildingId = $this->createBuilding($client, $em);

        // Devices are linked from the device side (the lot form only lists and unlinks them).
        $ids = [];
        foreach (['A', 'B'] as $suffix) {
            $this->json($client, 'POST', '/api/mapitems', $this->deviceBody($suffix, $typeId, ['parkingLot' => ['id' => $lotId], 'building' => ['id' => $buildingId]]));
            $this->assertResponseStatusCodeSame(201);
            $ids[$suffix] = json_decode($client->getResponse()->getContent(), true)['id'];
        }
        $lot = $this->getItem($client, $lotId);
        $this->assertEqualsCanonicalizing(array_values($ids), array_column($lot['emergencyDevices'], 'id'));
        $this->assertArrayNotHasKey('parkingLot', $lot['emergencyDevices'][0]);

        // Saving the lot with B removed from its list unlinks B; it is NOT deleted and keeps its building.
        $lot['emergencyDevices'] = array_values(array_filter($lot['emergencyDevices'], fn (array $d) => $d['id'] === $ids['A']));
        $this->json($client, 'PUT', '/api/mapitem', $lot);
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame([$ids['A']], array_column($this->getItem($client, $lotId)['emergencyDevices'], 'id'));
        $b = $this->getItem($client, $ids['B']);
        $this->assertNull($b['parkingLot']);
        $this->assertSame($buildingId, $b['building']['id']);

        // The lot form can't link a device: listing B again (or a brand-new one) changes nothing.
        $lot = $this->getItem($client, $lotId);
        $lot['emergencyDevices'][] = ['id' => $ids['B'], 'name' => 'x', 'type' => ['id' => $typeId]];
        $lot['emergencyDevices'][] = ['name' => self::NAME_PREFIX . ' Sneaky', 'type' => ['id' => $typeId]];
        $this->json($client, 'PUT', '/api/mapitem', $lot);
        $this->assertResponseStatusCodeSame(201);
        $this->assertSame([$ids['A']], array_column($this->getItem($client, $lotId)['emergencyDevices'], 'id'));
        $this->assertNull($this->getItem($client, $ids['B'])['parkingLot']);

        // Deleting the lot leaves its devices in place.
        $client->request('DELETE', '/api/mapitems/' . $lotId);
        $this->assertResponseIsSuccessful();
        $this->assertNull($this->getItem($client, $ids['A'])['parkingLot']);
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

    private function createLot(KernelBrowser $client, string $suffix = ' Lot'): int
    {
        $this->json($client, 'POST', '/api/mapitems', array_merge($this->common(self::NAME_PREFIX . $suffix), [
            'itemType' => 'parking',
            'hours' => '',
            'spaces' => 10,
            'hasHandicapSpaces' => false,
            'parkingTypes' => [],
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
