<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Location;
use OCA\LeiterrundeVeranstaltungen\Db\LocationMapper;
use OCA\LeiterrundeVeranstaltungen\Service\GeocodeService;
use OCA\LeiterrundeVeranstaltungen\Service\LocationService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\TestCase;

class LocationServiceTest extends TestCase {
	/** @var array<int, Location> */
	private array $saved = [];
	private array $moved = [];

	private function service(): LocationService {
		$mapper = $this->createStub(LocationMapper::class);
		$mapper->method('findAll')->willReturnCallback(fn () => array_values($this->saved));
		$mapper->method('find')->willReturnCallback(fn (int $id) => $this->saved[$id] ?? throw new DoesNotExistException(''));
		$mapper->method('insert')->willReturnCallback(function (Location $l) {
			$l->setId(count($this->saved) + 1);
			return $this->saved[$l->getId()] = $l;
		});
		$mapper->method('update')->willReturnArgument(0);
		$mapper->method('delete')->willReturnCallback(function (Location $l) {
			unset($this->saved[$l->getId()]);
			return $l;
		});
		$events = $this->createStub(EventMapper::class);
		$events->method('moveLocation')->willReturnCallback(function (int $from, ?int $to) { $this->moved[] = [$from, $to]; });
		return new LocationService($mapper, $events);
	}

	public function testTheSameNameInAnotherSpelling(): void {
		$this->assertSame(LocationService::key('Köln,  Musterstr. 3'), LocationService::key('koeln musterstraße 3'));
		$this->assertSame('strand', LocationService::key('Strand'));
		$this->assertFalse(LocationService::isPlace('noch offen'));
		$this->assertTrue(LocationService::isPlace('Offenburg'));
	}

	public function testAnEventFindsItsSavedLocation(): void {
		$service = $this->service();
		$service->create(['name' => 'Jugendhof Pallotti']);
		$event = new Event();
		$this->assertSame(['location' => 'jugendhof  pallotti'], $service->connect($event, ['location' => 'jugendhof  pallotti', 'location_id' => null, 'new_location' => true]));
		$this->assertSame(1, $event->getLocationId());
		$this->assertCount(1, $this->saved, 'no second entry');
		$this->assertSame(['location' => 'Jugendhof Pallotti'], $service->connect(new Event(), ['location_id' => 1]), 'the name is the text if there is none');
	}

	public function testANewOneIsOnlySavedOnRequest(): void {
		$service = $this->service();
		$event = new Event();
		$service->connect($event, ['location' => 'Biggesee']);
		$this->assertNull($event->getLocationId());
		$service->connect($event, ['location' => 'noch offen', 'new_location' => true]);
		$this->assertSame([], $this->saved);
		$service->connect($event, ['location' => 'Biggesee', 'new_location' => true]);
		$this->assertSame('Biggesee', $this->saved[$event->getLocationId()]->getName());
	}

	public function testTheConnectionStaysWhenOnlyOtherFieldsChange(): void {
		$service = $this->service();
		$event = new Event();
		$event->setLocation('Alter Name');
		$event->setLocationId(7);
		$service->connect($event, ['title' => 'Lager']);
		$service->connect($event, ['location' => 'Alter Name']);
		$this->assertSame(7, $event->getLocationId());
		$service->connect($event, ['location' => null]);
		$this->assertNull($event->getLocationId());
	}

	public function testAnUnknownLocationIsRefused(): void {
		$this->expectException(ApiException::class);
		$this->service()->connect(new Event(), ['location_id' => 99]);
	}

	public function testTheWebsiteNeverGetsTheNotes(): void {
		$service = $this->service();
		$service->create(['name' => 'Jugendhof', 'notes' => 'Schlüssel bei Frau Muster', 'address' => ' Weg 1,  57368 Ort ', 'lat' => 51.1234567, 'lon' => 8]);
		$event = new Event();
		$this->assertNull($service->forWebsite($event));
		$event->setLocationId(1);
		$this->assertSame(['address' => 'Weg 1, 57368 Ort', 'lat' => 51.123457, 'lon' => 8.0], $service->forWebsite($event));
		$service->update(1, ['on_website' => false]);
		$this->assertNull($service->forWebsite($event));
	}

	public function testMergingKeepsNotesAndPoint(): void {
		$service = $this->service();
		$service->create(['name' => 'Jugendhof', 'notes' => 'Gute Küche']);
		$service->create(['name' => 'Jugendhof Ort', 'notes' => '60 Betten', 'lat' => 51.5, 'lon' => 8.5, 'on_website' => false]);
		$to = $service->merge(2, 1);
		$this->assertSame(["Gute Küche\n\n60 Betten", 51.5, 0], [$to->getNotes(), $to->getLat(), $to->getOnWebsite()]);
		$this->assertSame([[2, 1]], $this->moved);
		$this->assertArrayNotHasKey(2, $this->saved);
		$this->expectException(ApiException::class);
		$service->merge(1, 1);
	}

	/** @dataProvider wrong */
	public function testWrongValuesAreRefused(array $data): void {
		$service = $this->service();
		$service->create(['name' => 'Jugendhof']);
		$this->expectException(ApiException::class);
		$service->create($data);
	}

	public static function wrong(): array {
		return [
			'no name' => [[]], 'only signs' => [['name' => ' – ']], 'taken' => [['name' => 'JUGENDHOF']], 'not text' => [['name' => ['x']]],
			'half a point' => [['name' => 'A', 'lat' => 51]], 'off the earth' => [['name' => 'A', 'lat' => 91, 'lon' => 8]],
			'long notes' => [['name' => 'A', 'notes' => str_repeat('x', 10001)]],
		];
	}

	public function testAnAddressAsOnALetter(): void {
		$this->assertSame('Musterweg 3, 57368 Lennestadt', GeocodeService::address(['road' => 'Musterweg', 'house_number' => '3', 'postcode' => '57368', 'town' => 'Lennestadt', 'country' => 'Deutschland']));
		$this->assertSame('Attendorn', GeocodeService::address(['city' => 'Attendorn']));
		$this->assertSame('', GeocodeService::address([]));
	}
}
