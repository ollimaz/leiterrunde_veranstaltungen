<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Module;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Module\CapabilityDefinition;
use OCA\Leiterrunde\Module\DocumentType;
use OCA\Leiterrunde\Module\IModule;
use OCA\Leiterrunde\Module\OverviewTile;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\LeiterrundeVeranstaltungen\Db\EventFlyerMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerification;
use OCA\LeiterrundeVeranstaltungen\Db\MembershipVerificationMapper;
use OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IUser;
use OCP\IL10N;

class VeranstaltungenModule implements IModule, \OCA\Leiterrunde\Module\IEventCatalog {
	public function __construct(
		private PermissionService $perm,
		private EventMapper $eventMapper,
		private RegistrationMapper $regMapper,
		private \OCA\Leiterrunde\Service\AuditService $audit,
		private ?IL10N $l10n = null,
		private ?MembershipVerificationMapper $membershipMapper = null,
		private ?EventFlyerMapper $flyerMapper = null,
		private ?\OCA\LeiterrundeVeranstaltungen\Service\MembershipService $memberships = null,
		private ?\OCA\LeiterrundeVeranstaltungen\Db\EventTeamMapper $teamMapper = null,
		private ?\OCA\LeiterrundeVeranstaltungen\Db\EventMilestoneMapper $milestoneMapper = null,
	) {
	}

	public function getId(): string {
		return 'leiterrunde_veranstaltungen';
	}

	public function getLabel(): string {
		return 'Veranstaltungen';
	}

	public function getNavUrl(): string {
		return '/apps/leiterrunde_veranstaltungen/';
	}

	public function getCapabilities(): array {
		return [
			new CapabilityDefinition('events.read', $this->l10n->t('Read events'), $this->l10n->t('Events'), ['any']),
			new CapabilityDefinition('events.write', $this->l10n->t('Write events'), $this->l10n->t('Events'), ['vorstand', 'admin']),
			new CapabilityDefinition('registrations.read', $this->l10n->t('See who is registered, and everything about it in the own team'), $this->l10n->t('Events'), ['vorstand', 'kasse', 'admin']),
			new CapabilityDefinition('registrations.details', $this->l10n->t('See all data of registrations without being in the team'), $this->l10n->t('Events'), ['admin']),
			new CapabilityDefinition('messages.send', $this->l10n->t('Write emails to families'), $this->l10n->t('Events'), ['vorstand', 'admin']),
			new CapabilityDefinition('kiosk.sell', $this->l10n->t('Sell at the kiosk'), $this->l10n->t('Events'), ['vorstand', 'kasse', 'admin']),
			new CapabilityDefinition('kiosk.manage', $this->l10n->t('Manage pocket money and limits'), $this->l10n->t('Events'), ['vorstand', 'kasse', 'admin']),
			new CapabilityDefinition('presale.verify', $this->l10n->t('Verify pre-sale access'), $this->l10n->t('Events'), ['vorstand', 'admin']),
			new CapabilityDefinition('flyer.approve', $this->l10n->t('Approve event flyers'), $this->l10n->t('Events'), ['vorstand', 'admin']),
			new CapabilityDefinition('families.read', $this->l10n->t('Read families'), $this->l10n->t('Events'), ['admin']),
			new CapabilityDefinition('families.write', $this->l10n->t('Write/delete families'), $this->l10n->t('Events'), ['admin']),
		];
	}

	public function eventOptions(): array {
		$this->perm->require('events.read');
		$person = $this->perm->currentPerson();
		$own = $person !== null && $this->teamMapper !== null ? $this->teamMapper->eventIdsForPerson($person->getId()) : [];
		// Receipts and books keep their event for years, so Finances still needs the archived ones.
		return array_map(static fn ($e) => [
			'id' => $e->getId(), 'title' => $e->getTitle(), 'start_date' => $e->getStartDate(),
			'in_team' => in_array($e->getId(), $own, true),
		], [...$this->eventMapper->findAll(), ...$this->eventMapper->findArchived()]);
	}

	public function requireEvent(int $id): void {
		$this->perm->require('events.read');
		try {
			$this->eventMapper->find($id);
		} catch (DoesNotExistException) {
			$this->eventMapper->findArchivedById($id);
		}
	}

	public function createEventOption(string $title): int {
		$this->perm->require('events.write');
		$title = trim($title);
		if ($title === '' || mb_strlen($title) > 200) {
			throw new ApiException('Invalid event title', 422);
		}
		$e = new \OCA\LeiterrundeVeranstaltungen\Db\Event();
		$e->setTitle($title);
		$e->setStartDate((new \DateTimeImmutable('today'))->format('Y-m-d'));
		$e->setStatus('draft');
		$e->setCreatedAt(time());
		$e->setUpdatedAt(time());
		$e = $this->eventMapper->insert($e);
		$this->audit->diff('event', $e->getId(), null, ['_action' => 'created']);
		return $e->getId();
	}

