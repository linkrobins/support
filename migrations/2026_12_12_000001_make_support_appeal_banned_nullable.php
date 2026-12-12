<?php

/*
 * This file is part of linkrobins/support.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

// flarum/gdpr's anonymization sets every users column it does not know to
// NULL. With this column NOT NULL, Postgres rejected the save and every
// anonymization request failed. NULL reads as "not appeal-banned"
// everywhere ((bool) casts, and the filter treats NULL as false).
return [
    'up' => function (Builder $schema) {
        $schema->table('users', function (Blueprint $table) {
            $table->boolean('support_appeal_banned')->nullable()->default(false)->change();
        });
    },
    'down' => function (Builder $schema) {
        $schema->getConnection()->table('users')->whereNull('support_appeal_banned')->update(['support_appeal_banned' => false]);
        $schema->table('users', function (Blueprint $table) {
            $table->boolean('support_appeal_banned')->nullable(false)->default(false)->change();
        });
    },
];
