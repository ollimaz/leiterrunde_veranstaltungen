<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

return [
	'routes' => [
		['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],
		['name' => 'Api\\Events#index', 'url' => '/api/events', 'verb' => 'GET'],
		['name' => 'Api\\Events#create', 'url' => '/api/events', 'verb' => 'POST'],
		['name' => 'Api\\Events#teamRoles', 'url' => '/api/events/team-roles', 'verb' => 'GET'],
		['name' => 'Api\\Events#templates', 'url' => '/api/events/templates', 'verb' => 'GET'],
		['name' => 'Api\\Events#templateCreate', 'url' => '/api/templates', 'verb' => 'POST'],
		['name' => 'Api\\Events#templateUpdate', 'url' => '/api/templates/{id}', 'verb' => 'PUT'],
		['name' => 'Api\\Events#templateDelete', 'url' => '/api/templates/{id}', 'verb' => 'DELETE'],
		['name' => 'Api\\Events#templatePresets', 'url' => '/api/template-presets', 'verb' => 'GET'],
		['name' => 'Api\\Events#regFieldSetCreate', 'url' => '/api/template-presets/reg-fields', 'verb' => 'POST'],
		['name' => 'Api\\Events#regFieldSetUpdate', 'url' => '/api/template-presets/reg-fields/{id}', 'verb' => 'PUT'],
		['name' => 'Api\\Events#regFieldSetDelete', 'url' => '/api/template-presets/reg-fields/{id}', 'verb' => 'DELETE'],
		['name' => 'Api\\Events#milestoneSetCreate', 'url' => '/api/template-presets/milestones', 'verb' => 'POST'],
		['name' => 'Api\\Events#milestoneSetUpdate', 'url' => '/api/template-presets/milestones/{id}', 'verb' => 'PUT'],
		['name' => 'Api\\Events#milestoneSetDelete', 'url' => '/api/template-presets/milestones/{id}', 'verb' => 'DELETE'],
		['name' => 'Api\\Events#show', 'url' => '/api/events/{id}', 'verb' => 'GET'],
		['name' => 'Api\\Events#update', 'url' => '/api/events/{id}', 'verb' => 'PUT'],
		['name' => 'Api\\Events#destroy', 'url' => '/api/events/{id}', 'verb' => 'DELETE'],
		['name' => 'Api\\Events#publish', 'url' => '/api/events/{id}/publish', 'verb' => 'POST'],
		['name' => 'Api\\Events#calculation', 'url' => '/api/events/{id}/calculation', 'verb' => 'GET'],
		['name' => 'Api\\Events#teamCheck', 'url' => '/api/events/{id}/team-check', 'verb' => 'GET'],
		['name' => 'Api\\Events#team', 'url' => '/api/events/{id}/team', 'verb' => 'GET'],
		['name' => 'Api\\Events#teamAdd', 'url' => '/api/events/{id}/team', 'verb' => 'POST'],
		['name' => 'Api\\Events#teamRemove', 'url' => '/api/events/{id}/team/{member_id}', 'verb' => 'DELETE'],
		['name' => 'Api\\Events#costs', 'url' => '/api/events/{id}/costs', 'verb' => 'GET'],
		['name' => 'Api\\Events#costAdd', 'url' => '/api/events/{id}/costs', 'verb' => 'POST'],
		['name' => 'Api\\Events#costRemove', 'url' => '/api/events/{id}/costs/{cost_id}', 'verb' => 'DELETE'],
		['name' => 'Api\\Events#milestones', 'url' => '/api/events/{id}/milestones', 'verb' => 'GET'],
		['name' => 'Api\\Events#milestoneAdd', 'url' => '/api/events/{id}/milestones', 'verb' => 'POST'],
		['name' => 'Api\\Events#milestoneUpdate', 'url' => '/api/events/{id}/milestones/{milestone_id}', 'verb' => 'PUT'],
		['name' => 'Api\\Events#milestoneRemove', 'url' => '/api/events/{id}/milestones/{milestone_id}', 'verb' => 'DELETE'],
		['name' => 'Api\\Events#backfillObligations', 'url' => '/api/backfill-obligations', 'verb' => 'POST'],
		['name' => 'Api\\Termine#index', 'url' => '/api/termine', 'verb' => 'GET'],
		['name' => 'Api\\Termine#create', 'url' => '/api/termine', 'verb' => 'POST'],
		['name' => 'Api\\Termine#audienceMeta', 'url' => '/api/termine/audience-meta', 'verb' => 'GET'],
		['name' => 'Api\\Termine#show', 'url' => '/api/termine/{id}', 'verb' => 'GET'],
		['name' => 'Api\\Termine#update', 'url' => '/api/termine/{id}', 'verb' => 'PUT'],
		['name' => 'Api\\Termine#destroy', 'url' => '/api/termine/{id}', 'verb' => 'DELETE'],
		['name' => 'Api\\Families#index', 'url' => '/api/families', 'verb' => 'GET'],
		['name' => 'Api\\Families#show', 'url' => '/api/families/{id}', 'verb' => 'GET'],
		['name' => 'Api\\Families#update', 'url' => '/api/families/{id}', 'verb' => 'PUT'],
		['name' => 'Api\\Families#destroy', 'url' => '/api/families/{id}', 'verb' => 'DELETE'],
		['name' => 'Api\\Registrations#index', 'url' => '/api/registrations', 'verb' => 'GET'],
		['name' => 'Api\\Registrations#update', 'url' => '/api/registrations/{id}', 'verb' => 'PUT'],
		['name' => 'Api\\Registrations#destroy', 'url' => '/api/registrations/{id}', 'verb' => 'DELETE'],
		['name' => 'Api\\Settings#show', 'url' => '/api/settings', 'verb' => 'GET'],
		['name' => 'Api\\Settings#update', 'url' => '/api/settings', 'verb' => 'PUT'],
		['name' => 'Api\\Settings#regenerate_secret', 'url' => '/api/settings/secret/regenerate', 'verb' => 'POST'],
	],
];
