<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\LeiterrundeVeranstaltungen\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Emails to families: templates, sent and planned emails, and who got which one. */
class Version1000Date20261224200000 extends SimpleMigrationStep {
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('lr_mail_templates')) {
			$table = $schema->createTable('lr_mail_templates');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 100]);
			$table->addColumn('subject', Types::STRING, ['notnull' => true, 'length' => 200]);
			$table->addColumn('body', Types::TEXT, ['notnull' => true]);
			$table->addColumn('updated_at', Types::BIGINT, ['notnull' => true]);
			$table->setPrimaryKey(['id']);
		}

		if (!$schema->hasTable('lr_event_mails')) {
			$table = $schema->createTable('lr_event_mails');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('event_id', Types::BIGINT, ['notnull' => true]);
			// Chosen by the browser for each email, so a repeated request cannot send it twice.
			$table->addColumn('request_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('subject', Types::STRING, ['notnull' => true, 'length' => 200]);
			$table->addColumn('body', Types::TEXT, ['notnull' => true]);
			$table->addColumn('audience', Types::STRING, ['notnull' => true, 'length' => 16]);
			$table->addColumn('registration_ids', Types::TEXT, ['notnull' => false]);
			$table->addColumn('auto_later', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16]);
			$table->addColumn('send_at', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('created_by', Types::STRING, ['notnull' => true, 'length' => 64]);
			$table->addColumn('reply_to', Types::STRING, ['notnull' => false, 'length' => 320]);
			$table->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
			$table->setPrimaryKey(['id']);
			$table->addIndex(['event_id'], 'lr_evmail_event_idx');
			$table->addIndex(['status', 'send_at'], 'lr_evmail_status_idx');
			$table->addUniqueIndex(['request_id'], 'lr_evmail_request_uniq');
		}

		if (!$schema->hasTable('lr_event_mail_rcpt')) {
			$table = $schema->createTable('lr_event_mail_rcpt');
			$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$table->addColumn('mail_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('registration_id', Types::BIGINT, ['notnull' => true]);
			$table->addColumn('address_hash', Types::STRING, ['notnull' => false, 'length' => 64]);
			$table->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16]);
			$table->addColumn('error', Types::STRING, ['notnull' => false, 'length' => 32]);
			$table->addColumn('attempts', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('next_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->addColumn('changed_at', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$table->setPrimaryKey(['id']);
			$table->addUniqueIndex(['mail_id', 'registration_id'], 'lr_mrcpt_once_uniq');
			$table->addIndex(['status', 'next_at'], 'lr_mrcpt_status_idx');
		}

		$events = $schema->getTable('lr_events');
		if (!$events->hasColumn('mail_confirmation')) {
			$events->addColumn('mail_confirmation', Types::TEXT, ['notnull' => false]);
		}
		if (!$events->hasColumn('mail_fields')) {
			$events->addColumn('mail_fields', Types::TEXT, ['notnull' => false]);
		}
		if (!$events->hasColumn('bank_account_id')) {
			$events->addColumn('bank_account_id', Types::BIGINT, ['notnull' => false]);
		}
		return $schema;
	}
}
