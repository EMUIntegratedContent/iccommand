# Emergency devices: building and parking lot links

An emergency device (`MapEmergency`, item type `emergency device`) can be linked to a building, a
parking lot, both, or neither (free-floating). The links are independent; nothing enforces one
over the other.

| Link | Column | On delete of the building / lot |
|---|---|---|
| Building | `map_emergency.building_id` -> `map_building` | device stays, `building_id` set to NULL |
| Parking lot | `map_emergency.parking_id` -> `map_parking` | device stays, `parking_id` set to NULL |

## Public feed

`GET /api/external/mapitems` (and the authenticated `GET /api/mapitems[/{id}]`) serialize, for a device:

```json
{ "itemType": "emergency device", "type": {...},
  "building":   { "id": 12, "name": "Pray-Harrold" },
  "parkingLot": { "id": 40, "name": "Lot 7" } }
```

`building` and `parkingLot` are each an `{id, name}` object or `null`. A parking lot lists its devices
as `emergencyDevices`. Devices nested there omit `building` and `parkingLot` (the lot is the parent);
the same device's own top-level entry keeps both. (A building's nested devices still carry `building`.)

## Managing links

- **On the device:** the device form has "Building" and "Parking lot" selects (both optional). The
  parking lot options come from `GET /api/mapparkinglots/` (`[{id, name}]`, map view role).
  `POST /api/mapitems` and `PUT /api/mapitem` accept `parkingLot: {id}` or `null`. An unknown id is a 404.
- **On the parking lot:** the parking lot form has an Emergency Devices section, like a building's tab.
  `POST`/`PUT` of a parking lot accept `emergencyDevices: [{id?, name, type: {id}}]`. Devices without an
  `id` are created. Devices listed with an `id` are updated and linked to the lot.
  A device that already belongs to a different lot is rejected (422).

## Removing a device from a parking lot

Unlike a building (where removing a device from its list deletes it), removing a device from a
parking lot's list only **unlinks** it: `parking_id` becomes NULL and the device, along with any
building link, is kept. Delete the device itself from its own page.

Migration: `Version20261209000000` (adds `map_emergency.parking_id`; safe to re-run; back up before rolling back).
