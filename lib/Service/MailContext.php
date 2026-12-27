<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Service;

use OCA\Leiterrunde\Db\Person;
use OCA\Leiterrunde\Db\PersonMapper;
use OCA\LeiterrundeVeranstaltungen\Db\Event;
use OCA\LeiterrundeVeranstaltungen\Db\EventTeam;
use OCA\LeiterrundeVeranstaltungen\Db\EventTeamMapper;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\App\IAppManager;
use OCP\Defaults;
use OCP\Server;
use Psr\Log\LoggerInterface;

/**
 * Values for emails that do not come from the event itself: the sender, the
 * insurance, the people in charge and the bank account the team picked. The accounts belong to the app
 * leiterrunde_finanzen. Without it, or without a choice, there simply is none.
 */
class MailContext {
	private const FINANCE_APP = 'leiterrunde_finanzen';
	/** Part of leiterrunde_finanzen, which does not have to be installed. */
	private const CATALOG = 'OCA\LeiterrundeFinanzen\Service\BankAccountCatalog';

	/**
	 * Roles whose holders are named to the families, with phone and email. Close
	 * variants only: "Stellvertretende Leitung" or "Leiter/in" must not match.
	 */
	private const LEADER_ROLE = '/^((verantwortliche|gesamt|haupt|lager|freizeit)[ -]?)?leitung$/iu';

	public function __construct(
		private ModuleConfigService $config,
		private Defaults $defaults,
		private IAppManager $apps,
		private LoggerInterface $logger,
		private EventTeamMapper $team,
		private PersonMapper $persons,
	) {
	}

	public function senderName(): string {
		return MailText::line($this->config->get('mail_sender_name', $this->defaults->getName()));
	}

	/** @return array<string, string> placeholders with their values, empty ones included */
	public function values(Event $event): array {
		return ['absender' => $this->senderName(), 'versicherung' => $this->config->get('mail_insurance')]
			+ $this->leaders((int)$event->getId())
			+ self::accountValues($this->account($event->getBankAccountId()));
	}

	/** @return array<string, string> {leitung}, {leitung handy} and {leitung mail} */
	public function leaders(int $eventId): array {
		$team = $eventId === 0 ? [] : array_filter($this->team->findForEvent($eventId), static fn (EventTeam $t) => self::isLeader($t->getRole()));
		usort($team, static fn (EventTeam $a, EventTeam $b) => $a->getId() <=> $b->getId());
		$persons = [];
		foreach ($team as $t) {
			try {
				$persons[$t->getPersonId()] ??= $this->persons->find($t->getPersonId());
			} catch (DoesNotExistException) {
				// Deleted in the core app, but still in the team.
			}
		}
		return self::leaderValues(array_values($persons));
	}

	public static function isLeader(?string $role): bool {
		return preg_match(self::LEADER_ROLE, trim((string)$role)) === 1;
	}

	/** @param list<Person> $persons @return array<string, string> */
	public static function leaderValues(array $persons): array {
		$names = $phones = $mails = [];
		foreach ($persons as $p) {
			$name = MailText::line($p->getFirstName() . ' ' . $p->getLastName());
			// With several people it has to be clear whose number it is.
			$whose = count($persons) > 1 ? ' (' . $name . ')' : '';
			$phone = MailText::line((string)$p->getMobile()) ?: MailText::line((string)$p->getPhone());
			$mail = MailText::line((string)$p->getEmail());
			$names[] = $name;
			$phones[] = $phone === '' ? '' : $phone . $whose;
			$mails[] = $mail === '' ? '' : $mail . $whose;
		}
		$list = static fn (array $v) => implode(', ', array_filter($v, static fn (string $x) => $x !== ''));
		return ['leitung' => MailText::names($names), 'leitung handy' => $list($phones), 'leitung mail' => $list($mails)];
	}

	/** @param ?array{holder: string, iban: string, bic: string, bank: string} $account @return array<string, string> */
	public static function accountValues(?array $account): array {
		if ($account === null) {
			return [];
		}
		$lines = ['Kontoinhaber' => $account['holder'], 'IBAN' => $account['iban'], 'BIC' => $account['bic'], 'Bank' => $account['bank']];
		$filled = array_filter($lines, static fn (string $v) => $v !== '');
		return [
			'konto' => implode("\n", array_map(static fn (string $k, string $v) => $k . ': ' . $v, array_keys($filled), $filled)),
			'kontoinhaber' => $account['holder'],
			'iban' => $account['iban'],
			'bic' => $account['bic'],
			'bank' => $account['bank'],
		];
	}

	/** Whether there is an app that keeps bank accounts. */
	public function hasAccounts(): bool {
		return $this->catalog() !== null;
	}

	/** @return list<array{id: int, name: string, holder: string, iban: string, bic: string, bank: string}> */
	public function accounts(): array {
		$catalog = $this->catalog();
		return $catalog === null ? [] : $this->safely(static fn () => array_values(array_map([self::class, 'clean'], $catalog->all())), []);
	}

	/** @return ?array{id: int, name: string, holder: string, iban: string, bic: string, bank: string} */
	public function account(?int $id): ?array {
		$catalog = $id === null ? null : $this->catalog();
		return $catalog === null ? null : $this->safely(static function () use ($catalog, $id) {
			$account = $catalog->get($id);
			return $account === null ? null : self::clean($account);
		}, null);
	}

	private static function clean(array $account): array {
		$out = ['id' => (int)$account['id']];
		foreach (['name', 'holder', 'iban', 'bic', 'bank'] as $k) {
			$out[$k] = MailText::line((string)($account[$k] ?? ''));
		}
		return $out;
	}

	private function catalog(): ?object {
		if (!$this->apps->isInstalled(self::FINANCE_APP) || !class_exists(self::CATALOG)) {
			return null;
		}
		return $this->safely(static fn () => Server::get(self::CATALOG), null);
	}

	/** A problem in the other app must not stop events or emails. */
	private function safely(callable $fn, mixed $fallback): mixed {
		try {
			return $fn();
		} catch (\Throwable $e) {
			$this->logger->warning('Leiterrunde bank accounts not available: ' . $e::class);
			return $fallback;
		}
	}
}
