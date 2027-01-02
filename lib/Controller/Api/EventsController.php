<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Controller\Api;

use OCA\Leiterrunde\Controller\Api\ApiController;
use OCA\Leiterrunde\AppInfo\Application;
use OCA\LeiterrundeVeranstaltungen\Db\AttendanceMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventCost;
use OCA\LeiterrundeVeranstaltungen\Db\EventCostMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventFlyerMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventMapper;
use OCA\LeiterrundeVeranstaltungen\Db\MailTemplateMapper;
use OCA\LeiterrundeVeranstaltungen\Db\EventMilestone;
use OCA\LeiterrundeVeranstaltungen\Db\EventMilestoneMapper;
use OCA\Leiterrunde\Db\PersonMapper;
use OCA\Leiterrunde\Exception\ApiException;
use OCA\Leiterrunde\Service\AuditService;
use OCA\Leiterrunde\Service\PermissionService;
use OCA\Leiterrunde\Service\SettingsService;
use OCA\LeiterrundeVeranstaltungen\Service\ConsentService;
use OCA\LeiterrundeVeranstaltungen\Service\Sync\EventSyncService;
use OCA\LeiterrundeVeranstaltungen\Service\AgeRange;
use OCA\LeiterrundeVeranstaltungen\Service\EventAccountService;
use OCA\LeiterrundeVeranstaltungen\Service\EventArchiveService;
use OCA\LeiterrundeVeranstaltungen\Service\EventFolderService;
use OCA\LeiterrundeVeranstaltungen\Service\EventMailService;
use OCA\LeiterrundeVeranstaltungen\Service\EventMilestoneService;
use OCA\LeiterrundeVeranstaltungen\Service\EventNotifyService;
use OCA\LeiterrundeVeranstaltungen\Service\EventTemplateService;
use OCA\LeiterrundeVeranstaltungen\Service\KioskService;
use OCA\LeiterrundeVeranstaltungen\Service\LocationService;
use OCA\LeiterrundeVeranstaltungen\Service\MailContext;
use OCA\LeiterrundeVeranstaltungen\Service\MailText;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationAccessService;
use OCA\LeiterrundeVeranstaltungen\Service\RegistrationApprovalService;
use OCA\LeiterrundeVeranstaltungen\Service\ScheduleService;
use OCA\LeiterrundeVeranstaltungen\Service\TeamService;
use OCA\LeiterrundeVeranstaltungen\Service\TicketService;
use OCA\LeiterrundeVeranstaltungen\Service\WebTags;
use OCA\Leiterrunde\Module\ITrainingCheckProvider;
use OCA\Leiterrunde\Module\ModuleRegistry;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

