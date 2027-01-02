<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2027 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Tests\Unit;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\SettingsService;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Location;
use OCA\LeiterrundeVeranstaltungen\Db\LocationMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Meetup;
use OCA\LeiterrundeVeranstaltungen\Db\MeetupMapper;
use OCA\LeiterrundeVeranstaltungen\Service\LocationService;
use OCA\LeiterrundeVeranstaltungen\Service\MeetupService;
use OCA\LeiterrundeVeranstaltungen\Service\ModuleConfigService;
use OCP\Http\Client\IClientService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class MeetupServiceTest extends TestCase {
	/** @var array<int, Meetup> */
	private array $saved = [];
	private array $config = [];
	private const GROUP = ['title' => 'Gruppenstunde', 'start_date' => '2027-01-07', 'freq' => 'weekly', 'start_time' => '17:00', 'end_time' => '18:30', 'on_website' => true];

	private function service(): MeetupService {
		$mapper = $this->createStub(MeetupMapper::class);
		$mapper->method('findAll')->willReturnCallback(fn () => array_values($this->saved));
		$mapper->method('find')->willReturnCallback(fn (int $id) => $this->saved[$id]);
		$mapper->method('insert')->willReturnCallback(function (Meetup $m) {
			$m->setId(count($this->saved) + 1);
			return $this->saved[$m->getId()] = $m;
		});
		$mapper->method('update')->willReturnArgument(0);
		$place = new Location();
		$place->setId(5);
		$place->setName('Pfarrheim');
		$place->setAddress('Musterweg 1');
		$place->setNotes('Schlüssel beim Küster');
		$places = $this->createStub(LocationMapper::class);
		$places->method('findAll')->willReturn([$place]);
		$places->method('find')->willReturn($place);
		$config = $this->createStub(ModuleConfigService::class);
		$config->method('get')->willReturnCallback(fn (string $k, string $default = '') => ($this->config[$k] ?? '') === '' ? $default : $this->config[$k]);
		$config->method('set')->willReturnCallback(function (string $k, string $v): void { $this->config[$k] = $v; });
		return new MeetupService($mapper, new LocationService($places, $this->createStub(EventMapper::class)), $config,
			$this->createStub(SettingsService::class), $this->createStub(IClientService::class), $this->createStub(LoggerInterface::class));
	}

	public function testBreaksAreLeftOut(): void {
		$s = $this->service();
		[, $m] = $s->save(null, self::GROUP + ['breaks' => [['from' => '2027-02-04', 'to' => '2027-02-12', 'note' => 'Karneval'], ['from' => '2027-01-14', 'to' => '', 'note' => ''], ['from' => '', 'to' => '']]]);
		$this->assertSame(['2027-01-07', '2027-01-21', '2027-01-28', '2027-02-18'], array_slice(MeetupService::days($m, '2027-01-02'), 0, 4));
		$this->assertSame(['from' => '2027-01-14', 'to' => '2027-01-14', 'note' => ''], $m->breakList()[0]);
	}

	public function testTheWebsiteOnlyGetsWhatItShows(): void {
		$s = $this->service();
		$s->save(null, self::GROUP + ['location' => 'Pfarrheim', 'location_id' => 5, 'age_min' => '8', 'age_max' => '', 'breaks' => [['from' => '2027-01-14', 'to' => '']]]);
		$s->save(null, ['title' => 'Intern', 'on_website' => false] + self::GROUP);
		$s->save(null, ['title' => 'Vorbei', 'repeat_until' => '2027-01-31'] + self::GROUP);
		$list = $s->forWebsite('2027-02-01');
		$this->assertCount(1, $list);
		$this->assertSame(['address' => 'Musterweg 1', 'lat' => null, 'lon' => null], $list[0]['place']);
		$this->assertSame([8, null, []], [$list[0]['age_min'], $list[0]['age_max'], $list[0]['breaks']]);
		$this->assertSame('2027-02-04', $list[0]['dates'][0]);
		$this->assertStringNotContainsString('Schlüssel', json_encode($list, JSON_UNESCAPED_UNICODE));
	}

	public function testOnlyWhatFamiliesSeeGoesToTheWebsite(): void {
		$s = $this->service();
		$s->save(null, ['on_website' => false] + self::GROUP);
		$this->assertArrayNotHasKey('meetups_push', $this->config);
		$s->save(1, self::GROUP);
		$this->assertSame('open', $this->config['meetups_push']);
		$this->config['meetups_push'] = '';
		$s->save(1, ['on_website' => false] + self::GROUP);
		$this->assertSame('open', $this->config['meetups_push'], 'it has to disappear there');
		$this->assertSame('off', $s->push('2027-01-02'), 'no website');
	}

	/** @dataProvider wrong */
	public function testWrongEntries(array $change): void {
		$this->expectException(ApiException::class);
		$this->service()->save(null, $change + self::GROUP);
	}

	public static function wrong(): array {
		return [[['title' => ' ']], [['freq' => 'once']], [['start_date' => '2027-02-30']], [['start_time' => '25:00']], [['end_time' => '17:00']], [['repeat_until' => '2026-01-01']],
			[['age_min' => 12, 'age_max' => 8]], [['age_min' => 'x']], [['breaks' => [['from' => '2027-02-04', 'to' => '2027-02-01']]]]];
	}
}
