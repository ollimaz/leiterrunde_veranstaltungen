<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Exception\ApiException;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventMilestone;
use OCA\LeiterrundeVeranstaltungen\Db\EventMilestoneMapper;
use OCA\LeiterrundeVeranstaltungen\Db\MailTemplateMapper;

/**
 * Events copy the values of their template when they are created. This finds what an
 * existing event lacks compared to its template today, and takes over what the team chooses.
 */
class TemplateChangeService {
	/** Events without a template start with the standard fields from the app settings. */
	public const NO_TEMPLATE = 'custom';

	public function __construct(
		private EventTemplateService $templates,
		private ModuleConfigService $config,
		private MailTemplateMapper $mailTemplates,
		private MailContext $mailContext,
		private EventMilestoneMapper $milestoneMapper,
		private EventMilestoneService $milestones,
		private ScheduleService $schedule,
	) {
	}

	private function template(string $id): array {
		$template = $this->templates->get($id);
		if ($template === null) {
			throw new ApiException('Unknown template', 422);
		}
		if ($id === self::NO_TEMPLATE && $template['reg_fields'] === []) {
			$template['reg_fields'] = json_decode($this->config->get('default_reg_fields', '[]'), true) ?: [];
		}
		return $template;
	}

	/**
	 * What the event could take over. "missing": the event has nothing there, so nothing
	 * gets lost. Everything else would replace something the event has on its own.
	 * @return list<array{key: string, missing: bool, current: mixed, new: mixed}>
	 */
	public function changes(Event $event, string $templateId, string $today): array {
		$t = $this->template($templateId);
		$out = [];
		$add = static function (string $key, mixed $current, mixed $new, ?bool $missing = null) use (&$out): void {
			if ($new !== null && $new !== $current) {
				$out[] = ['key' => $key, 'missing' => $missing ?? ($current === null || $current === ''), 'current' => $current, 'new' => $new];
			}
		};
		$money = static fn (?string $v): ?string => $v === null || $v === '' ? null : number_format((float)$v, 2, '.', '');

		$add('audience', $event->getAudience(), $t['audience']);
		$add('capacity', $event->getCapacity(), $t['capacity']);
		$add('fee', $money($event->getFee()), $money($t['fee']));
		$account = $t['bank_account_id'] ?? null;
		if ($account !== null && $this->mailContext->account($account) !== null) {
			$add('bank_account_id', $event->getBankAccountId(), $account);
		}
		$add('contact_email', $event->getContactEmail(), $t['contact_email'] ?? null);

		$deadline = $this->deadline($event, $t['reg_deadline_offset']);
		// A date in the past would only close the registration.
		if ($deadline !== null && $deadline >= $today) {
			$add('reg_deadline', $event->getRegDeadline() ?: null, $deadline);
		}

		$tags = WebTags::split($event->getWebTags());
		$newTags = array_values(array_diff(WebTags::split($t['web_tags'] ?? null), $tags));
		$add('web_tags', $tags, $newTags === [] ? null : $newTags, true);
		// Events are shown everywhere unless someone decides otherwise, so "list" is nothing to take over.
		$visibility = $t['web_visibility'] ?? Event::WEB_LIST;
		$add('web_visibility', $event->getWebVisibility(), $visibility === Event::WEB_LIST ? null : $visibility, false);

		$own = array_column(self::fields($event), null, 'key');
		$labels = static fn (array $fields): ?array => $fields === [] ? null : array_values(array_column($fields, 'label'));
		$add('reg_fields', [], $labels(array_filter($t['reg_fields'], static fn ($f) => !isset($own[$f['key']]))), true);
		$add('reg_fields_changed', [], $labels(self::changedFields($own, $t['reg_fields'])), false);

		$mail = $this->mail($t);
		if ($mail !== null) {
			$current = json_decode((string)$event->getMailConfirmation(), true);
			if (!is_array($current) || [$current['subject'] ?? '', $current['body'] ?? ''] !== [$mail['subject'], $mail['body']]) {
				$add('mail_confirmation', is_array($current) ? ($current['subject'] ?? '') : null, $mail['name'], !is_array($current));
			}
		}

		$add('milestones', [], $labels($this->newMilestones($event, $t, $today)), true);
		$plan = $this->newPlanEntries($event, $t);
		$add('day_plan', 0, $plan === 0 ? null : $plan, !$this->schedule->hasEntries($event));
		return $out;
	}