	public function getDocumentTypes(): array {
		return [
			new DocumentType('event_flyer', $this->l10n->t('Event flyers'),
				'Leiterrunde/Veranstaltungen/Flyer/{jahr}/{id}',
				['jahr', 'monat', 'datum', 'id']),
		];
	}

	public function getOverviewTiles(IUser $user): array {
		$tiles = [];
		$uid = $user->getUID();
		if ($this->perm->has('events.read', $uid)) {
			$upcoming = [];
			$syncBad = [];
			foreach ($this->eventMapper->findAll(200) as $e) {
				if ($e->getStartDate() >= date('Y-m-d')) {
					$upcoming[] = $e;
				}
				if ($e->getSyncPending()) {
					$syncBad[] = $e;
				}
			}
			usort($upcoming, static fn ($a, $b) => strcmp($a->getStartDate(), $b->getStartDate()));
			$items = [];
			foreach (array_slice($upcoming, 0, 5) as $e) {
				$cnt = count(array_filter($this->regMapper->findForEvent($e->getId()), static fn ($r) => $r->getStatus() === 'active'));
				$cap = $e->getCapacity();
				$items[] = ['label' => $e->getTitle(), 'date' => $e->getStartDate(), 'sublabel' => $cnt . '/' . ($cap ?? '?')];
			}
			$tiles[] = new OverviewTile('events.upcoming', $this->l10n->t('Upcoming events'), 'ok', count($upcoming), $items, '/apps/leiterrunde_veranstaltungen/#/liste');
			$series = [];
			foreach (array_slice($upcoming, 0, 5) as $e) {
				$active = count(array_filter($this->regMapper->findForEvent($e->getId()), static fn ($r) => $r->getStatus() === 'active'));
				$series[] = ['label' => $e->getTitle(), 'value' => $active, 'secondary' => $e->getCapacity() ?? 0, 'state' => 'info'];
			}
			$tiles[] = new OverviewTile('events.registrations', $this->l10n->t('Registrations'), 'info', null, [], '/apps/leiterrunde_veranstaltungen/#/liste', null,
				['type' => 'meters', 'series' => $series]);
			if ($this->perm->has('events.write', $uid)) {
				$items = array_map(static fn ($e) => ['label' => $e->getTitle(), 'sublabel' => $e->getLastSyncStatus()], $syncBad);
				$tiles[] = new OverviewTile('events.syncerrors', $this->l10n->t('Sync errors'), count($syncBad) > 0 ? 'fail' : 'ok', count($syncBad), array_slice($items, 0, 5), '/apps/leiterrunde_veranstaltungen/#/liste');
			}
			if ($this->milestoneMapper !== null && $this->perm->has('events.write', $uid)) {
				$items = [];
				$late = false;
				foreach ($this->milestoneMapper->findArchiveDue(date('Y-m-d', strtotime('+14 days'))) as $m) {
					try {
						$items[] = ['label' => $this->eventMapper->find($m->getEventId())->getTitle(), 'date' => $m->getDueDate()];
						$late = $late || $m->getDueDate() < date('Y-m-d');
					} catch (DoesNotExistException) {
						// deleted in the meantime
					}
				}
				if ($items !== []) {
					$tiles[] = new OverviewTile('events.archive', $this->l10n->t('Events to be archived soon'), $late ? 'warn' : 'info', count($items), array_slice($items, 0, 5), '/apps/leiterrunde_veranstaltungen/#/liste');
				}
			}
			if ($this->membershipMapper !== null && $this->memberships !== null && $this->perm->has('presale.verify', $uid)) {
				$pending = 0;
				$due = 0;
				$dueItems = [];
				foreach ($this->membershipMapper->findAll() as $m) {
					if ($m->getStatus() === MembershipVerification::STATUS_PENDING) {
						$pending++;
					} elseif ($this->memberships->recheckDue($m)) {
						$due++;
						$dueItems[] = ['label' => $m->getGroupName(), 'sublabel' => date('Y-m-d', $m->getConfirmedAt() ?? $m->getVerifiedAt() ?? $m->getClaimedAt())];
					}
				}
				$tiles[] = new OverviewTile('events.memberships.pending', $this->l10n->t('Membership claims'), $pending > 0 ? 'warn' : 'ok', $pending, [], '/apps/leiterrunde_veranstaltungen/#/mitgliedschaften');
				$tiles[] = new OverviewTile('events.memberships.recheck', $this->l10n->t('Membership re-checks due'), $due > 0 ? 'warn' : 'ok', $due, array_slice($dueItems, 0, 5), '/apps/leiterrunde_veranstaltungen/#/mitgliedschaften');
			}
			if ($this->flyerMapper !== null && $this->perm->has('flyer.approve', $uid)) {
				$pendingFlyers = $this->flyerMapper->findPending();
				$tiles[] = new OverviewTile('events.flyers.pending', $this->l10n->t('Flyers awaiting approval'), count($pendingFlyers) > 0 ? 'warn' : 'ok', count($pendingFlyers), [], '/apps/leiterrunde_veranstaltungen/#/liste');
			}
		}
		return $tiles;
	}
}