class EventsController extends ApiController {
	public function __construct(
		IRequest $request,
		LoggerInterface $logger,
		private PermissionService $perm,
		private EventMapper $mapper,
		private TeamService $team,
		private \OCA\LeiterrundeVeranstaltungen\Db\RegistrationMapper $regMapper,
		private \OCA\LeiterrundeVeranstaltungen\Db\PresaleAccessMapper $presaleAccessMapper,
		private EventFlyerMapper $flyerMapper,
		private \OCA\Leiterrunde\Service\DocumentStorageService $flyerStorage,
		private EventCostMapper $costMapper,
		private EventMilestoneMapper $milestoneMapper,
		private PersonMapper $personMapper,
		private ModuleRegistry $modules,
		private EventSyncService $syncService,
		private EventTemplateService $templates,
		private MailContext $mailContext,
		private MailTemplateMapper $mailTemplates,
		private EventMilestoneService $milestones,
		private EventMailService $mails,
		private KioskService $kiosk,
		private SettingsService $settings,
		private AuditService $audit,
		private RegistrationAccessService $access,
		private ScheduleService $schedule,
		private EventArchiveService $archive,
		private AttendanceMapper $attendance,
		private EventFolderService $folders,
		private EventNotifyService $notify,
		private EventAccountService $account,
		private RegistrationApprovalService $approval,
		private LocationService $locations,
	) {
		parent::__construct(Application::APP_ID, $request, $logger);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('events.read');
			return array_map(static fn ($e) => $e->jsonSerialize(), $this->mapper->findAll());
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function show(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('events.read');
			$e = $this->mapper->find($id);
			return $e->jsonSerialize() + ['registration_details' => $this->access->seesDetails($id)] + $this->website($e);
		});
	}

	/**
	 * Whether the plugin on the website knows where to show an event and its team (null before the first push),
	 * and whether confirming registrations waits for a bank account.
	 */
	private function website(Event $e): array {
		return ['website_visibility' => $this->syncService->websiteHas('event_visibility'), 'website_team' => $this->syncService->websiteHas('event_team'), 'website_place' => $this->syncService->websiteHas('event_place'), 'needs_account' => $this->account->blocks($e)];
	}

	#[NoAdminRequired]
	public function create(
		?string $title = null,
		?string $start_date = null,
		?string $template = null,
		?string $description = null,
		?string $end_date = null,
		?string $location = null,
		?float $fee = null,
		?int $capacity = null,
		?string $reg_deadline = null,
		?string $reg_fields = null,
		?string $event_type = null,
		?string $audience = null,
		?bool $presale_enabled = null,
		?string $presale_until = null,
		?int $verification_valid_days = null,
		?int $reg_start_at = null,
		?bool $reg_paused = null,
		?array $tickets = null,
		?int $age_min = null,
		?int $age_max = null,
		?string $confirmation = null,
		?int $bank_account_id = null,
		?string $contact_email = null,
		?int $location_id = null,
		bool $new_location = false,
	): JSONResponse {
		return $this->wrap(function () use ($title, $start_date, $template, $description, $end_date, $location, $fee, $capacity, $reg_deadline, $reg_fields, $event_type, $audience, $presale_enabled, $presale_until, $verification_valid_days, $reg_start_at, $reg_paused, $tickets, $age_min, $age_max, $confirmation, $bank_account_id, $contact_email, $location_id, $new_location) {
			$this->perm->require('events.write');
			$e = new Event();
			$provided = array_filter(
				compact('title', 'description', 'end_date', 'location', 'fee', 'capacity', 'reg_deadline', 'reg_fields', 'presale_enabled', 'presale_until', 'verification_valid_days', 'reg_start_at', 'reg_paused', 'tickets', 'age_min', 'age_max', 'confirmation', 'bank_account_id', 'contact_email'),
				static fn ($v) => $v !== null
			);
			if ($template !== null && $template !== '') {
				if ($this->templates->get($template) === null) {
					throw new ApiException('Unknown template', 422);
				}
				if ($start_date === null || \DateTimeImmutable::createFromFormat('!Y-m-d', $start_date) === false) {
					throw new ApiException('Start date required', 422);
				}
				$this->templates->applyTo($e, $template, $provided, $start_date);
				$mail = $this->mailTemplates->findById($this->templates->get($template)['mail_template_id'] ?? null);
				if ($mail !== null) {
					$e->setMailConfirmation((string)json_encode(['subject' => $mail->getSubject(), 'body' => $mail->getBody()], JSON_UNESCAPED_UNICODE));
				}
			}
			$this->applyFields($e, $this->locations->connect($e, array_merge($provided, array_filter(
				compact('start_date', 'event_type', 'audience', 'location_id'),
				static fn ($v) => $v !== null
			), ['new_location' => $new_location])));
			$e->setStatus('draft');
			$e->setCreatedAt(time());
			$e->setUpdatedAt(time());
			$e = $this->mapper->insert($e);
			if ($template !== null && $template !== '') {
				$definition = $this->templates->get($template);
				if ($definition !== null) {
					$this->milestones->materialize($e, $definition['milestones'] ?? [], $this->milestoneMapper);
					if ($definition['day_plan'] !== []) {
						$this->schedule->applyPlan($e, $definition['day_plan']);
					}
				}
			}
			$this->archive->plan($e, $this->archive->suggestedDate($e, date('Y-m-d')), date('Y-m-d'));
			$this->audit->diff('event', $e->getId(), null, ['_action' => 'created']);
			return new JSONResponse($e->jsonSerialize(), Http::STATUS_CREATED);
		});
	}

	#[NoAdminRequired]
	public function update(
		int $id,
		?string $title = null,
		?string $start_date = null,
		?string $description = null,
		?string $end_date = null,
		?string $location = null,
		?float $fee = null,
		?int $capacity = null,
		?string $reg_deadline = null,
		?string $reg_fields = null,
		?string $status = null,
		?string $event_type = null,
		?string $audience = null,
		?bool $presale_enabled = null,
		?string $presale_until = null,
		?int $verification_valid_days = null,
		?int $reg_start_at = null,
		?bool $reg_paused = null,
		?array $tickets = null,
		?int $age_min = null,
		?int $age_max = null,
		?string $confirmation = null,
		?int $bank_account_id = null,
		?string $contact_email = null,
		?bool $reg_enabled = null,
		?string $web_visibility = null,
		?string $web_tags = null,
		?string $web_team = null,
		?string $terms_url = null,
		?int $location_id = null,
		bool $new_location = false,
	): JSONResponse {
		return $this->wrap(function () use ($id, $title, $start_date, $description, $end_date, $location, $fee, $capacity, $reg_deadline, $reg_fields, $status, $event_type, $audience, $presale_enabled, $presale_until, $verification_valid_days, $reg_start_at, $reg_paused, $tickets, $age_min, $age_max, $confirmation, $bank_account_id, $contact_email, $reg_enabled, $web_visibility, $web_tags, $web_team, $terms_url, $location_id, $new_location) {
			$this->perm->require('events.write');
			$e = $this->mapper->find($id);
			$before = $e->jsonSerialize();
			$blocked = $this->account->blocks($e);
			$params = $this->request->getParams();
			$data = compact('title', 'start_date', 'description', 'end_date', 'location', 'fee', 'capacity', 'reg_deadline', 'reg_fields', 'event_type', 'audience', 'presale_enabled', 'presale_until', 'verification_valid_days', 'reg_start_at', 'reg_paused', 'tickets', 'age_min', 'age_max', 'confirmation', 'bank_account_id', 'contact_email', 'reg_enabled', 'web_visibility', 'web_tags', 'web_team', 'terms_url', 'location_id', 'new_location');
			foreach (array_keys($data) as $k) {
				if (!array_key_exists($k, $params)) {
					unset($data[$k]);
				}
			}
			$this->applyFields($e, $this->locations->connect($e, $data), true);
			if ($status !== null && in_array($status, ['draft', 'published'], true)) {
				$e->setStatus($status);
			}
			$e->setUpdatedAt(time());
			$sync = null;
			if ($e->getStatus() === 'published') {
				$e->setSyncPending(true);
				$sync = $this->syncService->push($e);
			} else {
				$e = $this->mapper->update($e);
			}
			$this->schedule->follow($e, $before['start_date'], $before['end_date']);
			$this->archive->follow($e, $before['start_date'], $before['end_date'], date('Y-m-d'));
			$this->audit->diff('event', $e->getId(), $before, $e->jsonSerialize());
			if ($blocked && $this->approval->approveWaiting($e) !== []) {
				$this->syncService->announceRegistrations($id);
			}
			$out = $e->jsonSerialize() + $this->website($e);
			if ($sync !== null) {
				$out['sync_result'] = $sync;
			}
			return $out;
		});
	}

	#[NoAdminRequired]
	public function destroy(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('events.write');
			$event = $this->folders->closeLinks($this->mapper->find($id)); // folders and photos stay
			$this->kiosk->deleteForEvent($id);
			$this->milestoneMapper->deleteForEvent($id);
			$this->schedule->deleteForEvent($id);
			$this->presaleAccessMapper->deleteForEvent($id);
			foreach ($this->flyerMapper->findForEvent($id) as $flyer) {
				try {
					$this->flyerStorage->get($flyer->getFileOwner(), $flyer->getFileId())->delete();
				} catch (\Throwable) {
					// file already gone — the metadata rows are removed regardless
				}
			}
			$this->flyerMapper->deleteForEvent($id);
			$this->mails->deleteForEvent($id);
			$this->mapper->delete($event);
			$this->audit->diff('event', $id, null, ['_action' => 'deleted']);
			$this->syncService->announceDeletion($event);
			return ['ok' => true];
		});
	}

	#[NoAdminRequired]
	public function publish(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('events.write');
			$e = $this->mapper->find($id);
			$res = $this->syncService->push($e);
			return ['ok' => $res['ok'], 'error' => $res['error'], 'event' => $this->mapper->find($id)->jsonSerialize()];
		});
	}

	/* ---- Team ---- */

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function team(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('events.read');
			$event = $this->mapper->find($id);
			$at = \DateTimeImmutable::createFromFormat('!Y-m-d', $event->getStartDate()) ?: new \DateTimeImmutable('today');
			$canFz = $this->perm->has('fz.read');
			$out = [];
			$team = $this->team->members($id);
			$visits = $this->attendance->findForPersons(array_column($team, 'person_id'));
			foreach ($team as $row) {
				$row['visits'] = count($visits[$row['person_id']] ?? []);
				try {
					$p = $this->personMapper->find($row['person_id']);
					$row['has_account'] = (string)$p->getNcUserId() !== '';
					$row['person_name'] = trim($p->getFirstName() . ' ' . $p->getLastName());
					$checkProvider = $this->modules->provider(ITrainingCheckProvider::class);
					if ($checkProvider !== null) {
						$check = $checkProvider->betreuerCheck($row['person_id'], $at, $canFz);
						$row['check'] = ['overall' => $check['overall'], 'fz' => $check['fz']];
					}
				} catch (\Throwable) {
					$row['check'] = null;
				}
				$out[] = $row;
			}
			return $out;
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function templates(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('events.read');
			return $this->templates->list();
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function templatePresets(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('events.read');
			return [
				'reg_field_sets' => $this->templates->listRegFieldSets(),
				'milestone_sets' => $this->templates->listMilestoneSets(),
			];
		});
	}

	#[NoAdminRequired]
	public function regFieldSetCreate(): JSONResponse {
		return $this->wrap(fn () => $this->presetCreate('reg_fields'));
	}

	#[NoAdminRequired]
	public function regFieldSetUpdate(string $id): JSONResponse {
		return $this->wrap(fn () => $this->presetUpdate('reg_fields', $id));
	}

	#[NoAdminRequired]
	public function regFieldSetDelete(string $id): JSONResponse {
		return $this->wrap(fn () => $this->presetDelete('reg_fields', $id));
	}

	#[NoAdminRequired]
	public function milestoneSetCreate(): JSONResponse {
		return $this->wrap(fn () => $this->presetCreate('milestones'));
	}

	#[NoAdminRequired]
	public function milestoneSetUpdate(string $id): JSONResponse {
		return $this->wrap(fn () => $this->presetUpdate('milestones', $id));
	}

	#[NoAdminRequired]
	public function milestoneSetDelete(string $id): JSONResponse {
		return $this->wrap(fn () => $this->presetDelete('milestones', $id));
	}

	#[NoAdminRequired]
	public function templateCreate(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('events.write');
			$params = $this->request->getParams();
			$rawId = $params['id'] ?? '';
			$rawLabel = $params['label'] ?? '';
			if (!is_scalar($rawId) || !is_scalar($rawLabel)) {
				throw new ApiException('Invalid template label', 422);
			}
			$id = trim((string)$rawId);
			if ($id === '') {
				$id = $this->templates->suggestId((string)$rawLabel);
			}
			if ($this->templates->get($id) !== null) {
				throw new ApiException('Template already exists', 422);
			}
			return new JSONResponse($this->templates->save($id, $params), Http::STATUS_CREATED);
		});
	}

	#[NoAdminRequired]
	public function templateUpdate(string $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('events.write');
			if ($this->templates->get($id) === null) {
				throw new ApiException('Unknown template', 422);
			}
			return $this->templates->save($id, $this->request->getParams());
		});
	}

	#[NoAdminRequired]
	public function templateDelete(string $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('events.write');
			$this->templates->delete($id);
			return ['ok' => true];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function teamRoles(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('events.read');
			return $this->team->rolesWithUse();
		});
	}

	/** Whoever has a role that counts as in charge is named to the families, so this takes more than events.write. */
	#[NoAdminRequired]
	public function teamRolesSave(array $roles): JSONResponse {
		return $this->wrap(function () use ($roles) {
			$this->perm->require('settings.manage');
			$before = $this->team->roles();
			$this->team->saveRoles($roles); // EventMailJob tells the website about other names
			$this->audit->diff('team_roles', 1, ['roles' => $before], ['roles' => $this->team->roles()]);
			return $this->team->rolesWithUse();
		});
	}

	#[NoAdminRequired]
	public function teamAdd(int $id, int $person_id, ?string $role = null, array $roles = []): JSONResponse {
		return $this->wrap(function () use ($id, $person_id, $role, $roles) {
			$this->perm->require('events.write');
			$event = $this->mapper->find($id);
			$this->personMapper->find($person_id);
			$wanted = (string)$role === '' ? $roles : [$role, ...$roles];
			return new JSONResponse($this->changeTeam($event, fn () => $this->team->add($id, $person_id, $wanted)), Http::STATUS_CREATED);
		});
	}

	#[NoAdminRequired]
	public function teamUpdate(int $id, int $member_id, array $roles): JSONResponse {
		return $this->wrap(function () use ($id, $member_id, $roles) {
			$this->perm->require('events.write');
			return $this->changeTeam($this->mapper->find($id), fn () => $this->team->setRoles($id, $member_id, $roles));
		});
	}

	#[NoAdminRequired]
	public function teamRemove(int $id, int $member_id): JSONResponse {
		return $this->wrap(function () use ($id, $member_id) {
			$this->perm->require('events.write');
			$this->changeTeam($this->mapper->find($id), fn () => $this->team->remove($id, $member_id));
			return ['ok' => true];
		});
	}

	/** The website shows names of the team and keeps a copy of the confirmation, which can name the people in charge. */
	private function changeTeam(Event $event, callable $change): mixed {
		$today = date('Y-m-d');
		$before = $this->team->state($event, $today);
		$result = $change();
		if ($event->getStatus() === 'published' && $this->team->state($event, $today) !== $before) {
			$event->setSyncPending(true);
			$this->syncService->push($event); // keeps it pending if the website does not answer
		}
		return $result;
	}

	/* ---- Kosten / Kalkulation ---- */

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function costs(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('events.read');
			$this->mapper->find($id);
			return array_map(static fn ($c) => $c->jsonSerialize(), $this->costMapper->findForEvent($id));
		});
	}

	#[NoAdminRequired]
	public function costAdd(int $id, string $label, float $amount, ?string $category = null): JSONResponse {
		return $this->wrap(function () use ($id, $label, $amount, $category) {
			$this->perm->require('events.write');
			$this->mapper->find($id);
			$c = new EventCost();
			$c->setEventId($id);
			$c->setLabel($label);
			$c->setAmount(number_format($amount, 2, '.', ''));
			$c->setCategory($category);
			return new JSONResponse($this->costMapper->insert($c)->jsonSerialize(), Http::STATUS_CREATED);
		});
	}

	#[NoAdminRequired]
	public function costRemove(int $id, int $cost_id): JSONResponse {
		return $this->wrap(function () use ($id, $cost_id) {
			$this->perm->require('events.write');
			$this->mapper->find($id);
			$c = $this->costMapper->find($cost_id);
			if ($c->getEventId() !== $id) {
				throw new ApiException('Not found', 404);
			}
			$this->costMapper->delete($c);
			return ['ok' => true];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function calculation(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('events.read');
			$event = $this->mapper->find($id);
			$total = 0.0;
			foreach ($this->costMapper->findForEvent($id) as $c) {
				$total += (float)$c->getAmount();
			}
			$capacity = $event->getCapacity();
			$out = [
				'total' => round($total, 2),
				'capacity' => $capacity,
				'suggested_fee' => ($capacity !== null && $capacity > 0) ? round($total / $capacity, 2) : null,
				'fee' => $event->getFee(),
			];
			if ($this->perm->has('finance.read')) {
				$accounting = $this->modules->provider(\OCA\Leiterrunde\Module\IEventAccountingProvider::class);
				if ($accounting !== null) {
					$out['actual'] = $accounting->eventAccounting($id);
				}
			}
			return $out;
		});
	}

	/* ---- Timeline / Deadlines / Zuschüsse ---- */

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function milestones(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('events.read');
			$this->mapper->find($id);
			return array_map(static fn ($m) => $m->jsonSerialize(), $this->milestoneMapper->findForEvent($id));
		});
	}

	#[NoAdminRequired]
	public function milestoneAdd(int $id): JSONResponse {
		return $this->wrap(function () use ($id) {
			$this->perm->require('events.write');
			$event = $this->mapper->find($id);
			if ($this->request->getParam('kind') === EventMilestoneService::ARCHIVE) {
				return $this->planArchive($event);
			}
			$data = $this->milestones->validate($this->milestoneInput());
			$m = new EventMilestone();
			$m->setEventId($id);
			$this->milestones->fill($m, $data);
			$m->setCreatedAt(time());
			$m->setUpdatedAt(time());
			$m = $this->milestoneMapper->insert($m);
			$this->timelineChanged($event, $m, 'added');
			return new JSONResponse($m->jsonSerialize(), Http::STATUS_CREATED);
		});
	}

	#[NoAdminRequired]
	public function milestoneUpdate(int $id, int $milestone_id): JSONResponse {
		return $this->wrap(function () use ($id, $milestone_id) {
			$this->perm->require('events.write');
			$m = $this->milestoneMapper->find($milestone_id);
			if ($m->getEventId() !== $id) {
				throw new ApiException('Not found', 404);
			}
			$event = $this->mapper->find($id);
			if ($m->getKind() === EventMilestoneService::ARCHIVE) {
				return $this->planArchive($event); // only its date can change
			}
			$data = $this->milestones->validate(array_merge($m->jsonSerialize(), $this->milestoneInput()));
			$before = $m->jsonSerialize();
			$this->milestones->fill($m, $data);
			$m->setUpdatedAt(time());
			$m = $this->milestoneMapper->update($m);
			$this->audit->diff('event_milestone', $m->getId(), $before, $m->jsonSerialize());
			// Saving without a change tells nobody.
			if (array_diff_key($before, ['updated_at' => 0]) != array_diff_key($m->jsonSerialize(), ['updated_at' => 0])) {
				$this->timelineChanged($event, $m, $m->getStatus() === 'done' && $before['status'] !== 'done' ? 'done' : 'changed', $before['due_date']);
			}
			return $m->jsonSerialize();
		});
	}

	#[NoAdminRequired]
	public function milestoneRemove(int $id, int $milestone_id): JSONResponse {
		return $this->wrap(function () use ($id, $milestone_id) {
			$this->perm->require('events.write');
			$m = $this->milestoneMapper->find($milestone_id);
			if ($m->getEventId() !== $id) {
				throw new ApiException('Not found', 404);
			}
			$event = $this->mapper->find($id);
			$this->milestoneMapper->delete($m);
			$this->audit->diff('event_milestone', $milestone_id, null, ['_action' => 'deleted']);
			$this->timelineChanged($event, $m, 'deleted');
			return ['ok' => true];
		});
	}

	#[NoAdminRequired]
	public function backfillObligations(): JSONResponse {
		return $this->wrap(function () {
			$this->perm->require('events.write');
			$provider = $this->modules->provider(\OCA\Leiterrunde\Module\IObligationProvider::class);
			if ($provider === null) {
				throw new ApiException('Finances module not active', 503);
			}
			$created = 0;
			foreach ($this->mapper->findAll() as $event) {
				foreach ($this->regMapper->findForEvent($event->getId()) as $r) {
					$price = RegistrationApprovalService::price($event, $r);
					if ($r->getStatus() !== 'active' || $r->getObligationId() !== null || $price <= 0) {
						continue;
					}
					$ref = $r->getPaymentRef();
					if ($ref === null || $ref === '') {
						$ref = 'EVT' . $event->getId() . '-REG' . $r->getRemoteRegId();
						$r->setPaymentRef($ref);
					}
					$oid = $provider->ensure(
						$ref, $r->getName(), 'Teilnahmebeitrag: ' . $event->getTitle(),
						number_format($price, 2, '.', ''),
						$event->getRegDeadline() ?? $event->getStartDate(),
						$r->getId(), null
					);
					$r->setObligationId($oid);
					$r->setUpdatedAt(time());
					$this->regMapper->update($r);
					$created++;
				}
			}
			return ['ok' => true, 'created' => $created];
		});
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function teamCheck(int $id): JSONResponse {
		return $this->team($id);
	}

	private function presetCreate(string $kind): JSONResponse {
		$this->perm->require('events.write');
		$params = $this->request->getParams();
		$rawId = $params['id'] ?? '';
		$rawLabel = $params['label'] ?? '';
		if (!is_scalar($rawId) || !is_scalar($rawLabel)) {
			throw new ApiException('Invalid preset label', 422);
		}
		$id = trim((string)$rawId);
		if ($kind === 'reg_fields') {
			$id = $id === '' ? $this->templates->suggestRegFieldSetId((string)$rawLabel) : $id;
			if ($this->templates->getRegFieldSet($id) !== null) {
				throw new ApiException('Preset already exists', 422);
			}
			return new JSONResponse($this->templates->saveRegFieldSet($id, $params), Http::STATUS_CREATED);
		}
		$id = $id === '' ? $this->templates->suggestMilestoneSetId((string)$rawLabel) : $id;
		if ($this->templates->getMilestoneSet($id) !== null) {
			throw new ApiException('Preset already exists', 422);
		}
		return new JSONResponse($this->templates->saveMilestoneSet($id, $params), Http::STATUS_CREATED);
	}

	private function presetUpdate(string $kind, string $id): array {
		$this->perm->require('events.write');
		if ($kind === 'reg_fields') {
			if ($this->templates->getRegFieldSet($id) === null) {
				throw new ApiException('Unknown registration field set', 422);
			}
			return $this->templates->saveRegFieldSet($id, $this->request->getParams());
		}
		if ($this->templates->getMilestoneSet($id) === null) {
			throw new ApiException('Unknown timeline preset', 422);
		}
		return $this->templates->saveMilestoneSet($id, $this->request->getParams());
	}

	private function presetDelete(string $kind, string $id): array {
		$this->perm->require('events.write');
		if ($kind === 'reg_fields') {
			$this->templates->deleteRegFieldSet($id);
		} else {
			$this->templates->deleteMilestoneSet($id);
		}
		return ['ok' => true];
	}

	private function planArchive(Event $event): array {
		$date = $this->request->getParam('due_date');
		$before = $this->archive->planned($event->getId())?->getDueDate();
		$m = $this->archive->plan($event, is_string($date) ? $date : '', date('Y-m-d'));
		if ($m->getDueDate() !== $before) {
			$this->timelineChanged($event, $m, $before === null ? 'added' : 'changed', $before);
		}
		return $m->jsonSerialize();
	}

	private function timelineChanged(Event $event, EventMilestone $m, string $action, ?string $dueBefore = null): void {
		$this->notify->timelineChanged($event, $m, $action, $this->perm->requireLoggedIn()->getUID(), date('Y-m-d'), $dueBefore);
	}

	private function milestoneInput(): array {
		return array_intersect_key($this->request->getParams(), array_flip(['label', 'kind', 'due_date', 'amount', 'status', 'notes']));
	}

	private function applyFields(Event $e, array $data, bool $partial = false): void {
		if (isset($data['title'])) {
			if (trim($data['title']) === '') {
				throw new ApiException('Titel ist erforderlich', 422);
			}
			$e->setTitle(trim($data['title']));
		}
		foreach (['start_date' => 'setStartDate', 'end_date' => 'setEndDate', 'reg_deadline' => 'setRegDeadline', 'presale_until' => 'setPresaleUntil'] as $k => $setter) {
			if (array_key_exists($k, $data)) {
				$v = $data[$k];
				if ($v !== null && $v !== '') {
					if (\DateTimeImmutable::createFromFormat('!Y-m-d', $v) === false) {
						throw new ApiException('Invalid date: %s', 422, [$k]);
					}
					$e->$setter($v);
				} else {
					$e->$setter(null);
				}
			}
		}
		foreach (['description' => 'setDescription', 'location' => 'setLocation'] as $k => $setter) {
			if (array_key_exists($k, $data)) {
				$e->$setter($data[$k]);
			}
		}
		if (array_key_exists('fee', $data)) {
			$e->setFee($data['fee'] === null ? null : number_format((float)$data['fee'], 2, '.', ''));
		}
		if (array_key_exists('capacity', $data)) {
			$e->setCapacity($data['capacity'] === null ? null : (int)$data['capacity']);
		}
		foreach (['age_min' => 'setAgeMin', 'age_max' => 'setAgeMax'] as $k => $setter) {
			if (array_key_exists($k, $data)) {
				$e->$setter($data[$k]);
			}
		}
		AgeRange::validate($e->getAgeMin(), $e->getAgeMax());
		if (array_key_exists('reg_fields', $data)) {
			$v = (string)($data['reg_fields'] ?? '');
			if ($v === '') {
				$v = '[]';
			}
			$this->settings->validateRegFields($v);
			$e->setRegFields($v);
		}
		if (array_key_exists('event_type', $data) && $data['event_type'] !== null) {
			if ($this->templates->get((string)$data['event_type']) === null) {
				throw new ApiException('Unknown event type', 422);
			}
			$e->setEventType((string)$data['event_type']);
		}
		if (array_key_exists('audience', $data)) {
			$v = $data['audience'];
			if ($v !== null && !in_array($v, ['kids', 'youth', 'both'], true)) {
				throw new ApiException('Invalid audience', 422);
			}
			$e->setAudience($v);
		}
		if (array_key_exists('presale_enabled', $data)) {
			$v = filter_var($data['presale_enabled'], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
			if ($v === null) {
				throw new ApiException('Invalid pre-sale flag', 422);
			}
			$e->setPresaleEnabled($v);
		}
		if (array_key_exists('verification_valid_days', $data) && $data['verification_valid_days'] !== null) {
			$days = (int)$data['verification_valid_days'];
			if ($days < 1 || $days > 3650) {
				throw new ApiException('Invalid verification validity', 422);
			}
			$e->setVerificationValidDays($days);
		}
		if (array_key_exists('reg_start_at', $data)) {
			$v = $data['reg_start_at'];
			if ($v !== null && ($v < 0 || $v > 4102444800)) {
				throw new ApiException('Invalid registration start', 422);
			}
			$e->setRegStartAt($v);
		}
		if (array_key_exists('reg_paused', $data) && $data['reg_paused'] !== null) {
			$e->setRegPausedAt($data['reg_paused'] ? ($e->getRegPausedAt() ?? time()) : null);
		}
		if (($data['reg_enabled'] ?? null) !== null) {
			$e->setRegOffAt($data['reg_enabled'] ? null : ($e->getRegOffAt() ?? time()));
		}
		if (($data['web_visibility'] ?? null) !== null) {
			if (!in_array($data['web_visibility'], [Event::WEB_LIST, Event::WEB_TAG, Event::WEB_OFF], true)) {
				throw new ApiException('Invalid visibility', 422);
			}
			$e->setWebVisibility($data['web_visibility']);
		}
		if (($data['web_team'] ?? null) !== null) {
			if (!in_array($data['web_team'], [Event::TEAM_LEADERS, Event::TEAM_ALL, Event::TEAM_NONE], true)) {
				throw new ApiException('Invalid visibility', 422);
			}
			$e->setWebTeam($data['web_team']);
		}
		if (array_key_exists('web_tags', $data)) {
			$e->setWebTags(WebTags::normalize((string)$data['web_tags']));
		}
		if ($e->getWebVisibility() === Event::WEB_TAG && $e->getWebTags() === null) {
			throw new ApiException('Please enter at least one tag', 422);
		}
		if (($data['confirmation'] ?? null) !== null) {
			if (!in_array($data['confirmation'], [Event::CONFIRM_AUTO, Event::CONFIRM_MANUAL], true)) {
				throw new ApiException('Invalid confirmation mode', 422);
			}
			$e->setConfirmation($data['confirmation']);
		}
		if (array_key_exists('bank_account_id', $data)) {
			$account = $data['bank_account_id'];
			// The current one may stay, even if it is not available at the moment.
			if ($account !== null && $account !== $e->getBankAccountId() && $this->mailContext->account($account) === null) {
				throw new ApiException('Unknown bank account', 422);
			}
			$e->setBankAccountId($account);
		}
		if (array_key_exists('terms_url', $data)) {
			$e->setTermsUrl(ConsentService::url($data['terms_url']) ?: null);
		}
		if (array_key_exists('contact_email', $data)) {
			$e->setContactEmail(MailText::email($data['contact_email']));
		}
		if (array_key_exists('tickets', $data)) {
			$e->setTickets((string)json_encode(TicketService::validate($data['tickets']), JSON_UNESCAPED_UNICODE));
		}
		if ($e->getRegStartAt() !== null && $e->getRegDeadline() !== null
			&& $e->getRegStartAt() >= (int)strtotime($e->getRegDeadline() . ' +2 days')) {
			throw new ApiException('Registration would start after its deadline', 422);
		}
		if ($e->getPresaleEnabled() && ($e->getPresaleUntil() === null || $e->getPresaleUntil() === '')) {
			throw new ApiException('Pre-sale end date required', 422);
		}
		if (!$partial) {
			if ($e->getStartDate() === '') {
				throw new ApiException('Start date required', 422);
			}
			if (trim($e->getTitle()) === '') {
				throw new ApiException('Titel ist erforderlich', 422);
			}
		}
	}
}
