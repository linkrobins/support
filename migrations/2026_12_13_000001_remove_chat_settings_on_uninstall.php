<?php

/*
 * This file is part of linkrobins/support.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Builder;

// The support chat keeps its configuration in settings rows only (no tables): the switches, the
// provider, model and prices, the monthly spend, and a provider key when one was saved through the
// admin panel. Nothing changes on upgrade. Uninstalling the extension runs `down`, which removes
// those rows so a stored key does not outlive the extension.
return [
    'up' => function (Builder $schema) {
    },
    'down' => function (Builder $schema) {
        $schema->getConnection()->table('settings')->where('key', 'like', 'linkrobins-support.chat%')->delete();
    },
];
