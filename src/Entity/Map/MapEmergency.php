<?php

namespace App\Entity\Map;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: "App\Repository\Map\MapEmergencyRepository")]
#[ORM\Table(name: 'map_emergency')]
class MapEmergency extends MapItem
{
	const ITEM_TYPE = 'emergency device';

	/**
	 * Emergency device is of one type
	 */
	#[ORM\ManyToOne(targetEntity: "MapEmergencyType")]
	#[ORM\JoinColumn(name: "type_id", referencedColumnName: "id")]
	#[Groups("bldgs")]
	private $type;

	/**
	 * Many emergency devices can belong to one building.
	 */
	#[ORM\ManyToOne(targetEntity: "MapBuilding", inversedBy: "emergencyDevices")]
	#[ORM\JoinColumn(name: "building_id", referencedColumnName: "id", nullable: true, onDelete: "SET NULL")]
	private $building;

	/**
	 * Many emergency devices can be in or next to one parking lot. Independent of the building link; either, both or neither may be set.
	 */
	#[ORM\ManyToOne(targetEntity: "MapParking", inversedBy: "emergencyDevices")]
	#[ORM\JoinColumn(name: "parking_id", referencedColumnName: "id", nullable: true, onDelete: "SET NULL")]
	private $parkingLot;

	#[SerializedName("itemType")]
	#[Groups("bldgs")]
	public function getItemType(): string
	{
		return self::ITEM_TYPE;
	}

	public function getType(): ?MapEmergencyType
	{
		return $this->type;
	}

	public function setType(?MapEmergencyType $type): void
	{
		$this->type = $type;
	}

	public function getBuilding(): ?MapBuilding
	{
		return $this->building;
	}

	public function setBuilding(?MapBuilding $building): void
	{
		$this->building = $building;
	}

	/**
	 * Return details about the associated building (avoids a 'circular reference' error when trying to return the actual MapBuilding model)
	 */
	#[SerializedName("building")]
	#[Groups("bldgs")]
	public function getBuildingFrontend(): ?array
	{
		if (!$this->building) {
			return null;
		}
		return ['id' => $this->building->getId(), 'name' => $this->building->getName()];
	}

	public function getParkingLot(): ?MapParking
	{
		return $this->parkingLot;
	}

	public function setParkingLot(?MapParking $parkingLot): void
	{
		$this->parkingLot = $parkingLot;
	}

	/**
	 * Return details about the associated parking lot (avoids a 'circular reference' error when trying to return the actual MapParking model)
	 */
	#[SerializedName("parkingLot")]
	#[Groups("bldgs")]
	public function getParkingLotFrontend(): ?array
	{
		if (!$this->parkingLot) {
			return null;
		}
		return ['id' => $this->parkingLot->getId(), 'name' => $this->parkingLot->getName()];
	}
}