	/**
	 * Take over the chosen changes. The caller stores the event.
	 * @param string[] $keys
	 * @return EventMilestone[] new entries of the timeline
	 */
	public function apply(Event $event, string $templateId, array $keys, string $today): array {
		$changes = array_column($this->changes($event, $templateId, $today), null, 'key');
		foreach ($keys as $key) {
			if (!is_string($key) || !isset($changes[$key])) {
				throw new ApiException('The event or the template has changed in the meantime. Please reload the page.', 409);
			}
		}
		$t = $this->template($templateId);
		$has = static fn (string $key): bool => in_array($key, $keys, true);
		foreach ([
			'audience' => $event->setAudience(...),
			'capacity' => $event->setCapacity(...),
			'fee' => $event->setFee(...),
			'bank_account_id' => $event->setBankAccountId(...),
			'contact_email' => $event->setContactEmail(...),
			'reg_deadline' => $event->setRegDeadline(...),
			'web_visibility' => $event->setWebVisibility(...),
		] as $key => $set) {
			if ($has($key)) {
				$set($changes[$key]['new']);
			}
		}
		if ($has('web_tags')) {
			$event->setWebTags(WebTags::normalize(implode(',', array_merge($changes['web_tags']['current'], $changes['web_tags']['new']))));
		}
		if ($event->getWebVisibility() === Event::WEB_TAG && $event->getWebTags() === null) {
			throw new ApiException('Please enter at least one tag', 422);
		}
		if ($event->getRegStartAt() !== null && $event->getRegDeadline() !== null
			&& $event->getRegStartAt() >= (int)strtotime($event->getRegDeadline() . ' +2 days')) {
			throw new ApiException('Registration would start after its deadline', 422);
		}
		if ($has('reg_fields') || $has('reg_fields_changed')) {
			$event->setRegFields((string)json_encode(self::mergedFields(self::fields($event), $t['reg_fields'], $has('reg_fields'), $has('reg_fields_changed')), JSON_UNESCAPED_UNICODE));
		}
		if ($has('mail_confirmation')) {
			$mail = $this->mail($t);
			$event->setMailConfirmation((string)json_encode(['subject' => $mail['subject'], 'body' => $mail['body']], JSON_UNESCAPED_UNICODE));
		}
		if ($templateId !== self::NO_TEMPLATE) {
			$event->setEventType($templateId);
		}
		$new = $has('milestones') ? $this->milestones->materialize($event, $this->newMilestones($event, $t, $today), $this->milestoneMapper) : [];
		if ($has('day_plan')) {
			$this->schedule->applyPlan($event, $t['day_plan']);
		}
		return $new;
	}

	private function deadline(Event $event, ?int $offset): ?string {
		$start = \DateTimeImmutable::createFromFormat('!Y-m-d', $event->getStartDate());
		return $start === false || $offset === null ? null : $start->modify(sprintf('%+d days', $offset))->format('Y-m-d');
	}

	private static function fields(Event $event): array {
		$fields = json_decode((string)$event->getRegFields(), true);
		return is_array($fields) ? array_values(array_filter($fields, static fn ($f) => is_array($f) && isset($f['key']))) : [];
	}

	/** @return array[] questions of the template that the event asks in another way */
	private static function changedFields(array $own, array $fields): array {
		$text = static fn (array $f): array => [$f['label'] ?? '', $f['type'] ?? '', (bool)($f['required'] ?? false), array_values((array)($f['options'] ?? []))];
		return array_filter($fields, static fn ($f) => isset($own[$f['key']]) && $text($own[$f['key']]) !== $text($f));
	}

	/** Questions that only the event has always stay, because families may have answered them. */
	private static function mergedFields(array $own, array $fields, bool $addNew, bool $replace): array {
		$byKey = array_column($fields, null, 'key');
		if ($replace) {
			$own = array_map(static fn ($f) => $byKey[$f['key']] ?? $f, $own);
		}
		if ($addNew) {
			$known = array_column($own, 'key');
			$own = array_merge($own, array_values(array_filter($fields, static fn ($f) => !in_array($f['key'], $known, true))));
		}
		if (count($own) > 50) {
			throw new ApiException('Too many template registration fields', 422);
		}
		return $own;
	}

	/** @return ?array{name: string, subject: string, body: string} */
	private function mail(array $template): ?array {
		$mail = $this->mailTemplates->findById($template['mail_template_id'] ?? null);
		return $mail === null ? null : ['name' => $mail->getName(), 'subject' => $mail->getSubject(), 'body' => $mail->getBody()];
	}

	/** @return array[] entries whose name the timeline does not have yet and that are not over */
	private function newMilestones(Event $event, array $template, string $today): array {
		$known = array_map(static fn (EventMilestone $m) => mb_strtolower(trim($m->getLabel())), $this->milestoneMapper->findForEvent((int)$event->getId()));
		return array_values(array_filter($template['milestones'], fn ($m) => !in_array(mb_strtolower(trim($m['label'])), $known, true)
			&& $this->deadline($event, (int)$m['offset_days']) >= $today));
	}

	private function newPlanEntries(Event $event, array $template): int {
		if ($template['day_plan'] === []) {
			return 0;
		}
		try {
			return $this->schedule->applyPlan($event, $template['day_plan'], null, true);
		} catch (ApiException) {
			return 0; // too long for a normal day
		}
	}
}
