<?php
declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Leiterrunde
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
?>
<!DOCTYPE html>
<html lang="<?php p($_['language']); ?>">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex">
	<title><?php p($l->t('Kiosk')); ?></title>
	<link rel="icon" href="data:,">
	<link rel="stylesheet" href="<?php p($_['style']); ?>">
	<script type="application/json" id="kasse-config"><?php print_unescaped(json_encode($_['config'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)); ?></script>
	<script type="module" nonce="<?php p($_['cspNonce']); ?>" src="<?php p($_['script']); ?>"></script>
</head>
<body>
	<div id="kasse"></div>
	<noscript><?php p($l->t('The kiosk needs JavaScript.')); ?></noscript>
</body>
</html>
